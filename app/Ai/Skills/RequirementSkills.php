<?php

declare(strict_types=1);

namespace App\Ai\Skills;

final class RequirementSkills
{
    public function forAction(string $key): RuntimeSkill
    {
        $domain = match (true) {
            str_starts_with($key, 'setup.customer') => 'customers',
            str_starts_with($key, 'setup.supplier') => 'suppliers',
            (bool) preg_match('/job_work|principal_job/', $key) => 'job-work',
            (bool) preg_match('/journal|account|payment|balance|voucher/', $key) => 'accounting',
            (bool) preg_match('/purchase|goods_received|grn|supplier/', $key) => 'buying',
            (bool) preg_match('/sales|delivery|quotation|customer/', $key) => 'selling',
            (bool) preg_match('/production|manufacturing/', $key) => 'manufacturing',
            (bool) preg_match('/stock|inventory|product|warehouse|unit|transfer/', $key) => 'inventory',
            (bool) preg_match('/employee|people|payroll|attendance/', $key) => 'people',
            (bool) preg_match('/report|ageing|receivables|payables/', $key) => 'reports',
            str_starts_with($key, 'setup.') => 'setup',
            default => 'workflow',
        };
        return app(RuntimeSkillRegistry::class)->get('requirements-'.$domain);
    }

    public function step(array $step, array $statuses): array
    {
        $blocked = array_values(array_filter($step['depends_on'], fn ($key) => ($statuses[$key] ?? null) !== 'completed'));
        $skill = $this->forAction($step['action_key'] ?: $step['step_key']);
        $name = str_replace('_', ' ', $step['step_key']);
        $next = match ($step['status']) {
            'completed' => 'Verified.',
            'skipped_not_applicable' => 'Not applicable on this route.',
            'needs_input' => ucfirst($name).'. '.$skill->instructions,
            'needs_validation' => 'Run the ERP check for '.$name.'.',
            'awaiting_real_event' => 'Verify '.$name.' with an ERP receipt before continuing.',
            'awaiting_proposal' => 'Complete the draft and request human review.',
            'unsupported' => 'Complete this step manually in ERP.',
            default => $step['proposal_id'] ? 'Review the linked proposal and wait for its receipt.' : $skill->instructions,
        };
        return ['skill' => $skill->id, 'missing_steps' => $blocked,
            'next_action' => $blocked ? 'Complete '.str_replace('_', ' ', implode(', ', $blocked)).' first.' : $next];
    }
}
