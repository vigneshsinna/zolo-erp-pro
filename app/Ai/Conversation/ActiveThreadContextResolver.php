<?php

declare(strict_types=1);

namespace App\Ai\Conversation;

use App\Ai\Capabilities\CapabilityCatalog;
use App\Ai\Capabilities\CapabilityExposurePolicy;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\Knowledge\BusinessWorkflowPlanner;
use App\Ai\Multimodal\Services\OpticalRegisterSales;
use App\Ai\Planning\BatchIntake;
use App\Ai\Services\ActionReadinessService;
use App\Ai\Services\AiFeatureGate;
use App\Models\AiMediaProcessingTask;
use App\Policies\AiMediaAssetPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Compact, non-mutating context. Keys used for dispatch stay on the server. */
final class ActiveThreadContextResolver
{
    public function __construct(
        private ActiveWorkflowTaskResolver $tasks,
        private CapabilityCatalog $catalog,
        private CapabilityExposurePolicy $policy,
        private ActionReadinessService $readiness,
    ) {}

    public function allowed(AiPrincipal $actor, string $key): bool
    {
        $descriptor = $this->catalog->find($key, 'prepare');
        return $descriptor && $this->policy->authorize($actor, $actor->turnScope?->channel ?: 'sdk', $descriptor);
    }

    /** Expose only draft properties. Server IDs, authority and concurrency tokens stay private. */
    public function fields(string $key): array
    {
        $schema = $this->catalog->find($key, 'prepare')?->draftInputSchema['properties'] ?? [];
        $line = $schema['items']['items']['properties'] ?? [];
        unset($schema['task_id'], $schema['expected_revision'], $schema['items'], $line['client_line_id']);
        if ($key === CustomerUpdateConversation::KEY) unset($schema['customer_id']);
        return ['fields' => array_keys($schema), 'line_fields' => array_keys($line)];
    }

    public function hasActiveWork(AiPrincipal $actor, string $thread): bool
    {
        if ($this->tasks->hasActiveTask($actor, $thread)) return true;
        if (!BatchIntake::enabled($actor->companyId)) return false;
        $scope = ['actor_id' => $actor->actorId, 'company_id' => $actor->companyId, 'thread_id' => $thread,
            'branch_id' => $actor->branchId, 'financial_year_id' => $actor->financialYearId];
        return AiMediaProcessingTask::where($scope)->where('state', 'review_ready')->whereNull('cancel_requested_at')
            ->whereNotNull('result_ref_json->intake')->whereNull('result_ref_json->intake->cancelled')->exists()
            || (config('ai_business_knowledge.planner_enabled') && DB::table('ai_business_workflows')->where($scope)
                ->where('expires_at', '>', now('UTC'))->whereNotIn('status', ['completed','cancelled'])->exists());
    }

    public function resolve(AiPrincipal $actor, string $thread): array
    {
        $scope = ['company_id' => $actor->companyId, 'actor_id' => $actor->actorId, 'thread_id' => $thread,
            'branch_id' => $actor->branchId, 'financial_year_id' => $actor->financialYearId];
        $tasks = $batches = $plans = $receipts = $proposals = [];
        if (!BatchIntake::enabled($actor->companyId)) {
            return compact('tasks', 'batches', 'plans', 'receipts', 'proposals');
        }
        $permissions = [];
        $blocked = [];
        $can = function (string $key) use ($actor, &$permissions): bool {
            return $permissions[$key] ??= $this->allowed($actor, $key);
        };
        foreach ($this->tasks->activeTasks($actor, $thread)->latest('updated_at')->limit(6)->get() as $task) {
            if (!$can($task->action_key)) continue;
            $slots = json_decode($task->slots_json, true, flags: JSON_THROW_ON_ERROR);
            $check = $this->readiness->inspect($actor, $task->action_key, $slots, $thread);
            $tasks[$task->id] = ['revision' => (int) $task->revision, 'action' => $task->action_key,
                'name' => $slots['name'] ?? null, 'status' => $task->status,
                'lines' => array_map(fn ($line) => array_intersect_key((array) $line,
                    array_flip(['product_query', 'product_name', 'qty', 'uom'])), array_slice($slots['items'] ?? [], 0, 20)),
                'readiness' => $check, 'paused' => !empty($slots['_dialogue_paused'])];
        }
        if (app(AiFeatureGate::class)->isMultimodalEnabledForCompany($actor->companyId)
            && config('ai_business_knowledge.opticals_enabled')) {
            $media = AiMediaProcessingTask::where($scope)->where('state', 'review_ready')->whereNull('cancel_requested_at')
                ->whereNotNull('result_ref_json->intake')->latest('created_at')->limit(4)->get();
            foreach ($media as $task) {
                $state = $task->result_ref_json['intake'];
                if (!$can(BatchIntake::action($state)) || !app(\App\Ai\Knowledge\IndustryContextResolver::class)
                    ->isOptical(app(\App\Ai\Services\ActionSecurity::class)->context($actor))) continue;
                $asset = $task->mediaAsset;
                if (!$asset || $asset->isExpired() || $asset->isPurged() || !empty($state['cancelled'])
                    || !app(AiMediaAssetPolicy::class)->canStageWriteAction($actor, $asset)
                    || ($state['source'] ?? null) !== $task->extraction_id || $asset->latestExtraction?->id !== $task->extraction_id) continue;
                $orders = $task->extraction->extracted_json['optical_orders'] ?? [];
                $rows = [];
                foreach ($state['dependencies'] as $key => $dep) {
                    if ($dep['entity'] !== 'customer') continue;
                    $pending = isset($dep['proposal']) && !isset($dep['resource_id']);
                    if ($pending && isset($dep['details'])) {
                        $check = $this->readiness->inspect($actor, CustomerSetupConversation::KEY, $dep['details'],
                            $thread, !empty($dep['proposal']['quick_create']));
                        if (!$check['ready_to_stage']) {
                            $blocked[] = $dep['proposal']['id'];
                            $pending = false;
                        }
                    }
                    foreach (array_keys($dep['members']) as $row) {
                        $i = (int) substr($row, 4);
                        $name = $state['rows'][$row]['corrected_name'] ?? $orders[$i]['customer'] ?? '';
                        $details = ($dep['details'] ?? []) + ['name' => $name];
                        $rows[$i+1] = ['key' => $key, 'name' => mb_substr($name, 0, 120),
                            'customer_id' => $dep['resource_id'] ?? $state['rows'][$row]['customer_id'] ?? null,
                            'shared' => count($dep['members']) > 1, 'confirmed' => !empty($dep['confirmed']),
                            'deferred' => !empty($dep['deferred']) || !empty($state['rows'][$row]['deferred']),
                            'linked' => isset($dep['resource_id']) || isset($state['rows'][$row]['customer_id']),
                            'pending' => $pending, 'group' => $details['customer_group_id'] ?? null,
                            'phone_supplied' => filled($details['phone_number'] ?? null)];
                    }
                }
                ksort($rows);
                $focus = $state['focus'] ?? [];
                $batches[$task->id] = ['revision' => (int) $task->state_version, 'goal' => $state['goal'] ?? 'process',
                    'focus' => $focus, 'rows' => $rows, 'paused' => !empty($state['paused'])];
            }
        }
        foreach (DB::table('ai_action_proposals')->where($scope)->whereNotIn('id', $blocked)->whereIn('status', ['pending','approved'])
            ->where('expires_at', '>', now('UTC'))->latest('updated_at')->limit(20)->get(['action_key','version','status']) as $p) {
            if ($can($p->action_key)) $proposals[] = ['action' => $p->action_key, 'version' => $p->version, 'status' => $p->status];
        }
        $executions = DB::table('ai_action_executions as e')->join('ai_action_proposals as p', function ($join) {
            $join->on('p.id', '=', 'e.proposal_id')->on('p.version', '=', 'e.version')->on('p.company_id', '=', 'e.company_id');
        })->where('p.status', 'completed')->where('e.status', 'completed');
        foreach ($scope as $key => $value) $executions->where('p.'.$key, $value);
        foreach ($executions->latest('p.updated_at')->limit(5)->get(['p.action_key','e.erp_resource_id','e.erp_resource_type']) as $e) {
            if ($can($e->action_key)) $receipts[] = ['type' => $e->erp_resource_type, 'id' => $e->erp_resource_id];
        }
        $custIds = array_values(array_unique(array_map(
            static fn (array $r): int => (int) $r['id'],
            array_filter($receipts, static fn (array $r): bool => ($r['type'] ?? '') === 'customer' && !empty($r['id']))
        )));
        if ($custIds !== []) {
            $custNames = \App\Models\Customer::where('company_id', $actor->companyId)
                ->whereIn('id', $custIds)
                ->pluck('name', 'id');
            foreach ($receipts as &$r) {
                if (($r['type'] ?? '') === 'customer') {
                    $r['name'] = (string) ($custNames[(int) $r['id']] ?? '');
                }
            }
            unset($r);
        }
        if (!config('ai_business_knowledge.planner_enabled')) {
            return compact('tasks', 'batches', 'plans', 'receipts', 'proposals');
        }
        foreach (DB::table('ai_business_workflows')->where($scope)->where('expires_at', '>', now('UTC'))->whereNotIn('status', ['completed','cancelled'])
            ->latest('updated_at')->limit(4)->pluck('id') as $id) {
            try {
                $plan = app(BusinessWorkflowPlanner::class)->inspect($actor, $id);
            } catch (AuthorizationException) {
                continue;
            }
            $steps = array_filter($plan['steps'], fn ($s) => $s['status'] !== 'completed');
            $plans[$id] = ['name' => $plan['process_id'], 'revision' => $plan['revision'], 'status' => $plan['status'],
                'steps' => array_slice(array_column($steps, 'next_action', 'step_key'), 0, 8)];
        }
        return compact('tasks', 'batches', 'plans', 'receipts', 'proposals');
    }
}
