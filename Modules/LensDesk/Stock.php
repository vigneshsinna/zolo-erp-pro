<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\Commercial\CommercialPermission;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Platform\CompanyContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class Stock
{
    public function __construct(private ImportPlan $planner) {}

    private function authorize(Request $request, string $kind): CompanyContext
    {
        abort_unless(isset(Workbook::HEADERS[$kind]) || $kind === 'restock', 404);
        $receive = in_array($kind, ['blank','finished','restock'], true);
        $ctx = Access::context($request, $receive ? 'purchases-edit' : 'products-edit', $receive);
        if ($receive) {
            app(CommercialPermission::class)->assert('purchases-index', $ctx, (int) $request->user()->id);
        }
        return $ctx;
    }

    public function index(Request $request): View|JsonResponse
    {
        $ctx = Access::context($request);
        $permissions = app(CommercialPermission::class)->allowed(
            ['products-edit','warehouse-stock-report','purchases-index','purchases-edit'], $ctx, (int) $request->user()->id
        );
        $manage = in_array('products-edit', $permissions, true);
        $report = in_array('warehouse-stock-report', $permissions, true);
        $purchase = in_array('purchases-index', $permissions, true);
        abort_unless($manage || $report || $purchase, 403);
        $receive = $purchase && in_array('purchases-edit', $permissions, true)
            && Access::table('settings',$ctx)->value('receiving');
        $warehouses = Warehouse::forCompany($ctx)->where('branch_id',$ctx->branchId)
            ->where('is_active',true)->pluck('name','id');
        $warehouse = $request->integer('warehouse') ?: $warehouses->keys()->first();
        abort_if($warehouse && !$warehouses->has($warehouse), 403);
        $suppliers = $receive ? Supplier::forCompany($ctx)->where('is_active',true)->pluck('name','id') : [];
        $skus = $balances = $movements = $pending = $prices = [];
        $request->validate(['from'=>'nullable|date_format:Y-m-d','filter'=>'nullable|string|max:100']);
        $from = $request->input('from') ?: today()->startOfMonth()->toDateString();
        if ($report && $warehouse && !$request->expectsJson()) {
            $query = Access::table('skus',$ctx);
            foreach (['brand','lens','base','addition','eye'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->string($column)->trim()->toString());
                }
            }
            $skus = $query->orderBy('id')->paginate(50)->withQueryString();
            $products = Product::forCompany($ctx)->whereIn('id',$skus->pluck('product_id'))->get()->keyBy('id');
            $balances = app(InventoryAvailabilityService::class)->forCatalogBatch($ctx,$products,[$warehouse]);
            $movements = DB::table('stock_movement_lines as l')->join('stock_movements as m','m.id','=','l.stock_movement_id')
                ->where('l.company_id',$ctx->companyId)->where('m.company_id',$ctx->companyId)
                ->where('l.warehouse_id',$warehouse)->whereIn('l.product_id',$products->keys())
                ->selectRaw('l.product_id, SUM(IF(m.movement_date < ?, l.qty_base, 0)) as opening,
                    SUM(IF(m.movement_date >= ? AND l.qty_base > 0,l.qty_base,0)) as incoming,
                    SUM(IF(m.movement_date >= ? AND l.qty_base < 0,-l.qty_base,0)) as outgoing', [$from,$from,$from])
                ->groupBy('l.product_id')->get()->keyBy('product_id');
        }
        if ($purchase && $warehouse) {
            $pending = Access::table('order_lines',$ctx)->where('branch_id',$ctx->branchId)->where('source','third-party')
                ->when($request->integer('order'),fn ($q) => $q->where('order_id',$request->integer('order')))
                ->whereIn('order_id',SalesOrder::visibleIn($ctx)->select('id')->where('warehouse_id',$warehouse)
                    ->whereIn('status',['open','partial'])->where('financial_year_id',$ctx->financialYearId))
                ->whereNotIn('item_id',Access::table('receipt_links',$ctx)->whereNotNull('item_id')->select('item_id'))
                ->orderByDesc('id')->paginate(30,['*'],'queue')->withQueryString();
            $orders = SalesOrder::visibleIn($ctx)->whereIn('id',$pending->pluck('order_id'))->get()->keyBy('id');
            $items = \App\Models\CommercialOrderItem::forCompany($ctx)->where('order_kind','sale')
                ->whereIn('id',$pending->pluck('item_id'))->get()->keyBy('id');
            $lenses = Product::forCompany($ctx)->whereIn('id',$items->pluck('product_id'))->pluck('name','id');
            foreach ($pending as $link) {
                $item = $items->get($link->item_id);
                if (!$item || $item->order_id != $link->order_id || $item->cancelled_qty_base > 0) {
                    continue;
                }
                $spec = $item->optical_spec_json;
                $link->product_id = $item->product_id;
                $link->row = [$orders[$link->order_id]->reference_no, (string) $item->id,
                    $spec['prescription_json']['brand_name'] ?? '', $lenses[$item->product_id] ?? '', $link->eye,
                    $spec['sph'] ?? '',$spec['cyl'] ?? '',$spec['axis'] ?? '',$spec['addition'] ?? '','1'];
            }
        }
        if ($request->expectsJson()) {
            return response()->json([
                'receiving'=>(bool) $receive,'suppliers'=>$suppliers,'warehouses'=>$warehouses,'warehouse'=>$warehouse,
                'pending'=>$receive && $warehouse ? $pending->getCollection()->filter(fn ($l) => isset($l->row))
                    ->map(fn ($l) => ['row'=>$l->row,'supplier'=>$l->supplier_id,'product'=>$l->product_id])->values() : [],
                'next'=>$receive && $warehouse && $pending->hasMorePages() ? $pending->currentPage()+1 : null,
            ]);
        }
        if ($manage) {
            $prices = DB::table('lens_desk_customer_prices as r')->join('customers as c','c.id','=','r.customer_id')
                ->join('products as p','p.id','=','r.product_id')->where('r.company_id',$ctx->companyId)
                ->where('c.company_id',$ctx->companyId)->where('p.company_id',$ctx->companyId)
                ->when($request->filled('filter'),fn ($q) => $q->where('c.name','like','%'.$request->input('filter').'%'))
                ->orderByDesc('r.id')->paginate(30,['c.name','r.customer_id','p.code','r.rate','r.starts','r.ends'],'prices')->withQueryString();
        }
        return view('lensdesk::stock',compact('manage','report','purchase','receive','warehouses','warehouse','suppliers',
            'skus','balances','movements','pending','prices','from') + ['products'=>$products ?? []]);
    }

    public function template(Request $request, string $type): StreamedResponse
    {
        $this->authorize($request,$type);
        return Workbook::download($type);
    }

    public function preview(Request $request): View|JsonResponse
    {
        $kind = $request->string('kind')->toString();
        $ctx = $this->authorize($request,$kind);
        $data = ['kind'=>$kind,'year'=>$ctx->financialYearId];
        if (in_array($kind,['blank','finished','restock'],true)) {
            $data += $request->validate(['warehouse'=>'required|integer','supplier'=>'required|integer',
                'bill'=>'required|string|max:150','date'=>'required|date_format:Y-m-d']);
        }
        if ($kind === 'restock') {
            abort_unless($request->expectsJson(), 404);
            $values = $request->validate(['code'=>'required|string|max:120','quantity'=>'required|integer|min:1|max:99999999']);
            $data['rows'] = [2=>[$values['code'], (string)$values['quantity']]];
        } elseif ($kind === 'finished' && $request->filled('eye')) {
            $request->validate(['eye'=>'array|list|size:10','eye.*'=>'nullable|string|max:255']);
            $data['rows'] = [2=>array_map('strval',$request->input('eye'))];
        } else {
            $request->validate(['file'=>'required|file|max:3072|extensions:xlsx']);
            try {
                $data['rows'] = Workbook::read($request->file('file')->getRealPath(),$kind);
            } catch (ValidationException $e) {
                throw $e;
            } catch (\Throwable) {
                throw ValidationException::withMessages(['file'=>'Invalid workbook. Use the XLSX template.']);
            }
        }
        $plan = $this->planner->build($ctx,$data);
        $id = (string) Str::uuid();
        $data['review'] = hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));
        $sorted = $plan;
        sort($sorted);
        $signature = hash('sha256',json_encode([$kind,$sorted],JSON_THROW_ON_ERROR));
        $scope = Access::table('imports',$ctx)->where('user_id',$request->user()->id)->whereNull('posted_at');
        $scope->where('created_at','<',now()->subHour())->delete();
        DB::table('lens_desk_imports')->insert([
            'id'=>$id,'company_id'=>$ctx->companyId,'branch_id'=>$ctx->branchId,'user_id'=>$request->user()->id,
            'kind'=>$kind,'fingerprint'=>$signature,'created_at'=>now(),'updated_at'=>now(),
            'payload'=>Crypt::encryptString(json_encode($data,JSON_THROW_ON_ERROR)),
        ]);
        if ($request->expectsJson() && isset($data['bill'])) {
            return response()->json(['confirm'=>route('lensdesk.confirm',$id),'lines'=>$plan,'bill'=>$data['bill'],'date'=>$data['date']]);
        }
        return view('lensdesk::review',compact('plan','id','data','kind'));
    }

    public function confirm(Request $request, string $id): RedirectResponse|JsonResponse
    {
        $ctx = Access::context($request);
        $actor = (int) $request->user()->id;
        DB::transaction(function () use ($ctx,$request,$id,$actor) {
            Access::table('settings',$ctx)->lockForUpdate()->firstOrFail();
            $query = Access::table('imports',$ctx)->where('branch_id',$ctx->branchId)->where('user_id',$actor)->where('id',$id);
            $job = $query->lockForUpdate()->firstOrFail();
            $this->authorize($request,$job->kind);
            if ($job->posted_at) {
                return;
            }
            abort_if($job->created_at < now()->subHour()->toDateTimeString(),410,'Preview expired.');
            $data = json_decode(Crypt::decryptString($job->payload),true,512,JSON_THROW_ON_ERROR);
            abort_unless($ctx->financialYearId === $data['year'],403);
            $duplicate = Access::table('imports',$ctx)->where('fingerprint',$job->fingerprint)->whereNotNull('posted_at')->exists();
            abort_if($duplicate,409,'This import was already posted.');
            $plan = $this->planner->build($ctx,$data,true);
            abort_unless(hash_equals($data['review'],hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR))),409,
                'Source records changed. Preview again.');
            $this->planner->commit($ctx,$data,$plan,$id,$actor);
            $query->update(['posted_at'=>now(),'updated_at'=>now(),'payload'=>null]);
        },3);
        return $request->expectsJson() ? response()->json(['confirmed'=>$id])
            : redirect()->route('lensdesk.stock')->with('lens_result','Confirmed import '.$id);
    }
}
