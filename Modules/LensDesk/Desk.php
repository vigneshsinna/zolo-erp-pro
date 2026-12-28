<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Http\Controllers\OpticalOrderSheetController;
use App\Models\Product;
use App\Models\Customer;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\Commercial\CommercialPermission;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Platform\CompanyContext;
use App\Support\LedgerAmount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class Desk
{
    public function __construct(private OpticalOrderSheetController $sheet) {}

    public function preference(Request $request): JsonResponse
    {
        $ctx = Access::context($request);
        $mode = $request->validate(['mode' => 'required|in:simple,default'])['mode'];
        DB::table('lens_desk_preferences')->upsert([[
            'company_id' => $ctx->companyId, 'user_id' => $request->user()->id,
            'mode' => $mode, 'created_at' => now(), 'updated_at' => now(),
        ]], ['company_id', 'user_id'], ['mode', 'updated_at']);
        return response()->json(['mode' => $mode]);
    }

    public function create(Request $request): View
    {
        $ctx = Access::context($request);
        $permissions = app(CommercialPermission::class)->allowed(
            ['products-edit', 'warehouse-stock-report', 'purchases-index'], $ctx, (int) $request->user()->id
        );
        return view('lensdesk::create', $this->sheet->index($request)->getData() + [
            'draftScope' => implode('-',[$ctx->companyId,$ctx->branchId,$ctx->financialYearId,$request->user()->id]),
            'canReceive' => Access::table('settings',$ctx)->value('receiving')
                && app(CommercialPermission::class)->allows('purchases-edit',$ctx,(int)$request->user()->id),
            'permissions' => $permissions,
            'suppliers' => in_array('purchases-index', $permissions, true)
                ? Supplier::forCompany($ctx)->where('is_active', true)->orderBy('name')->pluck('name', 'id') : [],
        ]);
    }

    public function paper(Request $request): View
    {
        Access::context($request);
        return view('lensdesk::paper');
    }

    private function rates(CompanyContext $ctx, int $customer, string $date, array $ids): \Illuminate\Support\Collection
    {
        if (!$customer) {
            return collect();
        }
        Customer::forCompany($ctx)->where('is_active', true)->findOrFail($customer);
        return Access::table('customer_prices', $ctx)->where('customer_id', $customer)
            ->whereIn('product_id', $ids)->where('starts', '<=', $date)->where('ends', '>=', $date)
            ->pluck('rate', 'product_id');
    }

    public function quote(Request $request): JsonResponse
    {
        $ctx = Access::context($request, 'sales-add');
        $v = $request->validate([
            'customer' => 'required|integer|min:1', 'date' => 'required|date_format:Y-m-d',
            'products' => 'required|array|list|max:51', 'products.*' => 'required|integer|min:1',
        ]);
        $rates = $this->rates($ctx, (int) $v['customer'], $v['date'], $v['products']);
        $prices = Product::forCompany($ctx)->forBill('sale')->where('is_active',true)
            ->whereIn('id',$v['products'])->pluck('price','id');
        abort_unless($prices->count() === count(array_unique($v['products'])),422);
        return response()->json($prices->map(fn ($price,$id) => [
            'price'=>$price, 'rate'=>$rates[$id] ?? $price, 'special'=>isset($rates[$id]),
        ]));
    }

    public function blanks(Request $request): JsonResponse
    {
        $ctx = Access::context($request, 'warehouse-stock-report');
        $v = $request->validate(['eye'=>'required|in:R,L', 'warehouse'=>'required|integer', 'q'=>'nullable|string|max:75']);
        $warehouse = Warehouse::forCompany($ctx)->where('branch_id',$ctx->branchId)
            ->where('is_active',true)->findOrFail($v['warehouse']);
        $like = '%'.addcslashes($v['q'] ?? '', '%_\\').'%';
        $rows = DB::table('lens_desk_skus as s')->join('products as p','p.id','=','s.product_id')
            ->where('s.company_id',$ctx->companyId)->where('p.company_id',$ctx->companyId)
            ->where('s.eye',$v['eye'])->where('p.is_active',true)
            ->where(fn ($q) => $q->where('p.code','like',$like)->orWhere('s.brand','like',$like)
                ->orWhere('s.lens','like',$like)->orWhere('s.base','like',$like)->orWhere('s.addition','like',$like))
            ->orderBy('p.code')->limit(40)->get(['s.*','p.code']);
        $products = Product::forCompany($ctx)->whereIn('id',$rows->pluck('product_id'))->get();
        $stock = app(InventoryAvailabilityService::class)->forCatalogBatch($ctx,$products,[$warehouse->id]);
        return response()->json($rows->map(function ($r) use ($stock) {
            $s = $stock[$r->product_id] ?? [];
            $available = ($s['unreconciled'] ?? false) ? 'Check ledger'
                : LedgerAmount::decimal(($s['on_hand'] ?? 0) - ($s['reserved'] ?? 0));
            return ['id'=>$r->id, 'label'=>"$r->code · $r->brand $r->lens · Base $r->base · ADD $r->addition · $r->eye · $available"];
        }));
    }

    public function catalog(Request $request): JsonResponse
    {
        $ctx = Access::context($request);
        $request->validate(['date' => 'required|date_format:Y-m-d', 'customer' => 'nullable|integer',
            'warehouse' => 'required|integer', 'q' => 'nullable|string|max:100']);
        $warehouse = Warehouse::forCompany($ctx)->where('branch_id', $ctx->branchId)
            ->where('is_active', true)->findOrFail($request->integer('warehouse'));
        $data = $this->sheet->products($request)->getData(true);
        $ids = array_column($data['items'], 'id');
        $rates = $this->rates($ctx, $request->integer('customer'), $request->date, $ids);
        $stock = null;
        if (app(CommercialPermission::class)->allows('warehouse-stock-report', $ctx, (int) $request->user()->id)) {
            $stock = app(InventoryAvailabilityService::class)->forCatalogBatch(
                $ctx, Product::forCompany($ctx)->whereIn('id', $ids)->get(), [$warehouse->id]
            );
        }
        foreach ($data['items'] as &$item) {
            $item['rate'] = $rates[$item['id']] ?? $item['price'];
            $item['special'] = isset($rates[$item['id']]);
            if ($stock !== null) {
                $s = $stock[$item['id']] ?? [];
                $item['available'] = ($s['unreconciled'] ?? false) ? 'Check ledger'
                    : LedgerAmount::decimal(($s['on_hand'] ?? 0) - ($s['reserved'] ?? 0));
            }
        }
        return response()->json($data);
    }

    public function store(Request $request): JsonResponse
    {
        $ctx = Access::context($request, 'sales-add');
        $v = $request->validate([
            'token' => 'required|uuid', 'customer' => 'required|integer|min:1',
            'date' => 'required|date_format:Y-m-d', 'warehouse' => 'required|integer|min:1',
            'party' => 'nullable|string|max:120', 'remarks' => 'nullable|string|max:1000',
            'lines' => 'required|array|list|min:1|max:50',
            'lines.*' => 'array:product,source,supplier,rate,reason,dia,coating,eyes',
            'lines.*.product' => 'required|integer|min:1',
            'lines.*.source' => 'required|in:in-house,third-party',
            'lines.*.supplier' => 'nullable|integer|min:1',
            'lines.*.rate' => ['required','regex:/^\d{1,8}(\.\d{1,4})?$/D'],
            'lines.*.reason' => 'nullable|string|max:200',
            'lines.*.dia' => 'nullable|string|max:16', 'lines.*.coating' => 'nullable|string|max:120',
            'lines.*.eyes' => 'required|array:re,le|min:1',
            'lines.*.eyes.*' => 'required|array:sph,cyl,axis,addition,blank',
            'lines.*.eyes.*.sph' => 'required|string|max:12',
            'lines.*.eyes.*.cyl' => 'nullable|string|max:12',
            'lines.*.eyes.*.addition' => 'nullable|string|max:12',
            'lines.*.eyes.*.axis' => 'nullable|string|max:6',
            'lines.*.eyes.*.blank' => 'nullable|integer|min:1',
        ]);
        $actor = (int) $request->user()->id;
        return DB::transaction(function () use ($v, $ctx, $actor, $request) {
            $fingerprint = hash('sha256', json_encode([$v, $actor, $ctx->branchId, $ctx->financialYearId], JSON_THROW_ON_ERROR));
            DB::table('lens_desk_orders')->insertOrIgnore([
                'company_id' => $ctx->companyId, 'branch_id' => $ctx->branchId, 'user_id' => $actor,
                'token' => $v['token'], 'fingerprint' => $fingerprint, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $ticket = Access::table('orders', $ctx)->where('token', $v['token'])->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals($ticket->fingerprint, $fingerprint), 409, 'This submission has changed. Check your saved orders.');
            if ($ticket->order_id) {
                return $this->result($ctx, $ticket->order_id);
            }
            $ids = array_column($v['lines'], 'product');
            $products = Product::forCompany($ctx)->forBill('sale')->where('is_active', true)
                ->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
            $rates = $this->rates($ctx, (int) $v['customer'], $v['date'], $ids);
            $orders = $links = [];
            foreach ($v['lines'] as $i => $line) {
                $product = $products->get($line['product']);
                if (!$product) {
                    throw ValidationException::withMessages(["lines.$i.product" => 'Choose an active sale lens.']);
                }
                $outside = $line['source'] === 'third-party';
                if ($outside) {
                    app(CommercialPermission::class)->assert('purchases-index', $ctx, $actor);
                    Supplier::forCompany($ctx)->where('is_active', true)->findOrFail($line['supplier'] ?? 0);
                }
                $special = isset($rates[$product->id]);
                $expected = LedgerAmount::units($rates[$product->id] ?? $product->price);
                $override = LedgerAmount::units($line['rate']) !== $expected;
                if ($override) {
                    app(CommercialPermission::class)->assert('products-edit', $ctx, $actor);
                    if (trim($line['reason'] ?? '') === '') {
                        throw ValidationException::withMessages(["lines.$i.rate" => 'Price changed. Refresh or enter an override reason.']);
                    }
                }
                $number = sprintf('%02d', $i + 1);
                foreach ($line['eyes'] as $side => $eye) {
                    $lr = $side === 're' ? 'R' : 'L';
                    $blank = $eye['blank'] ?? null;
                    if ($blank) {
                        abort_if($outside, 422);
                        app(CommercialPermission::class)->assert('warehouse-stock-report', $ctx, $actor);
                        $sku = Access::table('skus', $ctx)->where('eye', $lr)->where('id', $blank)->firstOrFail();
                        Product::forCompany($ctx)->where('is_active',true)->findOrFail($sku->product_id);
                    }
                    $links[$number.$lr] = [
                        'company_id' => $ctx->companyId, 'branch_id' => $ctx->branchId,
                        'eye' => $lr, 'source' => $line['source'], 'blank_id' => $blank,
                        'supplier_id' => $outside ? $line['supplier'] : null,
                        'pair_rate' => $line['rate'], 'price_source' => $override ? 'manual' : ($special ? 'customer' : 'catalog'),
                        'reason' => $override ? $line['reason'] : null, 'created_at' => now(), 'updated_at' => now(),
                    ];
                }
                $orders[] = [
                    'sheet_ord_no' => $number, 'customer_id' => $v['customer'], 'product_id' => $product->id,
                    'brand_id' => $product->brand_id, 'unit_rate' => $line['rate'], 'eyes' => $line['eyes'],
                    'is_pair' => count($line['eyes']) === 2, 'dia' => $line['dia'] ?? null,
                    'src_unc' => $line['coating'] ?? null, 'customer_order_no' => $v['party'] ?? null,
                    'remark' => $i === 0 ? ($v['remarks'] ?? null) : null,
                ];
            }
            // Fresh request excludes query parameters and arbitrary order overrides.
            $input = Request::create('/', 'POST', [
                'business_date' => $v['date'], 'warehouse_id' => $v['warehouse'], 'group_by' => 'customer',
                'idempotency_key' => 'lensdesk:'.$v['token'], 'orders' => $orders,
            ]);
            $input->attributes->set(CompanyContext::class, $ctx);
            $input->setUserResolver($request->getUserResolver());
            $created = $this->sheet->store($input)->getData(true)['orders'];
            abort_unless(count($created) === 1, 409);
            $order = SalesOrder::visibleIn($ctx)->findOrFail($created[0]['id']);
            foreach ($order->items()->forCompany($ctx)->get() as $item) {
                $spec = $item->optical_spec_json;
                $key = ($spec['prescription_json']['sheet_ord_no'] ?? '').($spec['lr'] ?? '');
                abort_unless(isset($links[$key]), 409, 'Unable to match the saved order eye.');
                DB::table('lens_desk_order_lines')->insert($links[$key] + ['order_id' => $order->id, 'item_id' => $item->id]);
                unset($links[$key]);
            }
            abort_if($links !== [], 409, 'An eye was not saved.');
            Access::table('orders', $ctx)->where('id', $ticket->id)->update(['order_id' => $order->id]);
            return $this->result($ctx, $order->id);
        }, 3);
    }

    private function result(CompanyContext $ctx, int $id): JsonResponse
    {
        $order = SalesOrder::visibleIn($ctx)->findOrFail($id);
        return response()->json([
            'next_token' => (string) \Illuminate\Support\Str::uuid(),
            'id' => $id, 'reference' => $order->reference_no, 'total' => $order->attributes_json['net_total'],
            'print' => route('sale.lab_receipt', ['id' => $id, 'order' => 1, 'autoprint' => 1]),
        ], 201);
    }
}
