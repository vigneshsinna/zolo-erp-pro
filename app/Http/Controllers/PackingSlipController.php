<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\CompanyWarrantySetting;
use App\Services\Inventory\LegacyInventoryPosting;
use App\Services\Inventory\StockLine;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use App\Services\Warranty\WarrantySettingsService;

use Illuminate\Http\Request;
use App\Models\Sale;
use App\Models\Product_Sale;
use App\Models\PackingSlip;
use App\Models\PackingSlipProduct;
use App\Models\Product;
use App\Models\Product_Warehouse;
use App\Models\Variant;
use App\Models\ProductVariant;
use App\Models\Delivery;
use DB;

class PackingSlipController extends Controller
{
    use \App\Http\Controllers\Concerns\NumbersLegacyDocuments;

	public function index()
	{
		return view('backend.packing_slip.index');
	}

	public function packingSlipData(Request $request)
    {
        $context = $this->resolveContext($request);
        $columns = array(
        	1 => 'reference_no',
            4 => 'amount',
        );

        $baseQuery = PackingSlip::whereHas('sale', fn ($q) => $q->forCompany($context));
        $totalData = (clone $baseQuery)->count();
        $totalFiltered = $totalData;

        if($request->input('length') != -1)
            $limit = $request->input('length');
        else
            $limit = max(1, $totalData);
        $start = $request->input('start', 0);
        $order = 'packing_slips.'.($columns[$request->input('order.0.column')] ?? 'id');
        $dir = $request->input('order.0.dir', 'desc');
        if(empty($request->input('search.value'))) {
            $packing_slips = (clone $baseQuery)->with('sale.customer', 'delivery', 'products')->offset($start)
                    ->limit($limit)
                    ->orderBy(DB::raw('CAST('.$order.' AS SIGNED)'), $dir)
                    ->get();
        }
        else
        {
            $search = $request->input('search.value');
            if($search[0] == 'p' || $search[0] == 'P')
                $search = substr($search, 1);
            elseif($search[0] == 'n' || $search[0] == 'N')
                $search = strtoupper($search);

            $searchQuery = PackingSlip::select('packing_slips.*')
                        ->with('sale.customer', 'delivery', 'products')
                        ->join('sales', 'packing_slips.sale_id', '=', 'sales.id')
                        ->where('sales.company_id', $context->companyId)
                        ->whereNull('sales.deleted_at')
                        ->where(function ($q) use ($search) {
                            $q->where('packing_slips.reference_no', 'LIKE', "%{$search}%")
                              ->orWhere('sales.reference_no', 'LIKE', "%{$search}%");
                        });

            $packing_slips = (clone $searchQuery)
                        ->offset($start)
                        ->limit($limit)
                        ->orderBy(DB::raw('CAST('.$order.' AS SIGNED)'), $dir)
                        ->get();

            $totalFiltered = (clone $searchQuery)->count();
        }

        $data = array();

        if(!empty($packing_slips))
        {
            foreach ($packing_slips as $key => $packing_slip)
            {
                $nestedData['id'] = $packing_slip->id;
                $nestedData['sale_id'] = $packing_slip->sale_id;
                $nestedData['reference'] = 'P' . $packing_slip->reference_no;
                $nestedData['sale_reference'] = $packing_slip->sale?->reference_no ?? 'N/A';
                $nestedData['delivery_reference'] = $packing_slip->delivery?->reference_no ?? 'N/A';
                $nestedData['customer_id'] = $packing_slip->sale?->customer_id;
                $nestedData['customer_name'] = $packing_slip->sale?->customer?->name ?? 'N/A';
                $nestedData['amount'] = $packing_slip->amount;
                $nestedData['item_list'] = '';
                $packing_slip_product = PackingSlipProduct::where([
                    ['packing_slip_id', $packing_slip->id],
                ])->get();
                foreach($packing_slip->products as $index => $product) {
                    $variant_id = isset($packing_slip_product[$index]) ? $packing_slip_product[$index]->variant_id : null;
                    if($variant_id){
                        $variant = Variant::find($variant_id);
                        if ($variant) {
                            $product->name .= ' ['.$variant->name.']';
                        }
                    }
                    if($index)
                        $nestedData['item_list'] .= ', '.$product->name;
                    else
                        $nestedData['item_list'] = $product->name;
                }

                if ($packing_slip->status == 'In Transit')
                    $nestedData['status'] = '<div class="badge badge-warning">'.$packing_slip->status.'</div>';
                elseif ($packing_slip->status == 'Cancelled' || $packing_slip->status == 'Pending')
                    $nestedData['status'] = '<div class="badge badge-danger">'.$packing_slip->status.'</div>';
                else
                    $nestedData['status'] = '<div class="badge badge-success">'.$packing_slip->status.'</div>';

                $nestedData['options'] = '<div class="btn-group">
                                            <a target="_blank" class="btn btn-sm btn-primary" href="'.route('sale.invoice', $packing_slip->sale_id).'" title="Generate Invoice"><i class="dripicons-document-new"></i></a>&nbsp;&nbsp;
                                            <a target="_blank" class="btn btn-sm btn-dark" href="'.route('packingSlip.genInvoice', $packing_slip->id).'" title="Generate Shipping Label"><i class="dripicons-ticket"></i></a>&nbsp;&nbsp;';
                $nestedData['options'] .= \Form::open(["route" => ["packingSlip.delete", $packing_slip->id], "method" => "POST"] ).'<button type="submit" class="btn btn-danger btn-sm" onclick="return confirmDelete()"><i class="dripicons-trash"></i> </button>'.\Form::close().'</div>';

                $data[] = $nestedData;
            }
        }
        $json_data = array(
            "draw"            => intval($request->input('draw')),
            "recordsTotal"    => intval($totalData),
            "recordsFiltered" => intval($totalFiltered),
            "data"            => $data
        );

        echo json_encode($json_data);
    }

    public function store(Request $request)
    {
    	$data = $request->all();
    	// return dd($data);
    	$packing_slip = PackingSlip::latest()->first();
        if(in_array('ecommerce',explode(',', config('addons'))))
    	    $sale = Sale::with('customer')->whereNull('deleted_at')->select('id', 'sale_status', 'customer_id', 'warehouse_id', 'shipping_name', 'shipping_address', 'shipping_city', 'shipping_country', 'sale_type')->find($data['sale_id']);
        else
            $sale = Sale::with('customer')->whereNull('deleted_at')->select('id', 'sale_status', 'customer_id', 'warehouse_id')->find($data['sale_id']);

        if($packing_slip)
    		$reference_no = $packing_slip->reference_no + 1;
    	else
    		$reference_no = 1001;

        DB::beginTransaction();
        try {
            $sale = Sale::whereKey($data['sale_id'])->lockForUpdate()->firstOrFail();
            $packing_slip = PackingSlip::create([
                                "reference_no" => $reference_no,
                                "sale_id" => $data['sale_id'],
                                "amount" => $data['amount'],
                                "status" => "Pending"
                            ]);
            
            $stockLines = [];
            foreach ($data['is_packing'] as $key => $product_info) {
                $product_info = explode("|", $product_info);
                $product_id = $product_info[0];
                $variant_id = $product_info[1];
                if(!$variant_id) {
                    if($sale->sale_type == 'online')
                        $variant_id = 0;
                    else
                        $variant_id = NULL;
                }

                PackingSlipProduct::create([
                    "packing_slip_id" => $packing_slip->id,
                    "product_id" => $product_id,
                    "variant_id" => $variant_id
                ]);
                $product_sale_data = Product_Sale::where([
                    ['sale_id', $data['sale_id']],
                    ['product_id', $product_id],
                    ['variant_id', $variant_id]
                ])->first();

                if (!$product_sale_data || $product_sale_data->is_packing) {
                    throw new \InvalidArgumentException('Sale line is missing or already packed.');
                }
                $product_sale_data->update(['is_packing' => true]);
                $stockLines = array_merge($stockLines, app(LegacyInventoryPosting::class)->saleLines($product_sale_data));
            }
            app(LegacyInventoryPosting::class)->post($packing_slip, 'issue', $stockLines, (int) $sale->warehouse_id);

            $delivery = Delivery::where('sale_id', $sale->id)->first();
            if(!$delivery) {
                //creating a new delivery
                $delivery = new Delivery();
                $deliveryReservation = $this->reserveNumber('delivery');
                $delivery->reference_no = $deliveryReservation->formatted_number;
                $delivery->sale_id = $sale->id;
                $delivery->user_id = \Auth::id();
                if($sale->shipping_address) {
                    $delivery->address = $sale->shipping_address;
                    if($sale->shipping_city)
                        $delivery->address .= ', '.$sale->shipping_city;
                    if($sale->shipping_country)
                        $delivery->address .= ', '.$sale->shipping_country;
                }
                elseif($sale->customer->address)
                    $delivery->address = $sale->customer->address;
                else
                    $delivery->address = 'No address available';
                if($sale->shipping_name) {
                    $delivery->recieved_by = $sale->shipping_name;
                }
                $delivery->status = 1;
                $delivery->packing_slip_ids = $packing_slip->id;
                $delivery->save();
                $this->assignNumber($deliveryReservation, $delivery);
            }
            else {
                $delivery->packing_slip_ids .= ','.$packing_slip->id;
                $delivery->save();
            }
            //updating packing slip
            $packing_slip->delivery_id = $delivery->id;
            $packing_slip->save();
            //updating sale status
            $sale->sale_status = 5;
            $sale->save();
            DB::commit();
        }
        catch(\Throwable $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 422);
        }
    	return redirect()->back()->with('message', __('db.Packing slip created successfully'));
    }
    public function genInvoice($id)
    {
        $context = $this->resolveContext(request());
        $packing_slip = PackingSlip::whereHas('sale', fn ($q) => $q->forCompany($context))
            ->with('sale.customer', 'sale.warehouse', 'sale.biller')
            ->findOrFail($id);
        $sale = $packing_slip->sale;
        $slipProducts = PackingSlipProduct::where('packing_slip_id', $id)->get();
        if ($slipProducts->isNotEmpty()) {
            $saleLines = Product_Sale::with('product.category', 'product.unit')->where('sale_id', $sale->id)->get()->groupBy(function ($line) {
                return $line->product_id . '-' . ($line->variant_id ?? '0');
            });
            foreach ($slipProducts as $slipProduct) {
                $key = $slipProduct->product_id . '-' . ($slipProduct->variant_id ?? '0');
                $saleLine = $saleLines->get($key)?->first();
                if ($saleLine) {
                    $slipProduct->product = $saleLine->product;
                    $slipProduct->qty = $saleLine->qty;
                    $slipProduct->net_unit_price = $saleLine->net_unit_price;
                    $slipProduct->total = $saleLine->total;
                    $slipProduct->sph = $saleLine->sph;
                    $slipProduct->cyl = $saleLine->cyl;
                    $slipProduct->axis = $saleLine->axis;
                    $slipProduct->base = $saleLine->base;
                    $slipProduct->addition = $saleLine->addition;
                    $slipProduct->lr = $saleLine->lr;
                    $slipProduct->dia = $saleLine->dia;
                }
                $slipProduct->sale_reference = $sale->reference_no ?? '';
            }
            $products = $slipProducts;
        } else {
            $products = Product_Sale::with('product.category', 'product.unit')->where('sale_id', $sale->id)->get();
            foreach ($products as $p) {
                $p->sale_reference = $sale->reference_no ?? '';
            }
        }

        $group = $this->makeSlipGroup(collect([$packing_slip]), $products, collect([$sale]), $context);

        return $this->renderLabelView([$group], $context, false, request()->query('format', request()->query('paper')));
    }

    public function bySale(Request $request, int $sale_id)
    {
        $context = $this->resolveContext($request);
        $sale = Sale::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->with(['customer', 'warehouse', 'biller', 'productSales.product.category', 'productSales.product.unit'])
            ->findOrFail($sale_id);

        foreach ($sale->productSales as $psLine) {
            $psLine->sale_reference = $sale->reference_no ?? '';
        }

        $packingSlip = PackingSlip::where('sale_id', $sale->id)->first();
        $group = $this->makeSlipGroup(
            $packingSlip ? collect([$packingSlip]) : collect(),
            $sale->productSales,
            collect([$sale]),
            $context
        );

        return $this->renderLabelView([$group], $context, false, $request->query('format', $request->query('paper')));
    }

    public function byBill(Request $request, int $bill_id)
    {
        return $this->bySale($request, $bill_id);
    }

    public function combined(Request $request)
    {
        $context = $this->resolveContext($request);
        $saleIds = $this->parseIdList($request->input('sale_ids', $request->input('bill_ids')));
        if (empty($saleIds)) {
            return redirect()->back()->with('not_permitted', 'Select one or more sales orders to combine onto a shipping label.');
        }

        $orderMap = array_flip($saleIds);
        $sales = Sale::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->with(['customer', 'warehouse', 'biller', 'productSales.product.category', 'productSales.product.unit'])
            ->whereIn('id', $saleIds)
            ->get()
            ->sortBy(fn ($s) => $orderMap[$s->id] ?? PHP_INT_MAX)
            ->values();

        if ($sales->isEmpty()) {
            return redirect()->back()->with('not_permitted', 'No matching company orders found for combined label.');
        }

        $products = $sales->flatMap(function ($s) {
            foreach ($s->productSales as $psLine) {
                $psLine->sale_reference = $s->reference_no ?? '';
            }
            return $s->productSales;
        })->values();
        $slips = PackingSlip::whereIn('sale_id', $sales->pluck('id'))->get();
        $group = $this->makeSlipGroup($slips, $products, $sales, $context);

        return $this->renderLabelView([$group], $context, false, $request->input('format', $request->input('paper')));
    }

    public function bulk(Request $request)
    {
        $context = $this->resolveContext($request);
        $slipIds = $this->parseIdList($request->input('slip_ids'));
        $saleIds = $this->parseIdList($request->input('sale_ids', $request->input('bill_ids')));
        $requestedFormat = $request->input('format', $request->input('paper'));

        $sales = collect();
        if (!empty($slipIds)) {
            $slips = PackingSlip::whereHas('sale', fn ($q) => $q->forCompany($context))
                ->with(['sale.customer', 'sale.warehouse', 'sale.biller', 'sale.productSales.product.category', 'sale.productSales.product.unit'])
                ->whereIn('id', $slipIds)
                ->get();
            $orderMap = array_flip($slipIds);
            $slips = $slips->sortBy(fn ($sl) => $orderMap[$sl->id] ?? PHP_INT_MAX)->values();
            $sales = $slips->pluck('sale')->filter()->unique('id')->values();
        } elseif (!empty($saleIds)) {
            $orderMap = array_flip($saleIds);
            $sales = Sale::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->with(['customer', 'warehouse', 'biller', 'productSales.product.category', 'productSales.product.unit'])
                ->whereIn('id', $saleIds)
                ->get()
                ->sortBy(fn ($s) => $orderMap[$s->id] ?? PHP_INT_MAX)
                ->values();
        } elseif ($request->filled('starting_date') || $request->filled('ending_date') || $request->filled('customer_id')) {
            $q = Sale::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->whereNull('deleted_at')
                ->whereNull('reversed_at')
                ->with(['customer', 'warehouse', 'biller', 'productSales.product.category', 'productSales.product.unit']);

            if ($request->filled('starting_date')) {
                $q->whereDate('created_at', '>=', (string) $request->input('starting_date'));
            }
            if ($request->filled('ending_date')) {
                $q->whereDate('created_at', '<=', (string) $request->input('ending_date'));
            }
            if ($request->filled('customer_id') && $request->input('customer_id') !== 'all') {
                $q->where('customer_id', (int) $request->input('customer_id'));
            }
            if ($request->filled('warehouse_id') && $request->input('warehouse_id') !== 'all') {
                $q->where('warehouse_id', (int) $request->input('warehouse_id'));
            }
            $sales = $q->orderBy('id')->limit(200)->get();
        }

        if ($sales->isEmpty()) {
            return redirect()->back()->with('not_permitted', 'No matching orders found for bulk shipping labels.');
        }

        $slipsBySale = PackingSlip::whereIn('sale_id', $sales->pluck('id'))->get()->groupBy('sale_id');
        $slipGroups = [];
        foreach ($sales as $s) {
            foreach ($s->productSales as $psLine) {
                $psLine->sale_reference = $s->reference_no ?? '';
            }
            $slipGroups[] = $this->makeSlipGroup(
                $slipsBySale->get($s->id, collect()),
                $s->productSales,
                collect([$s]),
                $context
            );
        }

        return $this->renderLabelView($slipGroups, $context, true, $requestedFormat);
    }

    private function renderLabelView(array $slipGroups, CompanyContext $context, bool $isBulkPrint, ?string $requestedFormat = null)
    {
        $first = $slipGroups[0];
        $sale = $first['sale'];
        $packing_slip = $first['packing_slip'];
        $packing_slips = $first['packing_slips'];
        $packing_slip_product_data = $first['packing_slip_product_data'];
        $isMultiOrder = $first['isMultiOrder'];
        $general_setting = cache()->get('general_setting')
            ?? (\Illuminate\Support\Facades\Schema::hasTable('general_settings') ? \App\Models\GeneralSetting::latest()->first() : null);
        $company = Company::find($context->companyId);
        $warrantySettings = app(WarrantySettingsService::class)->forCompany($context);
        $supportedFormats = array_keys(WarrantySettingsService::SHIPPING_FORMATS);

        $normalizedReq = $requestedFormat ? str_replace('-', '_', strtolower(trim($requestedFormat))) : null;
        $hasExplicitFormat = $normalizedReq && in_array($normalizedReq, $supportedFormats, true);
        $defaultFormat = $hasExplicitFormat
            ? $normalizedReq
            : (in_array($warrantySettings->default_shipping_format, $supportedFormats, true)
                ? $warrantySettings->default_shipping_format
                : 'a6');

        $requestedPaperMode = $hasExplicitFormat ? $this->toFrontendPaperMode($normalizedReq) : '';
        $defaultPaperMode = $this->toFrontendPaperMode($defaultFormat);

        $companyLogoUrl = '';
        if ($company && !empty($company->logo) && file_exists(public_path($company->logo))) {
            $companyLogoUrl = asset($company->logo);
        } elseif ($general_setting && !empty($general_setting->site_logo) && file_exists(public_path('logo/' . $general_setting->site_logo))) {
            $companyLogoUrl = url('logo/' . $general_setting->site_logo);
        }

        $currencySymbol = (string) (config('currency') ?: ($general_setting->currency ?? '₹'));
        if (strtoupper($currencySymbol) === 'INR' || trim($currencySymbol) === '') {
            $currencySymbol = '₹';
        }
        $isOpticalProfile = \App\Services\Industry\IndustryProfileService::isOptical($context);

        return view('backend.packing_slip.invoice', compact(
            'sale',
            'packing_slip',
            'packing_slips',
            'packing_slip_product_data',
            'slipGroups',
            'isMultiOrder',
            'isBulkPrint',
            'general_setting',
            'company',
            'warrantySettings',
            'defaultFormat',
            'defaultPaperMode',
            'requestedPaperMode',
            'companyLogoUrl',
            'currencySymbol',
            'isOpticalProfile'
        ));
    }

    private function toFrontendPaperMode(string $backendFormat): string
    {
        return match ($backendFormat) {
            'a5_dual' => 'a5-dual',
            'a5_full' => 'a5-full',
            'a4_quad' => 'a4-quad',
            'a4_combo' => 'a4-combo',
            'thermal_100mm' => 'a6',
            default => in_array($backendFormat, ['a6', 'a5', 'a4'], true) ? $backendFormat : 'a6',
        };
    }

    private function makeSlipGroup($packingSlips, $products, $sales, CompanyContext $context): array
    {
        $firstSale = $sales->first();
        $firstSlip = $packingSlips->first();
        $settings = app(WarrantySettingsService::class)->forCompany($context);

        $city = (string) ($firstSale?->shipping_city ?: $firstSale?->customer?->city ?: '');
        $addr = (string) ($firstSale?->shipping_address ?: $firstSale?->customer?->address ?: '');
        $pin = (string) ($firstSale?->shipping_zip ?: $firstSale?->customer?->postal_code ?: '');
        $warehouseName = (string) ($firstSale?->warehouse?->name ?: '');
        $warehouseAddr = (string) ($firstSale?->warehouse?->address ?: '');

        $originHub = $this->resolveLogisticsHub($warehouseName, $warehouseAddr, '', $settings)
            ?? $this->deriveFallbackHub($warehouseName, 'ORG');
        $matchedDestHub = $this->resolveLogisticsHub($city, $addr, $pin, $settings);
        $destHub = $matchedDestHub ?? $this->deriveFallbackHub($city ?: $addr, 'DST', $pin);

        return [
            'packing_slip' => $firstSlip,
            'packing_slips' => $packingSlips,
            'sale' => $firstSale,
            'sales' => $sales,
            'packing_slip_product_data' => $products,
            'isMultiOrder' => $sales->count() > 1,
            'combined_refs' => $sales->pluck('reference_no')->filter()->implode(', '),
            'combined_amount' => (float) $sales->sum('grand_total'),
            'hub' => $matchedDestHub,
            'origin_hub' => $originHub,
            'dest_hub' => $destHub,
        ];
    }

    private function deriveFallbackHub(string $label, string $fallbackCode, string $postal = ''): array
    {
        $searchStr = strtoupper(trim($label));
        $cityMap = [
            'THIRUVANANTHAPURAM' => ['hub_code' => 'TVM', 'city_label' => 'Thiruvananthapuram'],
            'TRIVANDRUM'         => ['hub_code' => 'TVM', 'city_label' => 'Thiruvananthapuram'],
            'ERNAKULAM'          => ['hub_code' => 'EKM', 'city_label' => 'Ernakulam'],
            'KOCHI'              => ['hub_code' => 'COK', 'city_label' => 'Kochi'],
            'KOZHIKODE'          => ['hub_code' => 'CLT', 'city_label' => 'Kozhikode'],
            'CALICUT'            => ['hub_code' => 'CLT', 'city_label' => 'Calicut'],
            'KOLLAM'             => ['hub_code' => 'QLN', 'city_label' => 'Kollam'],
            'ALAPPUZHA'          => ['hub_code' => 'ALP', 'city_label' => 'Alappuzha'],
            'KOTTAYAM'           => ['hub_code' => 'KTM', 'city_label' => 'Kottayam'],
            'IDUKKI'             => ['hub_code' => 'IDK', 'city_label' => 'Idukki'],
            'THRISSUR'           => ['hub_code' => 'TCR', 'city_label' => 'Thrissur'],
            'PALAKKAD'           => ['hub_code' => 'PGT', 'city_label' => 'Palakkad'],
            'MALAPPURAM'         => ['hub_code' => 'MLP', 'city_label' => 'Malappuram'],
            'WAYANAD'            => ['hub_code' => 'WYD', 'city_label' => 'Wayanad'],
            'KANNUR'             => ['hub_code' => 'CNN', 'city_label' => 'Kannur'],
            'KASARAGOD'          => ['hub_code' => 'KGD', 'city_label' => 'Kasaragod'],
            'PATHANAMTHITTA'     => ['hub_code' => 'PTA', 'city_label' => 'Pathanamthitta'],
            'CHENNAI'            => ['hub_code' => 'MAA', 'city_label' => 'Chennai'],
            'BANGALORE'          => ['hub_code' => 'BLR', 'city_label' => 'Bengaluru'],
            'BENGALURU'          => ['hub_code' => 'BLR', 'city_label' => 'Bengaluru'],
            'COIMBATORE'         => ['hub_code' => 'CJB', 'city_label' => 'Coimbatore'],
            'MADURAI'            => ['hub_code' => 'IXM', 'city_label' => 'Madurai'],
            'NAGERCOIL'          => ['hub_code' => 'NCJ', 'city_label' => 'Nagercoil'],
            'TIRUNELVELI'        => ['hub_code' => 'TEN', 'city_label' => 'Tirunelveli'],
            'MUMBAI'             => ['hub_code' => 'BOM', 'city_label' => 'Mumbai'],
            'DELHI'              => ['hub_code' => 'DEL', 'city_label' => 'Delhi'],
            'HYDERABAD'          => ['hub_code' => 'HYD', 'city_label' => 'Hyderabad'],
            'PUNE'               => ['hub_code' => 'PNQ', 'city_label' => 'Pune'],
            'KOLKATA'            => ['hub_code' => 'CCU', 'city_label' => 'Kolkata'],
            'AHMEDABAD'          => ['hub_code' => 'AMD', 'city_label' => 'Ahmedabad'],
        ];
        foreach ($cityMap as $needle => $hub) {
            if ($searchStr !== '' && str_contains($searchStr, $needle)) {
                return $hub;
            }
        }

        $cleanPin = preg_replace('/[^0-9]/', '', $postal);
        if (strlen($cleanPin) >= 3) {
            $pinMap = [
                '695' => ['hub_code' => 'TVM', 'city_label' => 'Thiruvananthapuram'],
                '682' => ['hub_code' => 'EKM', 'city_label' => 'Ernakulam'],
                '683' => ['hub_code' => 'EKM', 'city_label' => 'Ernakulam'],
                '691' => ['hub_code' => 'QLN', 'city_label' => 'Kollam'],
                '680' => ['hub_code' => 'TCR', 'city_label' => 'Thrissur'],
                '673' => ['hub_code' => 'CLT', 'city_label' => 'Kozhikode'],
                '686' => ['hub_code' => 'KTM', 'city_label' => 'Kottayam'],
                '688' => ['hub_code' => 'ALP', 'city_label' => 'Alappuzha'],
                '678' => ['hub_code' => 'PGT', 'city_label' => 'Palakkad'],
                '670' => ['hub_code' => 'CNN', 'city_label' => 'Kannur'],
                '671' => ['hub_code' => 'KGD', 'city_label' => 'Kasaragod'],
                '676' => ['hub_code' => 'MLP', 'city_label' => 'Malappuram'],
                '685' => ['hub_code' => 'IDK', 'city_label' => 'Idukki'],
                '689' => ['hub_code' => 'PTA', 'city_label' => 'Pathanamthitta'],
                '629' => ['hub_code' => 'NCJ', 'city_label' => 'Nagercoil'],
                '600' => ['hub_code' => 'MAA', 'city_label' => 'Chennai'],
                '560' => ['hub_code' => 'BLR', 'city_label' => 'Bengaluru'],
                '641' => ['hub_code' => 'CJB', 'city_label' => 'Coimbatore'],
            ];
            $prefix = substr($cleanPin, 0, 3);
            if (isset($pinMap[$prefix])) {
                return $pinMap[$prefix];
            }
        }

        $cleanName = trim($label);
        $alpha = strtoupper(preg_replace('/[^A-Za-z]/', '', $cleanName) ?: '');
        $code = strlen($alpha) >= 3 ? substr($alpha, 0, 3) : ($alpha !== '' ? str_pad($alpha, 3, 'X') : $fallbackCode);

        return [
            'city_label' => $cleanName !== '' ? strtoupper($cleanName) : 'LOCAL HUB',
            'hub_code' => $code,
        ];
    }

    public function resolveLogisticsHub(string $city, string $address, string $postal, CompanyWarrantySetting $settings): ?array
    {
        $rules = is_array($settings->shipping_logistics_hubs_json) ? $settings->shipping_logistics_hubs_json : [];
        if (empty($rules)) {
            return null;
        }

        $haystack = strtolower(trim($city . ' ' . $address . ' ' . $postal));
        foreach ($rules as $rule) {
            $pattern = strtolower(trim((string) ($rule['pattern'] ?? '')));
            if ($pattern !== '' && str_contains($haystack, $pattern)) {
                return [
                    'city_label' => (string) ($rule['city_label'] ?? $rule['hub_code'] ?? ''),
                    'hub_code' => strtoupper((string) ($rule['hub_code'] ?? '')),
                ];
            }
        }

        return null;
    }

    private function parseIdList(mixed $raw): array
    {
        if (empty($raw)) {
            return [];
        }
        $parts = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : []);

        return array_values(array_unique(array_filter(array_map('intval', $parts), fn ($id) => $id > 0)));
    }

    private function resolveContext(Request $request): CompanyContext
    {
        return $request->attributes->get(CompanyContext::class)
            ?? app(CompanyContextResolver::class)->forActor();
    }

    public function delete($id)
    {
        return DB::transaction(function () use ($id) {
            $packingSlip = PackingSlip::whereKey($id)->lockForUpdate()->firstOrFail();
            $sale = Sale::whereKey($packingSlip->sale_id)->lockForUpdate()->firstOrFail();
            $products = PackingSlipProduct::where('packing_slip_id', $id)->get();
            $posting = app(LegacyInventoryPosting::class);
            $posting->reverse($packingSlip, function () use ($posting, $packingSlip, $sale, $products) {
                $lines = [];
                foreach ($products as $product) {
                    if (Product::findOrFail($product->product_id)->type === 'combo') {
                        throw new \App\Services\Inventory\StockPolicyException('Historical combo packing slip requires a reviewed component snapshot before reversal.');
                    }
                    $saleLine = Product_Sale::where('sale_id', $sale->id)->where('product_id', $product->product_id)
                        ->where('variant_id', $product->variant_id)->firstOrFail();
                    $lines = array_merge($lines, $posting->saleLines($saleLine));
                }
                $posting->post($packingSlip, 'receive', $lines, (int) $sale->warehouse_id);
            });
            foreach ($products as $product) {
                Product_Sale::where('sale_id', $sale->id)->where('product_id', $product->product_id)
                    ->where('variant_id', $product->variant_id)->update(['is_packing' => false]);
                $product->delete();
            }
            $packingSlip->delete();
            $remaining = PackingSlip::where('sale_id', $sale->id)->pluck('id');
            $sale->update(['sale_status' => $remaining->isEmpty() ? 2 : 5]);
            if ($remaining->isEmpty()) {
                Delivery::where('sale_id', $sale->id)->delete();
            } else {
                Delivery::where('sale_id', $sale->id)->update(['packing_slip_ids' => $remaining->implode(',')]);
            }
            return redirect()->back()->with('message', __('db.Packing Slip deletes successfully'));
        });
    }
}
