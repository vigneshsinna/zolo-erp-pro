<?php

declare(strict_types=1);

namespace App\Ai\Knowledge;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Registries\ActionCapabilityRegistry;
use App\Ai\Services\ActionSecurity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Declarative plan lifecycle. NO writes to ERP domain tables, NO model calls,
 * NO synthetic proof of physical events and NO implicit approval.
 */
final class BusinessWorkflowPlanner
{
    public function __construct(
        private readonly BusinessKnowledgeRegistry $knowledge,
        private readonly ActionSecurity $security,
        private readonly ActionCapabilityRegistry $capabilities,
    ) {}

    public static function canSkip(array $definition): bool
    {
        return ($definition['optional'] ?? false) === true && ($definition['applicable'] ?? null) === false;
    }

    /** Guided intake uses reviewed catalogue contracts, never draft knowledge packs. */
    public function compose(array $definition, array $rows): array
    {
        $steps = [];
        $providers = $definition['providers'];
        if (!$rows || count($rows) > 100) {
            throw ValidationException::withMessages(['plan' => 'Expected between one and 100 rows.']);
        }
        $composition = app(\App\Ai\Skills\CapabilityComposition::class);
        foreach ($rows as $key => $row) {
            $facts = $composition->evidenceFor($definition, $row);
            $keys = [];
            foreach ($providers as $type => $provider) {
                $keys[$type] = ($row['shared'][$type] ?? $key).':'.$type;
            }
            foreach ($providers as $type => $provider) {
                $id = $keys[$type];
                $fact = $facts[$type] ?? null;
                $evidence = $fact === null ? null : hash('sha256', json_encode($fact, JSON_THROW_ON_ERROR));
                if (isset($steps[$id])) {
                    if ($steps[$id]['evidence'] !== $evidence || $provider['requires']) {
                        throw ValidationException::withMessages(['plan' => 'Conflicting shared dependency.']);
                    }
                    $steps[$id]['rows'][$key] = $row['revision'];
                    continue;
                }
                // A conditional recovery route also needs an explicit goal and an observed shortfall.
                $alternative = $definition['alternatives'][$type] ?? null;
                if (in_array($type, $definition['conditional'] ?? [], true) && empty($row['requested'][$type])) {
                    $alternative = null;
                }
                $steps[$id] = [
                    'key' => $id, 'provider' => $provider['id'], 'output' => $type,
                    'depends_on' => array_map(fn ($input) => $keys[$input] ?? '', $provider['requires']),
                    'rows' => [$key => $row['revision']], 'evidence' => $evidence,
                    'propose_if_unmatched' => $evidence === null ? $alternative : null,
                    'receipt' => $row['receipts'][$type] ?? null,
                    'proposal' => $type === 'draft' ? ($row['proposal'] ?? null) : null,
                ];
            }
        }
        return app(\App\Ai\Planning\DependencySchedule::class)->schedule($definition, $rows, $steps);
    }

    /** Attach a reviewed child goal to unresolved outputs. Its proposal cannot satisfy the parent. */
    public function composeFallback(array $parent, array $parentPlan, string $output, array $waiting,
        array $child, string $key, array $row): array
    {
        $action = $child['providers']['draft']['id'] ?? null;
        if (!$action || !$waiting || ($parent['alternatives'][$output] ?? null) !== $action
            || $parent['hash'] !== $parentPlan['definition_hash'] || $parent['providers']['draft']['id'] === $action) {
            throw ValidationException::withMessages(['plan' => 'The conditional provider is unavailable.']);
        }
        $scheduler = app(\App\Ai\Planning\DependencySchedule::class);
        $scheduler->validate(array_values($parentPlan['steps']), $parent['providers']);
        $resume = [];
        foreach (array_unique($waiting) as $target) {
            $id = $target.':'.$output;
            $step = $parentPlan['steps'][$id] ?? null;
            if (!$step || $step['output'] !== $output || $step['evidence'] !== null
                || $step['propose_if_unmatched'] !== $action || !isset($step['rows'][$target])) {
                throw ValidationException::withMessages(['plan' => 'Review the missing prerequisite again.']);
            }
            $resume[$id] = $step['rows'][$target];
        }
        $plan = $this->compose($child, [$key => $row]);
        if (count($parentPlan['steps']) + count($plan['steps']) > min(1200, (int) config('erp_ai.composition_step_limit', 1000))) {
            throw ValidationException::withMessages(['plan' => 'Combined plan exceeds the step budget.']);
        }
        return $plan + ['resume_after_receipt' => $resume];
    }

    /** Preview topology even when a definition is draft; draft previews can NEVER be started. */
    public function preview(AiPrincipal $principal, string $processId): array
    {
        $this->assertEnabled($principal);
        $definition = $this->knowledge->find($processId);
        if (!$definition || $definition->kind !== 'process') {
            throw ValidationException::withMessages(['process' => 'Unknown business process.']);
        }
        $context = $this->security->context($principal);
        $industry = app(IndustryContextResolver::class)->resolve($context);
        $profileMatches = $definition->appliesToProfile($industry['profile'], $industry['subtype'])
            && $definition->isEffectiveOn()
            && !$definition->isWithdrawnOrDeprecated();
        foreach ($definition->requiresCapabilities() as $requiredCap) {
            if (!$this->capabilities->has($requiredCap)) {
                $profileMatches = false;
                break;
            }
            try {
                $this->security->definition($requiredCap, $principal);
            } catch (AuthorizationException|\InvalidArgumentException) {
                $profileMatches = false;
                break;
            }
        }
        $steps = [];
        foreach ($definition->data['steps'] as $step) {
            $supported = $profileMatches && $step['kind'] !== 'unsupported_action';
            if ($step['kind'] === 'reviewed_action') {
                $supported = $supported
                    && $this->capabilities->has($step['action_key'])
                    && $this->knowledge->forAction(
                        $step['action_key'],
                        reviewedOnly: true,
                        profile: $industry['profile'],
                        subtype: $industry['subtype'],
                    ) !== [];
                if ($supported) {
                    try {
                        $this->security->definition($step['action_key'], $principal);
                    } catch (AuthorizationException|\InvalidArgumentException) {
                        $supported = false;
                    }
                }
            }
            $steps[] = [
                'step_key' => $step['id'], 'kind' => $step['kind'],
                'action_key' => $step['action_key'] ?? null, 'depends_on' => $step['depends_on'],
                'optional' => ($step['optional'] ?? false) === true,
                'applicable' => ($step['applicable'] ?? true) !== false,
                'status' => $supported ? 'planned' : 'unsupported',
                'requires_separate_approval' => $step['kind'] === 'reviewed_action',
                'requires_verified_external_event' => $step['kind'] === 'external_event',
            ];
        }
        return [
            'process_id' => $definition->id,
            'knowledge_hash' => $this->knowledge->versionHash(),
            'definition_status' => $definition->status,
            'profile' => $industry['profile'],
            'subtype' => $industry['subtype'],
            'can_start' => $definition->isReviewed()
                && $profileMatches
                && !in_array('unsupported', array_column($steps, 'status'), true),
            'writes_executed' => false,
            'steps' => $steps,
            'message' => $definition->isReviewed() && $profileMatches
                ? 'Planning preview. No action has been executed.'
                : 'Draft or inapplicable process knowledge; reviewed alignment with active company profile is required before starting.',
        ];
    }

    /** Persist a reviewed, fully supported plan; immutable per-step task identities remain independent. */
    public function start(AiPrincipal $principal, string $processId, ?string $threadId = null, ?string $taskId = null, ?array $shared = null): array
    {
        $preview = $this->preview($principal, $processId);
        if (!$preview['can_start']) {
            throw ValidationException::withMessages(['process' => 'Process is unreviewed or has unsupported steps.']);
        }
        if ($threadId !== null) {
            $ok = DB::table('ai_thread_scopes')->where([
                'id' => $threadId, 'user_id' => $principal->actorId,
                'company_id' => $principal->companyId, 'branch_id' => $principal->branchId,
                'financial_year_id' => $principal->financialYearId, 'status' => 'active',
            ])->exists();
            if (!$ok) throw new AuthorizationException('Conversation does not belong to the current context.');
        }
        if ($taskId !== null) {
            $ok = DB::table('ai_workflow_tasks')->where([
                'id' => $taskId, 'actor_id' => $principal->actorId,
                'company_id' => $principal->companyId, 'branch_id' => $principal->branchId,
                'financial_year_id' => $principal->financialYearId,
            ])->where('expires_at', '>', now('UTC'))->exists();
            if (!$ok) throw new AuthorizationException('Task is not in the current context.');
        }
        return DB::transaction(function () use ($principal, $preview, $threadId, $taskId, $shared): array {
            $facts = [];
            if ($shared !== null) {
                $binding = $this->sharedBinding($principal, $preview, $taskId, $threadId, $shared);
                $existing = DB::table('ai_business_workflows')->where([
                    'workflow_task_id' => $taskId, 'actor_id' => $principal->actorId,
                    'company_id' => $principal->companyId, 'branch_id' => $principal->branchId,
                    'financial_year_id' => $principal->financialYearId,
                ])->whereIn('status', ['planned', 'paused'])->whereNotNull('facts_json->shared')
                    ->where('expires_at', '>', now('UTC'))->lockForUpdate()->first();
                if ($existing) {
                    $saved = json_decode($existing->facts_json, true, flags: JSON_THROW_ON_ERROR);
                    if ($existing->process_id !== $preview['process_id'] || $saved['shared'] != $binding) {
                        throw new ConflictHttpException('A different dependency is already active on this draft.');
                    }
                    return $this->inspect($principal, $existing->id);
                }
                $facts['shared'] = $binding;
            }
            $id = (string) Str::uuid();
            $now = now('UTC');
            DB::table('ai_business_workflows')->insert([
                'id' => $id, 'company_id' => $principal->companyId,
                'branch_id' => $principal->branchId, 'financial_year_id' => $principal->financialYearId,
                'actor_id' => $principal->actorId, 'thread_id' => $threadId, 'workflow_task_id' => $taskId,
                'process_id' => $preview['process_id'], 'knowledge_hash' => $preview['knowledge_hash'],
                'status' => 'planned', 'revision' => 1, 'facts_json' => json_encode((object) $facts, JSON_THROW_ON_ERROR),
                'expires_at' => $now->copy()->addDays(30), 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($preview['steps'] as $step) {
                DB::table('ai_business_workflow_steps')->insert([
                    'id' => (string) Str::uuid(), 'workflow_id' => $id,
                    'step_key' => $step['step_key'], 'kind' => $step['kind'],
                    'action_key' => $step['action_key'],
                    'status' => $step['depends_on'] === []
                        ? $this->initialStatus($step['kind']) : 'blocked',
                    'depends_on_json' => json_encode($step['depends_on'], JSON_THROW_ON_ERROR),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $this->event($id, $principal, 1, 'created', ['process_id' => $preview['process_id']]);
            return $this->inspect($principal, $id);
        });
    }

    /** Only an explicit, scoped set of owned drafts may share a record. Never sweep a thread by name. */
    private function sharedBinding(AiPrincipal $actor, array $preview, ?string $source, ?string $thread, array $shared): array
    {
        abort_unless(\App\Ai\Planning\BatchIntake::enabled($actor->companyId), 403);
        validator($shared, [
            'confirmed' => 'required|accepted', 'field' => 'required|in:customer_id,supplier_id,warehouse_id,product_id',
            'tasks' => 'required|array|min:2|max:100', 'tasks.*.id' => 'required|uuid|distinct',
            'tasks.*.revision' => 'required|integer|min:1',
        ])->validate();
        $members = array_map('intval', array_column($shared['tasks'], 'revision', 'id'));
        ksort($members);
        abort_unless($source && isset($members[$source]), 422);
        $field = $shared['field'];
        $query = str_replace('_id', '_query', $field);
        $name = null;
        foreach ($members as $id => $revision) {
            $task = app(\App\Ai\Services\WorkflowTaskStateService::class)->getTask($actor, $id, true);
            $definition = $this->security->definition($task['action_key'], $actor);
            $slots = json_decode($task['slots_json'], true, flags: JSON_THROW_ON_ERROR);
            $current = trim((string) ($slots[$query] ?? ''));
            if ($task['thread_id'] !== $thread || $task['expires_at'] <= now('UTC')->toDateTimeString()
                || $task['linked_proposal_id'] || (int) $task['revision'] !== $revision
                || !in_array($task['status'], ['collecting', 'ready', 'awaiting_master'], true)
                || !in_array($task['action_key'], array_column($preview['steps'], 'action_key'), true)
                || !isset(app($definition->inputSchemaClass)->rules()[$field]) || !empty($slots[$field])
                || $current === '' || ($name !== null && $name !== $current)) {
                throw new ConflictHttpException('Review the current drafts before sharing this identity.');
            }
            $name = $current;
        }
        return ['field' => $field, 'members' => $members, 'query_hash' => hash('sha256', $name)];
    }

    public function inspect(AiPrincipal $principal, string $workflowId): array
    {
        $this->assertEnabled($principal);
        $workflow = $this->owned($principal, $workflowId)->first();
        if (!$workflow) throw new AuthorizationException('Workflow not accessible.');
        $steps = DB::table('ai_business_workflow_steps')->where('workflow_id', $workflowId)
            ->orderBy('created_at')->orderBy('step_key')->get();
        $currentHash = $this->knowledge->versionHash();
        $statuses = $steps->pluck('status', 'step_key')->all();
        if (in_array('skipped_not_applicable', $statuses, true)) {
            $definitions = collect($this->preview($principal, $workflow->process_id)['steps'])->keyBy('step_key');
            foreach ($steps as $stored) {
                if ($stored->status === 'skipped_not_applicable'
                    && $workflow->knowledge_hash === $currentHash && $stored->evidence_hash
                    && self::canSkip($definitions[$stored->step_key] ?? [])) {
                    $statuses[$stored->step_key] = 'completed';
                }
            }
        }
        return [
            'workflow_id' => $workflow->id, 'process_id' => $workflow->process_id,
            'revision' => (int) $workflow->revision, 'status' => $workflow->status,
            'knowledge_hash' => $workflow->knowledge_hash,
            'current_knowledge_hash' => $currentHash,
            'knowledge_drifted' => (string) $workflow->knowledge_hash !== $currentHash,
            'facts' => json_decode($workflow->facts_json ?: '{}', true, flags: JSON_THROW_ON_ERROR),
            'steps' => $steps->map(static fn ($s): array => [
                'step_key' => $s->step_key, 'kind' => $s->kind,
                'action_key' => $s->action_key, 'status' => $s->status,
                'depends_on' => json_decode($s->depends_on_json, true, flags: JSON_THROW_ON_ERROR),
                'proposal_id' => $s->proposal_id,
                'has_verified_evidence' => $s->evidence_hash !== null,
            ])->map(function (array $step) use ($statuses, $principal, $workflow, $currentHash): array {
                $step += app(\App\Ai\Skills\RequirementSkills::class)->step($step, $statuses);
                $key = $step['action_key'];
                if (!$key || $step['status'] !== 'awaiting_proposal' || $step['missing_steps']) return $step;
                if ($workflow->knowledge_hash !== $currentHash) {
                    $step['next_action'] = 'Review the changed workflow definition before continuing.';
                    return $step;
                }
                if (!app(\App\Ai\Registries\ActionRequirementsRegistry::class)->has($key)
                    || !app(\App\Ai\Conversation\ActiveThreadContextResolver::class)->allowed($principal, $key)) {
                    $step['next_action'] = 'Ask an authorized preparer to review this step.';
                    return $step;
                }
                $draft = $workflow->workflow_task_id && $workflow->thread_id
                    ? app(\App\Ai\Conversation\ActiveWorkflowTaskResolver::class)
                        ->activeTasks($principal, $workflow->thread_id, $workflow->workflow_task_id)
                        ->where('action_key', $key)->value('slots_json')
                    : null;
                $check = app(\App\Ai\Services\ActionReadinessService::class)->inspect($principal, $key,
                    $draft ? json_decode($draft, true, flags: JSON_THROW_ON_ERROR) : [], $workflow->thread_id);
                $step['missing_required'] = $check['missing_required'];
                $step['next_action'] = $check['next_action'];
                return $step;
            })->all(),
            'writes_executed' => false,
        ];
    }

    /** Metadata correction ONLY; not an ERP action or a domain fact assertion. */
    public function correct(AiPrincipal $principal, string $id, int $revision, array $patch): array
    {
        $allowed = ['supplier_query', 'product_query', 'warehouse_query', 'invoice_reference', 'notes'];
        if (count($patch) > 5 || array_diff(array_keys($patch), $allowed) !== []) {
            throw ValidationException::withMessages(['patch' => 'Unsupported planning correction.']);
        }
        foreach ($patch as $field => $value) {
            if (!is_string($value) || mb_strlen($value) > 250) {
                throw ValidationException::withMessages([$field => 'Invalid planning detail.']);
            }
        }
        return $this->mutate($principal, $id, $revision, 'corrected', function ($workflow) use ($patch): array {
            $facts = json_decode($workflow->facts_json ?: '{}', true, flags: JSON_THROW_ON_ERROR);
            return ['facts_json' => json_encode(array_replace($facts, $patch), JSON_THROW_ON_ERROR)];
        }, ['fields_changed' => array_keys($patch)]);
    }

    public function pause(AiPrincipal $principal, string $id, int $revision): array
    {
        return $this->mutate($principal, $id, $revision, 'paused',
            static fn () => ['status' => 'paused']);
    }

    public function cancel(AiPrincipal $principal, string $id, int $revision): array
    {
        return $this->mutate($principal, $id, $revision, 'cancelled',
            static fn () => ['status' => 'cancelled']);
    }

    public function resume(AiPrincipal $principal, string $id, int $revision): array
    {
        return $this->mutate($principal, $id, $revision, 'resumed',
            static fn () => ['status' => 'planned']);
    }

    /** Timeline is read-only; step progression belongs to later verified receipt bridges. */
    private function initialStatus(string $kind): string
    {
        return match ($kind) {
            'read_or_clarify' => 'needs_input',
            'reviewed_action' => 'awaiting_proposal',
            'read_only_validation' => 'needs_validation',
            'external_event' => 'awaiting_real_event',
            default => 'unsupported',
        };
    }

    private function mutate(
        AiPrincipal $principal, string $id, int $revision, string $event,
        \Closure $change, array $audit = [],
    ): array {
        $this->assertEnabled($principal);
        DB::transaction(function () use ($principal, $id, $revision, $event, $change, $audit): void {
            $workflow = $this->owned($principal, $id)->lockForUpdate()->first();
            if (!$workflow) throw new AuthorizationException('Workflow not accessible.');
            if ((int) $workflow->revision !== $revision) {
                throw new ConflictHttpException('Workflow changed. Reload its current revision.');
            }
            if ($workflow->expires_at <= now('UTC')->toDateTimeString()
                || in_array($workflow->status, ['cancelled', 'completed'], true)) {
                throw ValidationException::withMessages(['workflow' => 'Workflow can no longer be edited.']);
            }
            if ($event === 'resumed' && $workflow->status !== 'paused') {
                throw ValidationException::withMessages(['workflow' => 'Only paused workflows can be resumed.']);
            }
            $updates = $change($workflow);
            $affected = $this->owned($principal, $id)->where('revision', $revision)
                ->update($updates + ['revision' => $revision + 1, 'updated_at' => now('UTC')]);
            if ($affected !== 1) throw new ConflictHttpException('Workflow revision conflict.');
            $this->event($id, $principal, $revision + 1, $event, $audit);
            if ($event === 'resumed' && $workflow->workflow_task_id) {
                app(BusinessWorkflowProgress::class)->recoverShared($principal, $workflow);
            }
        }, 3);
        return $this->inspect($principal, $id);
    }

    private function event(string $id, AiPrincipal $principal, int $revision, string $name, array $metadata = []): void
    {
        DB::table('ai_business_workflow_events')->insert([
            'id' => (string) Str::uuid(), 'workflow_id' => $id,
            'actor_id' => $principal->actorId, 'revision' => $revision, 'event_type' => $name,
            'metadata_json' => json_encode($metadata, JSON_THROW_ON_ERROR), 'created_at' => now('UTC'),
        ]);
    }

    private function owned(AiPrincipal $principal, string $id)
    {
        return DB::table('ai_business_workflows')->where([
            'id' => $id, 'company_id' => $principal->companyId, 'branch_id' => $principal->branchId,
            'financial_year_id' => $principal->financialYearId, 'actor_id' => $principal->actorId,
        ]);
    }

    public function currentKnowledgeHash(): string
    {
        return $this->knowledge->versionHash();
    }

    public function assertWorkflowDefinitionCurrent(AiPrincipal $principal, object $workflow): void
    {
        $definition = $this->knowledge->find((string) $workflow->process_id);
        if (!$definition || $definition->kind !== 'process') {
            throw ValidationException::withMessages(['workflow' => 'Unknown business process definition.']);
        }
        if ($definition->isWithdrawnOrDeprecated() || !$definition->isEffectiveOn()) {
            throw ValidationException::withMessages(['workflow' => 'Process definition is withdrawn, deprecated, or outside effective dates.']);
        }
        $context = $this->security->context($principal);
        $industryResolver = app(IndustryContextResolver::class);
        $industry = $industryResolver->resolve($context);
        if (!$definition->appliesToProfile($industry['profile'], $industry['subtype'])) {
            throw new AuthorizationException('Process definition does not apply to the active company profile.');
        }
        if (str_contains((string) $workflow->process_id, 'opticals')) {
            if (!config('ai_business_knowledge.opticals_enabled', false) || !$industry['is_optical']) {
                throw new AuthorizationException('Optical workflow execution is disabled for this company profile.');
            }
            if (str_contains((string) $workflow->process_id, 'rx_lab') && !$industry['has_lab_capability']) {
                throw new AuthorizationException('Optical Rx lab workflow is disabled for this store profile.');
            }
        }
        // If started through planner::start(), enforce review + knowledge hash drift invariant.
        $plannerStarted = DB::table('ai_business_workflow_events')
            ->where('workflow_id', $workflow->id)
            ->where('event_type', 'created')
            ->exists();
        if ($plannerStarted) {
            if (!$definition->isReviewed()) {
                throw ValidationException::withMessages(['workflow' => 'Process definition is no longer in reviewed status.']);
            }
            $liveHash = $this->knowledge->versionHash();
            if ((string) $workflow->knowledge_hash !== $liveHash) {
                throw ValidationException::withMessages(['workflow' => 'Process knowledge hash has drifted since this workflow was started; re-preview and start a new plan.']);
            }
        }
    }

    private function assertEnabled(AiPrincipal $principal): void
    {
        if (!config('ai_business_knowledge.enabled', false) || !config('ai_business_knowledge.planner_enabled', false)) {
            throw new AuthorizationException('Business workflow planning is disabled.');
        }
        $this->security->assertEnabled($principal);
    }
}
