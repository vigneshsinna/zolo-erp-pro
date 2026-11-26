<?php

namespace App\Services\Warranty;

use App\Models\CompanyWarrantySetting;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\Warranty;
use App\Models\WarrantyClaimEvent;
use App\Services\Platform\CompanyContext;
use App\Support\Database\SchemaCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WarrantyService
{
    public function __construct(
        private readonly WarrantySettingsService $settings,
        private readonly WarrantyEligibilityService $eligibility,
    ) {
    }

    /** Atomically allocates a unique sequential warranty serial number scoped to the active company. */
    public function generateUniqueSerial(CompanyContext|int $company): string
    {
        $companyId = $this->settings->companyId($company);

        return DB::transaction(function () use ($companyId) {
            $cfg = CompanyWarrantySetting::class;
            $setting = $cfg::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first();

            if (!$setting) {
                $setting = $cfg::withoutGlobalScopes()->create(
                    ['company_id' => $companyId] + WarrantySettingsService::defaults()
                );
                $setting = $cfg::withoutGlobalScopes()->whereKey($setting->id)->lockForUpdate()->firstOrFail();
            }

            $prefix = trim((string) ($setting->serial_prefix ?? 'WRN-'));
            $padding = max(0, min(10, (int) ($setting->serial_padding ?? 6)));
            $next = max(1, (int) ($setting->serial_next_number ?? 1));

            for ($attempt = 0; $attempt < 50; $attempt++) {
                $number = $next + $attempt;
                $digits = $padding > 0 ? str_pad((string) $number, $padding, '0', STR_PAD_LEFT) : (string) $number;
                $candidate = $prefix . $digits;

                $exists = Warranty::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('serial_number', $candidate)
                    ->exists();

                if (!$exists) {
                    $setting->serial_next_number = $number + 1;
                    $setting->save();

                    return $candidate;
                }
            }

            $setting->serial_next_number = $next + 50;
            $setting->save();

            return $prefix . strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
        });
    }

    public function createWarranty(CompanyContext $context, array $data, ?int $actorId = null): Warranty
    {
        $cfg = $this->settings->forCompany($context);

        return DB::transaction(function () use ($context, $data, $actorId, $cfg) {
            $purchaseDate = !empty($data['purchase_date'])
                ? CarbonImmutable::parse((string) $data['purchase_date'])->toDateString()
                : now()->toDateString();

            $months = max(1, min(600, (int) ($data['warranty_months'] ?? $cfg->default_warranty_months ?: 12)));
            $expiryDate = !empty($data['expiry_date'])
                ? CarbonImmutable::parse((string) $data['expiry_date'])->toDateString()
                : CarbonImmutable::parse($purchaseDate)->addMonths($months)->toDateString();

            $serial = trim((string) ($data['serial_number'] ?? ''));
            if ($serial === '') {
                $serial = $this->generateUniqueSerial($context);
            }

            $customerId = !empty($data['customer_id']) ? (int) $data['customer_id'] : null;
            $retailerName = trim((string) ($data['retailer_name'] ?? ''));
            if ($customerId && $retailerName === '') {
                $retailerName = (string) (Customer::withoutGlobalScopes()
                    ->where('company_id', $context->companyId)
                    ->whereKey($customerId)
                    ->value('name') ?? '');
            }

            $endUserName = trim((string) ($data['end_user_name'] ?? ''));
            if ($endUserName === '') {
                $endUserName = $retailerName !== '' ? $retailerName : 'End User';
            }

            $candidateStatus = (string) ($data['status'] ?? Warranty::STATUS_ACTIVE);
            $status = in_array($candidateStatus, Warranty::STATUSES, true)
                ? $candidateStatus
                : Warranty::STATUS_ACTIVE;

            $specs = is_array($data['specs_json'] ?? null) ? $data['specs_json'] : [];

            $warranty = Warranty::withoutGlobalScopes()->create([
                'company_id' => $context->companyId,
                'branch_id' => $data['branch_id'] ?? $context->branchId,
                'sale_id' => $data['sale_id'] ?? null,
                'product_sale_id' => $data['product_sale_id'] ?? null,
                'sale_order_no' => $data['sale_order_no'] ?? null,
                'lab_no' => $data['lab_no'] ?? null,
                'product_id' => $data['product_id'] ?? null,
                'category_id' => $data['category_id'] ?? null,
                'product_name' => (string) ($data['product_name'] ?? 'Product'),
                'serial_number' => $serial,
                'batch_number' => $data['batch_number'] ?? null,
                'manufacturing_date' => !empty($data['manufacturing_date']) ? $data['manufacturing_date'] : null,
                'customer_id' => $customerId,
                'retailer_name' => $retailerName !== '' ? $retailerName : null,
                'end_user_name' => $endUserName,
                'end_user_phone' => $data['end_user_phone'] ?? null,
                'end_user_email' => $data['end_user_email'] ?? null,
                'end_user_address' => $data['end_user_address'] ?? null,
                'end_user_photo' => $data['end_user_photo'] ?? null,
                'specs_json' => !empty($specs) ? $specs : null,
                'purchase_date' => $purchaseDate,
                'warranty_months' => $months,
                'expiry_date' => $expiryDate,
                'status' => $status,
                'notes' => $data['notes'] ?? null,
                'claim_date' => $data['claim_date'] ?? null,
                'claim_notes' => $data['claim_notes'] ?? null,
                'created_by' => $actorId,
            ]);

            $this->logEvent($context, $warranty, null, $status, 'Warranty registered', $purchaseDate, $actorId);

            return $warranty;
        });
    }

    /**
     * Generates idempotent manufacturer warranty records for all warranty-eligible items on a Sale,
     * linking the billed Retailer (`sales.customer_id`) and the End User (`sales.end_user_*`).
     */
    public function createFromSale(Sale $sale, CompanyContext $context, array $options = [], ?int $actorId = null): Collection
    {
        $schema = app(SchemaCache::class);
        if (!$schema->hasTable(DB::connection(), 'warranties')) {
            return collect();
        }

        $cfg = $this->settings->forCompany($context);
        if (!$cfg->warranty_enabled) {
            return collect();
        }

        $sale->loadMissing(['customer', 'productSales.product.category']);

        $created = collect();
        $purchaseDate = $sale->created_at
            ? CarbonImmutable::parse($sale->created_at)->toDateString()
            : now()->toDateString();

        $globalSpecs = [];
        if (!empty($options['specs'])) {
            $decoded = is_string($options['specs']) ? json_decode($options['specs'], true) : $options['specs'];
            if (is_array($decoded)) {
                $globalSpecs = $decoded;
            }
        }

        foreach ($sale->productSales as $line) {
            $product = $line->product;
            if (!$product) {
                continue;
            }

            $decision = $this->eligibility->resolveForProduct($product, $context);
            if (!$decision['eligible']) {
                continue;
            }

            $alreadyExists = Warranty::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->where('sale_id', $sale->id)
                ->where('product_sale_id', $line->id)
                ->exists();

            if ($alreadyExists) {
                continue;
            }

            $lineSpecs = $globalSpecs;
            if (is_array($line->prescription_json)) {
                $lineSpecs = array_merge($lineSpecs, array_filter($line->prescription_json, fn ($v) => $v !== null && $v !== ''));
            }
            foreach (['sph', 'cyl', 'axis', 'base', 'addition', 'lr', 'dia'] as $rxCol) {
                $val = $line->getAttribute($rxCol);
                if ($val !== null && $val !== '') {
                    $lineSpecs[$rxCol] = $val;
                }
            }
            if (!empty($line->imei_number)) {
                $lineSpecs['imei_number'] = $line->imei_number;
            }
            if ((float) $line->qty > 1) {
                $lineSpecs['qty'] = (float) $line->qty;
            }

            $endUserName = trim((string) ($sale->end_user_name ?? ''));
            if ($endUserName === '') {
                $endUserName = trim((string) ($sale->shipping_name ?: $sale->billing_name ?: $sale->customer?->name ?: 'End User'));
            }

            $created->push($this->createWarranty($context, [
                'branch_id' => $context->branchId,
                'sale_id' => $sale->id,
                'product_sale_id' => $line->id,
                'sale_order_no' => $sale->customer_order_no ?: $sale->order_no ?: $sale->reference_no,
                'lab_no' => $sale->getAttribute('lab_no'),
                'product_id' => $product->id,
                'category_id' => $product->category_id,
                'product_name' => $product->name,
                'serial_number' => !empty($line->imei_number) ? null : null,
                'customer_id' => $sale->customer_id,
                'retailer_name' => $sale->customer?->name,
                'end_user_name' => $endUserName,
                'end_user_phone' => $sale->end_user_phone ?: $sale->shipping_phone ?: $sale->customer?->phone_number,
                'end_user_email' => $sale->end_user_email ?: $sale->shipping_email ?: $sale->customer?->email,
                'end_user_address' => $sale->end_user_address ?: $sale->shipping_address,
                'specs_json' => $lineSpecs,
                'purchase_date' => $purchaseDate,
                'warranty_months' => $decision['duration_months'],
                'status' => Warranty::STATUS_ACTIVE,
                'notes' => $sale->sale_note,
            ], $actorId));
        }

        return $created;
    }

    public function transitionClaimStatus(
        Warranty $warranty,
        CompanyContext $context,
        string $newStatus,
        ?string $remarks = null,
        ?string $claimDate = null,
        ?int $actorId = null
    ): Warranty {
        if ((int) $warranty->company_id !== $context->companyId) {
            throw ValidationException::withMessages(['warranty' => 'Warranty belongs to another company.']);
        }
        if (!in_array($newStatus, Warranty::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Unsupported warranty status.']);
        }

        return DB::transaction(function () use ($warranty, $context, $newStatus, $remarks, $claimDate, $actorId) {
            $locked = Warranty::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->lockForUpdate()
                ->findOrFail($warranty->id);

            $fromStatus = (string) $locked->status;
            $effectiveClaimDate = $claimDate ?: ($locked->claim_date?->toDateString() ?: now()->toDateString());

            $locked->status = $newStatus;
            if ($newStatus === Warranty::STATUS_UNDER_CLAIM && !$locked->claim_date) {
                $locked->claim_date = $effectiveClaimDate;
            } elseif ($claimDate) {
                $locked->claim_date = $claimDate;
            }
            if ($remarks !== null && trim($remarks) !== '') {
                $locked->claim_notes = trim($remarks);
            }
            $locked->save();

            $this->logEvent($context, $locked, $fromStatus, $newStatus, $remarks, now()->toDateString(), $actorId);

            return $locked->refresh();
        });
    }

    public function dashboardStats(CompanyContext $context): array
    {
        if (!app(SchemaCache::class)->hasTable(DB::connection(), 'warranties')) {
            return ['total_active' => 0, 'expiring_soon' => 0, 'under_claim' => 0, 'resolved' => 0, 'expired' => 0];
        }

        $today = now()->toDateString();
        $base = Warranty::withoutGlobalScopes()->where('company_id', $context->companyId);

        return [
            'total_active' => (clone $base)->where('status', Warranty::STATUS_ACTIVE)->whereDate('expiry_date', '>=', $today)->count(),
            'expiring_soon' => (clone $base)->expiringSoon(30)->count(),
            'under_claim' => (clone $base)->withClaims()->count(),
            'resolved' => (clone $base)->where('status', Warranty::STATUS_RESOLVED)->count(),
            'expired' => (clone $base)->where(function ($q) use ($today) {
                $q->where('status', Warranty::STATUS_EXPIRED)
                    ->orWhere(function ($q2) use ($today) {
                        $q2->where('status', Warranty::STATUS_ACTIVE)->whereDate('expiry_date', '<', $today);
                    });
            })->count(),
        ];
    }

    public function verificationToken(int $companyId, string $serialNumber): string
    {
        $key = (string) (config('app.key') ?: 'zolo-warranty-key');

        return substr(hash_hmac('sha256', $companyId . '|' . trim($serialNumber), $key), 0, 24);
    }

    public function isValidVerificationToken(int $companyId, string $serialNumber, string $token): bool
    {
        return hash_equals($this->verificationToken($companyId, $serialNumber), trim($token));
    }

    public function publicVerifyUrl(Warranty $warranty): string
    {
        return route('warranty.public.verify', [
            'serial' => $warranty->serial_number,
            'c' => $warranty->company_id,
            'sig' => $this->verificationToken((int) $warranty->company_id, (string) $warranty->serial_number),
        ]);
    }

    public function logEvent(
        CompanyContext $context,
        Warranty $warranty,
        ?string $fromStatus,
        string $toStatus,
        ?string $remarks,
        string $eventDate,
        ?int $actorId = null
    ): void {
        if (!app(SchemaCache::class)->hasTable(DB::connection(), 'warranty_claim_events')) {
            return;
        }

        WarrantyClaimEvent::withoutGlobalScopes()->create([
            'company_id' => $context->companyId,
            'warranty_id' => $warranty->id,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'remarks' => $remarks,
            'actor_id' => $actorId,
            'event_date' => $eventDate,
        ]);
    }
}
