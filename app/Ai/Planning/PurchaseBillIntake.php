<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use App\Ai\Adapters\PurchaseBillPreviewAdapter;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\EvaluationResult;
use App\Ai\DTOs\FieldIssue;
use App\Ai\Infrastructure\McpClientGrant;
use App\Ai\Knowledge\BusinessWorkflowPlanner;
use App\Ai\Services\ActionProposalService;
use App\Ai\Services\ActionSecurity;
use App\Ai\Services\WorkflowTaskStateService;
use App\Ai\Skills\RuntimeSkillRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Supply purchase evidence to the same document scheduler used by registers. */
final class PurchaseBillIntake
{
    public const ACTION = 'purchase_bill.create.v1';

    public static function enabled(int $company, string $action): bool
    {
        return $action === self::ACTION && BatchIntake::enabled($company) && config('erp_ai.composed_purchase_bills');
    }

    public static function assertAvailable(int $company, array $task): void
    {
        if ($task['action_key'] !== self::ACTION) {
            return;
        }
        if (isset(json_decode($task['resolution_json'] ?? '{}', true)['composition'])
            && !self::enabled($company, self::ACTION)) {
            throw ValidationException::withMessages(['bill' => 'Bill composition is paused. Keep this draft for review.']);
        }
    }

    private function assertSource(AiPrincipal $actor, array $task): void
    {
        $source = json_decode($task['provenance_json'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (empty($source['media_id'])) {
            return;
        }
        $asset = \App\Models\AiMediaAsset::where('company_id', $actor->companyId)
            ->where('actor_id', $task['actor_id'])->find($source['media_id']);
        abort_unless(config('ai_multimodal.allow_direct_purchase_bill')
            && app(\App\Ai\Services\AiFeatureGate::class)->isMultimodalEnabledForCompany($actor->companyId)
            && $asset && !$asset->isExpired() && !$asset->isPurged()
            && ((int) $task['actor_id'] === $actor->actorId
                ? app(\App\Policies\AiMediaAssetPolicy::class)->canStageWriteAction($actor, $asset)
                : (($asset->branch_id === null || (int) $asset->branch_id === $actor->branchId)
                    && ($asset->financial_year_id === null || (int) $asset->financial_year_id === $actor->financialYearId)))
            && $asset->latestExtraction?->id === ($source['extraction_id'] ?? null),
            409, 'Check the current bill extraction and direct billing policy.');
    }

    public static function requiresOrder(int $company): bool
    {
        return in_array((string) $company, config('erp_ai.purchase_order_required_companies', []), true);
    }

    public static function assertPolicy(int $company, array $slots): void
    {
        if (self::requiresOrder($company) && empty($slots['purchase_order_id'])) {
            throw ValidationException::withMessages(['purchase_order_id' => 'Company policy requires an open purchase order reference.']);
        }
    }

    /** Only evaluated ERP values are candidates for evidence. Run a read-only preview before scheduling. */
    public function review(AiPrincipal $actor, EvaluationResult $evaluation, int $revision, string $channel = 'internal',
        ?McpClientGrant $grant = null): array
    {
        $definition = app(RuntimeSkillRegistry::class)->composition($actor, self::ACTION,
            $channel === 'internal' ? 'rest' : $channel, $grant);
        $slots = $evaluation->validatedSlots;
        $issues = $evaluation->issues;
        $facts = [];
        if (!self::requiresOrder($actor->companyId) || !empty($slots['purchase_order_id'])) {
            $facts['billing_policy'] = $slots['purchase_order_id'] ?? 'direct_allowed';
        }
        if (!$issues) {
            $security = app(ActionSecurity::class);
            $action = $security->definition(self::ACTION, $actor);
            try {
                $preview = app(PurchaseBillPreviewAdapter::class)->preview($action,
                    $security->validate($action, $slots), $security->context($actor));
                $facts += ['supplier_id' => $slots['supplier_id'], 'warehouse_id' => $slots['warehouse_id'],
                    'lines' => $slots['items'], 'invoice_clearance' => $slots['supplier_invoice_no'],
                    'validated_document' => [$preview->payload, $preview->sourceStateHash]];
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $errors) {
                    $issues[] = new FieldIssue($field, 'Purchase bill', 'invalid', $errors[0]);
                }
            }
        }
        $plan = app(BusinessWorkflowPlanner::class)->compose($definition, ['bill' => [
            'revision' => $revision, 'facts' => $facts, 'reason' => $issues[0]->field ?? null,
        ]]);
        if (!$issues && $plan['outcomes']['bill'] !== 'ready') {
            $issues[] = new FieldIssue('bill', 'Purchase bill', 'blocked_by_dependency', 'Missing verified bill requirements.');
        }
        return [$plan, new EvaluationResult($issues, $evaluation->confirmedFields, $evaluation->pendingChecks, $slots)];
    }

    /** Claim and link the proposal in the same transaction. A lost response cannot leave an orphan draft. */
    public function stage(AiPrincipal $actor, array $task, EvaluationResult $evaluation,
        string $channel = 'internal', ?string $binding = null, ?McpClientGrant $grant = null): array
    {
        return DB::transaction(function () use ($actor, $task, $evaluation, $channel, $binding, $grant) {
            $tasks = app(WorkflowTaskStateService::class);
            $current = $tasks->getTask($actor, $task['id'], true);
            abort_unless($current['action_key'] === self::ACTION && (int) $current['revision'] === (int) $task['revision']
                && $current['expires_at'] > now('UTC')->toDateTimeString()
                && in_array($current['status'], ['collecting', 'ready', 'proposal_created'], true), 409);
            $this->assertSource($actor, $current);
            $proposals = app(ActionProposalService::class);
            $old = $current['linked_proposal_id'] ? $proposals->getOwned($actor, $current['linked_proposal_id']) : null;
            if ($old && $old['status'] !== 'superseded') {
                abort_unless(in_array($old['status'], ['pending', 'approved'], true)
                    && $old['expires_at'] > now('UTC')->toDateTimeString(), 409, 'Reconcile the previous bill.');
                return $old;
            }
            [$plan, $review] = $this->review($actor, $evaluation, (int) $current['revision'], $channel, $grant);
            if (!$review->isReady()) {
                throw ValidationException::withMessages(['bill' => $review->firstBlockingIssue()->reason]);
            }
            $proposal = app(DependencySchedule::class)->prepare($actor, $task['id'], 'bill', $plan,
                $review->validatedSlots, $current['thread_id'], $channel, $binding, $grant);
            $plan['outcomes']['bill'] = $plan['steps']['bill:draft']['status'] = 'prepared';
            $plan['steps']['bill:draft']['proposal'] = [$proposal['id'], (int) $proposal['version'], $proposal['payload_hash']];
            $resolution = json_decode($current['resolution_json'], true, flags: JSON_THROW_ON_ERROR);
            $resolution['composition'] = $plan;
            DB::table('ai_workflow_tasks')->where('company_id', $actor->companyId)->where('id', $current['id'])
                ->update(['resolution_json' => json_encode($resolution, JSON_THROW_ON_ERROR)]);
            $tasks->linkProposal($current['id'], $proposal['id']);

            return $proposal;
        });
    }

    public function assertCurrent(AiPrincipal $actor, object $proposal): void
    {
        self::assertPolicy($actor->companyId, json_decode($proposal->payload_json, true, flags: JSON_THROW_ON_ERROR));
        $task = DB::table('ai_workflow_tasks')->where([
            'company_id' => $actor->companyId, 'branch_id' => $actor->branchId, 'financial_year_id' => $actor->financialYearId,
            'actor_id' => $proposal->actor_id, 'linked_proposal_id' => $proposal->id, 'action_key' => self::ACTION,
        ])->lockForUpdate()->first();
        $plan = json_decode($task->resolution_json ?? '{}', true)['composition'] ?? null;
        if (!$plan) return;

        app(ActionSecurity::class)->assertPreparer($actor, (int) $proposal->actor_id, self::ACTION);
        $this->assertSource($actor, (array) $task);
        $definition = app(RuntimeSkillRegistry::class)->composition($actor, self::ACTION);
        $step = $plan['steps']['bill:draft'];
        abort_unless(self::enabled($actor->companyId, self::ACTION) && $task->status === 'proposal_created'
            && $task->expires_at > now('UTC')->toDateTimeString() && $task->thread_id === $proposal->thread_id
            && $plan['definition_hash'] === $definition['hash']
            && $step['rows']['bill'] === (int) $task->revision
            && $step['proposal'] === [$proposal->id, (int) $proposal->version, $proposal->payload_hash],
            409, 'Review the current purchase bill draft.');
    }
}
