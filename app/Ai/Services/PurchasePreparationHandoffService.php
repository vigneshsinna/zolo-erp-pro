<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\Conversation\ActiveWorkflowTaskResolver;
use App\Ai\DTOs\AiPrincipal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Controlled handoff from read-only review into the existing purchase-order
 * proposal workflow behind AI_PREPARATION_HANDOFF_ENABLED.
 * Never approves, posts, pays, or sends any ERP document.
 */
final class PurchasePreparationHandoffService
{
    public const ACTION_KEY = 'purchase_order.create.v1';

    public function __construct(
        private readonly ActionSecurity $security,
        private readonly ActionProposalService $proposals,
        private readonly ActionApprovalService $approvals,
        private readonly ActiveWorkflowTaskResolver $taskResolver,
    ) {}

    /**
     * Require an explicit request to prepare a Purchase Order draft.
     * Recommendations, advice, and low-stock questions always return false.
     */
    public function isExplicitPreparationRequest(string $utterance): bool
    {
        $text = trim($utterance);
        if ($text === '') {
            return false;
        }
        if (preg_match('/\b(?:recommend|suggest|should\s+(?:we|i)|what\s+should|enna\s+order\s+pannanum|why|explain|analyse|analyze|compare)\b/iu', $text)) {
            return false;
        }

        return (bool) preg_match('/^(?:please\s+)?(?:prepare|create|draft|raise)\s+(?:a\s+|an\s+|the\s+)?(?:new\s+)?(?:purchase\s+order|po)\b/iu', $text);
    }

    /**
     * Compute replenishment quantity deterministically using BigDecimal without
     * mixing thresholds, available stock, pending receipts, MOQ, or pack size.
     *
     * @param array<string, int|string|float> $metrics
     * @return array<string, string|int>
     */
    public function calculateReplenishment(array $metrics): array
    {
        $reorderThreshold = BigDecimal::of((string) ($metrics['reorder_threshold'] ?? '0'));
        $targetStock = BigDecimal::of((string) ($metrics['target_stock'] ?? (string) $reorderThreshold));
        $availableStock = BigDecimal::of((string) ($metrics['available_stock'] ?? '0'));
        $pendingReceipts = BigDecimal::of((string) ($metrics['pending_receipts'] ?? '0'));
        $moq = BigDecimal::of((string) ($metrics['moq'] ?? '0'));
        $packMultiple = BigDecimal::of((string) ($metrics['pack_multiple'] ?? '1'));
        $leadTimeDays = max(0, (int) ($metrics['lead_time_days'] ?? 0));

        $projectedPosition = $availableStock->plus($pendingReceipts);
        $shortfall = $targetStock->minus($projectedPosition);
        if ($shortfall->isNegativeOrZero() || $projectedPosition->isGreaterThanOrEqualTo($reorderThreshold)) {
            $recommended = BigDecimal::zero();
        } else {
            $recommended = $shortfall->isLessThan($moq) ? $moq : $shortfall;
            if ($packMultiple->isPositive() && $recommended->isPositive()) {
                $packs = $recommended->dividedBy($packMultiple, 0, RoundingMode::Ceiling);
                $recommended = $packs->multipliedBy($packMultiple);
            }
        }

        return [
            'reorder_threshold' => (string) $reorderThreshold->toScale(2, RoundingMode::HalfUp),
            'target_stock' => (string) $targetStock->toScale(2, RoundingMode::HalfUp),
            'available_stock' => (string) $availableStock->toScale(2, RoundingMode::HalfUp),
            'pending_receipts' => (string) $pendingReceipts->toScale(2, RoundingMode::HalfUp),
            'projected_position' => (string) $projectedPosition->toScale(2, RoundingMode::HalfUp),
            'moq' => (string) $moq->toScale(2, RoundingMode::HalfUp),
            'pack_multiple' => (string) $packMultiple->toScale(2, RoundingMode::HalfUp),
            'lead_time_days' => $leadTimeDays,
            'recommended_qty' => (string) $recommended->toScale(2, RoundingMode::HalfUp),
        ];
    }

    /**
     * Validate comparable terms before creating a proposal.
     *
     * @param list<array<string, mixed>> $termLines
     * @return list<array{code: string, message: string, product_id?: int}>
     */
    public function validateComparableTerms(array $termLines, string $asOfDate): array
    {
        $issues = [];
        $unitsByProduct = [];

        foreach ($termLines as $line) {
            $productId = isset($line['product_id']) ? (int) $line['product_id'] : 0;
            $unit = strtolower(trim((string) ($line['unit'] ?? '')));
            if ($productId > 0 && $unit !== '') {
                $unitsByProduct[$productId][$unit] = true;
            }
            if (!empty($line['price_expires_at']) && (string) $line['price_expires_at'] < $asOfDate) {
                $issues[] = [
                    'code' => 'EXPIRED_PRICE',
                    'product_id' => $productId,
                    'message' => 'A supplier quote has expired and requires a fresh price before creating a draft.',
                ];
            }
            if (($line['price_basis'] ?? null) === 'historical' && empty($line['historical_confirmed'])) {
                $issues[] = [
                    'code' => 'HISTORICAL_PRICE_CONFIRMATION_REQUIRED',
                    'product_id' => $productId,
                    'message' => 'Historical prices are labelled historical and must be confirmed before preparing a draft.',
                ];
            }
        }

        foreach ($unitsByProduct as $productId => $units) {
            if (count($units) > 1) {
                $issues[] = [
                    'code' => 'MIXED_UNITS',
                    'product_id' => $productId,
                    'message' => 'Mixed units were supplied for the same product. Clarify one consistent unit before preparing a draft.',
                ];
            }
        }

        return $issues;
    }

    /**
     * Hand off an explicit, validated purchase-order request into the existing
     * ActionProposalService. Reuses an existing active proposal on replay.
     *
     * @param array<string, mixed> $slots
     * @param list<array<string, mixed>> $termMetadata
     * @return array<string, mixed>
     */
    public function handoffPurchaseOrder(
        AiPrincipal $principal,
        string $utterance,
        array $slots,
        ?string $threadId = null,
        array $termMetadata = [],
    ): array {
        if (!config('erp_ai.preparation_handoff_enabled', false)) {
            return ['status' => 'handoff_disabled', 'proposal' => null];
        }

        if (!$this->isExplicitPreparationRequest($utterance)) {
            return [
                'status' => 'recommendation_only',
                'message' => 'No draft purchase order was created because preparation was not explicitly requested.',
                'proposal' => null,
            ];
        }

        if ($threadId !== null && $this->taskResolver->hasActiveTask($principal, $threadId)) {
            return [
                'status' => 'needs_clarification',
                'reason_code' => 'ACTIVE_WORKFLOW_EXISTS',
                'message' => 'Another active workflow owns this conversation. Resolve or cancel it before starting a new draft.',
                'proposal' => null,
            ];
        }

        $issues = $this->validateComparableTerms($termMetadata, now('UTC')->toDateString());
        if ($issues !== []) {
            return [
                'status' => 'needs_clarification',
                'reason_code' => $issues[0]['code'],
                'issues' => $issues,
                'message' => $issues[0]['message'],
                'proposal' => null,
            ];
        }

        return $this->prepareValidated($principal, $slots, $threadId);
    }

    public function prepareWorkflowProposal(AiPrincipal $principal, array $task, array $slots): array
    {
        $active = $this->taskResolver->resolve($principal, $task['thread_id']);
        if (!config('erp_ai.preparation_handoff_enabled') || count($active) !== 1
            || $active[0]['id'] !== $task['id'] || $active[0]['action_key'] !== self::ACTION_KEY
            || (int) $active[0]['revision'] !== (int) $task['revision']
            || (json_decode($active[0]['provenance_json'], true)['skill']['id'] ?? null) !== 'po-prepare') {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Purchase preparation is paused or the active draft changed.');
        }

        return $this->prepareValidated($principal, $slots, $task['thread_id'])['proposal'];
    }

    private function prepareValidated(AiPrincipal $principal, array $slots, ?string $threadId): array
    {
        if (app(AiFeatureGate::class)->isReadOnly($principal->companyId)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Purchase preparation is disabled in read-only mode.');
        }
        $principal = app(PrepareOperationGuard::class)->assertAllowed(
            $principal, self::ACTION_KEY, $principal->turnScope?->channel ?? 'handoff',
        );
        $definition = $this->security->definition(self::ACTION_KEY, $principal);
        $validated = $this->security->validate($definition, $slots);
        $context = $this->security->context($principal);
        $preview = app($definition->previewAdapterClass)->preview($definition, $validated, $context);
        $payloadHash = CanonicalActionPayload::hash($preview->payload);

        return DB::transaction(function () use ($principal, $payloadHash, $slots, $threadId): array {
            // Serialize retries even when no proposal row exists yet.
            DB::table('users')->where('id', $principal->actorId)->lockForUpdate()->first();
            $existing = DB::table('ai_action_proposals')
                ->where('actor_id', $principal->actorId)
                ->where('company_id', $principal->companyId)
                ->where('branch_id', $principal->branchId)
                ->where('financial_year_id', $principal->financialYearId)
                ->where('action_key', self::ACTION_KEY)
                ->where('payload_hash', $payloadHash)
                ->where('thread_id', $threadId)
                ->where('source_channel', 'handoff')
                ->whereIn('status', ['pending', 'approved'])
                ->where('expires_at', '>', now('UTC'))
                ->lockForUpdate()->first();

            if ($existing) {
                return [
                    'status' => 'proposal_reused',
                    'replayed' => true,
                    'proposal' => (array) $existing,
                ];
            }

            $created = $this->proposals->create($principal, self::ACTION_KEY, $slots, $threadId, sourceChannel: 'handoff');

            return [
                'status' => 'proposal_created',
                'replayed' => false,
                'proposal' => $created,
            ];
        }, 3);
    }

    /**
     * Recheck live permissions AND source price/master freshness at confirmation.
     *
     * @return array<string, mixed>
     */
    public function approveProposalSafely(AiPrincipal $approver, string $proposalId, int $expectedVersion): array
    {
        return $this->approvals->approve($approver, $proposalId, $expectedVersion, verifyFreshSourceState: true);
    }
}
