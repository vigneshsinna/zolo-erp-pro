<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use Illuminate\Validation\ValidationException;

/** Derive a fresh schedule from server observations. Never dispatch a supplied graph. */
final class DependencySchedule
{
    public function schedule(array $definition, array $rows, array $steps): array
    {
        $outcomes = [];
        $ordered = $this->validate(array_values($steps), $definition['providers']);
        foreach ($ordered as $id) {
            $step = $steps[$id];
            $missing = array_filter($step['depends_on'], fn ($key) => $steps[$key]['status'] !== 'verified');
            $steps[$id]['status'] = $missing ? 'blocked' : ($step['evidence'] !== null ? 'verified'
                : ($step['output'] === 'draft' ? 'ready' : 'waiting'));
        }
        foreach ($rows as $key => $row) {
            $id = $key.':draft';
            if (isset($row['hold']) && !in_array($row['hold'], ['cancelled', 'paused', 'deferred', 'failed',
                'waiting_for_fulfilment', 'prepared', 'approved', 'persisted', 'requires_reconciliation'], true)) {
                throw ValidationException::withMessages(['plan' => 'Invalid row state.']);
            }
            $status = $row['hold'] ?? $steps[$id]['status'];
            $steps[$id]['status'] = $outcomes[$key] = $status;
            $steps[$id]['reason'] = $row['reason'] ?? ($status === 'blocked' ? 'missing_requirements' : null);
        }

        return ['definition_hash' => $definition['hash'], 'steps' => $steps, 'outcomes' => $outcomes];
    }

    /** Called under the task lock. Only the existing proposal service may stage a draft. */
    public function prepare(\App\Ai\DTOs\AiPrincipal $actor, string $task, string $row, array $plan,
        array $slots, ?string $thread, string $channel, ?string $binding = null,
        ?\App\Ai\Infrastructure\McpClientGrant $grant = null): array
    {
        $step = $plan['steps'][$row.':draft'] ?? null;
        abort_unless($step && $step['status'] === 'ready' && \Illuminate\Support\Facades\DB::transactionLevel() > 0,
            409, 'Review this row again before preparing it.');
        $definition = app(\App\Ai\Skills\RuntimeSkillRegistry::class)->composition(
            $actor, $step['provider'], in_array($channel, ['internal', 'guided'], true) ? 'rest' : $channel, $grant);
        abort_unless(hash_equals($definition['hash'], $plan['definition_hash']), 409);
        $this->validate(array_values($plan['steps']), $definition['providers']);
        foreach ($plan['steps'] as $prior) {
            if (isset($prior['rows'][$row]) && $prior['key'] !== $step['key']) {
                abort_unless($prior['status'] === 'verified' && $prior['evidence'] !== null, 409);
            }
        }
        $effect = hash('sha256', json_encode([$actor->companyId, $actor->branchId, $actor->financialYearId,
            $actor->actorId, $task, $step['key'], $step['rows']], JSON_THROW_ON_ERROR));
        $checkpoints = app(PlanCheckpointService::class);
        if (config('erp_ai.plan_checkpoints_enabled')) {
            $checkpoint = $checkpoints->create($actor, 'workflow', threadId: $thread, effectKey: $effect);
            $lease = $checkpoints->claimLease($actor, $checkpoint['id'], $effect);
            abort_unless($lease['outcome'] === 'claimed', 409);
        }
        $proposal = app(\App\Ai\Services\ActionProposalService::class)->create(
            $actor, $step['provider'], $slots, $thread, $channel, $binding);
        abort_unless($proposal['action_key'] === $step['provider'], 409);
        if (isset($checkpoint)) {
            abort_unless($checkpoints->finalizeStep($actor, $checkpoint['id'], $effect, $lease['revision'],
                $step['key'], ['proposal_id' => $proposal['id'], 'version' => $proposal['version']], true), 409);
        }

        return $proposal;
    }

    /** @return list<string> Topological order, with prerequisites first. */
    public function validate(array $steps, array $providers): array
    {
        $byKey = $done = $visiting = [];
        if (!$steps || count($steps) > min(1200, (int) config('erp_ai.composition_step_limit', 1000))) {
            throw ValidationException::withMessages(['plan' => 'Composition exceeds the step budget or is empty.']);
        }
        foreach ($steps as $step) {
            if (!is_array($step) || !is_string($step['key'] ?? null) || !is_string($step['output'] ?? null)
                || !is_array($step['depends_on'] ?? null) || !array_is_list($step['depends_on'])
                || !is_array($step['rows'] ?? null) || !$step['rows']
                || array_filter($step['rows'], static fn ($revision) => !is_int($revision) || $revision < 1)
                || array_filter($step['depends_on'], static fn ($ref) => !is_string($ref) || $ref === '')) {
                throw ValidationException::withMessages(['plan' => 'Malformed step or row revision.']);
            }
            $key = $step['key'];
            $provider = $providers[$step['output']] ?? null;
            if (!$key || isset($byKey[$key]) || !$provider || ($step['provider'] ?? null) !== $provider['id']) {
                throw ValidationException::withMessages(['plan' => 'Duplicate step or unknown provider.']);
            }
            $byKey[$key] = $step;
        }
        $visit = function (string $key) use (&$visit, &$done, &$visiting, $byKey, $providers): void {
            if (isset($done[$key])) return;
            if (isset($visiting[$key]) || count($visiting) >= 16) {
                throw ValidationException::withMessages(['plan' => 'Dependency cycle or excessive depth.']);
            }
            $visiting[$key] = true;
            $step = $byKey[$key];
            $types = [];
            foreach ($step['depends_on'] as $parent) {
                if (!isset($byKey[$parent]) || array_diff_assoc($step['rows'], $byKey[$parent]['rows'])) {
                    throw ValidationException::withMessages(['plan' => 'Missing or unrelated prerequisite.']);
                }
                $types[] = $byKey[$parent]['output'];
                $visit($parent);
            }
            if ($types !== $providers[$step['output']]['requires']) {
                throw ValidationException::withMessages(['plan' => 'Incompatible prerequisite types.']);
            }
            unset($visiting[$key]);
            $done[$key] = true;
        };
        foreach (array_keys($byKey) as $key) $visit($key);

        return array_keys($done);
    }
}
