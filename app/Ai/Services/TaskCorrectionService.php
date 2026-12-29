<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\Adapters\CommercialDecimal;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\EvaluationResult;
use App\Ai\DTOs\WorkflowTaskContext;
use App\Ai\Registries\ActionRequirementsRegistry;
use App\Ai\Schemas\OpticalSchemaFragment;
use App\Ai\Security\BootstrapSetupPrincipal;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class TaskCorrectionService
{
    public function __construct(
        private readonly WorkflowTaskStateService $taskState,
        private readonly ActionRequirementsRegistry $requirementsRegistry,
        private readonly BatchRecordResolutionService $batchResolver,
        private readonly InputCompletenessEvaluator $evaluator,
        private readonly ClarificationResponseBuilder $clarificationBuilder,
    ) {
    }

    /**
     * Apply consolidated user corrections with optimistic concurrency check,
     * optional client_request_id idempotency, duplicate/conflict batch rejection,
     * and lossless preservation of optical specs and unrelated lines.
     *
     * @param list<array{field?: string, value?: mixed, operation?: string, line_id?: string, confirmation?: string, clear_rate?: bool}> $corrections
     * @return array{task: array, evaluation: EvaluationResult, clarification: ?array, replayed?: bool}
     */
    public function applyCorrections(
        AiPrincipal|BootstrapSetupPrincipal $principal,
        string $taskId,
        int $expectedRevision,
        array $corrections,
        ?string $clientRequestId = null,
    ): array {
        $cleanRequestId = is_string($clientRequestId) && trim($clientRequestId) !== ''
            ? substr(trim($clientRequestId), 0, 120)
            : null;
        $requestHash = hash('sha256', json_encode([
            'expected_revision' => $expectedRevision,
            'corrections' => $corrections,
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($principal, $taskId, $expectedRevision, $corrections, $cleanRequestId, $requestHash): array {
            DB::table('ai_workflow_tasks')
                ->where('id', $taskId)
                ->where('company_id', $principal->companyId)
                ->where('actor_id', $principal->actorId)
                ->lockForUpdate()
                ->first();

            $task = $this->taskState->getTask($principal, $taskId);

            if ($cleanRequestId !== null) {
                $prior = DB::table('ai_workflow_task_events')
                    ->where('task_id', $taskId)
                    ->where('actor_id', $principal->actorId)
                    ->where('event_type', 'patched')
                    ->where('metadata_json->client_request_id', $cleanRequestId)
                    ->orderByDesc('created_at')
                    ->first();

                if ($prior !== null) {
                    $meta = json_decode((string) ($prior->metadata_json ?? '{}'), true) ?? [];
                    if (!hash_equals((string) ($meta['request_hash'] ?? ''), $requestHash)) {
                        throw new ConflictHttpException('Idempotency key was already used for different field corrections.');
                    }

                    $slots = json_decode((string) $task['slots_json'], true, flags: JSON_THROW_ON_ERROR);
                    $taskContext = new WorkflowTaskContext(
                        principal: $principal,
                        context: $principal instanceof AiPrincipal
                            ? new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId)
                            : null,
                        mode: (string) $task['mode'],
                        taskId: $taskId,
                        threadId: $task['thread_id'] ? (string) $task['thread_id'] : null,
                    );
                    $provider = $this->requirementsRegistry->get((string) $task['action_key']);
                    $batchResult = $this->batchResolver->resolveAll($taskContext, $slots);
                    $evaluation = $this->evaluator->evaluate($provider, $taskContext, $slots, $batchResult);

                    return [
                        'task' => $task,
                        'evaluation' => $evaluation,
                        'clarification' => !$evaluation->isReady() ? $this->clarificationBuilder->build($task, $evaluation) : null,
                        'replayed' => true,
                    ];
                }
            }

            if (!in_array($task['status'], ['collecting', 'ready', 'proposal_created', 'awaiting_master'], true)
                || $task['expires_at'] <= now('UTC')->toDateTimeString()) {
                throw ValidationException::withMessages(['task' => 'This draft is no longer editable.']);
            }
            if ((int) $task['revision'] !== $expectedRevision) {
                throw new ConflictHttpException("Task revision conflict. Expected revision {$expectedRevision}, but current revision is {$task['revision']}. Reload latest task state.");
            }

            $actionKey = (string) $task['action_key'];
            $definition = app(\App\Ai\Registries\ActionCapabilityRegistry::class)->get($actionKey);
            if ($principal instanceof AiPrincipal) {
                app(ActionSecurity::class)->definition($actionKey, $principal);
            }
            $rules = app($definition->inputSchemaClass)->rules();
            $provider = $this->requirementsRegistry->get($actionKey);

            $isSalesAction = $this->isSalesAction($actionKey);
            $isPurchaseAction = $this->isPurchaseAction($actionKey);

            $slots = json_decode((string) $task['slots_json'], true, flags: JSON_THROW_ON_ERROR);
            foreach ($slots['items'] ?? [] as $index => $line) {
                $slots['items'][$index]['client_line_id'] ??= "line-{$index}";
            }

            $this->assertNoDuplicateOrConflictingPaths($corrections);

            foreach ($corrections as $correction) {
                $operation = isset($correction['operation']) ? (string) $correction['operation'] : 'set';
                $field = (string) ($correction['field'] ?? '');
                $value = $correction['value'] ?? null;

                if ($operation === 'add_line') {
                    if (!is_array($value)) {
                        throw ValidationException::withMessages(['items' => 'New line payload must be a structured object.']);
                    }
                    $this->applyAddLineOperation($slots, $value, $isSalesAction, $isPurchaseAction);
                    continue;
                }

                if ($operation === 'remove_line') {
                    $lineId = (string) ($correction['line_id'] ?? $correction['client_line_id'] ?? '');
                    if ($lineId === '' && preg_match('/^items\[([^\]]+)\]/D', $field, $m)) {
                        $lineId = $m[1];
                    }
                    if ($lineId === '') {
                        throw ValidationException::withMessages(['items' => 'Line removal requires a valid client_line_id.']);
                    }
                    $this->applyRemoveLineOperation($slots, $lineId);
                    continue;
                }

                if ($operation === 'replace_product') {
                    $lineId = (string) ($correction['line_id'] ?? $correction['client_line_id'] ?? '');
                    if ($lineId === '' && preg_match('/^items\[([^\]]+)\]\.(?:product_id|product_query)$/D', $field, $m)) {
                        $lineId = $m[1];
                    }
                    if ($lineId === '') {
                        throw ValidationException::withMessages(['items' => 'Product replacement requires a target client_line_id.']);
                    }
                    $this->applyReplaceProductOperation(
                        $slots,
                        $lineId,
                        $value,
                        clearRate: (bool) ($correction['clear_rate'] ?? false),
                    );
                    continue;
                }

                if ($field === '') {
                    continue;
                }

                $schemaField = preg_replace('/^items(?:\[[^\]]+\]|\.[^.]+)\./', 'items.*.', $field);
                $internalField = (in_array($field, ['supplier_query', 'warehouse_query', 'customer_query'], true)
                        && isset($rules[str_replace('_query', '_id', $field)]))
                    || preg_match('/^items\[[a-zA-Z0-9_-]+\]\.(?:_destroy|product_query|uom)$/D', $field);
                if (!isset($rules[$schemaField]) && !$internalField) {
                    if (preg_match('/^items(?:\[[^\]]+\]|\.[^.]+)\.net_unit_cost$/', $field) && $isSalesAction) {
                        throw ValidationException::withMessages(['rate' => 'Selling transactions require Selling Price (net_unit_price), not Purchase Rate. No amount was changed.']);
                    }
                    if (preg_match('/^items(?:\[[^\]]+\]|\.[^.]+)\.net_unit_price$/', $field) && $isPurchaseAction) {
                        throw ValidationException::withMessages(['rate' => 'Purchase transactions require Purchase Rate (net_unit_cost), not Selling Price. No amount was changed.']);
                    }
                    throw ValidationException::withMessages(['corrections' => 'Unsupported field correction.']);
                }

                if (isset($rules[$field]) && !str_contains($field, '.')) {
                    $fieldRules = is_array($rules[$field]) ? implode('|', $rules[$field]) : $rules[$field];
                    if (str_contains($fieldRules, 'array') && is_string($value)) {
                        try {
                            $value = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
                        } catch (\JsonException) {
                            throw ValidationException::withMessages([$field => 'Enter a valid JSON array.']);
                        }
                    }
                    if (!in_array($field, ['supplier_id', 'customer_id', 'warehouse_id', 'items'], true)) {
                        $slots[$field] = $value;
                        continue;
                    }
                }
                $this->applyFieldCorrection($slots, $field, $value, $isSalesAction, $isPurchaseAction, (bool) ($correction['clear_rate'] ?? false));
            }

            // Contextual re-evaluation
            $taskContext = new WorkflowTaskContext(
                principal: $principal,
                context: $principal instanceof AiPrincipal
                    ? new CompanyContext($principal->companyId, $principal->branchId, $principal->financialYearId)
                    : null,
                mode: (string) $task['mode'],
                taskId: $taskId,
                threadId: $task['thread_id'] ? (string) $task['thread_id'] : null,
            );

            $batchResult = $this->batchResolver->resolveAll($taskContext, $slots);
            $evaluation = $this->evaluator->evaluate($provider, $taskContext, $slots, $batchResult);

            if ($principal instanceof AiPrincipal) {
                \App\Ai\Planning\PurchaseBillIntake::assertAvailable($principal->companyId, $task);
            }
            $plan = [];
            if ($principal instanceof AiPrincipal && \App\Ai\Planning\PurchaseBillIntake::enabled($principal->companyId, $actionKey)) {
                [$plan['composition'], $evaluation] = app(\App\Ai\Planning\PurchaseBillIntake::class)
                    ->review($principal, $evaluation, $expectedRevision + 1);
            }
            $newStatus = $evaluation->isReady() ? 'ready' : 'collecting';

            $eventMeta = $cleanRequestId !== null ? [
                'client_request_id' => $cleanRequestId,
                'request_hash' => $requestHash,
            ] : [];

            $updatedTask = $this->taskState->updateTaskState(
                principal: $principal,
                taskId: $taskId,
                expectedRevision: $expectedRevision,
                slots: $slots,
                resolution: $plan + [
                    'resolved_ids' => $batchResult->resolvedIds,
                ],
                issues: $evaluation->issuesArray(),
                status: $newStatus,
                patch: $corrections,
                supersedeLinkedProposal: true,
                eventMetadata: $eventMeta,
            );

            $clarification = null;
            if (!$evaluation->isReady()) {
                $clarification = $this->clarificationBuilder->build($updatedTask, $evaluation);
            }

            return [
                'task' => $updatedTask,
                'evaluation' => $evaluation,
                'clarification' => $clarification,
                'replayed' => false,
            ];
        }, 3);
    }

    public function prepareProposal(AiPrincipal $principal, array $task, EvaluationResult $evaluation): array
    {
        $current = $this->taskState->getTask($principal, $task['id']);
        \App\Ai\Planning\PurchaseBillIntake::assertAvailable($principal->companyId, $current);
        if ((int) $current['revision'] !== (int) $task['revision']) {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Draft changed before proposal preparation.');
        }
        if (!in_array($current['status'], ['collecting', 'ready', 'proposal_created'], true) || $current['expires_at'] <= now('UTC')->toDateTimeString()) {
            throw ValidationException::withMessages(['task' => 'This draft is no longer editable.']);
        }
        if (!$evaluation->isReady()) {
            throw ValidationException::withMessages(['task' => 'ERP validation is incomplete.']);
        }
        $service = app(ActionProposalService::class);
        if (\App\Ai\Planning\PurchaseBillIntake::enabled($principal->companyId, $current['action_key'])) {
            $proposal = app(\App\Ai\Planning\PurchaseBillIntake::class)->stage($principal, $current, $evaluation);
        } elseif ($task['linked_proposal_id']) {
            $old = $service->getOwned($principal, $task['linked_proposal_id']);
            $proposal = $service->applyChangeRequest($principal, $old['id'], $evaluation->validatedSlots, (int) $old['version'], reuseUnchanged: true, allowSuperseded: true);
        } else {
            $handoff = $task['action_key'] === PurchasePreparationHandoffService::ACTION_KEY
                && (json_decode($current['provenance_json'] ?? '{}', true)['skill']['id'] ?? null) === 'po-prepare';
            $proposal = $handoff
                ? app(PurchasePreparationHandoffService::class)->prepareWorkflowProposal($principal, $current, $evaluation->validatedSlots)
                : $service->create($principal, $task['action_key'], $evaluation->validatedSlots, $task['thread_id']);
            $this->taskState->linkProposal($task['id'], $proposal['id']);
        }
        return ['status' => 'proposal_created', 'task_id' => $task['id'], 'task_revision' => (int) $task['revision'],
            'action_key' => $task['action_key'], 'proposal_id' => $proposal['id'], 'version' => (int) $proposal['version'],
            'preview' => json_decode($proposal['preview_json'], true, flags: JSON_THROW_ON_ERROR),
            'message' => 'ERP validation passed. Review the proposal before approving this document.',
            'can_prepare_proposal' => true];
    }

    private function applyFieldCorrection(
        array &$slots,
        string $field,
        mixed $value,
        bool $isSalesAction = false,
        bool $isPurchaseAction = false,
        bool $clearRate = false,
    ): void {
        if (in_array($field, ['supplier_query', 'warehouse_query', 'customer_query'], true)) {
            $slots[$field] = trim((string) $value);
            unset($slots[str_replace('_query', '_id', $field)]);
            return;
        }
        // 1. Direct scalar / entity fields
        if ($field === 'supplier_id') {
            if (is_numeric($value) && (int) $value > 0) {
                $slots['supplier_id'] = (int) $value;
                unset($slots['supplier_query']);
            } else {
                $slots['supplier_query'] = trim((string) $value);
                unset($slots['supplier_id']);
            }
            return;
        }

        if ($field === 'warehouse_id') {
            if (is_numeric($value) && (int) $value > 0) {
                $slots['warehouse_id'] = (int) $value;
                unset($slots['warehouse_query']);
            } else {
                $slots['warehouse_query'] = trim((string) $value);
                unset($slots['warehouse_id']);
            }
            return;
        }

        if ($field === 'customer_id') {
            if (is_numeric($value) && (int) $value > 0) {
                $slots['customer_id'] = (int) $value;
                unset($slots['customer_query']);
            } else {
                $slots['customer_query'] = trim((string) $value);
                unset($slots['customer_id']);
            }
            return;
        }

        if ($field === 'items') {
            if (is_array($value)) {
                $existingById = [];
                foreach ((array) ($slots['items'] ?? []) as $idx => $existingLine) {
                    if (is_array($existingLine)) {
                        $existingId = (string) ($existingLine['client_line_id'] ?? "line-{$idx}");
                        $existingById[$existingId] = $existingLine;
                    }
                }
                $cleanItems = [];
                foreach ($value as $idx => $line) {
                    if (!is_array($line)) {
                        continue;
                    }
                    $lineId = (string) ($line['client_line_id'] ?? "line-{$idx}");
                    $prior = $existingById[$lineId] ?? [];
                    $cleanItems[] = $this->sanitizeLinePayload($lineId, $line, $prior, $isSalesAction, $isPurchaseAction);
                }
                $slots['items'] = $cleanItems;
            } elseif (is_string($value) && trim($value) !== '') {
                $slots['items'] = [
                    [
                        'client_line_id' => 'line-0',
                        'product_query' => trim($value),
                    ]
                ];
            }
            return;
        }

        if (
            in_array($field, [
                'date',
                'note',
                'order_discount',
                'shipping_cost',
                'biller_id',
                'valid_until',
                'sales_order_id',
                'delivery_challan_id',
                'purpose',
                'due_date',
                'open_item_id',
                'amount',
                'settlement_account_id',
                'delivery_date',
                'customer_reference_no',
                'supplier_invoice_no',
                'payment_terms_type',
                'credit_days',
                'is_non_gst',
                'bill_type',
                'customer_order_no',
                'fitting_charge',
                'tinting_cost',
                'end_user_name',
                'end_user_phone',
                'end_user_email',
                'end_user_address',
            ], true)
        ) {
            $slots[$field] = $value;
            return;
        }

        // 2. Line item fields (e.g. items[line-0].product_id, items.0.net_unit_cost, items[0].optical_spec.sph)
        if (preg_match('/^items(?:\[([^\]]+)\]|\.([0-9a-zA-Z\-_]+))\.([a-z_]+(?:\.[a-z_]+)?)$/D', $field, $matches)) {
            $clientLineId = !empty($matches[1]) ? $matches[1] : $matches[2];
            $property = $matches[3];

            if (!isset($slots['items']) || !is_array($slots['items'])) {
                $slots['items'] = [];
            }

            $lineIndex = null;
            foreach ($slots['items'] as $idx => $item) {
                if (($item['client_line_id'] ?? null) === $clientLineId || (string) $idx === $clientLineId) {
                    $lineIndex = $idx;
                    break;
                }
            }

            if ($lineIndex === null) {
                if ($property === '_destroy') {
                    throw ValidationException::withMessages(['items' => 'The selected line no longer exists. Reload the task.']);
                }
                $lineIndex = count($slots['items']);
                $slots['items'][$lineIndex] = [
                    'client_line_id' => $clientLineId,
                ];
            }

            if ($property === '_destroy') {
                if ($value !== true) {
                    throw ValidationException::withMessages(['items' => 'Line deletion requires an explicit true value.']);
                }
                unset($slots['items'][$lineIndex]);
                $slots['items'] = array_values($slots['items']);
            } elseif (in_array($property, ['product_id', 'product_query'], true)) {
                if ($property === 'product_id' && is_numeric($value) && (int) $value > 0) {
                    $slots['items'][$lineIndex]['product_id'] = (int) $value;
                    unset($slots['items'][$lineIndex]['product_query']);
                } else {
                    $slots['items'][$lineIndex]['product_query'] = trim((string) $value);
                    unset($slots['items'][$lineIndex]['product_id']);
                }
                $toClear = ['uom', 'purchase_unit_id', 'sale_unit_id', 'tax_rate', 'hsn_code'];
                if ($clearRate) {
                    $toClear[] = 'net_unit_cost';
                    $toClear[] = 'net_unit_price';
                }
                foreach ($toClear as $dependent) {
                    unset($slots['items'][$lineIndex][$dependent]);
                }
            } elseif (in_array($property, ['purchase_unit_id', 'sale_unit_id'], true)) {
                $slots['items'][$lineIndex][$property] = $value !== null && $value !== '' ? (int) $value : null;
                unset($slots['items'][$lineIndex]['uom']);
            } elseif ($property === 'uom') {
                $slots['items'][$lineIndex]['uom'] = $value;
                unset($slots['items'][$lineIndex]['purchase_unit_id'], $slots['items'][$lineIndex]['sale_unit_id']);
            } elseif ($property === 'qty') {
                if ($value === null || $value === '' || !is_numeric($value) || !is_finite((float) $value) || (float) $value <= 0) {
                    throw ValidationException::withMessages(['qty' => 'Enter a positive numeric quantity. No quantity was changed.']);
                }
                $slots['items'][$lineIndex]['qty'] = CommercialDecimal::format((float) $value);
            } elseif ($property === 'net_unit_cost' || $property === 'net_unit_price') {
                if ($isSalesAction && $property === 'net_unit_cost') {
                    throw ValidationException::withMessages(['rate' => 'Selling transactions require Selling Price (net_unit_price). No amount was changed.']);
                }
                if ($isPurchaseAction && $property === 'net_unit_price') {
                    throw ValidationException::withMessages(['rate' => 'Purchase transactions require Purchase Rate (net_unit_cost). No amount was changed.']);
                }
                if ($value === null || $value === '' || !is_numeric($value) || !is_finite((float) $value) || (float) $value < 0) {
                    $rateLabel = $isSalesAction ? 'Selling Price' : ($isPurchaseAction ? 'Purchase Rate' : 'Purchase Order Rate');
                    throw ValidationException::withMessages([
                        'rate' => "Enter a valid, nonnegative {$rateLabel}. No amount was changed.",
                    ]);
                }
                $val = CommercialDecimal::format((float) $value);
                if ($isSalesAction) {
                    $slots['items'][$lineIndex]['net_unit_price'] = $val;
                    unset($slots['items'][$lineIndex]['net_unit_cost']);
                } elseif ($isPurchaseAction) {
                    $slots['items'][$lineIndex]['net_unit_cost'] = $val;
                    unset($slots['items'][$lineIndex]['net_unit_price']);
                } else {
                    $slots['items'][$lineIndex][$property] = $val;
                }
            } elseif (str_contains($property, '.')) {
                [$parentProp, $subProp] = explode('.', $property, 2);
                if (!is_array($slots['items'][$lineIndex][$parentProp] ?? null)) {
                    $slots['items'][$lineIndex][$parentProp] = [];
                }
                $slots['items'][$lineIndex][$parentProp][$subProp] = $value;
                if ($parentProp === 'optical_spec') {
                    $flatKey = $subProp === 'base_curve' ? 'base' : $subProp;
                    if (in_array($flatKey, ['sph', 'cyl', 'axis', 'addition', 'base', 'lr', 'dia'], true)) {
                        $slots['items'][$lineIndex][$flatKey] = $value;
                    }
                }
            } else {
                $slots['items'][$lineIndex][$property] = $value;
                if (in_array($property, ['sph', 'cyl', 'axis', 'addition', 'base', 'lr', 'dia'], true)) {
                    if (!is_array($slots['items'][$lineIndex]['optical_spec'] ?? null)) {
                        $slots['items'][$lineIndex]['optical_spec'] = [];
                    }
                    $specKey = $property === 'base' ? 'base_curve' : $property;
                    $slots['items'][$lineIndex]['optical_spec'][$specKey] = $value;
                }
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $corrections
     */
    private function assertNoDuplicateOrConflictingPaths(array $corrections): void
    {
        $seen = [];
        $removed = [];
        $lineTouched = [];

        foreach ($corrections as $correction) {
            if (!is_array($correction)) {
                continue;
            }
            $op = (string) ($correction['operation'] ?? 'set');
            $field = (string) ($correction['field'] ?? '');

            if ($op === 'remove_line' || str_ends_with($field, '._destroy')) {
                $lineId = (string) ($correction['line_id'] ?? $correction['client_line_id'] ?? '');
                if ($lineId === '' && preg_match('/^items\[([^\]]+)\]/D', $field, $m)) {
                    $lineId = $m[1];
                }
                if ($lineId !== '') {
                    if (isset($removed[$lineId]) || isset($lineTouched[$lineId])) {
                        throw ValidationException::withMessages(['corrections' => "Conflicting corrections targeting line [{$lineId}]."]);
                    }
                    $removed[$lineId] = true;
                }
                continue;
            }

            if ($op === 'add_line') {
                $lineId = (string) ($correction['value']['client_line_id'] ?? '');
                if ($lineId !== '' && isset($seen["add:{$lineId}"])) {
                    throw ValidationException::withMessages(['corrections' => "Duplicate add_line identifier [{$lineId}]."]);
                }
                if ($lineId !== '') {
                    $seen["add:{$lineId}"] = true;
                }
                continue;
            }

            if ($op === 'replace_product') {
                $lineId = (string) ($correction['line_id'] ?? $correction['client_line_id'] ?? '');
                if ($lineId === '' && preg_match('/^items\[([^\]]+)\]/D', $field, $m)) {
                    $lineId = $m[1];
                }
                $canonicalKey = "items[{$lineId}].product";
                if (isset($seen[$canonicalKey]) || isset($removed[$lineId])) {
                    throw ValidationException::withMessages(['corrections' => "Duplicate or conflicting product change for line [{$lineId}]."]);
                }
                $seen[$canonicalKey] = true;
                $lineTouched[$lineId] = true;
                continue;
            }

            if ($field === '') {
                continue;
            }

            $canonicalField = preg_replace('/^items\.([0-9a-zA-Z\-_]+)\./D', 'items[$1].', $field);

            if (preg_match('/^items(?:\[([^\]]+)\]|\.([0-9a-zA-Z\-_]+))\./D', $canonicalField, $m)) {
                $lineId = !empty($m[1]) ? $m[1] : $m[2];
                if (isset($removed[$lineId])) {
                    throw ValidationException::withMessages(['corrections' => "Conflicting corrections targeting removed line [{$lineId}]."]);
                }
                $lineTouched[$lineId] = true;
            }

            if (isset($seen[$canonicalField])) {
                throw ValidationException::withMessages(['corrections' => "Duplicate field correction path [{$field}] in batch."]);
            }
            $seen[$canonicalField] = true;
        }
    }

    /**
     * @param array<string, mixed> $slots
     * @param array<string, mixed> $line
     */
    private function applyAddLineOperation(array &$slots, array $line, bool $isSalesAction, bool $isPurchaseAction): void
    {
        if (!isset($slots['items']) || !is_array($slots['items'])) {
            $slots['items'] = [];
        }
        $lineId = isset($line['client_line_id']) && trim((string) $line['client_line_id']) !== ''
            ? trim((string) $line['client_line_id'])
            : 'line-' . Str::uuid();

        foreach ($slots['items'] as $existing) {
            if (($existing['client_line_id'] ?? null) === $lineId) {
                throw ValidationException::withMessages(['items' => "Line [{$lineId}] already exists in draft."]);
            }
        }

        $slots['items'][] = $this->sanitizeLinePayload($lineId, $line, [], $isSalesAction, $isPurchaseAction);
    }

    /**
     * @param array<string, mixed> $slots
     */
    private function applyRemoveLineOperation(array &$slots, string $lineId): void
    {
        $items = (array) ($slots['items'] ?? []);
        foreach ($items as $idx => $item) {
            if (($item['client_line_id'] ?? null) === $lineId || (string) $idx === $lineId) {
                unset($items[$idx]);
                $slots['items'] = array_values($items);
                return;
            }
        }

        throw ValidationException::withMessages(['items' => 'The selected line no longer exists. Reload the task.']);
    }

    /**
     * @param array<string, mixed> $slots
     */
    private function applyReplaceProductOperation(array &$slots, string $lineId, mixed $value, bool $clearRate = false): void
    {
        $items = (array) ($slots['items'] ?? []);
        foreach ($items as $idx => $item) {
            if (($item['client_line_id'] ?? null) === $lineId || (string) $idx === $lineId) {
                if (is_numeric($value) && (int) $value > 0) {
                    $items[$idx]['product_id'] = (int) $value;
                    unset($items[$idx]['product_query']);
                } elseif (is_string($value) && trim($value) !== '') {
                    $items[$idx]['product_query'] = trim($value);
                    unset($items[$idx]['product_id']);
                } else {
                    throw ValidationException::withMessages(['product_id' => 'Provide a valid replacement product ID or search term.']);
                }
                foreach (['uom', 'purchase_unit_id', 'sale_unit_id', 'tax_rate', 'hsn_code'] as $stale) {
                    unset($items[$idx][$stale]);
                }
                if ($clearRate) {
                    unset($items[$idx]['net_unit_cost'], $items[$idx]['net_unit_price']);
                }
                $slots['items'] = $items;
                return;
            }
        }

        throw ValidationException::withMessages(['items' => 'The selected line no longer exists. Reload the task.']);
    }

    /**
     * @param array<string, mixed> $line
     * @param array<string, mixed> $prior
     * @return array<string, mixed>
     */
    private function sanitizeLinePayload(string $lineId, array $line, array $prior, bool $isSalesAction, bool $isPurchaseAction): array
    {
        $preservedKeys = array_merge([
            'client_line_id', 'uom', 'discount', 'tax_rate', 'tax_rate_override', 'order_item_id',
            'note', 'sale_unit_id', 'purchase_unit_id', 'hsn_code', 'batch_no',
        ], OpticalSchemaFragment::LINE_FIELDS);

        $mergedInput = array_merge($prior, $line);
        $cleanLine = array_intersect_key($mergedInput, array_flip($preservedKeys));
        $cleanLine['client_line_id'] = $lineId;

        if (!empty($line['product_id']) && is_numeric($line['product_id']) && (int) $line['product_id'] > 0) {
            $cleanLine['product_id'] = (int) $line['product_id'];
            unset($cleanLine['product_query']);
        } elseif (!empty($line['product_query']) || !empty($line['product_name'])) {
            $cleanLine['product_query'] = trim((string) ($line['product_query'] ?? $line['product_name']));
            unset($cleanLine['product_id']);
        } elseif (!empty($prior['product_id'])) {
            $cleanLine['product_id'] = (int) $prior['product_id'];
        } elseif (!empty($prior['product_query'])) {
            $cleanLine['product_query'] = (string) $prior['product_query'];
        }

        if (array_key_exists('qty', $line)) {
            if ($line['qty'] === null || $line['qty'] === '') {
                unset($cleanLine['qty']);
            } elseif (!is_numeric($line['qty']) || !is_finite((float) $line['qty']) || (float) $line['qty'] <= 0) {
                throw ValidationException::withMessages(['qty' => 'Enter a positive numeric quantity.']);
            } else {
                $cleanLine['qty'] = CommercialDecimal::format((float) $line['qty']);
            }
        } elseif (isset($prior['qty']) && is_numeric($prior['qty'])) {
            $cleanLine['qty'] = CommercialDecimal::format((float) $prior['qty']);
        }

        $incomingCost = $line['net_unit_cost'] ?? null;
        $incomingPrice = $line['net_unit_price'] ?? null;
        $incomingRate = $line['rate'] ?? null;

        if ($isSalesAction) {
            $chosen = $incomingPrice ?? $incomingRate ?? ($prior['net_unit_price'] ?? null);
            if ($chosen !== null && $chosen !== '') {
                if (!is_numeric($chosen) || !is_finite((float) $chosen) || (float) $chosen < 0) {
                    throw ValidationException::withMessages(['rate' => 'Enter a valid, nonnegative Selling Price. No amount was changed.']);
                }
                $cleanLine['net_unit_price'] = CommercialDecimal::format((float) $chosen);
            }
            unset($cleanLine['net_unit_cost']);
        } elseif ($isPurchaseAction) {
            $chosen = $incomingCost ?? $incomingRate ?? ($prior['net_unit_cost'] ?? null);
            if ($chosen !== null && $chosen !== '') {
                if (!is_numeric($chosen) || !is_finite((float) $chosen) || (float) $chosen < 0) {
                    throw ValidationException::withMessages(['rate' => 'Enter a valid, nonnegative Purchase Rate. No amount was changed.']);
                }
                $cleanLine['net_unit_cost'] = CommercialDecimal::format((float) $chosen);
            }
            unset($cleanLine['net_unit_price']);
        } else {
            if ($incomingCost !== null && is_numeric($incomingCost)) {
                $cleanLine['net_unit_cost'] = CommercialDecimal::format((float) $incomingCost);
            }
            if ($incomingPrice !== null && is_numeric($incomingPrice)) {
                $cleanLine['net_unit_price'] = CommercialDecimal::format((float) $incomingPrice);
            }
        }

        if (isset($cleanLine['purchase_unit_id']) && is_numeric($cleanLine['purchase_unit_id'])) {
            $cleanLine['purchase_unit_id'] = (int) $cleanLine['purchase_unit_id'];
        }
        if (isset($cleanLine['sale_unit_id']) && is_numeric($cleanLine['sale_unit_id'])) {
            $cleanLine['sale_unit_id'] = (int) $cleanLine['sale_unit_id'];
        }

        return $cleanLine;
    }

    private function isSalesAction(string $actionKey): bool
    {
        return in_array($actionKey, [
            'sales_invoice.create.v1',
            'sales_order.create.v1',
            'quotation.create.v1',
            'delivery_challan.create.v1',
        ], true);
    }

    private function isPurchaseAction(string $actionKey): bool
    {
        return in_array($actionKey, [
            'purchase_order.create.v1',
            'purchase_bill.create.v1',
            'purchase_bill.service.create.v1',
        ], true);
    }
}
