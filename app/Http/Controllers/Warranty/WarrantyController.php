<?php

namespace App\Http\Controllers\Warranty;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Warranty;
use App\Services\Platform\CompanyContext;
use App\Services\Warranty\WarrantyEligibilityService;
use App\Services\Warranty\WarrantyService;
use App\Services\Warranty\WarrantySettingsService;
use App\Support\Database\SchemaCache;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WarrantyController extends Controller
{
    public function __construct(
        private readonly WarrantySettingsService $settings,
        private readonly WarrantyEligibilityService $eligibility,
        private readonly WarrantyService $warrantyService,
    ) {
    }

    private function context(Request $request): CompanyContext
    {
        return $request->attributes->get(CompanyContext::class);
    }

    public function index(Request $request)
    {
        $context = $this->context($request);
        $config = $this->settings->forCompany($context);

        if (!app(SchemaCache::class)->hasTable(DB::connection(), 'warranties')) {
            abort(503, 'Warranty schema migration is pending.');
        }

        $query = Warranty::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->with(['customer', 'sale', 'product', 'category'])
            ->orderByDesc('purchase_date')
            ->orderByDesc('id');

        if ($request->filled('search')) {
            $query->search((string) $request->input('search'));
        }
        if ($request->filled('order_no')) {
            $orderNo = trim((string) $request->input('order_no'));
            $query->where(function ($q) use ($orderNo) {
                $q->where('sale_order_no', 'like', "%{$orderNo}%")
                    ->orWhere('serial_number', 'like', "%{$orderNo}%")
                    ->orWhereHas('sale', fn ($sq) => $sq->where('reference_no', 'like', "%{$orderNo}%")->orWhere('customer_order_no', 'like', "%{$orderNo}%"));
            });
        }
        if ($request->filled('lab_no')) {
            $labNo = trim((string) $request->input('lab_no'));
            $query->where('lab_no', 'like', "%{$labNo}%");
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', (int) $request->input('customer_id'));
        }
        if ($request->filled('category_id')) {
            $query->where('category_id', (int) $request->input('category_id'));
        }
        if ($request->filled('date_from')) {
            $query->whereDate('purchase_date', '>=', (string) $request->input('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('purchase_date', '<=', (string) $request->input('date_to'));
        }

        $statusFilter = (string) $request->input('status', 'all');
        if ($statusFilter === 'expiring_30') {
            $query->expiringSoon(30);
        } elseif ($statusFilter === 'expiring_60') {
            $query->expiringSoon(60);
        } elseif ($statusFilter === 'expiring_90') {
            $query->expiringSoon(90);
        } elseif ($statusFilter === 'expired') {
            $today = now()->toDateString();
            $query->where(function ($q) use ($today) {
                $q->where('status', Warranty::STATUS_EXPIRED)
                    ->orWhere(fn ($q2) => $q2->where('status', Warranty::STATUS_ACTIVE)->whereDate('expiry_date', '<', $today));
            });
        } elseif ($statusFilter !== 'all' && in_array($statusFilter, Warranty::STATUSES, true)) {
            $query->where('status', $statusFilter);
        }

        $warranties = $query->paginate(25)->withQueryString();
        $stats = $this->warrantyService->dashboardStats($context);
        $customers = Customer::withoutGlobalScopes()->where('company_id', $context->companyId)->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $categories = Category::withoutGlobalScopes()->where('company_id', $context->companyId)->where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return view('backend.warranty.index', compact('warranties', 'stats', 'customers', 'categories', 'config'));
    }

    public function create(Request $request)
    {
        $context = $this->context($request);
        $config = $this->settings->forCompany($context);
        $customers = Customer::withoutGlobalScopes()->where('company_id', $context->companyId)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'phone_number']);
        $products = Product::withoutGlobalScopes()->where('company_id', $context->companyId)->where('is_active', true)->orderBy('name')->get();

        $prefillSale = $request->filled('sale_id')
            ? Sale::withoutGlobalScopes()->where('company_id', $context->companyId)->with('customer')->find((int) $request->input('sale_id'))
            : null;

        return view('backend.warranty.form', [
            'warranty' => null,
            'config' => $config,
            'customers' => $customers,
            'products' => $products,
            'prefillSale' => $prefillSale,
            'specFields' => is_array($config->custom_spec_schema_json) ? $config->custom_spec_schema_json : [],
        ]);
    }

    public function store(Request $request)
    {
        $context = $this->context($request);
        $config = $this->settings->forCompany($context);

        $validated = $request->validate([
            'sale_id' => 'nullable|integer',
            'sale_order_no' => 'nullable|string|max:80',
            'lab_no' => 'nullable|string|max:64',
            'product_id' => 'nullable|integer',
            'product_name' => 'required|string|max:255',
            'serial_number' => [
                'nullable', 'string', 'max:80',
                Rule::unique('warranties', 'serial_number')->where(fn ($q) => $q->where('company_id', $context->companyId)->whereNull('deleted_at')),
            ],
            'batch_number' => 'nullable|string|max:80',
            'manufacturing_date' => 'nullable|date',
            'customer_id' => 'nullable|integer',
            'retailer_name' => 'nullable|string|max:255',
            'end_user_name' => 'required|string|max:255',
            'end_user_phone' => 'nullable|string|max:30',
            'end_user_email' => 'nullable|email|max:191',
            'end_user_address' => 'nullable|string|max:1000',
            'end_user_photo' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
            'purchase_date' => 'required|date',
            'warranty_months' => 'required|integer|min:1|max:600',
            'status' => ['nullable', Rule::in(Warranty::STATUSES)],
            'notes' => 'nullable|string|max:2000',
            'specs' => 'nullable|array',
        ]);

        if (!empty($validated['product_id'])) {
            $product = Product::withoutGlobalScopes()->where('company_id', $context->companyId)->find($validated['product_id']);
            if ($product) {
                $validated['category_id'] = $product->category_id;
            }
        }

        if ($request->hasFile('end_user_photo')) {
            $file = $request->file('end_user_photo');
            $dir = public_path('uploads/warranties/' . $context->companyId);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $name = 'w_' . now()->format('YmdHis') . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $file->guessExtension();
            $file->move($dir, $name);
            $validated['end_user_photo'] = 'uploads/warranties/' . $context->companyId . '/' . $name;
        }

        $validated['specs_json'] = array_filter((array) ($validated['specs'] ?? []), fn ($v) => $v !== null && $v !== '');
        $warranty = $this->warrantyService->createWarranty($context, $validated, Auth::id());

        return redirect()->route('warranties.show', $warranty->id)
            ->with('message', 'Warranty card registered: ' . $warranty->serial_number);
    }

    public function show(Request $request, int $id)
    {
        $context = $this->context($request);
        $config = $this->settings->forCompany($context);

        $warranty = Warranty::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->with(['customer', 'sale', 'product', 'category', 'claimEvents.actor'])
            ->findOrFail($id);

        $verifyUrl = $this->warrantyService->publicVerifyUrl($warranty);

        return view('backend.warranty.show', compact('warranty', 'config', 'verifyUrl'));
    }

    public function edit(Request $request, int $id)
    {
        $context = $this->context($request);
        $config = $this->settings->forCompany($context);

        $warranty = Warranty::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->findOrFail($id);

        $customers = Customer::withoutGlobalScopes()->where('company_id', $context->companyId)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'phone_number']);
        $products = Product::withoutGlobalScopes()->where('company_id', $context->companyId)->where('is_active', true)->orderBy('name')->get();

        return view('backend.warranty.form', [
            'warranty' => $warranty,
            'config' => $config,
            'customers' => $customers,
            'products' => $products,
            'prefillSale' => null,
            'specFields' => is_array($config->custom_spec_schema_json) ? $config->custom_spec_schema_json : [],
        ]);
    }

    public function update(Request $request, int $id)
    {
        $context = $this->context($request);

        $warranty = Warranty::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'sale_order_no' => 'nullable|string|max:80',
            'lab_no' => 'nullable|string|max:64',
            'product_id' => 'nullable|integer',
            'product_name' => 'required|string|max:255',
            'serial_number' => [
                'required', 'string', 'max:80',
                Rule::unique('warranties', 'serial_number')
                    ->ignore($warranty->id)
                    ->where(fn ($q) => $q->where('company_id', $context->companyId)->whereNull('deleted_at')),
            ],
            'batch_number' => 'nullable|string|max:80',
            'manufacturing_date' => 'nullable|date',
            'customer_id' => 'nullable|integer',
            'retailer_name' => 'nullable|string|max:255',
            'end_user_name' => 'required|string|max:255',
            'end_user_phone' => 'nullable|string|max:30',
            'end_user_email' => 'nullable|email|max:191',
            'end_user_address' => 'nullable|string|max:1000',
            'end_user_photo' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
            'purchase_date' => 'required|date',
            'warranty_months' => 'required|integer|min:1|max:600',
            'status' => ['required', Rule::in(Warranty::STATUSES)],
            'notes' => 'nullable|string|max:2000',
            'claim_date' => 'nullable|date',
            'claim_notes' => 'nullable|string|max:2000',
            'specs' => 'nullable|array',
        ]);

        if (!empty($validated['customer_id']) && empty($validated['retailer_name'])) {
            $validated['retailer_name'] = Customer::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->whereKey((int) $validated['customer_id'])
                ->value('name');
        }

        if (!empty($validated['product_id'])) {
            $product = Product::withoutGlobalScopes()->where('company_id', $context->companyId)->find($validated['product_id']);
            if ($product) {
                $validated['category_id'] = $product->category_id;
            }
        }

        if ($request->hasFile('end_user_photo')) {
            $file = $request->file('end_user_photo');
            $dir = public_path('uploads/warranties/' . $context->companyId);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $name = 'w_' . now()->format('YmdHis') . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $file->guessExtension();
            $file->move($dir, $name);
            $validated['end_user_photo'] = 'uploads/warranties/' . $context->companyId . '/' . $name;
        }

        $validated['expiry_date'] = CarbonImmutable::parse($validated['purchase_date'])
            ->addMonths((int) $validated['warranty_months'])
            ->toDateString();
        $validated['specs_json'] = array_filter((array) ($validated['specs'] ?? []), fn ($v) => $v !== null && $v !== '');

        $oldStatus = (string) $warranty->status;
        $newStatus = (string) $validated['status'];

        $warranty->update($validated);
        if ($oldStatus !== $newStatus) {
            $this->warrantyService->logEvent(
                $context,
                $warranty,
                $oldStatus,
                $newStatus,
                $validated['claim_notes'] ?? 'Updated status via edit form',
                now()->toDateString(),
                Auth::id()
            );
        }

        return redirect()->route('warranties.show', $warranty->id)
            ->with('message', 'Warranty record updated.');
    }

    public function updateClaim(Request $request, int $id)
    {
        $context = $this->context($request);
        $warranty = Warranty::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', Rule::in(Warranty::STATUSES)],
            'claim_date' => 'nullable|date',
            'claim_notes' => 'nullable|string|max:2000',
        ]);

        $this->warrantyService->transitionClaimStatus(
            $warranty,
            $context,
            $validated['status'],
            $validated['claim_notes'] ?? null,
            $validated['claim_date'] ?? null,
            Auth::id()
        );

        return redirect()->route('warranties.show', $warranty->id)
            ->with('message', 'Warranty claim status updated.');
    }

    public function printCard(Request $request, int $id)
    {
        $context = $this->context($request);
        $config = $this->settings->forCompany($context);
        $company = Company::findOrFail($context->companyId);
        $warranty = Warranty::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->with(['customer', 'sale', 'product', 'category'])
            ->findOrFail($id);

        $verifyUrl = $this->warrantyService->publicVerifyUrl($warranty);

        return view('backend.warranty.card_print', compact('warranty', 'company', 'config', 'verifyUrl'));
    }

    public function destroy(Request $request, int $id)
    {
        $context = $this->context($request);
        $warranty = Warranty::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->findOrFail($id);

        $warranty->delete();

        return redirect()->route('warranties.index')
            ->with('message', 'Warranty deleted.');
    }

    public function serialLookup(Request $request)
    {
        $context = $this->context($request);
        $term = trim((string) $request->input('serial', ''));
        if ($term === '') {
            return response()->json(['found' => false]);
        }

        $warranty = Warranty::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->where(fn ($q) => $q->where('serial_number', $term)->orWhere('end_user_phone', $term))
            ->first();

        if (!$warranty) {
            return response()->json(['found' => false]);
        }

        return response()->json([
            'found' => true,
            'id' => $warranty->id,
            'serial_number' => $warranty->serial_number,
            'product_name' => $warranty->product_name,
            'status' => $warranty->effective_status,
            'end_user_name' => $warranty->end_user_name,
            'retailer_name' => $warranty->retailer_display_name,
        ]);
    }

    public function orderLookup(Request $request)
    {
        $context = $this->context($request);
        $raw = trim((string) $request->input('order_number', ''));
        if ($raw === '') {
            return response()->json(['found' => false]);
        }

        $sale = Sale::withoutGlobalScopes()
            ->where('company_id', $context->companyId)
            ->with(['customer', 'productSales.product.category'])
            ->where(function ($q) use ($raw) {
                $q->where('reference_no', $raw)
                    ->orWhere('customer_order_no', $raw)
                    ->orWhere('order_no', $raw)
                    ->orWhere('lab_no', $raw);
            })
            ->orderByDesc('id')
            ->first();

        if (!$sale) {
            return response()->json(['found' => false]);
        }

        $items = [];
        foreach ($sale->productSales as $line) {
            if (!$line->product) {
                continue;
            }
            $elig = $this->eligibility->resolveForProduct($line->product, $context);
            $items[] = [
                'product_id' => $line->product->id,
                'product_name' => $line->product->name,
                'qty' => (float) $line->qty,
                'eligible' => $elig['eligible'],
                'duration_months' => $elig['duration_months'],
            ];
        }

        return response()->json([
            'found' => true,
            'sale_id' => $sale->id,
            'sale_order_no' => $sale->customer_order_no ?: $sale->order_no ?: $sale->reference_no,
            'lab_no' => $sale->lab_no ?? '',
            'customer_id' => $sale->customer_id,
            'retailer_name' => $sale->customer?->name ?? '',
            'purchase_date' => $sale->created_at ? $sale->created_at->format('Y-m-d') : now()->toDateString(),
            'end_user_name' => $sale->end_user_name ?? '',
            'end_user_phone' => $sale->end_user_phone ?? '',
            'end_user_email' => $sale->end_user_email ?? '',
            'end_user_address' => $sale->end_user_address ?? '',
            'items' => $items,
        ]);
    }
}
