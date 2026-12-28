<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ai\Services\BootstrapSetupSecurity;
use App\Ai\Services\SetupReadinessService;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;

final class CheckAiSetupReadiness extends Command
{
    protected $signature = 'ai:setup-readiness {company} {branch} {year} {actor}';
    protected $description = 'Inspect billing prerequisites in an authorized installation administrator context';

    public function handle(BootstrapSetupSecurity $security, CompanyContextResolver $resolver, SetupReadinessService $service): int
    {
        foreach (['company', 'branch', 'year', 'actor'] as $key) {
            $id = filter_var($this->argument($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                return self::INVALID;
            }
            $ids[$key] = $id;
        }

        try {
            $actor = $security->resolvePrincipal($ids['actor']);
            if (!$actor->isActive) {
                return self::FAILURE;
            }
            $context = $resolver->forActor(new CompanyContext($ids['company'], $ids['branch'], $ids['year']), $ids['actor']);
        } catch (AuthorizationException) {
            $this->error('Setup inspection denied.');
            return self::FAILURE;
        }

        $report = $service->evaluate($context, $ids['actor']);
        $this->line(json_encode([
            'is_ready_for_billing' => $report['is_ready_for_billing'],
            'readiness_score' => $report['readiness_score'],
            'missing' => array_keys(array_filter($report['checklist'], static fn ($check) => !$check['passed'])),
        ], JSON_THROW_ON_ERROR));

        return $report['is_ready_for_billing'] ? self::SUCCESS : self::FAILURE;
    }
}
