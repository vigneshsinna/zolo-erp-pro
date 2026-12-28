<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Ai\Gateway\ApprovedModelGateway;
use App\Ai\Services\PlatformAiSettingsService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesAiMysql;
use Tests\TestCase;

final class PlatformAiEngineConfigTest extends TestCase
{
    use UsesAiMysql;

    private User $developer;
    private User $regularUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->developer = User::create([
            'name' => 'Dev Operator',
            'email' => 'dev_' . uniqid() . '@example.com',
            'phone' => '9800000001',
            'password' => bcrypt('secret'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
            'is_developer' => true,
        ]);

        $this->regularUser = User::create([
            'name' => 'Normal User',
            'email' => 'usr_' . uniqid() . '@example.com',
            'phone' => '9800000002',
            'password' => bcrypt('secret'),
            'role_id' => 2,
            'is_active' => true,
            'is_deleted' => false,
            'is_developer' => false,
        ]);

        app(PlatformAiSettingsService::class)->forgetCache();
    }

    public function test_developer_can_switch_ai_engine_to_gemini_and_reset_to_env(): void
    {
        config()->set('erp_ai.provider', 'nvidia');
        config()->set('erp_ai.model', 'nvidia/nemotron-3.5-lightning-30b-a3b');
        config()->set('ai_multimodal.provider', 'nvidia');
        config()->set('ai_multimodal.model', 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning');

        $res = $this->actingAs($this->developer)
            ->post('/developer/ai-engine', [
                'action' => 'save',
                'reasoning_engine' => 'gemini|gemini-4-hydrogen',
                'perception_engine' => 'gemini|gemini-4-hydrogen',
            ]);
        $this->assertSame(302, $res->getStatusCode(), substr($res->getContent(), 0, 500));
        $res->assertRedirect(route('developer.index', ['tab' => 'modules']));

        $gateway = app(ApprovedModelGateway::class);
        $this->assertSame(['provider' => 'gemini', 'model' => 'gemini-4-hydrogen'], $gateway->resolveApprovedModel());
        $this->assertSame(['provider' => 'gemini', 'model' => 'gemini-4-hydrogen'], $gateway->resolveApprovedPerceptionModel());

        $this->assertTrue(DB::table('company_license_audits')->where('action', 'ai_engine_updated')->exists());

        $this->actingAs($this->developer)
            ->post('/developer/ai-engine', ['action' => 'reset'])
            ->assertRedirect(route('developer.index', ['tab' => 'modules']));

        $this->assertSame(['provider' => 'nvidia', 'model' => 'nvidia/nemotron-3.5-lightning-30b-a3b'], $gateway->resolveApprovedModel());
        $this->assertSame(['provider' => 'nvidia', 'model' => 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning'], $gateway->resolveApprovedPerceptionModel());
    }

    public function test_non_developer_cannot_switch_platform_ai_engine_and_invalid_model_is_rejected(): void
    {
        $this->actingAs($this->regularUser)
            ->post('/developer/ai-engine', [
                'action' => 'save',
                'perception_engine' => 'gemini|gemini-4-hydrogen',
            ])
            ->assertStatus(403);

        $this->actingAs($this->developer)
            ->post('/developer/ai-engine', [
                'action' => 'save',
                'perception_engine' => 'gemini|not-a-real-model',
            ])
            ->assertSessionHasErrors('ai_engine');
    }
}
