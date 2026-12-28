<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ai\Planning\InventoryPlanRecovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ResumeAiPlans extends Command
{
    protected $signature = 'ai:resume-plans {--company=}';
    protected $description = 'Resume bounded read-only inventory checks after a foreground deadline';

    public function handle(InventoryPlanRecovery $recovery): int
    {
        if (!$recovery->enabled()) return self::SUCCESS;
        $rows = DB::table('ai_plan_checkpoints')->where('skill_id', 'inventory-review')
            ->whereIn('company_id', DB::table('ai_feature_settings')->where('enabled', true)->select('company_id'))
            ->where('resume_cursor', 'open_po')->where('effect_key', 'like', 'open-po:%')
            ->when($this->option('company') !== null, fn ($q) => $q->where('company_id', (int) $this->option('company')))
            ->where(fn ($q) => $q->where('status', 'pending')
                ->orWhere(fn ($q) => $q->where('status', 'leased')->where('lease_expires_at', '<=', now('UTC'))))
            ->orderBy('updated_at')->limit(25)->get(['id', 'company_id']);
        $failed = false;
        foreach ($rows as $row) {
            try {
                $recovery->resume($row->company_id, $row->id);
            } catch (\Throwable $error) {
                $failed = true;
                $this->error('Plan recovery failed for '.$row->id.' ('.$error::class.')');
            }
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
