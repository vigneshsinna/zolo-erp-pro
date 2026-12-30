<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Services\ActionProposalService;
use App\Ai\Services\ActionSecurity;
use App\Ai\Services\AiFeatureGate;
use App\Models\AiMediaProcessingTask;
use App\Policies\AiMediaAssetPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** One authorized proposal per confirmed identity. Never match a receipt by name. */
final class BatchDependencies
{
    public function __construct(private readonly ActionProposalService $proposals) {}

    public function locked(AiPrincipal $actor, string $id, ?int $taskOwnerId = null): AiMediaProcessingTask
    {
        abort_unless(BatchIntake::enabled($actor->companyId)
            && app(AiFeatureGate::class)->isMultimodalEnabledForCompany($actor->companyId)
            && !app(AiFeatureGate::class)->isReadOnly($actor->companyId), 403);
        app(ActionSecurity::class)->assertEnabled($actor);
        $context = app(ActionSecurity::class)->context($actor);
        $isDelegatedApproval = $taskOwnerId !== null && $taskOwnerId !== $actor->actorId;
        $ownerActorId = $actor->actorId;
        if ($isDelegatedApproval) {
            // Never impersonate the preparer inside the approver's HTTP request.
            // Authorize the authenticated approver for cross-user approval in the exact same scope.
            app(\App\Services\Commercial\CommercialPermission::class)->assert('ai.action.approve', $context, $actor->actorId);
            $ownerActorId = $taskOwnerId;
        }
        $task = AiMediaProcessingTask::where([
            'id' => $id, 'actor_id' => $ownerActorId, 'company_id' => $actor->companyId,
            'branch_id' => $actor->branchId, 'financial_year_id' => $actor->financialYearId,
        ])->lockForUpdate()->firstOrFail();
        if ($task->is_optical_profile) {
            $action = BatchIntake::action($task->result_ref_json['intake'] ?? []);
            abort_unless(config('ai_business_knowledge.opticals_enabled') && ($action === BatchIntake::ORDER || config('ai_multimodal.allow_direct_sales_invoice'))
                && app(\App\Ai\Knowledge\IndustryContextResolver::class)->isOptical($context), 403);
            if (!$isDelegatedApproval) {
                app(\App\Ai\Services\PrepareOperationGuard::class)->assertAllowed($actor, $action, $actor->turnScope?->channel ?: 'internal');
            }
        }
        $asset = $task->mediaAsset;
        if ($isDelegatedApproval) {
            abort_unless(
                $asset
                && (int) $asset->company_id === $actor->companyId
                && (int) $asset->actor_id === $ownerActorId
                && ($asset->branch_id === null || (int) $asset->branch_id === $actor->branchId)
                && ($asset->financial_year_id === null || (int) $asset->financial_year_id === $actor->financialYearId),
                403
            );
        } else {
            abort_unless($asset && app(AiMediaAssetPolicy::class)->canStageWriteAction($actor, $asset), 403);
        }
        abort_if($asset->isExpired() || $asset->isPurged(), 410);
        abort_unless($task->state === 'review_ready' && $task->extraction_id && isset($task->result_ref_json['intake']['source'])
            && !$task->cancel_requested_at
            && ($task->result_ref_json['intake']['source'] ?? null) === $task->extraction_id
            && $asset->latestExtraction?->id === $task->extraction_id, 409, 'Reload the current source.');
        return $task;
    }

    public function save(AiMediaProcessingTask $task, array $intake): void
    {
        $ref = $task->result_ref_json;
        $ref['intake'] = $intake;
        $task->update(['result_ref_json' => $ref, 'state_version' => $task->state_version + 1]);
    }

    public function propose(AiPrincipal $actor, AiMediaProcessingTask $task, array &$intake, string $key, array $data, bool $minimal = false): void
    {
        $dependency = $intake['dependencies'][$key];
        $entity = $dependency['entity'];
        abort_unless(in_array($entity, ['customer', 'supplier', 'product'], true), 422);
        abort_if(isset($dependency['proposal']) || isset($dependency['resource_id']), 409);
        abort_if(count($dependency['members']) > 1 && empty($dependency['confirmed']), 409);
        if ($entity === 'customer' && !empty($data['name'])) {
            $normalized = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $data['name'])));
            $duplicate = \App\Models\Customer::where('company_id', $actor->companyId)
                ->where('is_active', true)
                ->whereRaw('LOWER(TRIM(name)) = ?', [$normalized])
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['name' => 'A matching active customer already exists. Refresh and confirm its identity.']);
            }
        }
        $action = "setup.{$entity}.create.v1";
        if (BatchIntake::action($intake) === BatchIntake::ORDER) {
            $definition = app(\App\Ai\Skills\RuntimeSkillRegistry::class)->composition($actor, BatchIntake::ORDER);
            abort_unless(in_array($action, $definition['alternatives'], true), 403);
        }
        $proposal = $this->proposals->create($actor, $action, $data, $task->thread_id, 'guided', minimal: $minimal);
        $preview = json_decode($proposal['preview_json'], true, flags: JSON_THROW_ON_ERROR);
        if (!empty($preview['is_existing'])) {
            throw ValidationException::withMessages(['name' => 'A matching record already exists. Refresh and confirm its identity.']);
        }
        $intake['dependencies'][$key]['proposal'] = [
            'id' => $proposal['id'], 'version' => (int) $proposal['version'], 'hash' => $proposal['payload_hash'], 'definition_hash' => $definition['hash'] ?? null,
        ];
        if ($minimal) {
            $intake['dependencies'][$key]['proposal']['quick_create'] = true;
        }
        $intake['waiting'][] = $proposal['id'];
    }

    public function bind(array &$intake, string $key, int $id, array $protectedRows): void
    {
        $dependency = &$intake['dependencies'][$key];
        $field = $dependency['entity'].'_id';
        foreach ($dependency['members'] as $rowKey => $revision) {
            $row = $intake['rows'][$rowKey];
            if ($row['revision'] !== $revision || isset($protectedRows[$rowKey]) || isset($row[$field])
                || in_array($row['state'], ['cancelled', 'completed'], true)) {
                continue;
            }
            $row[$field] = $id;
            if ($dependency['entity'] === 'product' && isset($dependency['eye'], $dependency['code'])) {
                // Reopen matching with the approved SKU. A receipt is not a stock identity or a lab selection.
                $row['eyes'][$dependency['eye']]['query'] = $dependency['code'];
            }
            $row['revision']++;
            $row['state'] = 'validating';
            $intake['rows'][$rowKey] = $row;
            foreach ($intake['dependencies'] as &$other) {
                if (($other['members'][$rowKey] ?? null) === $revision) {
                    $other['members'][$rowKey] = $row['revision'];
                }
            }
            unset($other);
        }
        $dependency['resource_id'] = $id;
    }

    public function resume(AiPrincipal $actor, string $taskId): void
    {
        DB::transaction(function () use ($actor, $taskId) {
            $task = $this->locked($actor, $taskId);
            $ref = $task->result_ref_json;
            $intake = $ref['intake'];
            if (!empty($intake['cancelled'])) {
                return;
            }
            foreach ($intake['dependencies'] as $key => $dependency) {
                $link = $dependency['proposal'] ?? null;
                if (!$link || !in_array($link['id'], $intake['waiting'], true)) {
                    continue;
                }
                $proposal = $this->proposals->getOwned($actor, $link['id']);
                $entity = $dependency['entity'];
                if ($proposal['thread_id'] !== $task->thread_id || $proposal['status'] !== 'completed' || $proposal['action_key'] !== "setup.{$entity}.create.v1"
                    || (int) $proposal['version'] !== $link['version'] || $link['hash'] !== $proposal['payload_hash']) {
                    continue;
                }
                $id = DB::table('ai_action_executions')->where([
                    'proposal_id' => $link['id'], 'version' => $link['version'], 'company_id' => $actor->companyId,
                    'status' => 'completed', 'erp_resource_type' => $entity,
                ])->value('erp_resource_id');
                if (!$id || !DB::table($entity.'s')->where([
                    'company_id' => $actor->companyId, 'id' => $id, 'is_active' => true,
                ])->exists()) {
                    continue;
                }
                $this->bind($intake, $key, (int) $id, $ref['optical_proposals'] ?? []);
                $intake['waiting'] = array_values(array_diff($intake['waiting'], [$link['id']]));
            }
            if ($intake !== $ref['intake']) {
                $this->save($task, $intake);
            }
        });
    }

    /** Recheck source, exact binding and feature switches before approval and before dispatch. */
    public function assertCurrent(AiPrincipal $actor, object $proposal): void
    {
        $ownerActorId = (int) ($proposal->actor_id ?? $actor->actorId);
        $taskId = AiMediaProcessingTask::where([
            'actor_id' => $ownerActorId, 'company_id' => $actor->companyId,
            'branch_id' => $actor->branchId, 'financial_year_id' => $actor->financialYearId,
        ])->where(function ($q) use ($proposal) {
            $q->whereJsonContains('result_ref_json->intake->waiting', $proposal->id)
                ->orWhereJsonContains('result_ref_json->intake->transactions', $proposal->id);
        })->value('id');
        abort_unless($taskId, 403);
        $task = $this->locked($actor, $taskId, $ownerActorId);
        $ref = $task->result_ref_json;
        $state = $ref['intake'];
        abort_if(!empty($state['cancelled']) || !empty($state['paused']), 409);
        abort_unless($task->thread_id === $proposal->thread_id, 409);
        if (BatchIntake::action($state) === BatchIntake::ORDER) {
            app(ActionSecurity::class)->assertPreparer($actor, $ownerActorId, BatchIntake::ORDER, $proposal->action_key);
            $definition = app(\App\Ai\Skills\RuntimeSkillRegistry::class)->composition($actor, BatchIntake::ORDER);
            if ($proposal->action_key === ShortageProcurement::ACTION) {
                app(ShortageProcurement::class)->assertCurrent($actor, $state, $proposal, $definition);
                return;
            }
            if ($proposal->action_key === BatchIntake::ORDER) {
                $row = array_search($proposal->id, $ref['optical_proposals'] ?? [], true);
                abort_unless(is_string($row), 409);
                app(ShortageProcurement::class)->assertDelivered($actor, $state, $row);
                $check = $definition['batch_source_check'];
                abort_unless($check, 409, 'The reviewed source check is unavailable.');
                app($check)->assertCurrent($actor, $task, $proposal, $definition);
                return;
            }
        }
        foreach ($state['dependencies'] as $dependency) {
            $link = $dependency['proposal'] ?? [];
            if (($link['id'] ?? null) !== $proposal->id) {
                continue;
            }
            abort_unless($link['version'] === (int) $proposal->version && hash_equals($link['hash'], $proposal->payload_hash), 409);
            if (isset($definition)) {
                abort_unless($link['definition_hash'] === $definition['hash']
                    && in_array($proposal->action_key, $definition['alternatives'], true), 409);
            }
            // Old guided proposals must also satisfy today's requirements. Only
            // an explicit quick-create decision on this exact link can waive a field.
            if ($proposal->action_key === \App\Ai\Requirements\CustomerSetupRequirementsProvider::KEY) {
                app(\App\Ai\Services\ActionReadinessService::class)->enforce(
                    $actor, $proposal->action_key, json_decode($proposal->payload_json, true, flags: JSON_THROW_ON_ERROR),
                    $task->thread_id, !empty($link['quick_create'])
                );
            }
            foreach ($dependency['members'] as $key => $revision) {
                if (!isset($ref['optical_proposals'][$key]) && empty($state['rows'][$key]['deferred']) && $state['rows'][$key]['revision'] === $revision) {
                    return;
                }
            }
            abort(409, 'No current order requires this master.');
        }
        abort_unless(in_array($proposal->id, $ref['optical_proposals'] ?? [], true)
            && (int) $proposal->version === 1, 409);
    }

    /** Recovery also runs on reopen if a worker exits after committing the master. */
    public function afterExecution(AiPrincipal $actor, string $proposalId): void
    {
        $proposalOwnerId = (int) (DB::table('ai_action_proposals')
            ->where('company_id', $actor->companyId)
            ->where('id', $proposalId)
            ->value('actor_id') ?: $actor->actorId);

        $tasks = AiMediaProcessingTask::where([
            'actor_id' => $proposalOwnerId, 'company_id' => $actor->companyId,
            'branch_id' => $actor->branchId, 'financial_year_id' => $actor->financialYearId,
            'state' => 'review_ready',
        ])->whereJsonContains('result_ref_json->intake->waiting', $proposalId)->pluck('id');

        if ($tasks->isEmpty()) {
            return;
        }

        if ($proposalOwnerId !== $actor->actorId) {
            // Bind the verified master receipt directly under the approver's scope without impersonating the preparer.
            // The preparer's next conversation turn will re-run downstream order checks under their own principal.
            foreach ($tasks as $id) {
                DB::transaction(function () use ($actor, $id, $proposalOwnerId, $proposalId): void {
                    $task = $this->locked($actor, $id, $proposalOwnerId);
                    $ref = $task->result_ref_json;
                    $intake = $ref['intake'];
                    if (!empty($intake['cancelled'])) {
                        return;
                    }
                    foreach ($intake['dependencies'] as $key => $dependency) {
                        $link = $dependency['proposal'] ?? null;
                        if (!$link || $link['id'] !== $proposalId || !in_array($link['id'], $intake['waiting'], true)) {
                            continue;
                        }
                        $entity = $dependency['entity'];
                        $proposal = DB::table('ai_action_proposals')
                            ->where('id', $link['id'])
                            ->where('actor_id', $proposalOwnerId)
                            ->where('thread_id', $task->thread_id)
                            ->where('company_id', $actor->companyId)
                            ->where('branch_id', $actor->branchId)
                            ->where('financial_year_id', $actor->financialYearId)
                            ->first();
                        if (!$proposal || $proposal->status !== 'completed' || $proposal->action_key !== "setup.{$entity}.create.v1"
                            || (int) $proposal->version !== $link['version'] || $link['hash'] !== $proposal->payload_hash) {
                            continue;
                        }
                        $resId = DB::table('ai_action_executions')->where([
                            'proposal_id' => $link['id'], 'version' => $link['version'], 'company_id' => $actor->companyId,
                            'status' => 'completed', 'erp_resource_type' => $entity,
                        ])->value('erp_resource_id');
                        if (!$resId || !DB::table($entity.'s')->where([
                            'company_id' => $actor->companyId, 'id' => $resId, 'is_active' => true,
                        ])->exists()) {
                            continue;
                        }
                        $this->bind($intake, $key, (int) $resId, $ref['optical_proposals'] ?? []);
                        $intake['waiting'] = array_values(array_diff($intake['waiting'], [$link['id']]));
                    }
                    if ($intake !== $ref['intake']) {
                        $this->save($task, $intake);
                    }
                });
            }
            return;
        }

        foreach ($tasks as $id) {
            // turn() applies all outstanding receipts before rechecking newly eligible rows.
            app(\App\Ai\Conversation\BatchConversation::class)->turn($actor, $id, []);
        }
    }
}
