<?php

declare(strict_types=1);

namespace Tests\Feature\Ai\Metering;

use App\Ai\Agents\ErpCopilot;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\Gateway\ApprovedModelGateway;
use App\Ai\Services\AiFeatureGate;
use App\Ai\Services\AiTurnReceiptService;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\TextResponse;
use Symfony\Component\Process\Process;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

/**
 * Phase 04 acceptance tests covering atomic turn admission, two-worker MySQL
 * concurrency, replay safety, distinct parser metering, quotas, and rollback (M01–M06).
 */
final class TurnAdmissionAndConcurrencyTest extends TestCase
{
    use UsesAiMysql;

    private Company $company;
    private int $branchId;
    private int $fyId;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        RateLimiter::clear('ai:rpm:openai');

        $this->company = Company::create([
            'legal_name' => 'P04 Metering Mills Ltd',
            'code' => 'P04-' . Str::random(6),
            'status' => 'active',
            'country_code' => 'IN',
        ]);
        $this->branchId = $this->company->branches()->create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true])->id;
        $this->fyId = $this->company->fiscalYears()->create([
            'name' => 'FY 2026-27', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'status' => 'open',
        ])->id;
        $this->admin = User::create([
            'name' => 'P04 Admin', 'email' => Str::uuid() . '@p04.test', 'phone' => '9400000001',
            'password' => bcrypt('fixture'), 'role_id' => 1, 'is_active' => true, 'is_deleted' => false,
        ]);
        $this->company->users()->attach($this->admin->id, ['is_default' => true]);
        DB::table('company_user_branches')->insert([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id, 'branch_id' => $this->branchId,
        ]);

        config([
            'erp_ai.enabled' => true,
            'erp_ai.conversation_enabled' => true,
            'erp_ai.atomic_turn_receipts_enabled' => true,
            'erp_ai.provider' => 'openai',
            'erp_ai.model' => 'gpt-4o',
            'ai.providers.openai.key' => 'fixture-key',
            'ai.providers.openai.url' => 'https://provider.example/v1',
        ]);
        app(AiFeatureGate::class)->setCompanySetting($this->company->id, true, true);
        $this->actingAs($this->admin)->withSession($this->sessionVars());
    }

    public function test_m01_two_real_mysql_workers_with_barrier_claim_same_client_turn_id_once(): void
    {
        $clientTurnId = (string) Str::uuid();
        $threadId = (string) Str::uuid();
        $proposedThreadId = (string) Str::uuid();
        $payloadHash = hash('sha256', 'm01-concurrent-claim-' . $clientTurnId);
        $barrierDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zolo_m01_' . Str::random(8);
        mkdir($barrierDir, 0777, true);

        $workerScript = $barrierDir . DIRECTORY_SEPARATOR . 'worker.php';
        $autoload = str_replace('\\', '/', base_path('vendor/autoload.php'));
        $bootstrap = str_replace('\\', '/', base_path('bootstrap/app.php'));

        $code = <<<PHP
<?php
require '{$autoload}';
\$app = require '{$bootstrap}';
\$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();

[\$self, \$dir, \$id, \$actor, \$comp, \$br, \$fy, \$thread, \$turn, \$hash, \$proposed] = \$argv;
file_put_contents(\$dir . DIRECTORY_SEPARATOR . \$id . '.ready', '1');
\$deadline = microtime(true) + 10.0;
while (!file_exists(\$dir . DIRECTORY_SEPARATOR . 'go') && microtime(true) < \$deadline) {
    usleep(5000);
}
\$principal = new App\\Ai\\DTOs\\AiPrincipal((int) \$actor, (int) \$comp, (int) \$br, (int) \$fy, [], (string) Illuminate\\Support\\Str::uuid());
\$res = \$app->make(App\\Ai\\Services\\AiTurnReceiptService::class)->claim(\$principal, \$thread, \$turn, \$hash, \$proposed);
echo json_encode(\$res, JSON_THROW_ON_ERROR);
PHP;
        file_put_contents($workerScript, $code);

        $env = array_merge($_ENV, [
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) (getenv('DB_HOST') ?: '127.0.0.1'),
            'DB_PORT' => (string) (getenv('ERP_TEST_MYSQL_PORT') ?: getenv('DB_PORT') ?: '3307'),
            'DB_DATABASE' => (string) (getenv('ERP_TEST_MYSQL_DATABASE') ?: 'zolo_test_ai_release'),
            'DB_USERNAME' => (string) (getenv('ERP_TEST_MYSQL_USER') ?: getenv('DB_USERNAME') ?: 'zolo_erp'),
            'DB_PASSWORD' => (string) (getenv('ERP_TEST_MYSQL_PASSWORD') ?: getenv('DB_PASSWORD') ?: 'zolo_password_123'),
        ]);

        // Use random isolated positive ints that cannot collide with rolled-back fixture rows
        $actorId = random_int(800000000, 899999999);
        $companyId = random_int(800000000, 899999999);
        $branchId = random_int(800000000, 899999999);
        $fyId = random_int(800000000, 899999999);

        try {
            $p1 = new Process([PHP_BINARY, $workerScript, $barrierDir, 'w1', (string) $actorId, (string) $companyId, (string) $branchId, (string) $fyId, $threadId, $clientTurnId, $payloadHash, $proposedThreadId], base_path(), $env);
            $p2 = new Process([PHP_BINARY, $workerScript, $barrierDir, 'w2', (string) $actorId, (string) $companyId, (string) $branchId, (string) $fyId, $threadId, $clientTurnId, $payloadHash, $proposedThreadId], base_path(), $env);
            $p1->start();
            $p2->start();

            $deadline = microtime(true) + 10.0;
            while ((!file_exists($barrierDir . '/w1.ready') || !file_exists($barrierDir . '/w2.ready')) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($barrierDir . '/w1.ready');
            $this->assertFileExists($barrierDir . '/w2.ready');
            file_put_contents($barrierDir . '/go', '1');

            $p1->wait();
            $p2->wait();

            $this->assertSame(0, $p1->getExitCode(), $p1->getErrorOutput());
            $this->assertSame(0, $p2->getExitCode(), $p2->getErrorOutput());

            $r1 = json_decode(trim($p1->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            $r2 = json_decode(trim($p2->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            $outcomes = [$r1['outcome'], $r2['outcome']];
            sort($outcomes);

            $this->assertSame(['claimed', 'in_progress'], $outcomes);

            // Verify committed row count on a fresh connection outside the test's REPEATABLE READ snapshot
            $verifyDsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env['DB_HOST'], $env['DB_PORT'], $env['DB_DATABASE']);
            $verifyPdo = new \PDO($verifyDsn, $env['DB_USERNAME'], $env['DB_PASSWORD'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $stmt = $verifyPdo->prepare('SELECT COUNT(*) FROM ai_turn_receipts WHERE company_id = ? AND client_turn_id = ?');
            $stmt->execute([$companyId, $clientTurnId]);
            $this->assertSame(1, (int) $stmt->fetchColumn());
        } finally {
            $cleanDsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env['DB_HOST'], $env['DB_PORT'], $env['DB_DATABASE']);
            $cleanPdo = new \PDO($cleanDsn, $env['DB_USERNAME'], $env['DB_PASSWORD'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $del = $cleanPdo->prepare('DELETE FROM ai_turn_receipts WHERE company_id = ? AND client_turn_id = ?');
            $del->execute([$companyId, $clientTurnId]);
            @unlink($barrierDir . '/w1.ready');
            @unlink($barrierDir . '/w2.ready');
            @unlink($barrierDir . '/go');
            @unlink($workerScript);
            @rmdir($barrierDir);
        }
    }

    public function test_superseded_worker_cannot_finish_or_fail_another_claim(): void
    {
        $service = app(AiTurnReceiptService::class);
        $principal = app(\App\Ai\Services\AiPrincipalFactory::class)->createForUser(
            $this->admin->id, $this->company->id, $this->branchId, $this->fyId,
        );
        $claim = $service->claim($principal, null, (string) Str::uuid(), hash('sha256', 'test'), (string) Str::uuid());
        $id = $claim['receipt_id'];
        $newOwner = (string) Str::uuid();
        DB::table('ai_turn_receipts')->where('id', $id)->update(['run_id' => $newOwner]);
        $service->complete($principal, $id, 200, ['message' => 'obsolete']);
        $service->fail($principal, $id, 500);
        $this->assertDatabaseHas('ai_turn_receipts', [
            'id' => $id, 'status' => 'claimed', 'run_id' => $newOwner, 'response_json' => null,
        ]);
    }

    public function test_m02_same_client_turn_id_with_changed_message_returns_409_and_no_second_effect(): void
    {
        $clientTurnId = (string) Str::uuid();
        ErpCopilot::fake([
            new TextResponse('First safe response.', new TextUsage(100, 15), new Meta('openai', 'gpt-4o')),
        ])->preventStrayPrompts();

        $first = $this->postJson(route('ai.chat'), [
            'message' => 'Summarize available reports',
            'client_turn_id' => $clientTurnId,
        ])->assertOk();

        $second = $this->postJson(route('ai.chat'), [
            'message' => 'Different prompt text with same turn ID',
            'client_turn_id' => $clientTurnId,
        ])->assertConflict();

        $second->assertJsonPath('error_code', 'AI_TURN_PAYLOAD_CONFLICT');
        $this->assertSame(1, DB::table('ai_runs')->where('company_id', $this->company->id)->count());
        $this->assertSame(1, (int) DB::table('ai_usage_counters')->where('company_id', $this->company->id)->sum('request_count'));
        $this->assertNotEmpty($first->json('thread_id'));
    }

    public function test_m03_parser_then_fallthrough_meters_separately_with_single_user_admission(): void
    {
        $gateway = app(ApprovedModelGateway::class);
        $date = now('UTC')->toDateString();
        $threadId = $this->postJson(route('ai.threads.store'))->assertCreated()->json('id');
        $runId = (string) Str::uuid();
        $principal = new AiPrincipal($this->admin->id, $this->company->id, $this->branchId, $this->fyId, [], $runId);

        // Real runtime flow: parser admits BEFORE ai_runs is inserted as running, then
        // fallthrough admits again for the same requestId and inserts ai_runs as running.
        $gateway->admitRequest($principal, $date, $threadId);
        $gateway->admitRequest($principal, $date, $threadId);

        DB::table('ai_runs')->insert([
            'id' => $runId, 'thread_id' => $threadId, 'actor_id' => $this->admin->id,
            'company_id' => $this->company->id, 'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId,
            'agent_key' => 'erp_copilot', 'model_provider' => 'openai', 'model_key' => 'gpt-4o',
            'prompt_version' => 'v1', 'status' => 'running', 'request_hash' => hash('sha256', 'm03'),
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $step = new PendingStep(0, true, 'openai', 'gpt-4o', 'parse intent', [], [], null, null);
        $parserResult = $gateway->budgetStep($principal, $date, $step, function () use ($gateway, $step) {
            $gateway->admitProviderDispatch('https://provider.example/v1/responses');
            return new \Laravel\Ai\Gateway\StepResult(
                new \Laravel\Ai\Gateway\StepResponse(
                    '{"role":"ambiguous"}',
                    [],
                    \Laravel\Ai\Responses\Data\FinishReason::Stop,
                    new TextUsage(60, 10),
                    new Meta('openai', 'gpt-4o'),
                ),
                $step,
                null,
                null,
            );
        }, 'intent.parse')->response();

        $copilotStep = new PendingStep(1, true, 'openai', 'gpt-4o', 'answer user', [], [], null, null);
        $gateway->budgetStep($principal, $date, $copilotStep, function () use ($gateway, $copilotStep) {
            $gateway->admitProviderDispatch('https://provider.example/v1/responses');
            return new \Laravel\Ai\Gateway\StepResult(
                new \Laravel\Ai\Gateway\StepResponse(
                    'Here are the available reports.',
                    [],
                    \Laravel\Ai\Responses\Data\FinishReason::Stop,
                    new TextUsage(140, 20),
                    new Meta('openai', 'gpt-4o'),
                ),
                $copilotStep,
                null,
                null,
            );
        }, 'reasoning.step')->response();

        $this->assertNotNull($parserResult);
        $counter = DB::table('ai_usage_counters')->where('company_id', $this->company->id)->where('user_id', $this->admin->id)->first();
        $this->assertSame(1, (int) $counter->request_count);
        $this->assertSame(200, (int) $counter->input_tokens);
        $this->assertSame(30, (int) $counter->output_tokens);
        $this->assertSame(0, (int) $counter->reserved_tokens);
        $this->assertDatabaseHas('ai_model_invocations', ['run_id' => $runId, 'model_purpose' => 'intent.parse', 'input_tokens' => 60]);
        $this->assertDatabaseHas('ai_model_invocations', ['run_id' => $runId, 'model_purpose' => 'reasoning.step', 'input_tokens' => 140]);
    }

    public function test_m04_quota_exhausted_before_provider_blocks_dispatch_with_consistent_counters(): void
    {
        config(['erp_ai.daily_user_requests' => 1]);
        DB::table('ai_usage_counters')->insert([
            'company_id' => $this->company->id, 'user_id' => $this->admin->id, 'date' => now('UTC')->toDateString(),
            'request_count' => 1, 'input_tokens' => 10, 'output_tokens' => 5, 'reserved_tokens' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson(route('ai.chat'), [
            'message' => 'Should be blocked by quota',
            'client_turn_id' => (string) Str::uuid(),
        ])->assertTooManyRequests()->assertJsonPath('error_code', 'AI_QUOTA_EXCEEDED');

        Http::assertNothingSent();
        $this->assertSame(0, (int) DB::table('ai_usage_counters')->where('company_id', $this->company->id)->sum('reserved_tokens'));
    }

    public function test_m05_timeout_after_provider_acceptance_holds_unknown_usage_without_duplicate_billing(): void
    {
        $gateway = app(ApprovedModelGateway::class);
        ErpCopilot::fake([
            function () use ($gateway) {
                $gateway->admitProviderDispatch('https://provider.example/v1/responses');
                throw new ConnectionException('Simulated timeout after acceptance');
            },
        ])->preventStrayPrompts();

        $payload = [
            'message' => 'Trigger provider timeout after accept',
            'client_turn_id' => (string) Str::uuid(),
        ];
        $res = $this->postJson(route('ai.chat'), $payload)->assertStatus(502);
        $this->postJson(route('ai.chat'), $payload)->assertConflict()
            ->assertJsonPath('error_code', 'AI_TURN_RECONCILIATION_REQUIRED');

        $res->assertJsonPath('error_code', 'AI_PROVIDER_UNAVAILABLE');
        $this->assertGreaterThan(0, (int) DB::table('ai_usage_counters')->where('company_id', $this->company->id)->sum('reserved_tokens'));
        $this->assertSame(1, DB::table('ai_model_invocations')->where('company_id', $this->company->id)->where('status', 'failed')->count());
        $this->assertSame(1, DB::table('ai_runs')->where('company_id', $this->company->id)->where('status', 'failed')->count());
    }

    public function test_m06_reconnect_initial_turn_without_thread_id_reuses_original_receipt_and_thread(): void
    {
        $clientTurnId = (string) Str::uuid();
        ErpCopilot::fake([
            new TextResponse('Initial reply safely persisted.', new TextUsage(110, 12), new Meta('openai', 'gpt-4o')),
        ])->preventStrayPrompts();

        $first = $this->postJson(route('ai.chat'), [
            'message' => 'List available ERP reports',
            'client_turn_id' => $clientTurnId,
        ])->assertOk();
        $threadId = (string) $first->json('thread_id');

        // Reconnect without thread_id, same client_turn_id and message -> exact replay, zero new runs
        $replay = $this->postJson(route('ai.chat'), [
            'message' => 'List available ERP reports',
            'client_turn_id' => $clientTurnId,
        ])->assertOk();

        $this->assertSame($threadId, $replay->json('thread_id'));
        $this->assertSame($first->json('message'), $replay->json('message'));
        $this->assertSame($first->json('run_id'), $replay->json('run_id'));
        $this->assertSame(1, DB::table('ai_thread_scopes')->where('company_id', $this->company->id)->count());
        $this->assertSame(1, DB::table('ai_runs')->where('company_id', $this->company->id)->count());
        $this->assertSame(1, (int) DB::table('ai_usage_counters')->where('company_id', $this->company->id)->sum('request_count'));
    }

    public function test_phase04_rollback_flag_preserves_receipts_and_p0_protections(): void
    {
        $clientTurnId = (string) Str::uuid();
        ErpCopilot::fake([
            new TextResponse('Receipt stored.', new TextUsage(80, 10), new Meta('openai', 'gpt-4o')),
            new TextResponse('Total customer dues are ₹50,000.00.', new TextUsage(80, 10), new Meta('openai', 'gpt-4o')),
        ])->preventStrayPrompts();

        $this->postJson(route('ai.chat'), [
            'message' => 'Check available reports',
            'client_turn_id' => $clientTurnId,
        ])->assertOk();
        $this->assertSame(1, DB::table('ai_turn_receipts')->where('company_id', $this->company->id)->count());

        // Rollback flag OFF: existing receipts preserved AND Phase 02 verifier still suppresses hallucinated amount
        config(['erp_ai.atomic_turn_receipts_enabled' => false]);
        $after = $this->postJson(route('ai.chat'), [
            'message' => 'What are total customer dues?',
        ])->assertOk();
        $this->assertStringNotContainsString('50,000', (string) $after->json('message'));
        $this->assertSame(1, DB::table('ai_turn_receipts')->where('company_id', $this->company->id)->count());
    }

    private function sessionVars(): array
    {
        return ['company_id' => $this->company->id, 'branch_id' => $this->branchId, 'financial_year_id' => $this->fyId];
    }
}
