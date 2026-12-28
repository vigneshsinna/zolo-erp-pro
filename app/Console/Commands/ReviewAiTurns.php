<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ai\Evaluation\AgentEvaluationRunner;
use Illuminate\Console\Command;

final class ReviewAiTurns extends Command
{
    protected $signature = 'ai:review-turns {company} {--release=} {--channel=rest}';
    protected $description = 'Show observed AI metrics for one company and release without conversation content';

    public function handle(AgentEvaluationRunner $runner): int
    {
        $channel = $this->option('channel');
        $company = filter_var($this->argument('company'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$company || !in_array($channel, ['rest', 'sse'], true)) return self::INVALID;
        $report = $runner->dashboardMetrics($company, $this->option('release') ?: config('erp_ai.release_tag'), $channel);
        $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        return self::SUCCESS;
    }
}
