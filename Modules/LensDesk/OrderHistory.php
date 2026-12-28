<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Models\SalesOrder;
use App\Services\Commercial\CommercialPermission;
use App\Services\Commercial\OrderLifecycleService;
use App\Services\Optical\OpticalSpecNormalizer;
use App\Services\Platform\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OrderHistory
{
    private const POWERS = ['sph','cyl','axis','addition'];

    private function order(CompanyContext $ctx, int $id, bool $lock = false): SalesOrder
    {
        return SalesOrder::visibleIn($ctx)->where('financial_year_id',$ctx->financialYearId)
            ->where('attributes_json->source','optical_order_sheet')
            ->when($lock,fn($q)=>$q->lockForUpdate())->findOrFail($id);
    }

    private function editable(CompanyContext $ctx, SalesOrder $order, array $items): bool
    {
        if ($order->status !== 'open' || !$items) return false;
        foreach ($items as $item) {
            if ($item['delivered_qty_base'] || $item['billed_qty_base'] || $item['cancelled_qty_base']
                || !empty($item['optical_spec_json']['optical_spec']) || empty($item['optical_spec_json']['lr'])) return false;
        }
        return !Access::table('receipt_links',$ctx)->where('branch_id',$ctx->branchId)
            ->whereIn('item_id',array_column($items,'order_item_id'))->exists();
    }

    public function show(Request $request, int $id, OrderLifecycleService $service): JsonResponse
    {
        $ctx = Access::context($request);
        $order = $this->order($ctx,$id);
        $data = $service->remaining('sale',$id,$ctx);
        $items = collect($data['items'])->map(fn($item)=>[
            'id'=>$item['order_item_id'],'product'=>$item['product']['name'] ?? 'Lens',
            'eye'=>$item['optical_spec_json']['lr'] ?? '', 'rate'=>$item['unit_rate'],
            'rx'=>Arr::only($item['optical_spec_json'] ?? [],self::POWERS),
        ]);
        return response()->json([
            'reference'=>$order->reference_no, 'date'=>$order->business_date->toDateString(),
            'version'=>$order->attributes_json['order_version'] ?? 1,'note'=>$order->note,'items'=>$items,
            'editable'=>$this->editable($ctx,$order,$data['items']) && app(CommercialPermission::class)
                ->allows('sales-edit',$ctx,(int)$request->user()->id),
            'changes'=>collect($data['events'])->map(fn($e)=>Arr::only((array)$e,['event','reason','created_at'])),
        ])->header('Cache-Control','private, no-store');
    }

    public function update(Request $request, int $id, OrderLifecycleService $service): JsonResponse
    {
        $ctx = Access::context($request,'sales-edit');
        $v = $request->validate([
            'version'=>'required|integer|min:1','reason'=>'required|string|min:3|max:500',
            'date'=>'required|date_format:Y-m-d','note'=>'nullable|string|max:10000','token'=>'required|uuid',
            'items'=>'required|array|min:1|max:500','items.*.id'=>'required|integer|distinct',
            'items.*.sph'=>'required|string|max:15','items.*.cyl'=>'present|nullable|string|max:15',
            'items.*.axis'=>'present|nullable|string|max:3','items.*.addition'=>'present|nullable|string|max:15',
        ]);
        return DB::transaction(function () use ($request,$v,$ctx,$id,$service) {
            $order = $this->order($ctx,$id,true);
            $items = $order->items()->forCompany($ctx)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if (!$this->editable($ctx,$order,$service->remaining('sale',$id,$ctx)['items'])) {
                throw ValidationException::withMessages(['order'=>'This order is locked. Check receipts, dispatches and billing.']);
            }
            $changes = [];
            foreach ($v['items'] as $line) {
                $item = $items->get($line['id']);
                abort_unless($item,422,'Reload the order and check the selected eyes.');
                $rx = Arr::only(OpticalSpecNormalizer::normalizeSpec(Arr::only($line,self::POWERS),true)['canonical'],self::POWERS);
                if ($rx['sph'] === null) throw ValidationException::withMessages(['sph'=>'Enter SPH or PL.']);
                $spec = array_filter(array_replace($item->optical_spec_json,$rx),fn($value)=>$value !== null);
                $changes[] = ['order_item_id'=>$item->id,'qty'=>$item->qty,'unit_rate'=>$item->unit_rate,'optical_spec_json'=>$spec];
            }
            $key = 'ld-edit:'.$v['token'];
            $updated = $service->amend('sale',$id,[
                'version'=>$v['version'],'business_date'=>$v['date'],'reason'=>$v['reason'],
                'note'=>$v['note'] ?? $order->note,'items'=>$changes,
            ],$key,$ctx,(int)$request->user()->id);
            // A replay verified by the lifecycle service must never overwrite later corrections.
            if ((int)($order->attributes_json['order_version'] ?? 1) === (int)$v['version']) {
                foreach ($changes as $change) {
                    $items[$change['order_item_id']]->forceFill(['optical_spec_json'=>$change['optical_spec_json']])->save();
                }
            }
            return response()->json(['saved'=>$updated->reference_no]);
        },3);
    }
}
