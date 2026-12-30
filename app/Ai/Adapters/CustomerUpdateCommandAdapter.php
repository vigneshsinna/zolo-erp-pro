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

final class CustomerUpdateCommandAdapter implements ActionCommandAdapterInterface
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
            throw new \InvalidArgumentException('Mode B company context required for customer update execution.');
        }

        app(CommercialPermission::class)->assert('customers-edit', $context, $actorId);

        $existing = $this->recover($idempotencyKey, $context);
        if ($existing !== null) {
            return $existing;
        }

        $customerId = (int) ($payload['customer_id'] ?? 0);
        $updates = (array) ($payload['updates'] ?? []);

        $customer = DB::transaction(function () use ($context, $customerId, $updates, $expectedSourceStateHash): Customer {
            $row = Customer::where('company_id', $context->companyId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->find($customerId);

            if (!$row) {
                throw ValidationException::withMessages([
                    'customer_id' => 'Customer no longer exists in the active company.',
                ]);
            }

            $currentHash = CustomerUpdatePreviewAdapter::computeSourceStateHash($context, $row);
            if (!hash_equals($expectedSourceStateHash, $currentHash)) {
                throw ValidationException::withMessages([
                    'source_state' => 'Customer record changed in ERP since this proposal was prepared. Rebuild preview before approving.',
                ]);
            }

            if (isset($updates['customer_group_id'])) {
                $groupExists = DB::table('customer_groups')
                    ->where('company_id', $context->companyId)
                    ->where('id', (int) $updates['customer_group_id'])
                    ->exists();
                if (!$groupExists) {
                    throw ValidationException::withMessages([
                        'customer_group_id' => 'Selected customer group does not belong to the company.',
                    ]);
                }
            }

            if (isset($updates['name'])) {
                $conflict = Customer::where('company_id', $context->companyId)
                    ->where('is_active', true)
                    ->where('id', '!=', $row->id)
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower((string) $updates['name'])])
                    ->exists();
                if ($conflict) {
                    throw ValidationException::withMessages([
                        'name' => 'Another active customer already uses this name.',
                    ]);
                }
            }

            if (($updates['gst_registration_type'] ?? null) === 'unregistered') {
                $updates['tax_no'] = null;
            }
            unset($updates['gst_registration_type']);

            $row->update($updates);

            if (!empty($updates['tax_no'])) {
                DB::table('party_tax_profiles')->updateOrInsert(
                    [
                        'company_id' => $context->companyId,
                        'party_type' => 'customer',
                        'party_id' => $row->id,
                    ],
                    [
                        'gstin' => $updates['tax_no'],
                        'state_code' => substr((string) $updates['tax_no'], 0, 2),
                        'registration_type' => 'regular',
                        'updated_at' => now(),
                    ]
                );
            } elseif (array_key_exists('tax_no', $updates) && $updates['tax_no'] === null) {
                app(\App\Services\Tax\GstSetupService::class)->syncParty('customer', $row->fresh());
            }

            cache()->forget('customer_list');

            return $row->fresh();
        });

        return new ActionExecutionReceipt(
            resourceType: 'customer',
            resourceId: (int) $customer->id,
            status: 'completed',
            details: [
                'company_id' => $context->companyId,
                'customer_id' => (int) $customer->id,
                'name' => $customer->name,
                'updated_fields' => array_keys($updates),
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
