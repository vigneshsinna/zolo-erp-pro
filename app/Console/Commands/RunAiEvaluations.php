<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ai\Evaluation\AgentEvaluationRunner;
use App\Ai\Services\AiPrincipalFactory;
use App\Models\Company;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class RunAiEvaluations extends Command
{
    protected $signature = 'ai:run-evals {company} {--optical} {--mode=on_demand_manual} {--no-feedback}';
    protected $description = 'Run the deterministic AI evaluation suite (plus active feedback regression cases) and persist the result';

    public function handle(
        AgentEvaluationRunner $runner,
        AiPrincipalFactory $principalFactory,
        CompanyContextResolver $contextResolver,
    ): int {
        $companyId = filter_var($this->argument('company'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$companyId) {
            $this->error('Provide a valid company ID.');
            return self::INVALID;
        }

        $company = Company::find($companyId);
        if (!$company) {
            $this->error("Company [{$companyId}] not found.");
            return self::FAILURE;
        }

        $actorId = (int) DB::table('company_user')
            ->join('users', 'users.id', '=', 'company_user.user_id')
            ->where('company_user.company_id', $companyId)
            ->where('users.is_active', true)
            ->where('users.is_deleted', false)
            ->orderBy('users.role_id')
            ->value('users.id');

        if ($actorId <= 0) {
            $this->error("No active user found for company [{$companyId}].");
            return self::FAILURE;
        }

        $branchId = (int) DB::table('company_branches')->where('company_id', $companyId)->where('is_active', true)->value('id');
        $fyId = (int) DB::table('fiscal_years')->where('company_id', $companyId)->where('status', 'open')->value('id');
        if ($branchId <= 0 || $fyId <= 0) {
            $this->error("Company [{$companyId}] requires an active branch and open fiscal year.");
            return self::FAILURE;
        }

        $context = $contextResolver->forActor(
            new \App\Services\Platform\CompanyContext($companyId, $branchId, $fyId),
            $actorId
        );
        $principal = $principalFactory->createForUser(
            userId: $actorId,
            companyId: $context->companyId,
            branchId: $context->branchId,
            financialYearId: $context->financialYearId,
        );
        $report = $runner->runAndPersist(
            $principal,
            cases: null,
            includeFeedbackCases: !$this->option('no-feedback'),
            executionMode: (string) $this->option('mode'),
            isOpticalCompany: (bool) $this->option('optical'),
        );

        $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $report['release_blocked'] ? self::FAILURE : self::SUCCESS;
    }
}
