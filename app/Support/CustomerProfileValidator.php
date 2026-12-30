<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Tax\Gstin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Single source of truth for mandatory ERP customer profile rules shared by
 * web customer forms (/customer/create, /customer/{id}/edit, POS modal) and AI customer intake.
 * Keeps GST registration status explicit: default Registered (GSTIN required) or Unregistered (no GSTIN).
 */
final class CustomerProfileValidator
{
    public const PHONE_REGEX = '/^\+?(?=(?:\D*\d){7,15}\D*$)[0-9 ().-]+$/D';

    /** @var list<string> Fields always required on full ERP customer create/edit. */
    public const MANDATORY_FIELDS = [
        'customer_group_id',
        'name',
        'phone_number',
        'wa_number',
        'email',
        'gst_registration_type',
        'address',
        'city',
        'state',
        'postal_code',
        'country',
        'credit_limit',
        'credit_days',
    ];

    /** @return list<string> Fields required for a given GST registration status. */
    public static function requiredFields(string $gstRegistrationType = 'registered'): array
    {
        $fields = self::MANDATORY_FIELDS;
        if ($gstRegistrationType !== 'unregistered') {
            $fields[] = 'tax_no';
        }

        return $fields;
    }

    /**
     * Resolve explicit registration type from input (defaulting to 'registered' so GSTIN stays mandatory
     * unless the user explicitly marks the customer as Unregistered).
     *
     * @param array<string, mixed> $input
     */
    public static function resolveRegistrationType(array $input, string $default = 'registered'): string
    {
        $raw = strtolower(trim((string) ($input['gst_registration_type'] ?? $input['_conversation_gst_status'] ?? '')));
        if (in_array($raw, ['unregistered', 'registered'], true)) {
            return $raw;
        }
        if ($raw === 'regular' || $raw === 'composition') {
            return 'registered';
        }

        return $default;
    }

    /**
     * Resolve existing customer's registration status from party_tax_profiles, falling back to tax_no presence.
     */
    public static function currentRegistrationType(object $customer): string
    {
        if (Schema::hasTable('party_tax_profiles') && !empty($customer->company_id) && !empty($customer->id)) {
            $profileType = DB::table('party_tax_profiles')
                ->where('company_id', $customer->company_id)
                ->where('party_type', 'customer')
                ->where('party_id', $customer->id)
                ->value('registration_type');
            if ($profileType !== null) {
                return $profileType === 'unregistered' ? 'unregistered' : 'registered';
            }
        }

        return filled($customer->tax_no ?? null) ? 'registered' : 'unregistered';
    }

    /**
     * Validation rules for web CustomerController::store() and update().
     * Note: credit_limit and credit_days accept 0 (unlimited credit / immediate due).
     *
     * @return array<string, array<int, mixed>|string>
     */
    public static function webRules(string $gstRegistrationType, ?int $ignoreCustomerId = null): array
    {
        $isRegistered = $gstRegistrationType !== 'unregistered';
        $uniquePhone = array_values(array_filter(
            CompanyUnique::rules('customers', $ignoreCustomerId),
            static fn ($rule): bool => $rule !== 'nullable'
        ));
        $gstinFormat = array_values(array_filter(
            Gstin::rule(),
            static fn ($rule): bool => $rule !== 'nullable'
        ));

        return [
            'customer_group_id' => ['required', 'integer', 'min:1'],
            'customer_name' => ['required', 'string', 'max:255'],
            'phone_number' => array_merge(['required', 'string', 'regex:'.self::PHONE_REGEX], $uniquePhone),
            'wa_number' => ['required', 'string', 'max:50', 'regex:'.self::PHONE_REGEX],
            'email' => ['required', 'email', 'max:100'],
            'gst_registration_type' => ['required', 'in:registered,unregistered'],
            'tax_no' => $isRegistered
                ? array_merge(['required'], $gstinFormat)
                : ['nullable', 'string', 'max:50'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['required', 'string', 'max:100'],
            'postal_code' => ['required', 'string', 'max:30'],
            'country' => ['required', 'string', 'max:100'],
            'credit_limit' => ['required', 'numeric', 'min:0'],
            'credit_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'search_alias' => ['nullable', 'string', 'max:100'],
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'customer_name.required' => 'Customer name is required.',
            'phone_number.required' => 'Phone number is required.',
            'phone_number.regex' => 'Enter a phone number with 7 to 15 digits.',
            'wa_number.required' => 'WhatsApp number is required.',
            'wa_number.regex' => 'Enter a WhatsApp number with 7 to 15 digits.',
            'email.required' => 'Email address is required.',
            'gst_registration_type.required' => 'Select GST Registered or Unregistered.',
            'gst_registration_type.in' => 'Select GST Registered or Unregistered.',
            'tax_no.required' => 'GSTIN is required when GST registration is Registered. Select Unregistered if the customer has no GSTIN.',
            'address.required' => 'Address is required.',
            'city.required' => 'City is required.',
            'state.required' => 'State is required.',
            'postal_code.required' => 'Postal code is required.',
            'country.required' => 'Country is required.',
            'credit_limit.required' => 'Credit limit is required (enter 0 for unlimited credit).',
            'credit_days.required' => 'Credit days is required (enter 0 for immediate due).',
        ];
    }
}
