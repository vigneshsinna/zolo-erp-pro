<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Services\ERP\CompanyWriteGuard;
use App\Services\Tax\Gstin;
use App\Services\Tax\GstSetupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Recovery
{
    public function orders(Request $request): JsonResponse
    {
        $ctx = Access::context($request);
        $request->validate(['page'=>'sometimes|integer|min:1|max:100000','q'=>'nullable|string|max:120']);
        $term = trim((string)$request->query('q'));
        $rows = SalesOrder::visibleIn($ctx)->where('company_id', $ctx->companyId)
            ->where('branch_id', $ctx->branchId)->where('financial_year_id', $ctx->financialYearId)
            ->where('attributes_json->source','optical_order_sheet')
            ->when($term !== '', fn($query) => $query->where(function ($query) use ($term,$ctx) {
                $query->where('reference_no','like',"%$term%")->orWhere('attributes_json->customer_order_no','like',"%$term%")
                    ->orWhereHas('customer',fn($q)=>$q->forCompany($ctx)->where('name','like',"%$term%"));
            }))
            ->with(['customer'=>fn($q)=>$q->forCompany($ctx)->select('id','name')])
            ->latest('id')->simplePaginate(20,['id','reference_no','customer_id','status','business_date']);
        return response()->json(['orders'=>$rows->items(),'next'=>$rows->hasMorePages()])->header('Cache-Control','private, no-store');
    }

    public function category(Request $request, GstSetupService $gst): JsonResponse
    {
        $ctx = Access::context($request, 'products-edit');
        $actor = (int)$request->user()->id;
        app(CompanyWriteGuard::class)->context($ctx,$actor);
        app(\App\Services\Platform\CompanyContextResolver::class)->assertWriteAllowed($ctx);
        $data = $request->only('name','supply_type','rate','cess_rate','effective_from','input_credit_allowed');
        $id = $gst->createCategory($data,$ctx,$actor);
        return response()->json(['id'=>$id,'name'=>$data['name']]);
    }

    public function options(Request $request): JsonResponse
    {
        $ctx = Access::context($request);
        $v = $request->validate(['products'=>'array|max:200','products.*'=>'integer|min:1','customer'=>'nullable|integer']);
        $products = Product::forCompany($ctx)->whereIn('id', $v['products'] ?? [])->where('is_active', true)
            ->get(['id','name','code','tax_category_id','hsn_code']);
        $customer = Customer::where('company_id',$ctx->companyId)->where('is_active',true)
            ->find($v['customer'] ?? 0, ['id','name','state','tax_no']);
        $rates = DB::table('tax_categories')->where('company_id',$ctx->companyId)->pluck('name','id');
        $states = Gstin::$states;
        unset($states['97']);
        $units = DB::table('units')->where('company_id', $ctx->companyId)->where('is_active', true)->pluck('unit_code', 'id');
        $groups = DB::table('categories')->where('company_id', $ctx->companyId)->where('is_active', true)->pluck('name', 'id');
        return response()->json(compact('products','rates','states','customer','units','groups'))->header('Cache-Control','private, no-store');
    }

    public function save(Request $request, GstSetupService $gst): JsonResponse
    {
        $data = $request->validate(['kind'=>'required|in:product,customer,company','id'=>'required_unless:kind,company|integer|min:1',
            'tax_category_id'=>'required_if:kind,product|integer|min:1','hsn_code'=>'required_if:kind,product|string|max:8',
            'state_code'=>'required_unless:kind,product|string|size:2','gstin'=>'nullable|string|max:15',
            'legal_name'=>'required_if:kind,company|string|max:191','address'=>'required_if:kind,company|string|max:1000',
            'effective_from'=>'required_if:kind,company|date_format:Y-m-d','registration_type'=>'required_if:kind,company|in:regular,composition,unregistered']);
        $kind = $data['kind'];
        $ctx = Access::context($request, match ($kind) {
            'product'=>'products-edit', 'customer'=>'customers-edit', default=>'sales-index',
        });
        $actor = (int) $request->user()->id;
        app(CompanyWriteGuard::class)->context($ctx, $actor);
        app(\App\Services\Platform\CompanyContextResolver::class)->assertWriteAllowed($ctx);
        DB::transaction(function () use ($data,$kind,$ctx,$actor,$gst) {
            if ($kind === 'product') {
                $p = Product::forCompany($ctx)->where('is_active',true)->lockForUpdate()->findOrFail($data['id']);
                $gst->assignProduct($p->id,(int)$data['tax_category_id'],$data['hsn_code'],$ctx,$actor);
                $gst->ensureCode($ctx->companyId,$data['hsn_code'],$gst->kindFor($p->type),$p->name);
                return;
            }
            $code = $data['state_code'];
            $number = empty($data['gstin']) ? null : Gstin::normalize($data['gstin']);
            if (!isset(Gstin::$states[$code]) || $code === '97' || ($number && substr($number,0,2) !== $code)) {
                throw ValidationException::withMessages(['state_code'=>'Choose the state matching the GSTIN.']);
            }
            if ($kind === 'company') {
                DB::table('companies')->where('id',$ctx->companyId)->lockForUpdate()->firstOrFail();
                if (DB::table('tax_registrations')->where('company_id',$ctx->companyId)->where('branch_id',$ctx->branchId)->exists()) {
                    throw ValidationException::withMessages(['company'=>'Registration already exists. Review effective dates in GST settings.']);
                }
                $gst->registerCompany($data,$ctx,$actor);
                return;
            }
            $party = Customer::where('company_id',$ctx->companyId)->where('is_active',true)->lockForUpdate()->findOrFail($data['id']);
            if (($party->tax_no && $party->tax_no !== $number) || DB::table('party_tax_profiles')->where('company_id',$ctx->companyId)
                ->where('party_type','customer')->where('party_id',$party->id)->whereNotNull('gstin')->where('gstin','!=',$number)->exists()) {
                throw ValidationException::withMessages(['gstin'=>'Use the customer master to change an existing GSTIN.']);
            }
            $party->forceFill(['state'=>Gstin::$states[$code],'tax_no'=>$number])->save();
            $gst->syncParty('customer',$party);
        });
        return response()->json(['saved'=>true]);
    }
}
