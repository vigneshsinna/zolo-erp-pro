<?php

declare(strict_types=1);

namespace App\Ai\Adapters;

use App\Ai\Contracts\ActionCommandAdapterInterface;
use App\Ai\DTOs\ActionDefinition;
use App\Ai\DTOs\ActionExecutionReceipt;
use App\Ai\Security\BootstrapSetupPrincipal;
use App\Models\Customer;
use App\Services\Commercial\CommercialPermission;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CustomerSetupCommandAdapter implements ActionCommandAdapterInterface
{
    public function execute(
        ActionDefinition $definition,
        array $payload,
        CompanyContext|BootstrapSetupPrincipal $context,
        int $actorId,
        string $idempotencyKey,
        string $expectedSourceStateHash,
    ): ActionExecutionReceipt {
        if (!($context instanceof CompanyContext)) {
            throw new \InvalidArgumentException('Mode B company context required for customer setup execution.');
        }

        // 1. Assert action-specific Spatie permission
        app(CommercialPermission::class)->assert('customers-add', $context, $actorId);

        // 2. Idempotency recovery
        $existing = $this->recover($idempotencyKey, $context);
        if ($existing !== null) {
            return $existing;
        }

        $name = (string) ($payload['name'] ?? '');
        $customerGroupId = !empty($payload['customer_group_id']) ? (int) $payload['customer_group_id'] : null;
        $isUnregistered = ($payload['gst_registration_type'] ?? null) === 'unregistered';
        $taxNo = !$isUnregistered && !empty($payload['tax_no']) ? (string) $payload['tax_no'] : null;

        // 3. Enforce source-state hash
        $currentSourceStateHash = CustomerSetupPreviewAdapter::computeSourceStateHash($context, $name, $customerGroupId, $taxNo);
        if (!hash_equals($expectedSourceStateHash, $currentSourceStateHash)) {
            throw ValidationException::withMessages([
                'source_state' => 'Underlying ERP business state changed since proposal approval. Rebuild preview.',
            ]);
        }

        $customer = DB::transaction(function () use ($context, $payload, $customerGroupId, $taxNo) {
            if ($customerGroupId !== null) {
                $groupExists = DB::table('customer_groups')
                    ->where('company_id', $context->companyId)
                    ->where('id', $customerGroupId)
                    ->exists();
                if (!$groupExists) {
                    throw ValidationException::withMessages(['customer_group_id' => 'Selected customer group does not belong to the company.']);
                }
            }

            $row = Customer::where('company_id', $context->companyId)
                ->where('name', $payload['name'])
                ->first();

            if (!$row) {
                $row = Customer::create([
                    'company_id' => $context->companyId,
                    'customer_group_id' => $payload['customer_group_id'] ?? 1,
                    'name' => $payload['name'],
                    'company_name' => $payload['company_name'] ?? null,
                    'type' => $payload['type'] ?? 'REGULAR',
                    'phone_number' => $payload['phone_number'] ?? null,
                    'wa_number' => $payload['wa_number'] ?? null,
                    'tax_no' => $taxNo,
                    'state' => $payload['state'] ?? null,
                    'city' => $payload['city'] ?? null,
                    'address' => $payload['address'] ?? null,
                    'postal_code' => $payload['postal_code'] ?? null,
                    'country' => $payload['country'] ?? 'India',
                    'email' => $payload['email'] ?? null,
                    'credit_limit' => $payload['credit_limit'] ?? null,
                    'credit_days' => $payload['credit_days'] ?? 0,
                    'search_alias' => $payload['search_alias'] ?? null,
                    'is_active' => true,
                ]);
                cache()->forget('customer_list');

                if ($taxNo !== null) {
                    DB::table('party_tax_profiles')->updateOrInsert(
                        [
                            'company_id' => $context->companyId,
                            'party_type' => 'customer',
                            'party_id' => $row->id,
                        ],
                        [
                            'gstin' => $taxNo,
                            'state_code' => substr($taxNo, 0, 2),
                            'registration_type' => 'regular',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]
                    );
                } else {
                    app(\App\Services\Tax\GstSetupService::class)->syncParty('customer', $row);
                }
            }

            return $row;
        });

        return new ActionExecutionReceipt(
            resourceType: 'customer',
            resourceId: (int) $customer->id,
            status: 'completed',
            details: [
                'company_id' => $context->companyId,
                'customer_id' => (int) $customer->id,
                'name' => $customer->name,
                'tax_no' => $customer->tax_no,
            ],
        );
    }

    public function recover(
        string $idempotencyKey,
        CompanyContext|BootstrapSetupPrincipal $context,
    ): ?ActionExecutionReceipt {
        if (!($context instanceof CompanyContext)) {
            return null;
        }

        $row = DB::table('ai_action_executions')
            ->where('company_id', $context->companyId)
            ->where('idempotency_key', $idempotencyKey)
            ->where('status', 'completed')
            ->first();

        if (!$row) {
            return null;
        }

        $result = json_decode((string) $row->result_json, true, flags: JSON_THROW_ON_ERROR);

        return new ActionExecutionReceipt(
            resourceType: (string) ($row->erp_resource_type ?? 'customer'),
            resourceId: (int) ($row->erp_resource_id ?? 0),
            status: 'completed',
            details: (array) ($result['details'] ?? []),
        );
    }
}

