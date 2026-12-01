<?php

namespace App\Services\ERP;

use App\Models\Company;
use App\Models\Product;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Shared ownership checks for the commercial engine; never accepts ownership from payloads. */
class CompanyWriteGuard
{
    public function context(?CompanyContext $context, ?int $actor): CompanyContext
    {
        return app(CompanyContextResolver::class)->forActor($context, $actor);
    }

    /** The company lock serializes reviewed stock/balance writers and account setup. */
    public function begin(CompanyContext $context, ?string $businessDate): string
    {
        app(CompanyContextResolver::class)->assertWriteAllowed($context);
        $company = Company::whereKey($context->companyId)->lockForUpdate()->firstOrFail();
        $date = $businessDate ?? CarbonImmutable::now($company->timezone)->toDateString();
        app(CompanyContextResolver::class)->assertPostingDate($context, $date);
        return $date;
    }

    public function owned(string $model, mixed $id, CompanyContext $context, string $field): Model
    {
        if (filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw ValidationException::withMessages([$field => 'Select a company-owned record.']);
        }
        $record = $model::query()->where('company_id', $context->companyId)->whereKey($id)->lockForUpdate()->first();
        if (!$record) {
            throw ValidationException::withMessages([$field => 'Select a company-owned record.']);
        }
        return $record;
    }

    public function warehouse(mixed $id, CompanyContext $context, int $actor, bool $selectedBranch = true): Warehouse
    {
        if (filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw ValidationException::withMessages(['warehouse_id' => 'Select a company-owned record.']);
        }
        // Resolve branch authorization below, so a denied branch remains an authorization failure.
        $query = Warehouse::withoutGlobalScope('request_company')->where('company_id', $context->companyId)->whereKey($id);
        if ($query->getQuery() instanceof \App\Support\Database\CompanyScopedBuilder) {
            $query->getQuery()->withoutCompanyScope();
        }
        $warehouse = $query->lockForUpdate()->first();
        if (!$warehouse) {
            throw ValidationException::withMessages(['warehouse_id' => 'Select a company-owned record.']);
        }
        if ($selectedBranch && (int) $warehouse->branch_id !== $context->branchId) {
            throw ValidationException::withMessages(['warehouse_id' => 'Warehouse is outside the selected branch.']);
        }
        $conn = DB::connection();
        $schema = app(\App\Support\Database\SchemaCache::class);
        if ($schema->hasColumn($conn, 'company_user_branches', 'allowed_warehouse_ids_json')) {
            $rawAllowed = DB::table('company_user_branches')
                ->where('company_id', $context->companyId)
                ->where('user_id', $actor)
                ->where('branch_id', (int) $warehouse->branch_id)
                ->value('allowed_warehouse_ids_json');
            if ($rawAllowed !== null) {
                $allowedIds = array_map('intval', json_decode((string) $rawAllowed, true) ?: []);
                if (!in_array((int) $warehouse->id, $allowedIds, true)) {
                    throw new \Illuminate\Auth\Access\AuthorizationException('Warehouse access denied for your user seat.');
                }
            }
        }
        app(CompanyContextResolver::class)->resolve($actor, $context->companyId, $warehouse->branch_id, $context->financialYearId);
        return $warehouse;
    }

    public function product(array &$line, CompanyContext $context, string $unitField): Product
    {
        $lines = [$line];
        $products = $this->products($lines, $context, $unitField);
        $line = $lines[0];
        return $products->get($line['product_id']);
    }

    /** Validate a document's product/unit references with ordered locks and no cross-request cache. */
    public function products(array &$lines, CompanyContext $context, string $unitField): \Illuminate\Database\Eloquent\Collection
    {
        foreach ($lines as $line) {
            if (filter_var($line['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw ValidationException::withMessages(['items.product_id' => 'Select a company-owned record.']);
            }
        }
        $products = Product::where('company_id', $context->companyId)->whereIn('id', array_column($lines, 'product_id'))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $fallbackUnit = null;
        foreach ($lines as &$line) {
            $product = $products->get($line['product_id']);
            if (!$product) {
                throw ValidationException::withMessages(['items.product_id' => 'Select a company-owned record.']);
            }
            $line[$unitField] ??= $product->unit_id ?: ($fallbackUnit ??= Unit::where('company_id', $context->companyId)->orderBy('id')->value('id'));
            if (filter_var($line[$unitField], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw ValidationException::withMessages(['items.'.$unitField => 'Select a company-owned record.']);
            }
            foreach (['product_batch_id', 'variant_id'] as $field) {
                if (empty($line[$field])) {
                    $line[$field] = null;
                    continue;
                }
                $query = $field === 'product_batch_id'
                    ? DB::table('product_batches')->where('id', $line[$field])->where('product_id', $product->id)
                    : DB::table('product_variants')->where('variant_id', $line[$field])->where('product_id', $product->id);
                $reference = $query->lockForUpdate()->first();
                if (!$reference) {
                    throw ValidationException::withMessages(['items.'.$field => 'The reference must belong to the selected product.']);
                }
                if ($field === 'product_batch_id' && isset($reference->batch_no)) {
                    if (isset($line['batch']) && !is_array($line['batch'])) {
                        throw ValidationException::withMessages(['items.batch' => 'Use a batch object.']);
                    }
                    foreach ([$line['batch']['batch_no'] ?? null, $line['batch_no'] ?? null] as $name) {
                        if ($name !== null && (string) $name !== (string) $reference->batch_no) {
                            throw ValidationException::withMessages(['items.product_batch_id' => 'Batch ID and lot name must identify the same lot.']);
                        }
                    }
                    $line['batch'] = ['batch_no' => $reference->batch_no] + ($line['batch'] ?? []);
                }
            }
        }
        unset($line);
        $unitIds = array_unique(array_column($lines, $unitField));
        $units = Unit::where('company_id', $context->companyId)->whereIn('id', $unitIds)->orderBy('id')->lockForUpdate()->get();
        if ($units->count() !== count($unitIds)) {
            throw ValidationException::withMessages(['items.'.$unitField => 'Select a company-owned record.']);
        }
        // Serials, batches and projection ownership are validated by InventoryMovementService.
        return $products;
    }

    public function businessDate(array $data): ?string
    {
        $date = $data['business_date'] ?? $data['payment_at'] ?? $data['created_at'] ?? null;
        foreach (['business_date', 'payment_at', 'created_at'] as $field) {
            if (isset($data[$field]) && $data[$field] !== $date) {
                throw ValidationException::withMessages(['business_date' => 'Document and posting dates must agree.']);
            }
        }
        if ($date !== null && !is_string($date)) {
            throw ValidationException::withMessages(['business_date' => 'Use a YYYY-MM-DD business date.']);
        }
        return $date;
    }

    public function paymentAccount(array $data, CompanyContext $context): int
    {
        if (!in_array($data['paying_method'] ?? 'Cash', ['Cash', 'Bank', 'Cheque', 'Credit Card'], true)) {
            throw ValidationException::withMessages(['paying_method' => 'This payment method requires its reviewed company-owned settlement path.']);
        }
        $id = $data['account_id'] ?? \App\Models\Account::where('company_id', $context->companyId)->orderBy('id')->value('id');
        $account = $this->owned(\App\Models\Account::class, $id, $context, 'account_id');
        if (array_key_exists('is_active', $account->getAttributes()) && !$account->is_active) {
            throw ValidationException::withMessages(['account_id' => 'Select an active company-owned account.']);
        }
        return $account->id;
    }

    public function rejectUnscopedReferences(array $data): void
    {
        foreach (['coupon_id', 'cash_register_id', 'table_id', 'service_id', 'waiter_id', 'installment_id'] as $field) {
            if (!empty($data[$field])) {
                throw ValidationException::withMessages([$field => 'This reference requires its company-owned operational path.']);
            }
        }
    }
}
