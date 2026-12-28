<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\Adapters\CommercialDecimal;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\EvaluationResult;
use App\Ai\DTOs\WorkflowTaskContext;
use App\Ai\Registries\ActionCapabilityRegistry;
use App\Ai\Registries\ActionRequirementsRegistry;
use App\Ai\Schemas\OpticalSchemaFragment;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Platform\CompanyContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Single authoritative presenter projecting canonical contract_version=2
 * workflow review envelopes and backwards-compatible task/clarification keys
 * from live persisted workflow task, proposal, execution, and media state.
 */
final class WorkflowReviewPresenter
{
    public const CONTRACT_VERSION = 2;

    public function __construct(
        private readonly ActionRequirementsRegistry $requirementsRegistry,
        private readonly ActionCapabilityRegistry $capabilityRegistry,
        private readonly BatchRecordResolutionService $batchResolver,
        private readonly InputCompletenessEvaluator $evaluator,
        private readonly ActionProposalService $proposalService,
    ) {
    }

    /**
     * Present a canonical contract_version=2 review envelope for any workflow task.
     *
     * @param array<string, mixed> $task
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function presentTask(
        AiPrincipal $principal,
        array $task,
        ?EvaluationResult $evaluation = null,
        array $options = [],
    ): array {
        $actionKey = (string) ($task['action_key'] ?? '');
        $taskId = (string) ($task['id'] ?? '');
        $taskRevision = (int) ($task['revision'] ?? 1);
        $meta = $this->actionMeta($actionKey);
        $context = new CompanyContext(
            companyId: $principal->companyId,
            branchId: $principal->branchId,
            financialYearId: $principal->financialYearId,
        );

        $slots = $this->decodeJsonArray($task['slots_json'] ?? null);
        $provenance = $this->decodeJsonArray($task['provenance_json'] ?? null);
        $dependentMasters = $this->decodeJsonArray($task['dependent_masters_json'] ?? null);

        if ($evaluation === null && $actionKey !== '' && $this->requirementsRegistry->has($actionKey)) {
            $taskContext = new WorkflowTaskContext(
                principal: $principal,
                context: $context,
                mode: (string) ($task['mode'] ?? 'company'),
                taskId: $taskId !== '' ? $taskId : null,
                threadId: isset($task['thread_id']) ? (string) $task['thread_id'] : null,
            );
            $provider = $this->requirementsRegistry->get($actionKey);
            $batch = $this->batchResolver->resolveAll($taskContext, $slots);
            $evaluation = $this->evaluator->evaluate($provider, $taskContext, $slots, $batch);
        }

        $evaluation ??= new EvaluationResult([], [], [], $slots);

        $proposal = $options['proposal'] ?? null;
        if ($proposal === null && !empty($task['linked_proposal_id'])) {
            try {
                $proposal = $this->proposalService->getOwned($principal, (string) $task['linked_proposal_id']);
            } catch (Throwable) {
                $proposal = null;
            }
        }

        $proposalDto = null;
        $receiptDto = $options['receipt'] ?? null;
        if (is_array($proposal) && !empty($proposal['id'])) {
            $proposalVersion = (int) ($proposal['version'] ?? 1);
            $proposalStatus = (string) ($proposal['status'] ?? 'pending');
            $preview = is_array($proposal['preview'] ?? null)
                ? $proposal['preview']
                : $this->decodeJsonArray($proposal['preview_json'] ?? null);

            $isExpiredProposal = !empty($proposal['expires_at'])
                && \Illuminate\Support\Carbon::parse((string) $proposal['expires_at'], 'UTC')->isPast();

            $isStale = in_array($proposalStatus, ['superseded', 'cancelled', 'expired'], true)
                || ($proposalStatus === 'pending' && ($isExpiredProposal || !$evaluation->isReady()));

            $proposalDto = [
                'id' => (string) $proposal['id'],
                'proposal_id' => (string) $proposal['id'],
                'action_key' => (string) ($proposal['action_key'] ?? $actionKey),
                'version' => $proposalVersion,
                'status' => $proposalStatus,
                'payload_hash' => $proposal['payload_hash'] ?? null,
                'source_state_hash' => $proposal['source_state_hash'] ?? null,
                'preview' => $preview,
                'preview_json' => is_string($proposal['preview_json'] ?? null)
                    ? $proposal['preview_json']
                    : json_encode($preview, JSON_THROW_ON_ERROR),
                'expires_at' => $proposal['expires_at'] ?? null,
                'is_stale' => $isStale,
            ];

            if ($receiptDto === null && $proposalStatus === 'completed') {
                $receiptDto = $this->loadExecutionReceipt($principal, (string) $proposal['id'], $proposalVersion);
            }
        }

        $isExpiredTask = !empty($task['expires_at'])
            && \Illuminate\Support\Carbon::parse((string) $task['expires_at'], 'UTC')->isPast()
            && $receiptDto === null
            && ($task['status'] ?? '') !== 'cancelled'
            && ($task['status'] ?? '') !== 'completed';

        $canonicalStatus = $this->resolveCanonicalStatus(
            rawTaskStatus: (string) ($task['status'] ?? 'collecting'),
            isExpired: $isExpiredTask,
            evaluation: $evaluation,
            proposalDto: $proposalDto,
            receiptDto: $receiptDto,
        );

        $canPrepareProposal = $evaluation->isReady()
            && !in_array($canonicalStatus, ['completed', 'cancelled', 'expired'], true);

        $mediaDto = $options['media_dto'] ?? null;
        $extractionDto = $options['extraction_dto'] ?? null;
        if (($mediaDto === null || !empty($options['include_media'])) && $taskId !== '') {
            $loadedMedia = $this->loadMediaContext($principal, $taskId, $provenance);
            $mediaDto ??= $loadedMedia['media'];
            $extractionDto ??= $loadedMedia['extraction'];
        }

        $draft = $this->buildDraftState(
            context: $context,
            actionKey: $actionKey,
            meta: $meta,
            slots: $slots,
            provenance: $provenance,
            evaluation: $evaluation,
            proposalDto: $proposalDto,
            extractionDto: $extractionDto,
            normalizedInput: $options['normalized_input'] ?? null,
        );

        $clarification = null;
        if (!$evaluation->isReady() || !empty($options['include_clarification'])) {
            $clarification = $this->buildClarificationProjection(
                task: $task,
                meta: $meta,
                evaluation: $evaluation,
                draft: $draft,
                canPrepareProposal: $canPrepareProposal,
            );
        }

        $activeDependentMaster = $this->resolvePendingMasterSummary($principal, $dependentMasters);

        $allowedOperations = $this->computeAllowedOperations(
            canonicalStatus: $canonicalStatus,
            evaluation: $evaluation,
            canPrepareProposal: $canPrepareProposal,
            proposalDto: $proposalDto,
            receiptDto: $receiptDto,
        );

        $nextAction = $this->computeNextAction(
            canonicalStatus: $canonicalStatus,
            evaluation: $evaluation,
            canPrepareProposal: $canPrepareProposal,
            proposalDto: $proposalDto,
            activeMaster: $activeDependentMaster,
        );

        $formattedTask = $this->formatTask($task, $slots, $evaluation, $dependentMasters, $provenance);

        $envelopeStatus = $options['status_override'] ?? $canonicalStatus;

        $envelope = [
            'contract_version' => self::CONTRACT_VERSION,
            'status' => $envelopeStatus,
            'task_status' => $canonicalStatus,
            'action_key' => $actionKey,
            'transaction_label' => $meta['label'],
            'task_id' => $taskId,
            'task_revision' => $taskRevision,
            'task' => $formattedTask,
            'evaluation' => [
                'is_ready' => $evaluation->isReady(),
                'confirmed_fields' => $evaluation->confirmedFields,
                'required_inputs' => $evaluation->issuesArray(),
                'pending_checks' => $evaluation->pendingChecks,
            ],
            'clarification' => $clarification,
            'draft' => $draft,
            'proposal' => $proposalDto,
            'receipt' => $receiptDto,
            'media' => $mediaDto,
            'extraction' => $extractionDto,
            'dependent_masters' => $dependentMasters,
            'dependent_master' => $activeDependentMaster,
            'can_prepare_proposal' => $canPrepareProposal,
            'allowed_operations' => $allowedOperations,
            'next_action' => $nextAction,
        ];

        if ($clarification && \App\Ai\Planning\BatchIntake::enabled($principal->companyId)) {
            $clarification = app(\App\Ai\Conversation\ConversationQuestionPlanner::class)->guide($task, $clarification);
            if (isset($clarification['question']) && config('ai_business_knowledge.enabled')
                && app(\App\Ai\Registries\ActionCapabilityRegistry::class)->has($actionKey)) {
                $industry = app(\App\Ai\Knowledge\IndustryContextResolver::class)->resolve($context);
                $knowledge = app(\App\Ai\Knowledge\BusinessKnowledgeRegistry::class)
                    ->forAction($actionKey, true, $industry['profile'], $industry['subtype']);
                $clarification['question']['guidance'] = collect($knowledge)->first()?->summary;
            }
            $envelope['clarification'] = $clarification;
        }

        if (isset($options['message']) && is_string($options['message']) && $options['message'] !== '') {
            $envelope['message'] = $options['message'];
        } elseif ($clarification !== null && !empty($clarification['message'])) {
            $envelope['message'] = $clarification['message'];
        }

        if (isset($options['master_result'])) {
            $envelope['master_result'] = $options['master_result'];
        }
        if (isset($options['normalized_input'])) {
            $envelope['normalized_input'] = $options['normalized_input'];
        }

        return $envelope;
    }

    /**
     * @return array<string, mixed>
     */
    public function actionMeta(string $actionKey): array
    {
        return match ($actionKey) {
            'sales_invoice.create.v1' => [
                'label' => 'Sales Invoice',
                'review_title' => 'Sales Invoice Review',
                'party_role' => 'customer',
                'party_label' => 'Customer',
                'rate_field' => 'net_unit_price',
                'rate_label' => 'Selling Price',
                'unit_field' => 'sale_unit_id',
                'invoice_no_field' => 'customer_reference_no',
                'is_sales' => true,
                'is_purchase' => false,
                'checks_stock' => true,
            ],
            'sales_order.create.v1' => [
                'label' => 'Sales Order',
                'review_title' => 'Sales Order Review',
                'party_role' => 'customer',
                'party_label' => 'Customer',
                'rate_field' => 'net_unit_price',
                'rate_label' => 'Selling Price',
                'unit_field' => 'sale_unit_id',
                'invoice_no_field' => 'customer_reference_no',
                'is_sales' => true,
                'is_purchase' => false,
                'checks_stock' => true,
            ],
            'quotation.create.v1' => [
                'label' => 'Quotation',
                'review_title' => 'Quotation Review',
                'party_role' => 'customer',
                'party_label' => 'Customer',
                'rate_field' => 'net_unit_price',
                'rate_label' => 'Quoted Price',
                'unit_field' => 'sale_unit_id',
                'invoice_no_field' => 'customer_reference_no',
                'is_sales' => true,
                'is_purchase' => false,
                'checks_stock' => false,
            ],
            'delivery_challan.create.v1' => [
                'label' => 'Delivery Challan',
                'review_title' => 'Delivery Challan Review',
                'party_role' => 'customer',
                'party_label' => 'Customer',
                'rate_field' => 'net_unit_price',
                'rate_label' => 'Unit Value',
                'unit_field' => 'sale_unit_id',
                'invoice_no_field' => 'customer_reference_no',
                'is_sales' => true,
                'is_purchase' => false,
                'checks_stock' => true,
            ],
            'purchase_bill.create.v1', 'purchase_bill.service.create.v1' => [
                'label' => 'Purchase Bill',
                'review_title' => 'Purchase Bill Review',
                'party_role' => 'supplier',
                'party_label' => 'Supplier',
                'rate_field' => 'net_unit_cost',
                'rate_label' => 'Unit Cost',
                'unit_field' => 'purchase_unit_id',
                'invoice_no_field' => 'supplier_invoice_no',
                'is_sales' => false,
                'is_purchase' => true,
                'checks_stock' => false,
            ],
            'purchase_order.create.v1' => [
                'label' => 'Purchase Order',
                'review_title' => 'Purchase Order Review',
                'party_role' => 'supplier',
                'party_label' => 'Supplier',
                'rate_field' => 'net_unit_cost',
                'rate_label' => 'Purchase Rate',
                'unit_field' => 'purchase_unit_id',
                'invoice_no_field' => 'note',
                'is_sales' => false,
                'is_purchase' => true,
                'checks_stock' => false,
            ],
            'grn.create.v1' => [
                'label' => 'Goods Received Note',
                'review_title' => 'GRN Review',
                'party_role' => 'supplier',
                'party_label' => 'Supplier',
                'rate_field' => 'net_unit_cost',
                'rate_label' => 'Unit Cost',
                'unit_field' => 'purchase_unit_id',
                'invoice_no_field' => 'supplier_invoice_no',
                'is_sales' => false,
                'is_purchase' => true,
                'checks_stock' => false,
            ],
            default => [
                'label' => $this->humanizeActionKey($actionKey),
                'review_title' => $this->humanizeActionKey($actionKey) . ' Review',
                'party_role' => null,
                'party_label' => 'Party',
                'rate_field' => 'net_unit_price',
                'rate_label' => 'Rate',
                'unit_field' => 'unit_id',
                'invoice_no_field' => 'note',
                'is_sales' => false,
                'is_purchase' => false,
                'checks_stock' => false,
            ],
        };
    }

    /**
     * Normalize draft lines + compute exact decimal totals shared between draft and clarification views.
     *
     * @param array<string, mixed> $slots
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $provenance
     * @param ?array<string, mixed> $proposalDto
     * @return array{lines: list<array<string, mixed>>, totals: array<string, mixed>, available_units: list<array<string, mixed>>}
     */
    public function buildNormalizedLinesAndTotals(
        CompanyContext $context,
        string $actionKey,
        array $meta,
        array $slots,
        EvaluationResult $evaluation,
        array $provenance = [],
        ?array $proposalDto = null,
    ): array {
        $rawItems = is_array($slots['items'] ?? null) ? $slots['items'] : [];
        $validatedItems = is_array($evaluation->validatedSlots['items'] ?? null) ? $evaluation->validatedSlots['items'] : [];
        $warehouseId = (int) ($evaluation->validatedSlots['warehouse_id'] ?? $slots['warehouse_id'] ?? 0);

        $availableUnits = Unit::where('company_id', $context->companyId)
            ->where('is_active', true)
            ->orderBy('unit_name')
            ->get(['id', 'unit_code', 'unit_name'])
            ->map(static fn (Unit $u): array => [
                'id' => (int) $u->id,
                'code' => (string) $u->unit_code,
                'name' => (string) $u->unit_name,
                'label' => trim("{$u->unit_name} ({$u->unit_code})"),
            ])
            ->values()
            ->all();
        $unitsById = [];
        foreach ($availableUnits as $u) {
            $unitsById[$u['id']] = $u;
        }

        $productIds = array_values(array_unique(array_filter(array_map(
            static fn ($line): int => (int) ($line['product_id'] ?? 0),
            $rawItems
        ))));
        $productsById = $productIds !== []
            ? Product::where('company_id', $context->companyId)->whereIn('id', $productIds)->get()->keyBy('id')
            : collect();

        $issuesByField = [];
        foreach ($evaluation->issues as $issue) {
            $issuesByField[$issue->field] = $issue->toArray();
        }
        $confirmedByField = [];
        foreach ($evaluation->confirmedFields as $cf) {
            if (!empty($cf['field'])) {
                $confirmedByField[(string) $cf['field']] = $cf;
            }
        }

        $previewLines = [];
        if ($proposalDto !== null && !($proposalDto['is_stale'] ?? false)) {
            $previewLines = (array) ($proposalDto['preview']['lines'] ?? $proposalDto['preview']['items'] ?? []);
        }

        $availabilityService = null;
        if ($meta['checks_stock'] && $productIds !== []) {
            try {
                $availabilityService = app(InventoryAvailabilityService::class);
            } catch (Throwable) {
                $availabilityService = null;
            }
        }

        $lines = [];
        $subtotalDec = BigDecimal::zero();
        $lineFieldProvenance = is_array($provenance['lines'] ?? null) ? $provenance['lines'] : [];

        foreach ($rawItems as $index => $line) {
            if (!is_array($line)) {
                continue;
            }
            $clientLineId = (string) ($line['client_line_id'] ?? "line-{$index}");
            $valLine = is_array($validatedItems[$index] ?? null) ? $validatedItems[$index] : [];
            $previewLine = is_array($previewLines[$index] ?? null) ? $previewLines[$index] : [];

            $productId = isset($line['product_id']) && is_numeric($line['product_id']) && (int) $line['product_id'] > 0
                ? (int) $line['product_id']
                : (isset($valLine['product_id']) ? (int) $valLine['product_id'] : null);
            $productEntity = $productId ? $productsById->get($productId) : null;
            $confirmedProd = $confirmedByField["items[{$clientLineId}].product_id"] ?? null;
            $productName = $productEntity?->name
                ?? $previewLine['product_name'] ?? null
                ?? $line['product_name'] ?? null
                ?? $line['product_query'] ?? null
                ?? ($confirmedProd['display'] ?? ('Line ' . ($index + 1)));
            $productCode = $productEntity?->code ?? ($previewLine['product_code'] ?? ($line['product_code'] ?? null));

            // Strict quantity extraction (never fabricate 1.00 when omitted)
            $rawQty = $line['qty'] ?? $valLine['qty'] ?? null;
            $qtyStr = ($rawQty !== null && $rawQty !== '' && is_numeric($rawQty))
                ? CommercialDecimal::format((string) $rawQty)
                : null;

            // Strict rate extraction: sales=net_unit_price, purchase=net_unit_cost
            $rateField = $meta['rate_field'];
            $rawRate = $previewLine[$rateField]
                ?? $line[$rateField]
                ?? ($rateField === 'net_unit_price'
                    ? ($line['unit_price'] ?? $line['rate'] ?? null)
                    : ($line['unit_cost'] ?? $line['rate'] ?? null))
                ?? $valLine[$rateField]
                ?? null;

            $confirmedRate = $confirmedByField["items[{$clientLineId}].{$rateField}"] ?? null;
            $rateStr = ($rawRate !== null && $rawRate !== '' && is_numeric($rawRate))
                ? CommercialDecimal::format((string) $rawRate)
                : null;

            $discountStr = isset($line['discount']) && is_numeric($line['discount'])
                ? CommercialDecimal::format((string) $line['discount'], 2)
                : (isset($previewLine['discount']) && is_numeric($previewLine['discount']) ? CommercialDecimal::format((string) $previewLine['discount'], 2) : null);
            $taxRateStr = isset($line['tax_rate']) && is_numeric($line['tax_rate'])
                ? CommercialDecimal::format((string) $line['tax_rate'], 2)
                : (isset($previewLine['tax_rate']) ? rtrim((string) $previewLine['tax_rate'], '%') : null);
            $taxAmountStr = isset($previewLine['tax_amount']) && is_numeric($previewLine['tax_amount'])
                ? BigDecimal::of((string) $previewLine['tax_amount'])->toScale(2, RoundingMode::HalfUp)->__toString()
                : null;

            $lineTotalStr = null;
            if (isset($previewLine['line_total']) && is_numeric($previewLine['line_total'])) {
                $lineTotalStr = BigDecimal::of((string) $previewLine['line_total'])->toScale(2, RoundingMode::HalfUp)->__toString();
            } elseif (isset($previewLine['total']) && is_numeric($previewLine['total'])) {
                $lineTotalStr = BigDecimal::of((string) $previewLine['total'])->toScale(2, RoundingMode::HalfUp)->__toString();
            } elseif ($qtyStr !== null && $rateStr !== null) {
                $gross = BigDecimal::of($qtyStr)->multipliedBy(BigDecimal::of($rateStr));
                if ($discountStr !== null && BigDecimal::of($discountStr)->isPositive()) {
                    $gross = $gross->minus(BigDecimal::of($discountStr));
                    if ($gross->isNegative()) {
                        $gross = BigDecimal::zero();
                    }
                }
                $lineTotalStr = $gross->toScale(2, RoundingMode::HalfUp)->__toString();
                $subtotalDec = $subtotalDec->plus($gross->toScale(2, RoundingMode::HalfUp));
            }

            // Unit resolution
            $unitField = $meta['unit_field'];
            $unitId = $line[$unitField] ?? $valLine[$unitField] ?? $previewLine[$unitField]
                ?? ($productEntity ? ($meta['is_sales'] ? ($productEntity->sale_unit_id ?? $productEntity->unit_id) : ($productEntity->purchase_unit_id ?? $productEntity->unit_id)) : null);
            $unitId = $unitId !== null && is_numeric($unitId) ? (int) $unitId : null;
            $unitLabel = ($unitId !== null && isset($unitsById[$unitId]))
                ? $unitsById[$unitId]['code']
                : (!empty($line['uom']) ? (string) $line['uom'] : null);

            // Optical specification normalization (tolerant if user mid-edit has incomplete power)
            $optical = $this->extractOpticalLineData($line);

            // Stock availability check on sales / outward lines
            $stockInfo = null;
            if ($availabilityService !== null && $productId !== null) {
                try {
                    $avail = $availabilityService->forProduct($productId, $warehouseId > 0 ? $warehouseId : null);
                    $availableQty = (float) ($avail['available'] ?? 0);
                    $requestedQty = $qtyStr !== null ? (float) $qtyStr : 0.0;
                    $stockInfo = [
                        'checked' => true,
                        'warehouse_id' => $warehouseId > 0 ? $warehouseId : null,
                        'on_hand' => CommercialDecimal::format((string) ($avail['on_hand'] ?? '0')),
                        'reserved' => CommercialDecimal::format((string) ($avail['reserved'] ?? '0')),
                        'available' => CommercialDecimal::format((string) $availableQty),
                        'sufficient' => $qtyStr === null ? null : ($availableQty >= $requestedQty),
                    ];
                } catch (Throwable) {
                    $stockInfo = null;
                }
            }

            $lineIssues = [];
            foreach (['product_id', 'qty', $rateField, $unitField, 'sph', 'cyl', 'axis', 'lr'] as $suffix) {
                $k = "items[{$clientLineId}].{$suffix}";
                if (isset($issuesByField[$k])) {
                    $lineIssues[] = $issuesByField[$k];
                }
            }

            $lineEntry = [
                'index' => $index,
                'client_line_id' => $clientLineId,
                'product_id' => $productId,
                'product_query' => $line['product_query'] ?? null,
                'product_name' => $productName,
                'product_code' => $productCode,
                'label' => $productName,
                'hsn_code' => $line['hsn_code'] ?? $productEntity?->hsn_code ?? null,
                'qty' => $qtyStr,
                'quantity' => $qtyStr,
                'uom' => $line['uom'] ?? $unitLabel,
                'unit_id' => $unitId,
                'unit_label' => $unitLabel,
                'rate' => $rateStr,
                'rate_field' => $rateField,
                'rate_source' => $confirmedRate['source'] ?? ($rateStr !== null ? 'user' : null),
                'discount' => $discountStr,
                'tax_rate' => $taxRateStr,
                'tax_amount' => $taxAmountStr,
                'line_total' => $lineTotalStr,
                'total' => $lineTotalStr,
                'note' => $line['note'] ?? null,
                'optical' => $optical['structured'],
                'optical_summary' => $optical['summary'],
                'stock_availability' => $stockInfo,
                'issues' => $lineIssues,
                'provenance' => $lineFieldProvenance[$clientLineId] ?? $line['provenance'] ?? null,
            ];

            if ($meta['is_sales']) {
                $lineEntry['sale_unit_id'] = $unitId;
                $lineEntry['net_unit_price'] = $rateStr;
            } elseif ($meta['is_purchase']) {
                $lineEntry['purchase_unit_id'] = $unitId;
                $lineEntry['net_unit_cost'] = $rateStr;
            } else {
                $lineEntry[$rateField] = $rateStr;
            }

            foreach (['lr', 'sph', 'cyl', 'axis', 'addition', 'base', 'dia', 'optical_spec'] as $optKey) {
                if (array_key_exists($optKey, $optical['flat']) && $optical['flat'][$optKey] !== null && $optical['flat'][$optKey] !== '') {
                    $lineEntry[$optKey] = $optical['flat'][$optKey];
                }
            }

            $lines[] = $lineEntry;
        }

        // Totals calculation: validated proposal totals take strict precedence over preliminary line sums
        $totals = [
            'validated' => false,
            'tax_estimated' => false,
            'subtotal' => $subtotalDec->toScale(2, RoundingMode::HalfUp)->__toString(),
            'tax_total' => '0.00',
            'grand_total' => $subtotalDec->toScale(2, RoundingMode::HalfUp)->__toString(),
            'note' => 'Preliminary sum only; authoritative GST and rounding calculate when Generate preview runs.',
        ];

        if ($proposalDto !== null && !($proposalDto['is_stale'] ?? false)) {
            $previewTotals = $proposalDto['preview']['totals'] ?? $proposalDto['preview']['summary'] ?? null;
            if (is_array($previewTotals)) {
                $sub = $previewTotals['subtotal'] ?? $previewTotals['total_price'] ?? $totals['subtotal'];
                $tax = $previewTotals['tax_total'] ?? $previewTotals['total_tax'] ?? '0.00';
                $grand = $previewTotals['grand_total'] ?? $totals['grand_total'];
                $totals = [
                    'validated' => true,
                    'tax_estimated' => true,
                    'subtotal' => BigDecimal::of((string) $sub)->toScale(2, RoundingMode::HalfUp)->__toString(),
                    'tax_total' => BigDecimal::of((string) $tax)->toScale(2, RoundingMode::HalfUp)->__toString(),
                    'grand_total' => BigDecimal::of((string) $grand)->toScale(2, RoundingMode::HalfUp)->__toString(),
                    'tax_breakdown' => $previewTotals['tax_breakdown'] ?? null,
                    'order_discount' => isset($previewTotals['order_discount']) ? CommercialDecimal::format((string) $previewTotals['order_discount'], 2) : null,
                    'shipping_cost' => isset($previewTotals['shipping_cost']) ? CommercialDecimal::format((string) $previewTotals['shipping_cost'], 2) : null,
                ];
            }
        }

        return [
            'lines' => $lines,
            'totals' => $totals,
            'available_units' => $availableUnits,
        ];
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $slots
     * @param array<string, mixed> $provenance
     * @param ?array<string, mixed> $proposalDto
     * @param ?array<string, mixed> $extractionDto
     * @param ?array<string, mixed> $normalizedInput
     * @return array<string, mixed>
     */
    private function buildDraftState(
        CompanyContext $context,
        string $actionKey,
        array $meta,
        array $slots,
        array $provenance,
        EvaluationResult $evaluation,
        ?array $proposalDto,
        ?array $extractionDto,
        ?array $normalizedInput,
    ): array {
        $partyRole = $meta['party_role'];
        $party = null;
        if ($partyRole !== null) {
            $party = $this->resolvePartySummary($context, $partyRole, $meta['party_label'], $slots, $evaluation, $proposalDto);
        }

        $warehouse = $this->resolveWarehouseSummary($context, $slots, $evaluation, $proposalDto);
        $linesAndTotals = $this->buildNormalizedLinesAndTotals($context, $actionKey, $meta, $slots, $evaluation, $provenance, $proposalDto);

        $header = [
            'date' => $slots['date'] ?? $evaluation->validatedSlots['date'] ?? $proposalDto['preview']['date'] ?? $proposalDto['preview']['order_date'] ?? null,
            'due_date' => $slots['due_date'] ?? $proposalDto['preview']['due_date'] ?? null,
            'delivery_date' => $slots['delivery_date'] ?? $proposalDto['preview']['delivery_date'] ?? null,
            'invoice_number' => $slots['supplier_invoice_no'] ?? $slots['customer_reference_no'] ?? $slots['customer_order_no'] ?? $proposalDto['preview']['supplier_invoice_no'] ?? null,
            'supplier_invoice_no' => $slots['supplier_invoice_no'] ?? null,
            'customer_reference_no' => $slots['customer_reference_no'] ?? null,
            'payment_terms_type' => $slots['payment_terms_type'] ?? null,
            'credit_days' => $slots['credit_days'] ?? null,
            'is_non_gst' => (bool) ($slots['is_non_gst'] ?? false),
            'note' => $slots['note'] ?? null,
        ];

        foreach (OpticalSchemaFragment::SALES_HEADER_FIELDS as $optHeader) {
            if (array_key_exists($optHeader, $slots) && $slots[$optHeader] !== null && $slots[$optHeader] !== '') {
                $header[$optHeader] = $slots[$optHeader];
            }
        }

        $sourceTotals = $this->extractSourceTotals($slots, $extractionDto, $normalizedInput);
        $isOpticalProfile = false;
        try {
            $isOpticalProfile = app(\App\Ai\Knowledge\IndustryContextResolver::class)->isOptical($context);
        } catch (Throwable) {
            $isOpticalProfile = false;
        }

        return [
            'action_key' => $actionKey,
            'transaction_label' => $meta['label'],
            'review_title' => $meta['review_title'],
            'party' => $party,
            'warehouse' => $warehouse,
            'header' => $header,
            'lines' => $linesAndTotals['lines'],
            'available_units' => $linesAndTotals['available_units'],
            'totals' => $linesAndTotals['totals'],
            'source_totals' => $sourceTotals,
            'is_optical_profile' => $isOpticalProfile,
            'provenance' => $provenance,
            'warnings' => $proposalDto['preview']['warnings'] ?? [],
        ];
    }

    /**
     * @param array<string, mixed> $task
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    private function buildClarificationProjection(
        array $task,
        array $meta,
        EvaluationResult $evaluation,
        array $draft,
        bool $canPrepareProposal,
    ): array {
        $firstIssue = $evaluation->firstBlockingIssue();
        $missingField = 'slots';
        $message = $canPrepareProposal
            ? 'All required details are ready. Generate preview to validate taxes and totals before approval.'
            : 'Additional details are required to complete this proposal.';
        $candidates = [];

        if ($firstIssue) {
            $missingField = match (true) {
                $firstIssue->field === 'supplier_id' => 'supplier',
                $firstIssue->field === 'customer_id' => 'customer',
                str_contains($firstIssue->field, 'items') && str_contains($firstIssue->field, 'product_id') => preg_replace('/items\[line-(\d+)\]\.product_id/', 'items.$1.product', $firstIssue->field),
                default => $firstIssue->field,
            };
            $message = $firstIssue->reason;
            $candidates = $firstIssue->candidates;
        }

        $totals = $draft['totals'] ?? ['subtotal' => '0.00', 'tax_total' => '0.00', 'grand_total' => '0.00', 'validated' => false];

        return [
            'status' => $canPrepareProposal ? 'ready' : 'needs_input',
            'task_id' => (string) ($task['id'] ?? ''),
            'task_revision' => (int) ($task['revision'] ?? 1),
            'action_key' => (string) ($task['action_key'] ?? ''),
            'transaction_label' => $meta['label'],
            'review_title' => $meta['review_title'],
            'missing_field' => $missingField,
            'message' => $message,
            'candidates' => $candidates,
            'confirmed_fields' => $evaluation->confirmedFields,
            'line_items' => $draft['lines'],
            'totals' => $totals,
            'required_inputs' => $evaluation->issuesArray(),
            'pending_checks' => $evaluation->pendingChecks,
            'next_action' => $canPrepareProposal ? 'prepare_proposal' : 'submit_all_corrections',
            'can_prepare_proposal' => $canPrepareProposal,
        ];
    }

    /**
     * @param array<string, mixed> $slots
     * @param ?array<string, mixed> $proposalDto
     * @return array<string, mixed>
     */
    private function resolvePartySummary(
        CompanyContext $context,
        string $role,
        string $label,
        array $slots,
        EvaluationResult $evaluation,
        ?array $proposalDto,
    ): array {
        $field = "{$role}_id";
        $queryField = "{$role}_query";
        $partyId = (int) ($evaluation->validatedSlots[$field] ?? $slots[$field] ?? 0);
        $partyName = null;
        $gstin = null;

        if ($partyId > 0) {
            $record = $role === 'customer'
                ? Customer::where('company_id', $context->companyId)->find($partyId)
                : Supplier::where('company_id', $context->companyId)->find($partyId);
            if ($record) {
                $partyName = (string) $record->name;
                $gstin = $role === 'customer' ? ($record->tax_no ?? null) : ($record->vat_number ?? null);
            }
        }

        if ($partyName === null && $proposalDto !== null) {
            $previewParty = $proposalDto['preview'][$role] ?? null;
            if (is_array($previewParty)) {
                $partyName = $previewParty['name'] ?? null;
                $gstin ??= $previewParty['tax_no'] ?? ($previewParty['gst_number'] ?? null);
            }
        }

        $issue = collect($evaluation->issues)->first(fn ($i): bool => $i->field === $field);
        $status = $partyId > 0 ? 'confirmed' : ($issue ? $issue->status : 'missing');

        return [
            'role' => $role,
            'field' => $field,
            'label' => $label,
            'id' => $partyId > 0 ? $partyId : null,
            'name' => $partyName,
            'query' => $slots[$queryField] ?? null,
            'gstin' => $gstin,
            'status' => $status,
        ];
    }

    /**
     * @param array<string, mixed> $slots
     * @param ?array<string, mixed> $proposalDto
     * @return array<string, mixed>
     */
    private function resolveWarehouseSummary(
        CompanyContext $context,
        array $slots,
        EvaluationResult $evaluation,
        ?array $proposalDto,
    ): array {
        $warehouseId = (int) ($evaluation->validatedSlots['warehouse_id'] ?? $slots['warehouse_id'] ?? 0);
        $warehouseName = null;

        if ($warehouseId > 0) {
            $wh = Warehouse::where('company_id', $context->companyId)->find($warehouseId);
            $warehouseName = $wh?->name;
        }
        if ($warehouseName === null && $proposalDto !== null) {
            $warehouseName = $proposalDto['preview']['warehouse']['name'] ?? null;
        }

        $confirmedWh = collect($evaluation->confirmedFields)->firstWhere('field', 'warehouse_id');
        if ($warehouseName === null && is_array($confirmedWh)) {
            $warehouseName = $confirmedWh['display'] ?? null;
        }

        $issue = collect($evaluation->issues)->first(fn ($i): bool => $i->field === 'warehouse_id');
        $status = $warehouseId > 0 ? 'confirmed' : ($issue ? $issue->status : 'missing');

        return [
            'field' => 'warehouse_id',
            'id' => $warehouseId > 0 ? $warehouseId : null,
            'name' => $warehouseName,
            'query' => $slots['warehouse_query'] ?? null,
            'status' => $status,
            'source' => $confirmedWh['source'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $line
     * @return array{structured: array<string, mixed>, flat: array<string, mixed>, summary: ?string}
     */
    private function extractOpticalLineData(array $line): array
    {
        $rawSpec = is_array($line['optical_spec'] ?? null) ? $line['optical_spec'] : [];
        $flat = [];

        foreach (['lr', 'sph', 'cyl', 'axis', 'addition', 'base', 'dia'] as $key) {
            $specKey = $key === 'base' ? 'base_curve' : $key;
            $val = $line[$key] ?? ($rawSpec[$specKey] ?? ($rawSpec[$key] ?? null));
            if ($val !== null && $val !== '') {
                $flat[$key] = (string) $val;
            }
        }

        try {
            $normalized = OpticalSchemaFragment::normalizeLineOpticalFields($flat + ($rawSpec !== [] ? ['optical_spec' => $rawSpec] : []));
            $flat = array_merge($flat, array_intersect_key($normalized, array_flip(['lr', 'sph', 'cyl', 'axis', 'addition', 'base', 'dia', 'optical_spec'])));
        } catch (Throwable) {
            // Preserve raw mid-edit strings without aborting presentation; validation flags invalid values separately.
        }

        $structured = [
            'lr' => $flat['lr'] ?? null,
            'sph' => $flat['sph'] ?? null,
            'cyl' => $flat['cyl'] ?? null,
            'axis' => $flat['axis'] ?? null,
            'addition' => $flat['addition'] ?? null,
            'base' => $flat['base'] ?? ($rawSpec['base_curve'] ?? null),
            'dia' => $flat['dia'] ?? null,
            'lens_family' => $rawSpec['lens_family'] ?? null,
            'lens_material' => $rawSpec['lens_material'] ?? null,
            'refractive_index' => $rawSpec['refractive_index'] ?? null,
            'coating' => $rawSpec['coating'] ?? null,
            'lens_form' => $rawSpec['lens_form'] ?? null,
            'spec_signature' => $flat['optical_spec']['spec_signature'] ?? ($rawSpec['spec_signature'] ?? null),
        ];

        $parts = [];
        if (!empty($structured['lr'])) {
            $parts[] = $structured['lr'];
        }
        if ($structured['sph'] !== null) {
            $parts[] = 'SPH ' . $structured['sph'];
        }
        if ($structured['cyl'] !== null) {
            $parts[] = 'CYL ' . $structured['cyl'];
        }
        if ($structured['axis'] !== null) {
            $parts[] = 'AXIS ' . $structured['axis'];
        }
        if ($structured['addition'] !== null) {
            $parts[] = 'ADD ' . $structured['addition'];
        }
        if ($structured['base'] !== null) {
            $parts[] = 'BASE ' . $structured['base'];
        }
        if ($structured['dia'] !== null) {
            $parts[] = 'DIA ' . $structured['dia'];
        }

        return [
            'structured' => $structured,
            'flat' => $flat,
            'summary' => $parts !== [] ? implode(' | ', $parts) : null,
        ];
    }

    /**
     * @param array<string, mixed> $slots
     * @param ?array<string, mixed> $extractionDto
     * @param ?array<string, mixed> $normalizedInput
     * @return ?array<string, mixed>
     */
    private function extractSourceTotals(array $slots, ?array $extractionDto, ?array $normalizedInput): ?array
    {
        $expected = is_array($slots['expected_totals'] ?? null) ? $slots['expected_totals'] : null;
        $extracted = is_array($extractionDto['extracted'] ?? null) ? $extractionDto['extracted'] : null;
        $normMeta = is_array($normalizedInput['extracted_totals'] ?? null) ? $normalizedInput['extracted_totals'] : null;

        $sub = $expected['subtotal'] ?? $normMeta['subtotal'] ?? $extracted['subtotal'] ?? null;
        $tax = $expected['tax_total'] ?? $normMeta['tax_amount'] ?? $extracted['tax_amount'] ?? null;
        $grand = $expected['grand_total'] ?? $normMeta['total_amount'] ?? $extracted['total_amount'] ?? null;

        if ($sub === null && $tax === null && $grand === null) {
            return null;
        }

        return [
            'subtotal' => $sub !== null && is_numeric($sub) ? CommercialDecimal::format((string) $sub, 2) : null,
            'tax_total' => $tax !== null && is_numeric($tax) ? CommercialDecimal::format((string) $tax, 2) : null,
            'grand_total' => $grand !== null && is_numeric($grand) ? CommercialDecimal::format((string) $grand, 2) : null,
        ];
    }

    /**
     * @return ?array<string, mixed>
     */
    private function loadExecutionReceipt(AiPrincipal $principal, string $proposalId, int $version): ?array
    {
        if (!Schema::hasTable('ai_action_executions')) {
            return null;
        }

        $row = DB::table('ai_action_executions')
            ->where('company_id', $principal->companyId)
            ->where('proposal_id', $proposalId)
            ->where('version', $version)
            ->where('status', 'completed')
            ->orderByDesc('executed_at')
            ->first();

        if (!$row) {
            return null;
        }

        $receipt = $this->decodeJsonArray($row->result_json ?? null);
        $resourceType = (string) ($receipt['resource_type'] ?? $row->erp_resource_type ?? '');
        $resourceId = $receipt['resource_id'] ?? $row->erp_resource_id ?? null;
        $details = is_array($receipt['details'] ?? null) ? $receipt['details'] : [];

        $pdfType = match ($resourceType) {
            'purchase', 'purchase_order', 'purchase_bill', 'grn' => 'purchase',
            'sale', 'sales_order', 'sales_invoice', 'delivery_challan' => 'sale',
            'quotation' => 'quotation',
            default => null,
        };

        $pdfUrl = null;
        if ($pdfType !== null && $resourceId) {
            $pdfUrl = Route::has('ai.documents.pdf')
                ? route('ai.documents.pdf', ['type' => $pdfType, 'id' => $resourceId], false)
                : "/ai/documents/{$pdfType}/{$resourceId}/pdf";
        }

        return [
            'execution_id' => (string) $row->id,
            'status' => (string) $row->status,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'reference_no' => $details['reference_no'] ?? null,
            'pdf_url' => $pdfUrl,
            'details' => $details,
        ];
    }

    /**
     * @param array<string, mixed> $provenance
     * @return array{media: ?array<string, mixed>, extraction: ?array<string, mixed>}
     */
    private function loadMediaContext(AiPrincipal $principal, string $taskId, array $provenance): array
    {
        if (!Schema::hasTable('ai_media_assets')) {
            return ['media' => null, 'extraction' => null];
        }

        $mediaId = $provenance['media_id'] ?? null;
        $query = DB::table('ai_media_assets')->where('company_id', $principal->companyId)->where('actor_id', $principal->actorId);
        $assetRow = $mediaId
            ? $query->where('id', $mediaId)->first()
            : $query->where('workflow_task_id', $taskId)->orderByDesc('created_at')->first();

        if (!$assetRow || ($assetRow->state ?? '') === 'purged') {
            return ['media' => null, 'extraction' => null];
        }

        $derivs = $this->decodeJsonArray($assetRow->derivatives_json ?? null);
        $pages = [];
        foreach ($derivs as $idx => $deriv) {
            if (!is_array($deriv)) {
                continue;
            }
            $pageNum = (int) ($deriv['page'] ?? ($idx + 1));
            $pages[] = [
                'page' => $pageNum,
                'mime' => $deriv['mime'] ?? $assetRow->canonical_mime,
                'preview_url' => Route::has('ai.media.preview') ? route('ai.media.preview', ['id' => $assetRow->id, 'page' => $pageNum], false) : "/ai/media/{$assetRow->id}/preview?page={$pageNum}",
            ];
        }

        $media = [
            'id' => (string) $assetRow->id,
            'source_kind' => (string) $assetRow->source_kind,
            'file_name' => (string) $assetRow->original_file_name_sanitized,
            'page_count' => $assetRow->page_count,
            'workflow_task_id' => $assetRow->workflow_task_id,
            'preview_url' => Route::has('ai.media.preview') ? route('ai.media.preview', ['id' => $assetRow->id], false) : "/ai/media/{$assetRow->id}/preview",
            'pages' => $pages,
        ];

        $extraction = null;
        if (Schema::hasTable('ai_media_extractions')) {
            $extId = $provenance['extraction_id'] ?? null;
            $extQuery = DB::table('ai_media_extractions')->where('company_id', $principal->companyId)->where('media_id', $assetRow->id);
            $extRow = $extId
                ? $extQuery->where('id', $extId)->first()
                : $extQuery->orderByDesc('revision')->first();

            if ($extRow) {
                $extraction = [
                    'id' => (string) $extRow->id,
                    'media_id' => (string) $extRow->media_id,
                    'revision' => (int) $extRow->revision,
                    'confirmation_status' => (string) $extRow->confirmation_status,
                    'extracted' => $this->decodeJsonArray($extRow->extracted_json ?? null),
                    'source_evidence' => $this->decodeJsonArray($extRow->source_evidence_json ?? null),
                ];
            }
        }

        return ['media' => $media, 'extraction' => $extraction];
    }

    /**
     * @param array<string, mixed> $dependentMasters
     * @return ?array<string, mixed>
     */
    private function resolvePendingMasterSummary(AiPrincipal $principal, array $dependentMasters): ?array
    {
        $pending = array_filter(
            $dependentMasters,
            static fn ($master): bool => is_array($master)
                && in_array($master['status'] ?? '', ['conversation_collecting', 'proposal_prepared'], true)
        );
        if (count($pending) !== 1) {
            return null;
        }

        $field = (string) array_key_first($pending);
        $summary = ['field' => $field] + $pending[$field];
        if (!empty($summary['proposal_id'])) {
            try {
                $masterProposal = $this->proposalService->getOwned($principal, (string) $summary['proposal_id']);
                $summary['proposal'] = array_intersect_key($masterProposal, array_flip(['id', 'version', 'status', 'action_key']));
                $summary['proposal']['preview'] = $this->decodeJsonArray($masterProposal['preview_json'] ?? null);
            } catch (Throwable) {
                // Keep sanitized summary if proposal is no longer available
            }
        }

        return $summary;
    }

    /**
     * @param ?array<string, mixed> $proposalDto
     * @param ?array<string, mixed> $receiptDto
     */
    private function resolveCanonicalStatus(
        string $rawTaskStatus,
        bool $isExpired,
        EvaluationResult $evaluation,
        ?array $proposalDto,
        ?array $receiptDto,
    ): string {
        if ($rawTaskStatus === 'cancelled') {
            return 'cancelled';
        }
        if ($isExpired) {
            return 'expired';
        }
        if ($receiptDto !== null || ($proposalDto['status'] ?? '') === 'completed' || $rawTaskStatus === 'completed') {
            return 'completed';
        }
        if (!$evaluation->isReady()) {
            return 'needs_input';
        }
        if ($proposalDto !== null && !($proposalDto['is_stale'] ?? false)
            && in_array($proposalDto['status'], ['pending', 'approved', 'executing'], true)) {
            return 'proposal_created';
        }
        if ($rawTaskStatus === 'awaiting_master') {
            return 'master_needs_input';
        }

        return 'ready';
    }

    /**
     * @param ?array<string, mixed> $proposalDto
     * @param ?array<string, mixed> $receiptDto
     * @return list<string>
     */
    private function computeAllowedOperations(
        string $canonicalStatus,
        EvaluationResult $evaluation,
        bool $canPrepareProposal,
        ?array $proposalDto,
        ?array $receiptDto,
    ): array {
        if (in_array($canonicalStatus, ['cancelled', 'expired'], true)) {
            return [];
        }
        if ($canonicalStatus === 'completed') {
            return $receiptDto !== null ? ['view_pdf'] : [];
        }

        $ops = ['save_inputs', 'cancel'];
        if (!$evaluation->isReady()) {
            $ops[] = 'resolve_master';
        }
        if ($canPrepareProposal) {
            $ops[] = 'prepare_proposal';
        }
        if ($proposalDto !== null && ($proposalDto['status'] ?? '') === 'pending' && !($proposalDto['is_stale'] ?? false)) {
            $ops[] = 'approve_proposal';
            $ops[] = 'reject_proposal';
            $ops[] = 'preview_draft_pdf';
        }

        return $ops;
    }

    /**
     * @param ?array<string, mixed> $proposalDto
     * @param ?array<string, mixed> $activeMaster
     */
    private function computeNextAction(
        string $canonicalStatus,
        EvaluationResult $evaluation,
        bool $canPrepareProposal,
        ?array $proposalDto,
        ?array $activeMaster,
    ): string {
        return match ($canonicalStatus) {
            'completed' => 'completed',
            'cancelled' => 'cancelled',
            'expired' => 'expired',
            'proposal_created' => 'review_and_approve',
            default => $activeMaster !== null
                ? 'resolve_master'
                : ($canPrepareProposal ? 'prepare_proposal' : 'resolve_blockers'),
        };
    }

    /**
     * @param array<string, mixed> $task
     * @param array<string, mixed> $slots
     * @param array<string, mixed> $dependentMasters
     * @param array<string, mixed> $provenance
     * @return array<string, mixed>
     */
    private function formatTask(
        array $task,
        array $slots,
        EvaluationResult $evaluation,
        array $dependentMasters,
        array $provenance,
    ): array {
        return [
            'id' => $task['id'],
            'action_key' => $task['action_key'],
            'status' => $task['status'],
            'revision' => (int) $task['revision'],
            'mode' => $task['mode'],
            'company_id' => (int) $task['company_id'],
            'branch_id' => (int) $task['branch_id'],
            'financial_year_id' => (int) $task['financial_year_id'],
            'slots' => $slots,
            'issues' => $evaluation->issuesArray(),
            'dependent_masters' => $dependentMasters,
            'provenance' => $provenance,
            'linked_proposal_id' => $task['linked_proposal_id'] ?? null,
            'expires_at' => $task['expires_at'] ?? null,
            'created_at' => $task['created_at'] ?? null,
            'updated_at' => $task['updated_at'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        try {
            $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            return [];
        }
    }

    private function humanizeActionKey(string $actionKey): string
    {
        $clean = preg_replace('/\.v\d+$/', '', $actionKey) ?? $actionKey;
        $clean = str_replace(['.create', '.', '_'], [' ', ' ', ' '], $clean);

        return ucwords(trim($clean)) ?: 'ERP Action';
    }
}
