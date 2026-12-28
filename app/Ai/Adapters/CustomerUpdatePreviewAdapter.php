<?php

declare(strict_types=1);

namespace App\Ai\Adapters;

use App\Ai\Contracts\ActionPreviewAdapterInterface;
use App\Ai\DTOs\ActionDefinition;
use App\Ai\DTOs\ActionPreviewResult;
use App\Ai\Security\BootstrapSetupPrincipal;
use App\Ai\Skills\CustomerMasterSkill;
use App\Models\Customer;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CustomerUpdatePreviewAdapter implements ActionPreviewAdapterInterface
{
    public function preview(
        ActionDefinition $definition,
        array $slots,
        CompanyContext|BootstrapSetupPrincipal $context,
    ): ActionPreviewResult {
        if (!($context instanceof CompanyContext)) {
            throw new \InvalidArgumentException('Mode B company context required for customer update.');
        }

        $customerId = (int) ($slots['customer_id'] ?? 0);
        $customer = Customer::where('company_id', $context->companyId)
            ->where('is_active', true)
            ->find($customerId);

        if (!$customer) {
            throw ValidationException::withMessages([
                'customer_id' => 'Customer not found in the active company.',
            ]);
        }

        $skill = app(CustomerMasterSkill::class);
        $allowed = $skill->allowedFields();
        $updates = [];
        $changes = [];

        foreach ($allowed as $field) {
            if (!array_key_exists($field, $slots)) {
                continue;
            }
            $raw = $slots[$field];
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                continue;
            }

            $normalized = match ($field) {
                'customer_group_id', 'credit_days' => (int) $raw,
                'credit_limit' => number_format((float) $raw, 2, '.', ''),
                'tax_no', 'type' => strtoupper(trim((string) $raw)),
                default => trim((string) $raw),
            };

            if ($field === 'customer_group_id') {
                $groupExists = DB::table('customer_groups')
                    ->where('company_id', $context->companyId)
                    ->where('id', $normalized)
                    ->exists();
                if (!$groupExists) {
                    throw ValidationException::withMessages([
                        'customer_group_id' => 'Selected customer group does not belong to the company.',
                    ]);
                }
            }

            if ($field === 'name') {
                $conflict = Customer::where('company_id', $context->companyId)
                    ->where('is_active', true)
                    ->where('id', '!=', $customer->id)
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower((string) $normalized)])
                    ->exists();
                if ($conflict) {
                    throw ValidationException::withMessages([
                        'name' => "Another active customer named \"{$normalized}\" already exists in this company.",
                    ]);
                }
            }

            if ($field === 'tax_no') {
                $conflict = Customer::where('company_id', $context->companyId)
                    ->where('is_active', true)
                    ->where('id', '!=', $customer->id)
                    ->where('tax_no', $normalized)
                    ->exists();
                if ($conflict) {
                    throw ValidationException::withMessages([
                        'tax_no' => "Another active customer already uses GSTIN {$normalized}.",
                    ]);
                }
            }

            $current = $customer->{$field};
            $currentComparable = is_numeric($current) && is_numeric($normalized)
                ? (float) $current === (float) $normalized
                : (string) ($current ?? '') === (string) $normalized;

            if (!$currentComparable) {
                $updates[$field] = $normalized;
                $changes[$field] = ['from' => $current, 'to' => $normalized];
            }
        }

        if ($updates === []) {
            throw ValidationException::withMessages([
                'changes' => 'No customer fields changed.',
            ]);
        }

        $currentAttrs = [];
        foreach ($allowed as $field) {
            $currentAttrs[$field] = $customer->{$field};
        }
        $projected = array_merge($currentAttrs, $updates);
        $missing = $skill->missingDetails($projected);

        $previewData = [
            'entity' => 'Customer Directory',
            'customer_id' => (int) $customer->id,
            'name' => (string) ($projected['name'] ?? $customer->name),
            'previous_name' => (string) $customer->name,
            'changes' => $changes,
            'customer_group_id' => $projected['customer_group_id'],
            'phone_number' => $projected['phone_number'],
            'wa_number' => $projected['wa_number'],
            'email' => $projected['email'],
            'tax_no' => $projected['tax_no'],
            'address' => $projected['address'],
            'city' => $projected['city'],
            'state' => $projected['state'],
            'postal_code' => $projected['postal_code'],
            'country' => $projected['country'],
            'credit_limit' => $projected['credit_limit'],
            'credit_days' => $projected['credit_days'],
            'search_alias' => $projected['search_alias'],
            'missing_details' => $missing['summary'],
        ];

        return new ActionPreviewResult(
            payload: [
                'customer_id' => (int) $customer->id,
                'updates' => $updates,
            ],
            preview: $previewData,
            sourceStateHash: self::computeSourceStateHash($context, $customer),
        );
    }

    public static function computeSourceStateHash(CompanyContext $context, Customer $customer): string
    {
        $taxProfile = DB::table('party_tax_profiles')
            ->where('company_id', $context->companyId)
            ->where('party_type', 'customer')
            ->where('party_id', $customer->id)
            ->first();

        $state = [
            'company_id' => $context->companyId,
            'customer_id' => (int) $customer->id,
            'updated_at' => $customer->updated_at?->toIso8601String(),
            'name' => (string) $customer->name,
            'tax_no' => (string) ($customer->tax_no ?? ''),
            'tax_profile_updated_at' => $taxProfile?->updated_at,
        ];

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }
}
