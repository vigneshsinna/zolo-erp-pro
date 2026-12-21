<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\Warehouse;
use App\Services\Commercial\CommercialPermission;
use App\Services\Commercial\OrderLifecycleService;
use App\Services\Fulfillment\LabNumberService;
use App\Services\Industry\IndustryProfileService;
use App\Services\Optical\OpticalSpecNormalizer;
use App\Services\Platform\CompanyContext;
use App\Services\Platform\CompanyContextResolver;
use App\Services\Warranty\WarrantySettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Fast keyboard-first Optical Phone Order Sheet.
 * Strictly isolated to the Optical industry profile; creates real SalesOrder records
 * through OrderLifecycleService::createSale() with atomic numbering and optional lab_no.
 */
final class OpticalOrderSheetController extends Controller
{
    private function context(Request $request, bool $write = false): CompanyContext
    {
        $context = $request->attributes->get(CompanyContext::class)
            ?? app(CompanyContextResolver::class)->forActor();

        abort_unless(
            $context && Schema::hasTable('sales_orders') && Schema::hasTable('commercial_order_items'),
            503,
            'Order lifecycle tables are not installed.'
        );

        abort_unless(
            IndustryProfileService::isOptical($context),
            403,
            'Fast Optical Order Sheet is available only for the Optical industry profile.'
        );

        app(CommercialPermission::class)->assert(
            $write ? 'sales-add' : 'sales-index',
            $context,
            (int) $request->user()->id
        );

        return $context;
    }

    public function index(Request $request)
    {
        $context = $this->context($request, false);
        $actorId = (int) $request->user()->id;

        $canCreate = true;
        try {
            app(CommercialPermission::class)->assert('sales-add', $context, $actorId);
        } catch (\Throwable) {
            $canCreate = false;
        }

        $customers = Customer::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'city', 'phone_number', 'customer_group_id']);

        $brands = Brand::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('is_active', true)
            ->orderBy('title')
            ->get(['id', 'title']);

        $warehouses = Warehouse::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('branch_id', $context->branchId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $defaultWarehouseId = $warehouses->first()?->id;

        $warrantySettingsSvc = app(WarrantySettingsService::class);
        $labService = app(LabNumberService::class);
        $labReceiptEnabled = $warrantySettingsSvc->isLabNoEnabled($context);
        $bulkPrintEnabled = $warrantySettingsSvc->isBulkPrintEnabled($context);
        $labSettings = $labReceiptEnabled ? $labService->getSettings($context) : [];
        $labAutoOnCreate = (bool) ($labSettings['auto_on_create'] ?? false);
        $labLabel = trim((string) ($labSettings['label'] ?? '')) ?: 'Lab No.';
        $nextLabPreview = ($labReceiptEnabled && $labService->hasSalesOrderColumn())
            ? $labService->previewNext($context)
            : null;

        $recentOrders = SalesOrder::visibleIn($context)
            ->with(['customer:id,name,city', 'items'])
            ->orderByDesc('id')
            ->limit(15)
            ->get();

        $brandMap = $brands->pluck('title', 'id');

        $productTypes = Schema::hasTable('product_types')
            ? \App\Models\ProductType::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->orderBy('name')
                ->pluck('name', 'id')
            : collect();

        return view('backend.optical.order_sheet', [
            'customers' => $customers,
            'brands' => $brands,
            'warehouses' => $warehouses,
            'defaultWarehouseId' => $defaultWarehouseId,
            'recentOrders' => $recentOrders,
            'brandMap' => $brandMap,
            'productTypes' => $productTypes,
            'canCreate' => $canCreate,
            'labReceiptEnabled' => $labReceiptEnabled,
            'bulkPrintEnabled' => $bulkPrintEnabled,
            'labAutoOnCreate' => $labAutoOnCreate,
            'labLabel' => $labLabel,
            'nextLabPreview' => $nextLabPreview,
            'businessDate' => now()->toDateString(),
            'idempotencySeed' => (string) Str::uuid(),
        ]);
    }

    public function products(Request $request): JsonResponse
    {
        $context = $this->context($request, false);

        $brandId = $request->integer('brand_id');
        $productTypeId = $request->integer('product_type_id');
        $term = trim((string) $request->query('q', ''));
        $limit = max(1, min(80, $request->integer('limit', 50)));

        $hasProductTypeCol = Schema::hasColumn('products', 'product_type_id');

        $query = Product::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('is_active', true)
            ->forBill('sale')
            ->with(['brand:id,title', 'tax:id,rate']);

        if ($brandId > 0) {
            $query->where('brand_id', $brandId);
        }

        if ($hasProductTypeCol && $productTypeId > 0) {
            $query->where('product_type_id', $productTypeId);
        }

        if ($term !== '') {
            $like = '%' . addcslashes($term, '%_\\') . '%';
            $query->where(function ($q) use ($like): void {
                $q->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like);
            });
        }

        $selectCols = ['id', 'name', 'code', 'brand_id', 'unit_id', 'sale_unit_id', 'price', 'tax_id'];
        if ($hasProductTypeCol) {
            $selectCols[] = 'product_type_id';
        }

        $products = $query
            ->orderBy('name')
            ->limit($limit)
            ->get($selectCols);

        $availableTypes = null;
        if ($hasProductTypeCol && $request->boolean('include_types') && Schema::hasTable('product_types')) {
            $typesQuery = DB::table('products as p')
                ->join('product_types as pt', 'pt.id', '=', 'p.product_type_id')
                ->where('p.company_id', $context->companyId)
                ->where('p.is_active', true)
                ->where('pt.company_id', $context->companyId)
                ->whereIn('p.product_usage', ['sale', 'composite']);
            if ($brandId > 0) {
                $typesQuery->where('p.brand_id', $brandId);
            }
            $availableTypes = $typesQuery
                ->distinct()
                ->orderBy('pt.name')
                ->get(['pt.id', 'pt.name'])
                ->map(static fn ($t): array => ['id' => (int) $t->id, 'name' => (string) $t->name])
                ->values()
                ->all();
        }

        $payload = [
            'items' => $products->map(static function (Product $product) use ($hasProductTypeCol): array {
                $unitId = (int) ($product->sale_unit_id ?: $product->unit_id);
                return [
                    'id' => (int) $product->id,
                    'name' => (string) $product->name,
                    'code' => (string) ($product->code ?? ''),
                    'brand_id' => $product->brand_id ? (int) $product->brand_id : null,
                    'brand_name' => (string) ($product->brand?->title ?? ''),
                    'product_type_id' => ($hasProductTypeCol && $product->product_type_id) ? (int) $product->product_type_id : null,
                    'unit_id' => $unitId > 0 ? $unitId : null,
                    'price' => round((float) ($product->price ?? 0), 2),
                    'tax_rate' => round((float) ($product->tax?->rate ?? 0), 2),
                ];
            })->values()->all(),
        ];

        if ($availableTypes !== null) {
            $payload['available_types'] = $availableTypes;
        }

        return response()->json($payload);
    }

    public function store(Request $request): JsonResponse
    {
        $context = $this->context($request, true);
        $actorId = (int) $request->user()->id;

        $validated = $request->validate([
            'business_date' => ['required', 'date_format:Y-m-d'],
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'group_by' => ['nullable', 'in:order,customer'],
            'auto_lab_no' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:6', 'max:100'],
            'orders' => ['required', 'array', 'min:1', 'max:50'],
            'orders.*.sheet_ord_no' => ['nullable', 'string', 'max:32'],
            'orders.*.customer_id' => ['required', 'integer', 'min:1'],
            'orders.*.brand_id' => ['nullable', 'integer', 'min:1'],
            'orders.*.product_type_id' => ['nullable', 'integer', 'min:1'],
            'orders.*.product_id' => ['nullable', 'integer', 'min:1'],
            'orders.*.qty' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
            'orders.*.is_pair' => ['nullable', 'boolean'],
            'orders.*.unit_rate' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'orders.*.discount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'orders.*.src_unc' => ['nullable', 'string', 'max:120'],
            'orders.*.dia' => ['nullable', 'string', 'max:16'],
            'orders.*.base' => ['nullable', 'string', 'max:20'],
            'orders.*.customer_order_no' => ['nullable', 'string', 'max:120'],
            'orders.*.remark' => ['nullable', 'string', 'max:1000'],
            'orders.*.eyes' => ['required', 'array'],
            'orders.*.eyes.re' => ['nullable', 'array'],
            'orders.*.eyes.le' => ['nullable', 'array'],
        ]);

        $groupBy = (string) ($validated['group_by'] ?? 'order');
        $autoLabNo = (bool) ($validated['auto_lab_no'] ?? false);
        $businessDate = (string) $validated['business_date'];
        $warehouseId = (int) $validated['warehouse_id'];
        $sheetKey = (string) $validated['idempotency_key'];

        $warehouse = Warehouse::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('branch_id', $context->branchId)
            ->where('is_active', true)
            ->find($warehouseId);
        if (!$warehouse) {
            throw ValidationException::withMessages([
                'warehouse_id' => 'Select an active warehouse in the current branch.',
            ]);
        }

        // Preload referenced customers, brands, and products strictly within current company.
        $customerIds = collect($validated['orders'])->pluck('customer_id')->map(fn ($v) => (int) $v)->unique()->all();
        $customers = Customer::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('is_active', true)
            ->whereIn('id', $customerIds)
            ->get()
            ->keyBy('id');

        $productIds = collect($validated['orders'])->flatMap(function (array $row): array {
            $ids = [];
            if (!empty($row['product_id'])) {
                $ids[] = (int) $row['product_id'];
            }
            foreach (['re', 'le'] as $eye) {
                if (!empty($row['eyes'][$eye]['product_id'])) {
                    $ids[] = (int) $row['eyes'][$eye]['product_id'];
                }
            }
            return $ids;
        })->unique()->all();

        $products = Product::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('is_active', true)
            ->forBill('sale')
            ->with('brand:id,title')
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        $brandTitles = Brand::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->pluck('title', 'id');

        $productTypeNames = Schema::hasTable('product_types')
            ? \App\Models\ProductType::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->pluck('name', 'id')
            : collect();

        $pendingProduct = null;

        $errors = [];
        $preparedBlocks = [];

        foreach ($validated['orders'] as $idx => $row) {
            $rowNum = $idx + 1;
            $customerId = (int) $row['customer_id'];
            $customer = $customers->get($customerId);
            if (!$customer) {
                $errors["orders.{$idx}.customer_id"] = "Row {$rowNum}: Select an active customer in this company.";
                continue;
            }

            $re = is_array($row['eyes']['re'] ?? null) ? $row['eyes']['re'] : [];
            $le = is_array($row['eyes']['le'] ?? null) ? $row['eyes']['le'] : [];
            $reActive = $this->hasEyeData($re);
            $leActive = $this->hasEyeData($le);

            if (!$reActive && !$leActive) {
                $errors["orders.{$idx}.eyes"] = "Row {$rowNum}: Enter power (SPH/CYL/AXIS/ADD) for RE, LE, or both.";
                continue;
            }

            $rowDia = null;
            $rowBase = null;
            try {
                $rowDia = OpticalSpecNormalizer::normalizeDia($row['dia'] ?? null, "orders.{$idx}.dia");
                $rowBase = OpticalSpecNormalizer::normalizePower($row['base'] ?? null, "orders.{$idx}.base");
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    $errors[$field] = "Row {$rowNum}: " . $messages[0];
                }
                continue;
            }

            $eyeCount = ($reActive ? 1 : 0) + ($leActive ? 1 : 0);
            $hasExplicitPair = array_key_exists('is_pair', $row) && $row['is_pair'] !== null && $row['is_pair'] !== '';
            $rowQtyOverride = isset($row['qty']) && $row['qty'] !== '' && $row['qty'] !== null ? (float) $row['qty'] : null;
            if ($rowQtyOverride !== null) {
                $rowTotalQty = $rowQtyOverride;
            } elseif ($hasExplicitPair) {
                $rowTotalQty = filter_var($row['is_pair'], FILTER_VALIDATE_BOOLEAN) ? 1.0 : 0.5;
            } else {
                $rowTotalQty = $eyeCount === 2 ? 1.0 : 0.5;
            }
            $perEyeQty = $eyeCount === 2 ? round($rowTotalQty / 2, 4) : $rowTotalQty;

            $rowDiscount = isset($row['discount']) && $row['discount'] !== '' ? max(0.0, (float) $row['discount']) : 0.0;
            $perEyeDiscount = $eyeCount === 2 ? round($rowDiscount / 2, 4) : $rowDiscount;

            $brandId = !empty($row['brand_id']) ? (int) $row['brand_id'] : null;
            $brandName = $brandId ? (string) ($brandTitles[$brandId] ?? '') : '';
            $productTypeId = !empty($row['product_type_id']) ? (int) $row['product_type_id'] : null;
            $productTypeName = $productTypeId ? (string) ($productTypeNames[$productTypeId] ?? '') : '';
            $srcUnc = trim((string) ($row['src_unc'] ?? ''));
            $custOrdNo = trim((string) ($row['customer_order_no'] ?? ''));
            $remark = trim((string) ($row['remark'] ?? ''));
            $sheetOrdNo = trim((string) ($row['sheet_ord_no'] ?? sprintf('%02d', $rowNum)));

            $items = [];
            $grossTotal = 0.0;
            $discountTotal = 0.0;

            foreach (['re' => 'R', 'le' => 'L'] as $eyeKey => $eyeCode) {
                $eyeData = $eyeKey === 're' ? $re : $le;
                if (!($eyeKey === 're' ? $reActive : $leActive)) {
                    continue;
                }

                $prodId = !empty($eyeData['product_id']) ? (int) $eyeData['product_id'] : (int) ($row['product_id'] ?? 0);
                $isPendingProduct = false;
                if ($prodId > 0) {
                    $product = $products->get($prodId);
                    if (!$product) {
                        $errors["orders.{$idx}.product_id"] = "Row {$rowNum} ({$eyeCode}): Selected lens product was not found in this company.";
                        continue;
                    }
                } else {
                    $pendingProduct ??= $this->resolvePendingOpticalProduct($context);
                    $product = $pendingProduct;
                    $isPendingProduct = true;
                }

                try {
                    $sph = OpticalSpecNormalizer::normalizePower($eyeData['sph'] ?? null, "orders.{$idx}.eyes.{$eyeKey}.sph");
                    $cyl = OpticalSpecNormalizer::normalizePower($eyeData['cyl'] ?? null, "orders.{$idx}.eyes.{$eyeKey}.cyl");
                    $axis = OpticalSpecNormalizer::normalizeAxis($eyeData['axis'] ?? null, "orders.{$idx}.eyes.{$eyeKey}.axis");
                    $addition = OpticalSpecNormalizer::normalizePower($eyeData['addition'] ?? null, "orders.{$idx}.eyes.{$eyeKey}.addition");
                    if ($cyl !== null && $cyl !== '0.00' && $axis === null) {
                        throw ValidationException::withMessages([
                            "orders.{$idx}.eyes.{$eyeKey}.axis" => "Axis (0–180°) is required when CYL is non-zero.",
                        ]);
                    }
                } catch (ValidationException $e) {
                    foreach ($e->errors() as $field => $messages) {
                        $errors[$field] = "Row {$rowNum} ({$eyeCode}): " . $messages[0];
                    }
                    continue;
                }

                $grossPairRate = isset($row['unit_rate']) && $row['unit_rate'] !== '' && $row['unit_rate'] !== null
                    ? max(0.0, (float) $row['unit_rate'])
                    : (float) ($product->price ?? 0);

                $lineQty = $perEyeQty;
                $lineGross = round($grossPairRate * $lineQty, 4);
                $lineDiscount = min($lineGross, $perEyeDiscount);
                $netUnitPrice = $lineQty > 0 ? round(max(0.0, $lineGross - $lineDiscount) / $lineQty, 4) : 0.0;

                $grossTotal += $lineGross;
                $discountTotal += $lineDiscount;

                $effectiveBrand = $brandName !== '' ? $brandName : (string) ($product->brand?->title ?? '');
                $effectiveTypeId = $productTypeId ?: (!empty($product->product_type_id) ? (int) $product->product_type_id : null);
                $effectiveTypeName = $productTypeName !== '' ? $productTypeName : ($effectiveTypeId ? (string) ($productTypeNames[$effectiveTypeId] ?? '') : '');
                $rxMeta = array_filter([
                    'sheet_ord_no' => $sheetOrdNo,
                    'brand_id' => $brandId ?: ($product->brand_id ? (int) $product->brand_id : null),
                    'brand_name' => $effectiveBrand !== '' ? $effectiveBrand : null,
                    'product_type_id' => $effectiveTypeId,
                    'lens_type_label' => $effectiveTypeName !== '' ? $effectiveTypeName : null,
                    'src_unc' => $srcUnc !== '' ? $srcUnc : null,
                    'gross_pair_rate' => $grossPairRate,
                    'line_discount' => $lineDiscount,
                    'party_order_no' => $custOrdNo !== '' ? $custOrdNo : null,
                    'product_pending' => $isPendingProduct ? true : null,
                ], static fn ($v) => $v !== null && $v !== '');

                $item = [
                    'product_id' => (int) $product->id,
                    'sale_unit_id' => (int) ($product->sale_unit_id ?: $product->unit_id),
                    'qty' => $lineQty,
                    'net_unit_price' => $netUnitPrice,
                    'lr' => $eyeCode,
                    'sph' => $sph,
                    'cyl' => $cyl,
                    'axis' => $axis,
                    'addition' => $addition,
                    'dia' => $rowDia,
                    'base' => $rowBase,
                    'prescription_json' => $rxMeta,
                ];
                $items[] = $item;
            }

            if ($items === []) {
                continue;
            }

            $preparedBlocks[] = [
                'customer' => $customer,
                'customer_id' => $customerId,
                'sheet_ord_no' => $sheetOrdNo,
                'customer_order_no' => $custOrdNo,
                'remark' => $remark,
                'items' => $items,
                'gross_total' => round($grossTotal, 2),
                'discount_total' => round($discountTotal, 2),
                'net_total' => round(max(0.0, $grossTotal - $discountTotal), 2),
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($preparedBlocks === []) {
            throw ValidationException::withMessages([
                'orders' => 'Add at least one complete optical order row.',
            ]);
        }

        // Group blocks according to selected mode: 1 SalesOrder per row block or merged per customer.
        $groups = [];
        if ($groupBy === 'customer') {
            foreach ($preparedBlocks as $block) {
                $cid = $block['customer_id'];
                if (!isset($groups[$cid])) {
                    $groups[$cid] = [
                        'key' => 'cust-' . $cid,
                        'customer' => $block['customer'],
                        'customer_id' => $cid,
                        'sheet_ord_nos' => [],
                        'customer_order_nos' => [],
                        'remarks' => [],
                        'items' => [],
                        'gross_total' => 0.0,
                        'discount_total' => 0.0,
                        'net_total' => 0.0,
                    ];
                }
                $groups[$cid]['sheet_ord_nos'][] = $block['sheet_ord_no'];
                if ($block['customer_order_no'] !== '') {
                    $groups[$cid]['customer_order_nos'][] = $block['customer_order_no'];
                }
                if ($block['remark'] !== '') {
                    $groups[$cid]['remarks'][] = $block['remark'];
                }
                array_push($groups[$cid]['items'], ...$block['items']);
                $groups[$cid]['gross_total'] += $block['gross_total'];
                $groups[$cid]['discount_total'] += $block['discount_total'];
                $groups[$cid]['net_total'] += $block['net_total'];
            }
            $groups = array_values($groups);
        } else {
            foreach ($preparedBlocks as $i => $block) {
                $groups[] = [
                    'key' => 'row-' . $i,
                    'customer' => $block['customer'],
                    'customer_id' => $block['customer_id'],
                    'sheet_ord_nos' => [$block['sheet_ord_no']],
                    'customer_order_nos' => $block['customer_order_no'] !== '' ? [$block['customer_order_no']] : [],
                    'remarks' => $block['remark'] !== '' ? [$block['remark']] : [],
                    'items' => $block['items'],
                    'gross_total' => $block['gross_total'],
                    'discount_total' => $block['discount_total'],
                    'net_total' => $block['net_total'],
                ];
            }
        }

        $lifecycle = app(OrderLifecycleService::class);
        $labService = app(LabNumberService::class);
        $created = [];

        DB::transaction(function () use ($groups, $businessDate, $warehouseId, $sheetKey, $context, $actorId, $lifecycle, $labService, $autoLabNo, &$created): void {
            foreach ($groups as $group) {
                $partyOrdNo = implode(', ', array_unique($group['customer_order_nos']));
                $noteParts = [];
                if ($partyOrdNo !== '') {
                    $noteParts[] = 'Order No: ' . $partyOrdNo;
                }
                if ($group['remarks'] !== []) {
                    $noteParts[] = implode(' | ', array_unique($group['remarks']));
                }
                $note = $noteParts !== [] ? implode(' · ', $noteParts) : null;

                $payload = [
                    'business_date' => $businessDate,
                    'customer_id' => $group['customer_id'],
                    'warehouse_id' => $warehouseId,
                    'note' => $note,
                    'items' => $group['items'],
                ];

                $orderKey = substr($sheetKey . ':' . $group['key'], 0, 148);
                $order = $lifecycle->createSale($payload, $orderKey, $context, $actorId);

                if ($autoLabNo && $labService->hasSalesOrderColumn() && empty($order->lab_no)) {
                    $labService->ensureOrderForPrint($order, $context);
                }

                $attrs = is_array($order->attributes_json ?? null) ? $order->attributes_json : [];
                $attrs['source'] = 'optical_order_sheet';
                $attrs['sheet_ord_nos'] = $group['sheet_ord_nos'];
                if ($partyOrdNo !== '') {
                    $attrs['customer_order_no'] = $partyOrdNo;
                }
                $attrs['gross_total'] = round($group['gross_total'], 2);
                $attrs['discount_total'] = round($group['discount_total'], 2);
                $attrs['net_total'] = round($group['net_total'], 2);
                $order->forceFill(['attributes_json' => $attrs])->save();

                $created[] = [
                    'id' => (int) $order->id,
                    'reference_no' => (string) $order->reference_no,
                    'lab_no' => $order->lab_no ? (string) $order->lab_no : null,
                    'customer_name' => (string) $group['customer']->name,
                    'customer_order_no' => $partyOrdNo,
                    'sheet_ord_nos' => $group['sheet_ord_nos'],
                    'item_count' => count($group['items']),
                    'net_total' => round($group['net_total'], 2),
                    'lab_receipt_url' => route('sale.lab_receipt', ['id' => $order->id, 'order' => 1, 'autoprint' => 1]),
                ];
            }
        });

        $orderIds = implode(',', array_column($created, 'id'));
        $warrantySettingsSvc = app(WarrantySettingsService::class);
        $bulkLabUrl = ($warrantySettingsSvc->isBulkPrintEnabled($context) && $warrantySettingsSvc->isLabNoEnabled($context))
            ? route('sale.bulk_lab_receipts', ['order_ids' => $orderIds, 'autoprint' => 1])
            : (count($created) === 1 ? $created[0]['lab_receipt_url'] : null);

        return response()->json([
            'success' => true,
            'count' => count($created),
            'orders' => $created,
            'bulk_lab_url' => $bulkLabUrl,
        ], 201);
    }

    /** @param array<string, mixed> $eye */
    private function hasEyeData(array $eye): bool
    {
        foreach (['sph', 'cyl', 'axis', 'addition'] as $field) {
            if (isset($eye[$field]) && trim((string) $eye[$field]) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Resolve or lazily create a company-scoped placeholder product so fast phone
     * intake orders can be created even when the exact SKU is not yet selected.
     */
    private function resolvePendingOpticalProduct(CompanyContext $context): Product
    {
        $code = 'OPT-RX-PENDING';
        $existing = Product::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where('code', $code)
            ->first();

        if ($existing) {
            if (!$existing->is_active) {
                $existing->forceFill(['is_active' => true])->save();
            }
            return $existing;
        }

        $unitId = (int) (DB::table('units')
            ->where('company_id', $context->companyId)
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id') ?? 0);

        if ($unitId <= 0) {
            $unitPayload = [
                'company_id' => $context->companyId,
                'unit_code' => 'pair',
                'unit_name' => 'Pair',
                'operator' => '*',
                'operation_value' => 1,
                'is_active' => true,
            ];
            if (Schema::hasColumn('units', 'created_at')) {
                $unitPayload['created_at'] = now();
                $unitPayload['updated_at'] = now();
            }
            $unitId = (int) DB::table('units')->insertGetId($unitPayload);
        }

        $payload = [
            'company_id' => $context->companyId,
            'name' => 'Optical RX Order (Pending Item)',
            'code' => $code,
            'type' => 'service',
            'barcode_symbology' => 'C128',
            'unit_id' => $unitId,
            'sale_unit_id' => $unitId,
            'purchase_unit_id' => $unitId,
            'cost' => 0,
            'price' => 0,
            'qty' => 0,
            'is_active' => true,
            'product_usage' => 'composite',
        ];

        $product = new Product();
        $filtered = [];
        foreach ($payload as $col => $val) {
            if (Schema::hasColumn('products', $col)) {
                $filtered[$col] = $val;
            }
        }
        $product->forceFill($filtered)->save();

        return $product;
    }
}
