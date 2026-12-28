<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\WorkflowTaskContext;
use App\Ai\Registries\ActionCapabilityRegistry;
use App\Ai\Registries\ActionRequirementsRegistry;
use App\Services\Commercial\CommercialPermission;
use App\Services\Platform\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Phase 2.2+: Orchestrates intelligent dependent master data creation and workflow resumption.
 * Manages the Three-Way Disambiguation Triad, master setup sub-flows, separate approval gates,
 * and automatic resumption of parent workflow tasks upon master creation.
 */
class DependentMasterOrchestrator
{
    private readonly WorkflowReviewPresenter $presenter;

    public function __construct(
        private readonly ActionCapabilityRegistry $capabilityRegistry,
        private readonly ActionRequirementsRegistry $requirementsRegistry,
        private readonly BatchRecordResolutionService $batchResolver,
        private readonly InputCompletenessEvaluator $evaluator,
        private readonly ActionProposalService $proposalService,
        private readonly ActionApprovalService $approvalService,
        private readonly ApprovedActionExecutor $actionExecutor,
        private readonly CommercialPermission $permissions,
        private readonly AiPrincipalFactory $principalFactory,
        ?WorkflowReviewPresenter $presenter = null,
    ) {
        $this->presenter = $presenter ?? app(WorkflowReviewPresenter::class);
    }

    /**
     * Resolves metadata for an unresolved slot field.
     *
     * @return array{entity_type: string, capability_key: string, permission: string, client_line_id: ?string}
     */
    public function resolveFieldEntity(string $field): array
    {
        if (preg_match('/^items(?:\[([a-zA-Z0-9\-_]+)\]|\.(?!\.)([a-zA-Z0-9\-_]+))\.product_id$/', $field, $matches)) {
            $lineId = $matches[1] !== '' ? $matches[1] : ($matches[2] ?? null);
            return [
                'entity_type' => 'product',
                'capability_key' => 'setup.product.create.v1',
                'permission' => 'products-add',
                'client_line_id' => $lineId,
            ];
        }

        if (preg_match('/^items(?:\[([a-zA-Z0-9\-_]+)\]|\.(?!\.)([a-zA-Z0-9\-_]+))\.(?:sale_unit_id|purchase_unit_id|unit_id)$/', $field, $matches)) {
            $lineId = $matches[1] !== '' ? $matches[1] : ($matches[2] ?? null);
            return [
                'entity_type' => 'unit',
                'capability_key' => 'setup.unit.create.v1',
                'permission' => 'unit',
                'client_line_id' => $lineId,
            ];
        }

        if ($field === 'product_id' || $field === 'items') {
            return [
                'entity_type' => 'product',
                'capability_key' => 'setup.product.create.v1',
                'permission' => 'products-add',
                'client_line_id' => null,
            ];
        }

        return match ($field) {
            'supplier_id' => [
                'entity_type' => 'supplier',
                'capability_key' => 'setup.supplier.create.v1',
                'permission' => 'suppliers-add',
                'client_line_id' => null,
            ],
            'warehouse_id' => [
                'entity_type' => 'warehouse',
                'capability_key' => 'setup.warehouse.create.v1',
                'permission' => 'warehouse',
                'client_line_id' => null,
            ],
            'customer_id' => [
                'entity_type' => 'customer',
                'capability_key' => 'setup.customer.create.v1',
                'permission' => 'customers-add',
                'client_line_id' => null,
            ],
            'unit_id' => [
                'entity_type' => 'unit',
                'capability_key' => 'setup.unit.create.v1',
                'permission' => 'unit',
                'client_line_id' => null,
            ],
            default => throw new InvalidArgumentException("Field '{$field}' is not a resolvable master entity."),
        };
    }

    /**
     * Spawns requirements schema and smart defaults for a dependent master creation sub-flow.
     *
     * @return array<string, mixed>
     */
    public function spawnMasterRequirements(
        WorkflowTaskContext $context,
        string $taskId,
        string $field,
        ?int $expectedParentRevision = null,
    ): array {
        $task = $this->getAuthorizedTask($context, $taskId);
        if ($expectedParentRevision !== null && (int) $task->revision !== $expectedParentRevision) {
            throw new ConflictHttpException("Parent workflow task changed (expected revision {$expectedParentRevision}, current {$task->revision}).");
        }
        $entityMeta = $this->resolveFieldEntity($field);
        $companyContext = new CompanyContext($context->companyId(), $context->branchId(), $context->financialYearId());

        // Assert actor has Spatie permission to create this master record
        $this->permissions->assert($entityMeta['permission'], $companyContext, $context->actorId());

        $slots = json_decode((string) $task->slots_json, true) ?? [];
        $linkedMasters = json_decode((string) ($task->dependent_masters_json ?? '{}'), true) ?? [];
        $conversational = (bool) ($linkedMasters[$field]['conversation'] ?? false);
        $prefilled = $this->extractPrefilledSlots($field, $entityMeta, $slots, $companyContext, (string) $task->action_key);
        if ($entityMeta['entity_type'] === 'product' && $conversational) {
            unset($prefilled['unit_id'], $prefilled['tax_category_id'], $prefilled['hsn_code'], $prefilled['code']);
        }
        $tenantDefaults = $this->loadTenantDefaults($entityMeta['entity_type'], $companyContext);

        $schemaFields = [];
        if ($this->requirementsRegistry->has($entityMeta['capability_key'])) {
            $reqProvider = $this->requirementsRegistry->get($entityMeta['capability_key']);
            foreach ($reqProvider->requirements($context, $prefilled) as $req) {
                $schemaFields[] = [
                    'field' => $req->fieldPath,
                    'label' => $req->label,
                    'data_type' => $req->dataType,
                    'input_control' => $req->inputControl,
                    'required' => $req->isRequired($prefilled, $context),
                    'help_text' => $req->helpText,
                ];
            }
        }

        return [
            'task_id' => $taskId,
            'parent_task_revision' => (int) $task->revision,
            'field' => $field,
            'entity_type' => $entityMeta['entity_type'],
            'capability_key' => $entityMeta['capability_key'],
            'required_permission' => $entityMeta['permission'],
            'prefilled' => $prefilled,
            'tenant_defaults' => $tenantDefaults,
            'schema_requirements' => $schemaFields,
        ];
    }

    /**
     * Previews a governed master setup proposal linked to the parent workflow task.
     *
     * @param array<string, mixed> $masterData
     * @return array<string, mixed>
     */
    public function previewMasterProposal(
        WorkflowTaskContext $context,
        string $taskId,
        string $field,
        array $masterData,
        ?int $expectedParentRevision = null,
    ): array {
        $task = $this->getAuthorizedTask($context, $taskId);
        if ($expectedParentRevision !== null && (int) $task->revision !== $expectedParentRevision) {
            throw new ConflictHttpException("Parent workflow task changed (expected revision {$expectedParentRevision}, current {$task->revision}).");
        }
        $entityMeta = $this->resolveFieldEntity($field);
        $companyContext = new CompanyContext($context->companyId(), $context->branchId(), $context->financialYearId());

        // Assert actor has permission
        $this->permissions->assert($entityMeta['permission'], $companyContext, $context->actorId());

        $principal = $this->resolvePrincipal($context);

        $linkedMasters = json_decode((string) ($task->dependent_masters_json ?? '{}'), true) ?? [];
        $conversational = (bool) ($linkedMasters[$field]['conversation'] ?? false);
        if ($conversational && $entityMeta['entity_type'] === 'product') {
            validator($masterData, [
                'code' => 'required|string',
                'unit_id' => 'required|integer|min:1',
                'tax_category_id' => 'required|integer|min:1',
                'hsn_code' => 'required|string'
            ])->validate();
        }

        if ($entityMeta['entity_type'] === 'warehouse') {
            unset($masterData['branch_id']);
            if (empty($masterData['address'])) {
                $masterData['address'] = '-';
            }
        }

        // Create the governed Action Proposal using existing setup capability
        $proposal = $this->proposalService->create(
            principal: $principal,
            key: $entityMeta['capability_key'],
            slots: $masterData,
            threadId: $task->thread_id
        );

        // Record the dependent master proposal on the parent task
        $dependentMasters = json_decode((string) ($task->dependent_masters_json ?? '{}'), true) ?? [];
        $dependentMasters[$field] = [
            'status' => 'proposal_prepared',
            'proposal_id' => $proposal['id'],
            'action_key' => $entityMeta['capability_key'],
            'entity_type' => $entityMeta['entity_type'],
            'expected_parent_revision' => (int) $task->revision,
            'updated_at' => now()->toIso8601String(),
            'conversation' => $conversational,
        ];

        DB::table('ai_workflow_tasks')->where('company_id', $context->companyId())->where('branch_id', $context->branchId())
            ->where('financial_year_id', $context->financialYearId())->where('actor_id', $context->actorId())->where('id', $taskId)->update([
                    'dependent_masters_json' => json_encode($dependentMasters),
                    'updated_at' => now(),
                ]);

        return [
            'parent_task_id' => $taskId,
            'parent_task_revision' => (int) $task->revision,
            'field' => $field,
            'proposal' => $proposal,
        ];
    }

    /**
     * Approves and executes the master proposal, then automatically resumes the parent workflow task
     * by injecting the newly created ERP resource ID into the parent slot bindings.
     *
     * @return array<string, mixed>
     */
    public function approveAndExecuteMaster(
        WorkflowTaskContext $context,
        string $taskId,
        string $field,
        string $masterProposalId,
        int $expectedVersion = 1,
        ?int $expectedParentRevision = null,
    ): array {
        $parent = $this->getAuthorizedTask($context, $taskId);
        $entityMeta = $this->resolveFieldEntity($field);
        $companyContext = new CompanyContext($context->companyId(), $context->branchId(), $context->financialYearId());

        // Assert permissions: user must have ai.action.approve and the master creation permission
        $this->permissions->assert('ai.action.approve', $companyContext, $context->actorId());
        $this->permissions->assert($entityMeta['permission'], $companyContext, $context->actorId());

        $principal = $this->resolvePrincipal($context);

        $bindings = json_decode((string) ($parent->dependent_masters_json ?? '{}'), true) ?? [];
        if (($bindings[$field]['proposal_id'] ?? null) !== $masterProposalId) {
            throw new AuthorizationException('Master proposal is not bound to this parent field.');
        }

        if (
            $expectedParentRevision !== null
            && (int) $parent->revision !== $expectedParentRevision
            && ($bindings[$field]['status'] ?? '') !== 'completed'
        ) {
            throw new ConflictHttpException("Parent workflow task changed (expected revision {$expectedParentRevision}, current {$parent->revision}).");
        }

        $proposal = $this->proposalService->getOwned($principal, $masterProposalId);
        if ($proposal['action_key'] !== $entityMeta['capability_key'] || (int) $proposal['version'] !== $expectedVersion) {
            throw ValidationException::withMessages(['master_proposal' => 'Master proposal type or version changed.']);
        }

        // 1. Approve the master proposal (HMAC verified, version locked)
        if ($proposal['status'] === 'pending') {
            $this->approvalService->approve($principal, $masterProposalId, $expectedVersion);
        }

        // 2. Execute the master proposal through authoritative ERP domain command adapter (idempotent on completed receipt)
        $executionResult = $this->actionExecutor->execute($principal, $masterProposalId, $expectedVersion);

        $receipt = $executionResult['receipt'] ?? [];
        $createdResourceId = (int) ($receipt['resource_id'] ?? $receipt['details']['company_id'] ?? 0);
        $createdResourceType = (string) ($receipt['resource_type'] ?? $entityMeta['entity_type']);
        $createdName = $receipt['details']['name'] ?? $receipt['details']['code'] ?? $receipt['details']['unit_name'] ?? null;

        if ($createdResourceId <= 0) {
            throw new \RuntimeException('Master execution completed without returning a valid ERP resource ID.');
        }

        $newlyCreated = [
            'field' => $field,
            'resource_type' => $createdResourceType,
            'resource_id' => $createdResourceId,
            'name' => $createdName,
        ];
        $masterResult = $newlyCreated + [
            'entity_type' => $entityMeta['entity_type'],
            'capability_key' => $entityMeta['capability_key'],
            'master_proposal_id' => $masterProposalId,
            'master_proposal_version' => $expectedVersion,
            'receipt' => $receipt,
        ];

        // 3. Resumption: Atomically update parent workflow task with newly created ERP resource ID
        try {
            $resumed = DB::transaction(function () use ($principal, $context, $taskId, $field, $entityMeta, $masterProposalId, $createdResourceId, $createdResourceType, $newlyCreated, $masterResult): array {
                $taskRow = DB::table('ai_workflow_tasks')
                    ->where('id', $taskId)
                    ->where('company_id', $context->companyId())
                    ->where('branch_id', $context->branchId())
                    ->where('financial_year_id', $context->financialYearId())
                    ->where('actor_id', $context->actorId())
                    ->lockForUpdate()
                    ->first();

                if (!$taskRow) {
                    throw new AuthorizationException('Workflow task not accessible for resumption.');
                }

                $slots = json_decode((string) $taskRow->slots_json, true) ?? [];
                $dependentMasters = json_decode((string) ($taskRow->dependent_masters_json ?? '{}'), true) ?? [];
                if (
                    ($dependentMasters[$field]['status'] ?? '') === 'completed'
                    && ($dependentMasters[$field]['proposal_id'] ?? '') === $masterProposalId
                ) {
                    $envelope = $this->presenter->presentTask($principal, (array) $taskRow, null, [
                        'status_override' => 'resumed',
                        'master_result' => $masterResult + ['replayed' => true],
                        'include_media' => true,
                    ]);

                    return $envelope + [
                        'parent_task_id' => $taskId,
                        'revision' => (int) $taskRow->revision,
                        'replayed' => true,
                        'newly_created' => $newlyCreated,
                    ];
                }

                if (($dependentMasters[$field]['proposal_id'] ?? null) !== $masterProposalId
                    || (int) ($dependentMasters[$field]['expected_parent_revision'] ?? $taskRow->revision) !== (int) $taskRow->revision
                    || in_array($taskRow->status, ['cancelled', 'expired'], true)) {
                    throw new ConflictHttpException('The dependency changed during execution.');
                }
                // Inject the new ID strictly into the targeted field / client_line_id
                $this->injectSlotValue($slots, $field, $entityMeta, $createdResourceId);

                // Supersede any stale parent proposal prepared before master binding
                if (!empty($taskRow->linked_proposal_id)) {
                    DB::table('ai_action_proposals')
                        ->where('id', $taskRow->linked_proposal_id)
                        ->where('company_id', $context->companyId())
                        ->whereIn('status', ['pending', 'approved'])
                        ->update([
                            'status' => 'superseded',
                            'updated_at' => now('UTC'),
                        ]);
                }

                // Record completed master in dependent_masters_json
                $dependentMasters[$field] = [
                    'status' => 'completed',
                    'proposal_id' => $masterProposalId,
                    'created_resource_id' => $createdResourceId,
                    'created_resource_type' => $createdResourceType,
                    'completed_at' => now()->toIso8601String(),
                ];

                // Re-resolve and re-evaluate completeness with the new slot bindings
                $provider = $this->requirementsRegistry->get($taskRow->action_key);
                $batchResult = $this->batchResolver->resolveAll($context, $slots);
                $evaluation = $this->evaluator->evaluate($provider, $context, $slots, $batchResult);

                $newRevision = (int) $taskRow->revision + 1;
                $newStatus = $evaluation->isReady() ? 'ready' : 'collecting';

                DB::table('ai_workflow_tasks')
                    ->where('company_id', $context->companyId())
                    ->where('branch_id', $context->branchId())
                    ->where('financial_year_id', $context->financialYearId())
                    ->where('actor_id', $context->actorId())
                    ->where('id', $taskId)
                    ->update([
                        'slots_json' => json_encode($slots, JSON_THROW_ON_ERROR),
                        'resolution_json' => json_encode($batchResult->toArray(), JSON_THROW_ON_ERROR),
                        'issues_json' => json_encode($evaluation->issuesArray(), JSON_THROW_ON_ERROR),
                        'dependent_masters_json' => json_encode($dependentMasters, JSON_THROW_ON_ERROR),
                        'status' => $newStatus,
                        'revision' => $newRevision,
                        'updated_at' => now(),
                    ]);

                DB::table('ai_workflow_task_events')->insert([
                    'id' => (string) Str::uuid(),
                    'task_id' => $taskId,
                    'actor_id' => $context->actorId(),
                    'event_type' => 'master_resumed',
                    'revision' => $newRevision,
                    'patch_json' => json_encode(['field' => $field, 'resource_id' => $createdResourceId], JSON_THROW_ON_ERROR),
                    'metadata_json' => json_encode(['master_proposal_id' => $masterProposalId, 'status' => $newStatus], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);

                $updatedRow = (array) DB::table('ai_workflow_tasks')->where('id', $taskId)->first();
                $envelope = $this->presenter->presentTask($principal, $updatedRow, $evaluation, [
                    'status_override' => 'resumed',
                    'master_result' => $masterResult + ['replayed' => false],
                    'include_media' => true,
                ]);

                return array_merge($envelope, [
                    'status' => 'resumed',
                    'parent_task_id' => $taskId,
                    'revision' => $newRevision,
                    'newly_created' => $newlyCreated,
                    'evaluation' => $evaluation->toArray(),
                    'can_prepare_proposal' => $evaluation->isReady(),
                    'master_result' => $masterResult + ['replayed' => false],
                ]);
            });
            if (\App\Ai\Planning\BatchIntake::enabled($principal->companyId)) {
                try {
                    $resumed['related_tasks'] = app(\App\Ai\Knowledge\BusinessWorkflowProgress::class)
                        ->resumeSiblings($principal, $taskId, $field, $masterProposalId, $expectedVersion);
                } catch (\Throwable $error) {
                    $resumed['related_tasks_pending'] = true;
                    logger()->warning('Related draft resumption pending', ['proposal_id' => $masterProposalId, 'error' => $error::class]);
                }
            }
            return $resumed;
        } catch (\Throwable $error) {
            return [
                'contract_version' => WorkflowReviewPresenter::CONTRACT_VERSION,
                'status' => 'master_created_parent_pending',
                'parent_task_id' => $taskId,
                'task_id' => $taskId,
                'newly_created' => $newlyCreated,
                'master_result' => $masterResult + ['parent_resume_required' => true],
                'error_code' => 'PARENT_RESUMPTION_REQUIRED',
                'can_prepare_proposal' => false,
                'message' => 'The master was created. The parent draft needs correction before resumption; retry reuses the master receipt.',
            ];
        }
    }

    /**
     * Injects a resolved resource ID into the slot structure.
     */
    private function injectSlotValue(array &$slots, string $field, array $entityMeta, int $resourceId): void
    {
        if ($entityMeta['client_line_id'] !== null) {
            $clientLineId = $entityMeta['client_line_id'];
            $items = (array) ($slots['items'] ?? []);

            $targetKey = match ($entityMeta['entity_type']) {
                'unit' => str_contains($field, 'sale_unit_id') ? 'sale_unit_id' : (str_contains($field, 'purchase_unit_id') ? 'purchase_unit_id' : 'unit_id'),
                default => 'product_id',
            };

            // Locate matching item line strictly by clientLineId
            $matched = false;
            foreach ($items as $idx => $line) {
                if (($line['client_line_id'] ?? null) === $clientLineId) {
                    $items[$idx][$targetKey] = $resourceId;
                    if ($targetKey === 'product_id') {
                        unset($items[$idx]['product_query']);
                    } else {
                        unset($items[$idx]['uom']);
                    }
                    $matched = true;
                    break;
                }
            }

            if (!$matched && preg_match('/^line-(\d+)$/', $clientLineId, $m)) {
                $idx = (int) $m[1];
                if (isset($items[$idx])) {
                    $items[$idx][$targetKey] = $resourceId;
                    if ($targetKey === 'product_id') {
                        unset($items[$idx]['product_query']);
                    } else {
                        unset($items[$idx]['uom']);
                    }
                }
            }

            $slots['items'] = $items;
            return;
        }

        $slots[$field] = $resourceId;
        unset($slots[$entityMeta['entity_type'] . '_query']);
    }

    /**
     * Extracts prefilled slot values from parent task context.
     *
     * @return array<string, mixed>
     */
    private function extractPrefilledSlots(
        string $field,
        array $entityMeta,
        array $slots,
        CompanyContext $context,
        string $parentActionKey = '',
    ): array {
        $prefilled = [];
        $isSalesParent = in_array($parentActionKey, [
            'sales_invoice.create.v1',
            'sales_order.create.v1',
            'quotation.create.v1',
            'delivery_challan.create.v1',
        ], true);

        if ($entityMeta['entity_type'] === 'supplier') {
            $query = trim((string) ($slots['supplier_query'] ?? ''));
            $prefilled['name'] = $query !== '' ? $query : null;
            $company = DB::table('companies')->where('id', $context->companyId)->first();
            $prefilled['state'] = $company?->state_code;
        } elseif ($entityMeta['entity_type'] === 'warehouse') {
            $query = trim((string) ($slots['warehouse_query'] ?? ''));
            $prefilled['name'] = $query !== '' ? $query : null;
            $prefilled['branch_id'] = $context->branchId ?: DB::table('company_branches')->where('company_id', $context->companyId)->value('id');
        } elseif ($entityMeta['entity_type'] === 'product') {
            $query = '';
            $unitCost = null;
            $unitPrice = null;
            $matchedLine = [];

            if ($entityMeta['client_line_id'] !== null) {
                $clientLineId = $entityMeta['client_line_id'];
                foreach ((array) ($slots['items'] ?? []) as $idx => $line) {
                    if (($line['client_line_id'] ?? "line-{$idx}") === $clientLineId) {
                        $matchedLine = is_array($line) ? $line : [];
                        $query = trim((string) ($line['product_query'] ?? $line['product_name'] ?? ''));
                        $unitCost = isset($line['net_unit_cost']) && is_numeric($line['net_unit_cost']) ? (float) $line['net_unit_cost'] : null;
                        $unitPrice = isset($line['net_unit_price']) && is_numeric($line['net_unit_price']) ? (float) $line['net_unit_price'] : null;
                        break;
                    }
                }
            }

            $prefilled['name'] = $query !== '' ? $query : null;
            $cleanCode = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $query), 0, 10));
            $prefilled['code'] = $cleanCode !== '' ? "SKU-{$cleanCode}" : 'SKU-' . strtoupper(Str::random(6));
            // Strictly keep purchase cost and selling price separate (never cross-copy cost -> price).
            if ($unitCost !== null && $unitCost > 0 && !$isSalesParent) {
                $prefilled['cost'] = $unitCost;
            }
            if ($unitPrice !== null && $unitPrice > 0) {
                $prefilled['price'] = $unitPrice;
            }

            foreach (['base', 'addition', 'lr', 'dia'] as $optAttr) {
                if (!empty($matchedLine[$optAttr])) {
                    $prefilled[$optAttr] = (string) $matchedLine[$optAttr];
                }
            }

            // Default primary unit
            $defaultUnit = DB::table('units')->where('company_id', $context->companyId)->where('is_active', true)->first();
            if ($defaultUnit) {
                $prefilled['unit_id'] = (int) $defaultUnit->id;
            }

            // Default GST tax category and HSN code in GST-active company
            if (Schema::hasTable('tax_categories')) {
                $defaultTax = DB::table('tax_categories')
                    ->where('company_id', $context->companyId)
                    ->where('supply_type', 'taxable')
                    ->orderByRaw("CASE WHEN name LIKE '%5%' THEN 1 WHEN name LIKE '%18%' THEN 2 ELSE 3 END")
                    ->first();
                if ($defaultTax) {
                    $prefilled['tax_category_id'] = (int) $defaultTax->id;
                }
            }
            if (Schema::hasTable('hsn_sac_codes')) {
                $defaultHsn = DB::table('hsn_sac_codes')
                    ->where('company_id', $context->companyId)
                    ->where('kind', 'hsn')
                    ->first();
                if ($defaultHsn) {
                    $prefilled['hsn_code'] = (string) $defaultHsn->code;
                }
            }
            if (empty($prefilled['hsn_code']) && Schema::hasTable('products')) {
                $existingHsn = DB::table('products')
                    ->where('company_id', $context->companyId)
                    ->whereNotNull('hsn_code')
                    ->where('hsn_code', '!=', '')
                    ->value('hsn_code');
                if ($existingHsn) {
                    $prefilled['hsn_code'] = (string) $existingHsn;
                }
            }
        } elseif ($entityMeta['entity_type'] === 'customer') {
            $query = trim((string) ($slots['customer_query'] ?? ''));
            $prefilled['name'] = $query !== '' ? $query : null;
            $company = DB::table('companies')->where('id', $context->companyId)->first();
            if ($company?->state_code) {
                $prefilled['state'] = (string) $company->state_code;
            }
        }

        return array_filter($prefilled, static fn($v): bool => $v !== null && $v !== '');
    }

    /**
     * Loads active tenant defaults for reference when creating masters.
     *
     * @return array<string, mixed>
     */
    private function loadTenantDefaults(string $entityType, CompanyContext $context): array
    {
        $defaults = [];

        if ($entityType === 'product' || $entityType === 'unit') {
            $defaults['units'] = DB::table('units')
                ->where('company_id', $context->companyId)
                ->where('is_active', true)
                ->get(['id', 'unit_name', 'unit_code'])
                ->toArray();
        }

        if ($entityType === 'product') {
            if (Schema::hasTable('categories')) {
                $defaults['categories'] = DB::table('categories')
                    ->where('company_id', $context->companyId)
                    ->get(['id', 'name'])
                    ->toArray();
            }

            if (Schema::hasTable('tax_categories')) {
                $defaults['tax_categories'] = DB::table('tax_categories')
                    ->where('company_id', $context->companyId)
                    ->get(['id', 'name'])
                    ->toArray();
            }

            if (Schema::hasTable('hsn_sac_codes')) {
                $defaults['hsn_codes'] = DB::table('hsn_sac_codes')
                    ->where('company_id', $context->companyId)
                    ->where('kind', 'hsn')
                    ->get(['code', 'description'])
                    ->toArray();
            }
            if (empty($defaults['hsn_codes']) && Schema::hasTable('products')) {
                $productHsns = DB::table('products')
                    ->where('company_id', $context->companyId)
                    ->whereNotNull('hsn_code')
                    ->where('hsn_code', '!=', '')
                    ->distinct()
                    ->pluck('hsn_code');
                $defaults['hsn_codes'] = $productHsns->map(fn($code) => (object) ['code' => (string) $code, 'description' => 'HSN ' . $code])->toArray();
            }
        } elseif ($entityType === 'warehouse') {
            $defaults['branches'] = DB::table('company_branches')
                ->where('company_id', $context->companyId)
                ->get(['id', 'name', 'code'])
                ->toArray();
        } elseif ($entityType === 'customer' && Schema::hasTable('customer_groups')) {
            $defaults['customer_groups'] = DB::table('customer_groups')
                ->where('company_id', $context->companyId)
                ->where('is_active', true)
                ->get(['id', 'name'])
                ->toArray();
        }

        return $defaults;
    }

    private function getAuthorizedTask(WorkflowTaskContext $context, string $taskId): object
    {
        $task = DB::table('ai_workflow_tasks')
            ->where('id', $taskId)
            ->where('company_id', $context->companyId())
            ->where('branch_id', $context->branchId())
            ->where('financial_year_id', $context->financialYearId())
            ->where('actor_id', $context->actorId())
            ->whereIn('status', ['collecting', 'ready', 'proposal_created', 'awaiting_master'])
            ->first();

        if (!$task) {
            throw new AuthorizationException('Workflow task not accessible or does not exist.');
        }

        if (!$task->expires_at || \Illuminate\Support\Carbon::parse($task->expires_at, 'UTC')->isPast()) {
            throw ValidationException::withMessages(['task' => 'Workflow task has expired.']);
        }

        return $task;
    }

    private function resolvePrincipal(WorkflowTaskContext $context): AiPrincipal
    {
        if ($context->principal instanceof AiPrincipal) {
            return $context->principal;
        }

        return $this->principalFactory->createForUser(
            $context->actorId(),
            $context->companyId(),
            $context->branchId(),
            $context->financialYearId()
        );
    }

    private function isConversationTask(WorkflowTaskContext $context, object $task): bool
    {
        return config('erp_ai.conversation_enabled', false) && DB::table('ai_thread_scopes')->where('id', $task->thread_id)
            ->where('company_id', $context->companyId())->where('branch_id', $context->branchId())
            ->where('financial_year_id', $context->financialYearId())->where('user_id', $context->actorId())->exists();
    }
}
