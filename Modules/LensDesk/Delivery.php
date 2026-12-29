<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Models\Product;
use App\Services\Commercial\PostingAccounts;
use App\Services\ERP\CompanyWriteGuard;
use App\Services\ERP\ProductMasterService;
use App\Services\Platform\CompanyContextResolver;
use App\Services\Tax\GstSetupService;
use App\Support\LedgerAmount;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Delivery extends \App\Http\Controllers\CommercialController
{
    public const CODE = 'LD-DELIVERY';

    public function preview(Request $request, string $kind)
    {
        return $this->withDelivery($request, $kind, fn () => parent::preview($request, $kind));
    }

    public function store(Request $request, string $kind, bool $legacy = false)
    {
        return $this->withDelivery($request, $kind, fn () => parent::store($request, $kind, $legacy));
    }

    public function replace(Request $request, string $kind, int $id)
    {
        return $this->withDelivery($request, $kind, fn () => parent::replace($request, $kind, $id));
    }

    public function setup(Request $request, ProductMasterService $master, GstSetupService $gst)
    {
        $ctx = Access::context($request, 'products-add');
        app(CompanyWriteGuard::class)->context($ctx, $request->user()->id);
        app(CompanyContextResolver::class)->assertWriteAllowed($ctx);
        $data = $request->validate([
            'hsn_code' => 'required|string|regex:/^99[0-9]{4}$/D',
            'tax_category_id' => 'required|integer|min:1',
            'unit_id' => 'required|integer|min:1',
            'category_id' => 'required|integer|min:1',
        ]);
        DB::transaction(function () use ($ctx, $data, $master, $gst) {
            $gst->validateCode($data['hsn_code'], 'sac');
            $product = $master->create([
                'type' => 'service', 'name' => 'Delivery charges', 'code' => self::CODE,
                'price' => 0, 'cost' => 0, 'barcode_symbology' => 'C128',
                'unit_id' => $data['unit_id'], 'sale_unit_id' => $data['unit_id'],
                'purchase_unit_id' => $data['unit_id'], 'category_id' => $data['category_id'],
            ], ['type' => 'service', 'tax_category_id' => $data['tax_category_id'], 'hsn_code' => $data['hsn_code']], $ctx);
            $gst->ensureCode($ctx->companyId, $data['hsn_code'], 'sac', $product->name);
        });
        return response()->json(['success' => true]);
    }

    // GST freight must be a classified service. Both preview and posting use
    // the same company product and the ERP's tax engine, including rounding.
    private function withDelivery(Request $request, string $kind, Closure $next)
    {
        if (!$request->boolean('lensdesk_delivery') || $kind !== 'sale'
            || $request->boolean('is_non_gst') || $request->input('bill_type') === 'non_gst'
            || !config('compliance.enabled')) {
            return $next();
        }
        $ctx = Access::context($request, 'sales-add');
        $date = app(CompanyWriteGuard::class)->businessDate($request->all()) ?? today()->toDateString();
        if (!DB::table('tax_registrations')->where('company_id', $ctx->companyId)
            ->where('branch_id', $ctx->branchId)->where('status', 'active')
            ->where('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))->exists()) {
            throw ValidationException::withMessages(['gst' => 'Set up company GST registration for this branch and bill date.']);
        }
        if (!$request->filled('shipping_cost')) return $next();
        $request->validate(['shipping_cost' => 'numeric|min:0|max:1000000000|decimal:0,4',
            'items' => 'required|array|list|min:1|max:500', 'items.*' => 'array']);
        $amount = LedgerAmount::units($request->input('shipping_cost'));
        if (!$amount) {
            $request->merge(['shipping_cost' => 0]);
            return $next();
        }

        $items = $request->input('items');
        $service = Product::forCompany($ctx)->forBill('sale')->where('is_active', true)
            ->where('code', self::CODE)->where('type', 'service')->first();
        if (!$service || !$service->tax_category_id || !$service->hsn_code) {
            throw ValidationException::withMessages(['shipping_cost' =>
                'Set up GST delivery with an approved SAC and tax category before saving.']);
        }
        // Report missing delivery mapping during review, before attempting a journal.
        try {
            app(PostingAccounts::class)->account('shipping_income', $ctx, (int) $request->user()->id);
        } catch (ValidationException | \InvalidArgumentException) {
            throw ValidationException::withMessages(['shipping_cost' =>
                'Check the Delivery income mapping. An administrator must map freight to one active revenue leaf account, then review this bill again.']);
        }
        $hits = array_keys(array_filter($items, fn ($line) => (int) ($line['product_id'] ?? 0) === $service->id));
        if ($hits) {
            // The ERP submits its preview lines again. Never add a second fee.
            $last = array_key_last($items);
            if ($request->route()->getActionMethod() === 'preview' || $hits !== [$last]
                || count($items) < 2 || !empty($items[$last]['order_item_id'])
                || !empty($items[$last]['material_sources'])) {
                throw ValidationException::withMessages(['shipping_cost' => 'Use either the delivery line or the shipping fields once.']);
            }
            array_pop($items);
        }
        $items[] = ['product_id' => $service->id, 'qty' => 1, 'net_unit_price' => LedgerAmount::decimal($amount),
            'sale_unit_id' => $service->sale_unit_id ?: $service->unit_id];
        $request->merge(['shipping_cost' => 0, 'items' => $items]);
        $request->attributes->set(self::class, [$ctx->companyId, $service->id, $amount]);
        try {
            return $next();
        } finally {
            $request->attributes->remove(self::class);
        }
    }
}
