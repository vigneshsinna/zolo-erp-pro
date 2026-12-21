<?php

namespace App\Services\Platform;

use App\Models\Company;
use App\Models\Platform\CompanyLicense;
use App\Models\Platform\CompanyLicenseAudit;
use App\Models\Platform\SaasPlan;
use App\Models\Platform\SaasRegistrationOrder;
use App\Models\User;
use App\Services\Industry\IndustryCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Self-service tenant onboarding: validates business vertical, admin credentials, and SaaS plan.
 * Trial plans provision immediately; paid plans require verified Razorpay payment before tenant creation.
 */
class TenantRegistrationService
{
    public function __construct(
        private CompanyDirectoryService $directory,
        private LicenseService $licenses,
    ) {
    }

    public function isTrialPlan(SaasPlan $plan): bool
    {
        return $plan->code === 'trial' || $plan->billing_cycle === 'trial' || (float) $plan->price <= 0;
    }

    /** @return array{key: ?string, secret: ?string} */
    public function resolveRazorpayCredentials(): array
    {
        $key = config('services.razorpay.key') ?: env('RAZORPAY_KEY');
        $secret = config('services.razorpay.secret') ?: env('RAZORPAY_SECRET');
        if (!empty($key) && !empty($secret)) {
            return ['key' => trim((string) $key), 'secret' => trim((string) $secret)];
        }

        try {
            if (Schema::hasTable('external_services')) {
                $service = DB::table('external_services')->where('name', 'Razorpay')->first();
                if ($service && !empty($service->details)) {
                    $cred = explode(';', $service->details);
                    if (isset($cred[1]) && str_contains($cred[1], ',')) {
                        [$k, $s] = explode(',', $cred[1], 2);
                        if (trim($k) !== '' && trim($s) !== '') {
                            return ['key' => trim($k), 'secret' => trim($s)];
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable('general_settings')) {
                $general = DB::table('general_settings')->first();
                if ($general && !empty($general->razorpay_key) && !empty($general->razorpay_secret)) {
                    return ['key' => trim((string) $general->razorpay_key), 'secret' => trim((string) $general->razorpay_secret)];
                }
            }
        } catch (\Throwable) {
        }

        return ['key' => null, 'secret' => null];
    }

    /**
     * Validate self-registration input and either provision a trial tenant immediately
     * or create a pending Razorpay registration order for payment completion.
     *
     * @return array<string, mixed>
     */
    public function startRegistration(array $input): array
    {
        $this->licenses->ensurePlansSeeded();

        $validated = Validator::make($input, [
            'legal_name' => 'required|string|max:255',
            'trade_name' => 'nullable|string|max:255',
            'industry' => ['required', Rule::in(array_keys(IndustryCatalog::SUBTYPES))],
            'subtype' => 'nullable|string|max:50',
            'state_code' => 'nullable|string|max:20',
            'gstin' => 'nullable|string|max:30',
            'name' => ['required', 'string', 'max:255', Rule::unique('users', 'name')->where('is_deleted', false)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->where('is_deleted', false)],
            'phone_number' => 'required|string|max:50',
            'password' => 'required|string|min:8|max:100|confirmed',
            'saas_plan' => 'required|string|max:50',
        ], [
            'legal_name.required' => 'Business / company name is required.',
            'industry.required' => 'Please select your business vertical.',
            'saas_plan.required' => 'Please select a subscription plan.',
        ])->validate();

        $subtypes = IndustryCatalog::SUBTYPES[$validated['industry']];
        $subtype = ($validated['subtype'] ?? null) ?: array_key_first($subtypes);
        if (!array_key_exists($subtype, $subtypes)) {
            throw ValidationException::withMessages(['subtype' => 'Select a valid business type for this vertical.']);
        }
        $validated['subtype'] = $subtype;

        $plan = SaasPlan::where('code', $validated['saas_plan'])
            ->where('is_active', true)
            ->first();
        if (!$plan) {
            throw ValidationException::withMessages(['saas_plan' => 'Selected subscription plan is not available.']);
        }

        if ($this->isTrialPlan($plan)) {
            $result = DB::transaction(function () use ($validated, $plan) {
                $passwordHash = Hash::make($validated['password']);
                $order = SaasRegistrationOrder::create([
                    'order_token' => Str::random(40),
                    'legal_name' => $validated['legal_name'],
                    'trade_name' => $validated['trade_name'] ?? null,
                    'industry' => $validated['industry'],
                    'subtype' => $validated['subtype'],
                    'state_code' => $validated['state_code'] ?? null,
                    'gstin' => !empty($validated['gstin']) ? strtoupper(trim((string) $validated['gstin'])) : null,
                    'admin_name' => $validated['name'],
                    'admin_email' => $validated['email'],
                    'admin_phone' => $validated['phone_number'],
                    'password_hash' => $passwordHash,
                    'saas_plan_id' => $plan->id,
                    'billing_cycle' => 'trial',
                    'amount' => 0,
                    'currency_code' => $plan->currency_code ?: 'INR',
                    'payment_gateway' => 'free_trial',
                    'status' => 'completed',
                    'paid_at' => now(),
                    'completed_at' => now(),
                ]);

                $provisioned = $this->provisionTenantFromOrder($order, $plan, 'trial', 'trial', 'Self-registered (Free Trial)');
                $order->forceFill([
                    'company_id' => $provisioned['company']->id,
                    'user_id' => $provisioned['user']->id,
                ])->save();

                return $provisioned + ['order' => $order->fresh()];
            });

            return ['requires_payment' => false] + $result;
        }

        // Paid plan: must create a Razorpay order and NEVER provision user/company until payment succeeds.
        $creds = $this->resolveRazorpayCredentials();
        if (empty($creds['key']) || empty($creds['secret'])) {
            throw ValidationException::withMessages([
                'saas_plan' => 'Razorpay payment gateway is not configured. Choose the Free Trial plan or configure RAZORPAY_KEY and RAZORPAY_SECRET.',
            ]);
        }

        $amountMinor = (int) round(((float) $plan->price) * 100);
        if ($amountMinor <= 0) {
            throw ValidationException::withMessages(['saas_plan' => 'Invalid paid plan price.']);
        }

        $order = SaasRegistrationOrder::create([
            'order_token' => Str::random(40),
            'legal_name' => $validated['legal_name'],
            'trade_name' => $validated['trade_name'] ?? null,
            'industry' => $validated['industry'],
            'subtype' => $validated['subtype'],
            'state_code' => $validated['state_code'] ?? null,
            'gstin' => !empty($validated['gstin']) ? strtoupper(trim((string) $validated['gstin'])) : null,
            'admin_name' => $validated['name'],
            'admin_email' => $validated['email'],
            'admin_phone' => $validated['phone_number'],
            'password_hash' => Hash::make($validated['password']),
            'saas_plan_id' => $plan->id,
            'billing_cycle' => $plan->billing_cycle ?: 'monthly',
            'amount' => (float) $plan->price,
            'currency_code' => $plan->currency_code ?: 'INR',
            'payment_gateway' => 'razorpay',
            'status' => 'pending',
        ]);

        try {
            $razorpayOrderId = $this->createRazorpayOrder(
                $creds['key'],
                $creds['secret'],
                $amountMinor,
                $order->currency_code,
                'zolo_reg_' . $order->id,
                [
                    'order_token' => $order->order_token,
                    'plan_code' => $plan->code,
                    'admin_email' => $order->admin_email,
                    'industry' => $order->industry,
                ]
            );
        } catch (\Throwable $e) {
            $order->forceFill(['status' => 'failed', 'failure_reason' => mb_substr($e->getMessage(), 0, 500)])->save();
            throw ValidationException::withMessages([
                'payment' => 'Unable to initialize Razorpay checkout: ' . $e->getMessage(),
            ]);
        }

        $order->forceFill(['razorpay_order_id' => $razorpayOrderId])->save();

        return [
            'requires_payment' => true,
            'order' => $order->fresh('plan'),
            'plan' => $plan,
            'razorpay_key' => $creds['key'],
            'amount_minor' => $amountMinor,
        ];
    }

    /**
     * Verify Razorpay HMAC-SHA256 payment signature and provision tenant + admin + active license atomically.
     *
     * @return array{user: User, company: Company, license: CompanyLicense, order: SaasRegistrationOrder}
     */
    public function completePaidRegistration(
        string $orderToken,
        string $razorpayOrderId,
        string $razorpayPaymentId,
        string $razorpaySignature
    ): array {
        $creds = $this->resolveRazorpayCredentials();
        if (empty($creds['secret'])) {
            throw ValidationException::withMessages(['payment' => 'Razorpay secret is not configured.']);
        }

        return DB::transaction(function () use ($orderToken, $razorpayOrderId, $razorpayPaymentId, $razorpaySignature, $creds) {
            $order = SaasRegistrationOrder::where('order_token', $orderToken)->lockForUpdate()->firstOrFail();

            if ($order->status === 'completed' && $order->user_id && $order->company_id) {
                if ($order->razorpay_payment_id === $razorpayPaymentId) {
                    return [
                        'user' => User::findOrFail($order->user_id),
                        'company' => Company::findOrFail($order->company_id),
                        'license' => CompanyLicense::where('company_id', $order->company_id)->firstOrFail(),
                        'order' => $order,
                    ];
                }
                throw ValidationException::withMessages(['payment' => 'This registration order has already been paid.']);
            }

            if ($order->razorpay_order_id !== $razorpayOrderId) {
                $order->forceFill(['status' => 'failed', 'failure_reason' => 'Order ID mismatch.'])->save();
                throw ValidationException::withMessages(['payment' => 'Razorpay order ID mismatch.']);
            }

            $expectedSignature = hash_hmac('sha256', $razorpayOrderId . '|' . $razorpayPaymentId, $creds['secret']);
            if (!hash_equals($expectedSignature, $razorpaySignature)) {
                $order->forceFill(['status' => 'failed', 'failure_reason' => 'Invalid payment signature.'])->save();
                throw ValidationException::withMessages(['payment' => 'Razorpay payment verification failed.']);
            }

            if (User::where('is_deleted', false)->where('email', $order->admin_email)->exists()
                || User::where('is_deleted', false)->where('name', $order->admin_name)->exists()) {
                throw ValidationException::withMessages(['email' => 'An account with this name or email was already created.']);
            }

            $plan = SaasPlan::findOrFail($order->saas_plan_id);
            $cycle = $order->billing_cycle ?: ($plan->billing_cycle ?: 'monthly');
            $provisioned = $this->provisionTenantFromOrder(
                $order,
                $plan,
                'active',
                $cycle,
                'Self-registered · Razorpay Payment ' . $razorpayPaymentId
            );

            $order->forceFill([
                'razorpay_payment_id' => $razorpayPaymentId,
                'razorpay_signature' => $razorpaySignature,
                'status' => 'completed',
                'failure_reason' => null,
                'company_id' => $provisioned['company']->id,
                'user_id' => $provisioned['user']->id,
                'paid_at' => now(),
                'completed_at' => now(),
            ])->save();

            return $provisioned + ['order' => $order->fresh()];
        });
    }

    /** @return array{user: User, company: Company, license: CompanyLicense} */
    private function provisionTenantFromOrder(
        SaasRegistrationOrder $order,
        SaasPlan $plan,
        string $licenseStatus,
        string $billingCycle,
        string $notes
    ): array {
        $this->ensureAdminRoleExists();

        $userAttributes = [
            'name' => $order->admin_name,
            'email' => $order->admin_email,
            'phone' => $order->admin_phone,
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
            'password' => $order->password_hash,
        ];
        if (Schema::hasColumn('users', 'company_name')) {
            $userAttributes['company_name'] = $order->legal_name;
        }
        $user = User::create($userAttributes);

        $timezone = config('app.timezone', 'Asia/Kolkata') ?: 'Asia/Kolkata';
        $today = CarbonImmutable::now($timezone);
        $fyStart = $today->month >= 4 ? $today->setDate($today->year, 4, 1) : $today->setDate($today->year - 1, 4, 1);

        $companyInput = [
            'legal_name' => $order->legal_name,
            'trade_name' => $order->trade_name ?: null,
            'code' => '',
            'industry' => $order->industry,
            'subtype' => $order->subtype,
            'state_code' => $order->state_code ?: null,
            'timezone' => $timezone,
            'fy_start' => $fyStart->toDateString(),
            'fy_end' => $fyStart->addYear()->subDay()->toDateString(),
        ];
        if (Schema::hasColumn('companies', 'phone')) {
            $companyInput['phone'] = $order->admin_phone;
            $companyInput['email'] = $order->admin_email;
        }
        if (!empty($order->gstin)) {
            $companyInput['gstin'] = $order->gstin;
            $companyInput['registration_type'] = 'regular';
        }

        $company = $this->directory->createCompany((int) $user->id, $companyInput);

        if (Schema::hasColumn('companies', 'owner_user_id')) {
            $company->forceFill(['owner_user_id' => $user->id])->save();
        }

        $cuUpdate = ['is_default' => true, 'updated_at' => now()];
        if (Schema::hasColumn('company_user', 'seat_type')) {
            $cuUpdate['seat_type'] = 'tenant_admin';
        }
        DB::table('company_user')
            ->where('company_id', $company->id)
            ->where('user_id', $user->id)
            ->update($cuUpdate);

        $license = $this->licenses->assignPlan($company->id, $plan->code, [
            'status' => $licenseStatus,
            'billing_cycle' => $billingCycle,
            'notes' => $notes,
        ], (int) $user->id);

        if (Schema::hasTable('company_license_audits')) {
            CompanyLicenseAudit::create([
                'company_id' => $company->id,
                'saas_plan_id' => $plan->id,
                'actor_id' => $user->id,
                'action' => $licenseStatus === 'trial' ? 'self_registered_trial' : 'self_registered_paid',
                'summary' => "Customer self-registered ({$order->industry}/{$order->subtype}) on {$plan->name}",
                'after_json' => [
                    'order_token' => $order->order_token,
                    'payment_gateway' => $order->payment_gateway,
                    'razorpay_payment_id' => $order->razorpay_payment_id,
                    'admin_email' => $order->admin_email,
                ],
                'created_at' => now(),
            ]);
        }

        return ['user' => $user, 'company' => $company, 'license' => $license];
    }

    protected function createRazorpayOrder(
        string $key,
        string $secret,
        int $amountMinor,
        string $currency,
        string $receipt,
        array $notes
    ): string {
        if (config('services.razorpay.fake_orders')) {
            return 'order_test_' . Str::random(14);
        }

        $api = new \Razorpay\Api\Api($key, $secret);
        $order = $api->order->create([
            'receipt' => $receipt,
            'amount' => $amountMinor,
            'currency' => $currency,
            'notes' => $notes,
        ]);

        return (string) $order['id'];
    }

    private function ensureAdminRoleExists(): void
    {
        if (Schema::hasTable('roles') && !DB::table('roles')->where('id', 1)->exists()) {
            DB::table('roles')->insert([
                'id' => 1,
                'name' => 'Admin',
                'guard_name' => 'web',
                'is_active' => true,
            ]);
        }
    }
}
