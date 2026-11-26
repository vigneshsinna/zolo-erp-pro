# Warranty, End-User Order Capture, Lab Receipt, Multi-Format Shipping Labels & Reports — Low-Level Agent Task Specification

> **Document Type:** Executable Engineering Runbook for Low-Level Execution Agents  
> **Target Repository:** `f:\PROJECTS\WEBSITES\zolo-erp-pro` (active branch: `ui`)  
> **Reference Implementation (Read-Only Source for Logic & Print Layouts):** `F:\PROJECTS\WEBSITES\lenzbreeze`  
> **Laravel / PHP Stack:** Laravel 13.40.0 on PHP 8.5.12 | MySQL 8.4 / MariaDB  

---

## 0. Mandatory Operating Rules & Hard Guardrails (READ BEFORE TOUCHING CODE)

Every rule below is **NON-NEGOTIABLE**. Violating any of these will break existing CI gates or tenant isolation.

### 0.1 Zero Core Modifications
NEVER alter core accounting, stock ledger, or platform capability contracts:
- DO NOT modify `app/Services/Commercial/SalePostingService.php`
- DO NOT modify `app/Services/Commercial/PurchasePostingService.php`
- DO NOT modify `app/Services/Accounting/*` or `app/Services/Inventory/InventoryMovementService.php`
- DO NOT modify `app/Services/Platform/CapabilityCatalog.php` (`DEFINITIONS['service.warranty_amc']`, `SWITCHABLE`, or `OPTIONAL_ACTIVATION_READY = false`) or `app/Services/Platform/CapabilityService.php`.
  - **Why:** `tests/Feature/SwitchableCapabilityTest.php` and `tests/Feature/CapabilityEngineTest.php` assert exact switchable and per-profile capability lists. Company-level customization for this module lives in `company_warranty_settings`, NOT in `CapabilityCatalog::SWITCHABLE`.

### 0.2 Zero Hardcoding & 100% Company-Profile-Agnostic
The reference repo `F:\PROJECTS\WEBSITES\lenzbreeze` contains single-tenant optical hardcoding. **NEVER copy those literals:**
- **FORBIDDEN strings/literals:** `'RAJ LENS HOUSE'`, `'LB-'`, category IDs `[3, 4]`, optical-only profile locks for warranty/end-user/shipping/lab, hardcoded city-to-hub maps without DB config, or global unscoped `general_settings` lookups.
- **Company-Profile-Agnostic:** Works identically across ALL company profiles (`general_trading`, `fmcg`, `textile`, `timber`, `solar`, `opticals`) whenever the company enables the module in **Settings → Company Profile** (`company_warranty_settings.warranty_enabled`, `lab_no_enabled`, `shipping_labels_enabled`).
- **Retailer vs End-User Model:** In B2B/B2B2C orders, `sales.customer_id` is the billed Retailer/Dealer/Store, while the Manufacturer issues warranty to the **End User** (`sales.end_user_name`, `end_user_phone`, `end_user_email`, `end_user_address` and `warranties.end_user_*`).

### 0.3 3-Tier Warranty Eligibility & Duration Cascade
Resolve whether a product/line qualifies for warranty and for how long using this exact precedence order:
1. **Product Override (`products`):**
   - `products.warranty_enabled`: `null` = **Inherit from Category**, `1` (`true`) = **Force Enable Warranty**, `0` (`false`) = **Force Exclude (No Warranty)**.
   - Product duration (`products.warranty` + `products.warranty_type` in `days|months|years`) overrides category/company duration when > 0.
2. **Category Default (`categories`):**
   - `categories.has_warranty` (`boolean`, default `false`): governs items in that category when `products.warranty_enabled` is `null`.
   - `categories.default_warranty_months` (`unsignedSmallInteger`, nullable): used when item has no explicit `products.warranty`.
3. **Company Default (`company_warranty_settings`):**
   - `default_category_policy`: `'opt_in'` (only categories with `has_warranty = true` or products with `warranty_enabled = true`) vs `'all_unless_excluded'` (all products warrantable unless category `has_warranty === false` explicitly or `products.warranty_enabled === false`).
   - `default_warranty_months` (`unsignedSmallInteger`, default `12`): fallback duration when neither product nor category specifies duration.

### 0.4 Mandatory `Schema::hasTable` & `Schema::hasColumn` Guards on Shared Code
`CompanyContextTestCase` creates lightweight minimal database fixtures (without running all migrations). Any query or column write on new tables (`company_warranty_settings`, `warranties`, `warranty_claim_events`) or new columns (`categories.has_warranty`, `products.warranty_enabled`, `sales.lab_no`) executed inside shared code paths MUST be guarded with `Schema::hasTable(...)` / `Schema::hasColumn(...)` before reading or writing.
Shared paths requiring guards:
- `resources/views/backend/layout/sidebar.blade.php`
- `app/Services/Commercial/ProductQueryService.php`
- `app/Services/Commercial/CommercialApplicationService.php`
- `app/Http/Controllers/CompanyProfileController.php`
- `app/Http/Controllers/SaleController.php`
- `app/Services/Warranty/WarrantySettingsService.php`

### 0.5 Strict Multi-Tenancy (`company_id`) & Atomic Concurrency
- **Every new table MUST have `company_id`** (indexed) and Eloquent models MUST use `App\Models\Concerns\ScopesCompanyQueries`.
- Always resolve tenant via `app(CompanyContextResolver::class)->resolve()` or explicit `CompanyContext` — NEVER trust `company_id` from request payload.
- All counter increments (`LabNumberService`, warranty `serial_number` generation) MUST run inside `DB::transaction()` with `->lockForUpdate()`.
- Never modify historical migrations (2014–2026); create **new additive migrations only**.

### 0.6 Important Repo Fact: Sales Entry Screen Location
- `resources/views/backend/sale/create.blade.php` **DOES NOT EXIST** (`SaleController::create()` redirects to `route('sales.index', ['new' => 1])`). All order-creation form inputs, end-user capture drawer fields, and live calculation JS belong in `resources/views/backend/sale/index.blade.php`.

### 0.7 Design Tokens & UI Rules (`AGENTS.md` §4.4 & `tests/Unit/DesignTokensTest.php`)
- **Non-print Blade views (`index.blade.php`, `form.blade.php`, `show.blade.php`, `settings.blade.php`, `public_verify.blade.php`, `warranty_register.blade.php`, `warranty_claims.blade.php`, `periodic_billing.blade.php`):**
  - ZERO `<style>` tags.
  - ZERO inline `style="..."` attributes (only literal `display: none` or Blade `{{ ... }}` dynamic tokens if unavoidable; prefer CSS classes).
  - ZERO hardcoded indigo/violet hex codes (`#4f46e5`, `#6366f1`, `#7c3aed`, `#7c5cc4`, `#8b5cf6`).
  - Place all styles in `public/css/pages/warranty.css` loaded via `@push('css')` using `var(--z-primary)`, `var(--zp-800)`, `var(--z-ink)`, `var(--neo-surface)`, `var(--neo-bg)`, `var(--neo-border)`.
  - Reuse `.kpi-summary-strip` → `.kpi-card` → `.z-icon-tile.z-tone-*`, `.desk-filter-card`, `.desk-card-wrapper`, `<table class="table table-sm">` inside `.table-responsive`, Bootstrap `.badge.badge-*`, and Dripicons (`dripicons-*`).
- **Printable Blade views containing `<style>` blocks MUST match `DesignTokensTest::SKIP_VIEWS` regex** (`#/(mail|emails?)/|invoice|print|receipt|reciept|pdf|label|barcode|/auth/#i`):
  - Use filenames: `card_print.blade.php`, `address_print.blade.php`, `lab_receipt.blade.php`, `packing_slip/invoice.blade.php`, `periodic_billing_print.blade.php`, `customer_group_summary_print.blade.php`.

### 0.8 Database & PHPUnit Safety
- **NEVER** run `php artisan migrate`, `db:seed`, or tests against `zoloerp` on port `3307` or production.
- Always run PHPUnit with `$env:ERP_TEST_MYSQL="1"`:
  ```powershell
  $env:ERP_TEST_MYSQL="1"; php vendor/bin/phpunit tests/Unit/DesignTokensTest.php
  ```

---

## Task 1: Additive Database Migrations & Eloquent Models

### Objective
Create tenant-scoped warranty/claim/settings tables, extend `categories`, `products`, and `sales` additively, create new models, and fix the dangling `Sale::saleWarrantyGuarantees()` relationship.

### Reference Source Files (Read-Only)
- `F:\PROJECTS\WEBSITES\lenzbreeze\database\migrations\2026_02_19_111731_create_warranties_table.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\database\migrations\2026_03_02_000002_extend_warranties_table.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\database\migrations\2026_07_10_000001_add_has_warranty_to_categories_table.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\database\migrations\2026_11_14_000001_add_lab_no_to_sales_and_general_settings.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\app\Models\Warranty.php`

### Target Files
- Create `database/migrations/2026_11_27_000001_create_company_warranty_settings_table.php`
- Create `database/migrations/2026_11_27_000002_create_warranties_table.php`
- Create `database/migrations/2026_11_27_000003_create_warranty_claim_events_table.php`
- Create `database/migrations/2026_11_27_000004_add_warranty_and_lab_columns_to_erp_tables.php`
- Create `app/Models/CompanyWarrantySetting.php`
- Create `app/Models/Warranty.php`
- Create `app/Models/WarrantyClaimEvent.php`
- Edit `app/Models/Category.php`
- Edit `app/Models/Product.php`
- Edit `app/Models/Sale.php`

### Detailed Steps

1. **Create migration `2026_11_27_000001_create_company_warranty_settings_table.php`**:
   If `!Schema::hasTable('company_warranty_settings')`, create table:
   - `id` (`bigIncrements`)
   - `company_id` (`unsignedBigInteger`, unique)
   - `warranty_enabled` (`boolean`, default `false`)
   - `serial_prefix` (`string(24)`, default `'WRN-'`) — admin-configurable per company
   - `serial_next_number` (`unsignedInteger`, default `1`)
   - `serial_padding` (`unsignedTinyInteger`, default `6`)
   - `default_warranty_months` (`unsignedSmallInteger`, default `12`)
   - `default_category_policy` (`string(32)`, default `'opt_in'`) — `'opt_in'` | `'all_unless_excluded'`
   - `auto_create_on_sale` (`boolean`, default `true`)
   - `require_end_user_on_warranty_sale` (`boolean`, default `false`)
   - `allow_public_verification` (`boolean`, default `true`)
   - `custom_spec_schema_json` (`json`, nullable) — stores industry/company-specific warranty card specification fields (e.g. Optical presets `{key, label, type, group}`, Serial/IMEI presets, Solar capacity presets, Appliance model presets — **zero hardcoded schema in PHP**; optical preset helper returns default JSON only when company chooses "Load Optical Preset" or profile is `opticals`)
   - `card_terms_text` (`text`, nullable)
   - `lab_no_enabled` (`boolean`, default `false`)
   - `lab_no_prefix` (`string(30)`, nullable, default `''`)
   - `lab_no_next` (`unsignedInteger`, default `1`)
   - `lab_no_padding` (`unsignedTinyInteger`, default `0`)
   - `lab_no_reset_mode` (`string(20)`, default `'continuous'`) — `'continuous'|'daily'|'monthly'|'cyclic'`
   - `lab_no_max` (`unsignedInteger`, nullable)
   - `lab_no_last_reset_period` (`string(20)`, nullable)
   - `lab_no_auto_on_create` (`boolean`, default `true`)
   - `lab_no_auto_on_print` (`boolean`, default `true`)
   - `lab_no_label` (`string(40)`, nullable, default `'Job / Lab No.'`)
   - `lab_no_position` (`string(20)`, default `'top-right'`) — `'top-right'|'header-date'|'bottom-right'|'bottom-left'`
   - `lab_no_font_size` (`unsignedTinyInteger`, default `18`)
   - `lab_no_color` (`string(20)`, default `'#000000'`)
   - `shipping_labels_enabled` (`boolean`, default `true`)
   - `default_shipping_format` (`string(20)`, default `'a6'`) — `'a6'|'a5_full'|'a5_dual'|'thermal_100mm'`
   - `shipping_logistics_hubs_json` (`json`, nullable) — admin-configured PIN/city-to-hub mapping array `[{pattern, city_label, hub_code}]`
   - `timestamps`

2. **Create migration `2026_11_27_000002_create_warranties_table.php`**:
   If `!Schema::hasTable('warranties')`, create table:
   - `id`, `company_id` (`unsignedBigInteger`, indexed), `branch_id` (`unsignedBigInteger`, nullable, indexed)
   - `sale_id` (`unsignedBigInteger`, nullable, indexed), `product_sale_id` (`unsignedBigInteger`, nullable), `sale_order_no` (`string(80)`, nullable), `lab_no` (`string(64)`, nullable, indexed)
   - `product_id` (`unsignedBigInteger`, nullable, indexed), `category_id` (`unsignedBigInteger`, nullable)
   - `product_name` (`string(255)`), `serial_number` (`string(80)`), `batch_number` (`string(80)`, nullable), `manufacturing_date` (`date`, nullable)
   - **Retailer / Store (Billed Customer on Order):** `customer_id` (`unsignedBigInteger`, nullable, indexed), `retailer_name` (`string(255)`, nullable)
   - **End User (Warranty Beneficiary):** `end_user_name` (`string(255)`), `end_user_phone` (`string(30)`, nullable, indexed), `end_user_email` (`string(191)`, nullable), `end_user_address` (`text`, nullable), `end_user_photo` (`string(255)`, nullable)
   - **Flexible Specifications:** `specs_json` (`json`, nullable) — holds industry/company spec fields dynamically (`right_eye_sph`, `left_eye_sph`, `panel_wattage`, `inverter_serial`, `frame_model`, etc.)
   - **Coverage & Lifecycle:** `purchase_date` (`date`), `warranty_months` (`unsignedSmallInteger`, default `12`), `expiry_date` (`date`, indexed), `status` (`string(24)`, default `'active'`, indexed) — `'active'|'expired'|'under_claim'|'approved'|'rejected'|'resolved'|'void'`
   - **Claims & Audit:** `notes` (`text`, nullable), `claim_date` (`date`, nullable), `claim_notes` (`text`, nullable), `created_by` (`unsignedBigInteger`, nullable), `timestamps`, `softDeletes`
   - **Unique constraint:** `$table->unique(['company_id', 'serial_number'], 'warranties_company_serial_unique');`
   - Compound index: `['company_id', 'status', 'expiry_date']`.

3. **Create migration `2026_11_27_000003_create_warranty_claim_events_table.php`**:
   If `!Schema::hasTable('warranty_claim_events')`, create immutable event history table:
   - `id`, `company_id` (`unsignedBigInteger`, indexed), `warranty_id` (`unsignedBigInteger`, indexed), `from_status` (`string(24)`, nullable), `to_status` (`string(24)`), `remarks` (`text`, nullable), `actor_id` (`unsignedBigInteger`, nullable), `event_date` (`date`), `timestamps`.

4. **Create migration `2026_11_27_000004_add_warranty_and_lab_columns_to_erp_tables.php`**:
   Use `Schema::hasColumn` guards before adding each column:
   - `categories`: `has_warranty` (`boolean`, default `false`, after `is_active`), `default_warranty_months` (`unsignedSmallInteger`, nullable, after `has_warranty`).
   - `products`: `warranty_enabled` (`boolean`, nullable, after `warranty_type` — `null` = Inherit Category, `1` = Force Enable, `0` = Force Exclude).
   - `sales`: `lab_no` (`string(64)`, nullable, indexed, after `reference_no`). (Note: `end_user_name`, `end_user_phone`, `end_user_email`, `end_user_address`, `customer_order_no`, `order_no` already exist on `sales` via `2026_11_11_000002`, so guard each with `!Schema::hasColumn('sales', ...)` just in case a clean schema needs them).

5. **Create Models**:
   - `app/Models/CompanyWarrantySetting.php`: Uses `ScopesCompanyQueries`; `$casts` for booleans and `custom_spec_schema_json` (`array`), `shipping_logistics_hubs_json` (`array`).
   - `app/Models/Warranty.php`: Uses `ScopesCompanyQueries`, `SoftDeletes`; defines constants `STATUS_ACTIVE`, `STATUS_EXPIRED`, `STATUS_UNDER_CLAIM`, `STATUS_APPROVED`, `STATUS_REJECTED`, `STATUS_RESOLVED`, `STATUS_VOID`, `STATUSES`; relations `company()`, `sale()`, `product()`, `category()`, `customer()`, `claimEvents()`; scopes `expiringSoon(int $days = 30)`, `withClaims()`, `search(string $term)`; accessor `getIsExpiredAttribute()` & `getEffectiveStatusAttribute()`.
   - `app/Models/WarrantyClaimEvent.php`: Uses `ScopesCompanyQueries`.

6. **Update Existing Models**:
   - `app/Models/Category.php`: Add `'has_warranty'`, `'default_warranty_months'` to `$fillable`, cast `'has_warranty' => 'boolean'`.
   - `app/Models/Product.php`: Add `'warranty_enabled'` to `$fillable`, cast `'warranty_enabled' => 'boolean'`.
   - `app/Models/Sale.php`: Add `'lab_no'` to `$fillable`; keep `saleWarrantyGuarantees()` as an alias or replace with `warranties(): HasMany` pointing to `Warranty::class` (`saleWarrantyGuarantees()` currently references non-existent `SaleWarrantyGuarantee` — verify with grep across the codebase before removing `saleWarrantyGuarantees()` name; keeping `warranties()` AND pointing `saleWarrantyGuarantees()` to `Warranty::class` preserves backwards compatibility safely!).

### Definition of Done
- [ ] All 4 migrations run cleanly (`up` and `down`) on a disposable test database without errors.
- [ ] `Warranty::STATUSES` includes all 7 lifecycle states.
- [ ] `warranties.serial_number` is unique per `(company_id, serial_number)` (not globally unique).

### Verification
```powershell
Get-ChildItem database/migrations/2026_11_27_*.php | ForEach-Object { php -l $_.FullName }
php -l app/Models/CompanyWarrantySetting.php; php -l app/Models/Warranty.php; php -l app/Models/WarrantyClaimEvent.php; php -l app/Models/Category.php; php -l app/Models/Product.php; php -l app/Models/Sale.php
```

---

## Task 2: Domain Services (`WarrantySettingsService`, `WarrantyEligibilityService`, `WarrantyService`, `LabNumberService`)

### Objective
Build pure, multi-tenant domain services that encapsulate settings resolution, 3-tier eligibility inheritance, atomic serial & lab numbering, end-user warranty creation from orders, and claim state transitions.

### Reference Source Files (Read-Only)
- `F:\PROJECTS\WEBSITES\lenzbreeze\app\Services\LabNumberService.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\app\Http\Controllers\Admin\WarrantyController.php`

### Target Files
- Create `app/Services/Warranty/WarrantySettingsService.php`
- Create `app/Services/Warranty/WarrantyEligibilityService.php`
- Create `app/Services/Warranty/WarrantyService.php`
- Create `app/Services/Fulfillment/LabNumberService.php`

### Detailed Steps

1. **`App\Services\Warranty\WarrantySettingsService`**:
   - `forCompany(CompanyContext|int $company): CompanyWarrantySetting` — returns cached/fetched record (auto-creating sensible defaults with `warranty_enabled = false`, `serial_prefix = 'WRN-'` if missing). Guard with `Schema::hasTable('company_warranty_settings')`, returning an unsaved in-memory `CompanyWarrantySetting` model with `warranty_enabled = false` when table doesn't exist in minimal test fixtures.
   - `isWarrantyEnabled(CompanyContext|int $company): bool`
   - `isLabNoEnabled(CompanyContext|int $company): bool`
   - `isShippingLabelsEnabled(CompanyContext|int $company): bool`
   - `saveForCompany(CompanyContext $context, array $validated): CompanyWarrantySetting` — persists all toggles, prefixes, reset modes, hub JSON, and custom spec schema JSON.
   - `presetSpecTemplates(): array` — returns optional template arrays keyed by preset name (`'opticals'`, `'electronics_serial'`, `'solar_energy'`, `'general'`) that an admin can click to load into `custom_spec_schema_json` in Settings UI. **NEVER auto-applied by hardcoded profile checks unless the admin explicitly loads or saves it** (except optional opt-in seed when first enabling on `opticals` industry if `custom_spec_schema_json` is null, editable anytime).

2. **`App\Services\Warranty\WarrantyEligibilityService`**:
   - `resolveForProduct(Product $product, CompanyContext|int $company): array` returning:
     ```php
     [
         'eligible' => bool,
         'duration_months' => int,
         'source' => 'product_override'|'category'|'company_default'|'disabled',
     ]
     ```
   - Exact cascade:
     1. If company warranty module is disabled -> `['eligible' => false, 'duration_months' => 0, 'source' => 'disabled']`.
     2. Check `$product->warranty_enabled`: if `false` (strict `=== false` or `=== 0`) -> `eligible = false, source = 'product_override'`.
     3. Determine duration helper `durationInMonths(Product $p, ?Category $cat, CompanyWarrantySetting $settings): int`:
        - If `$p->warranty > 0`: convert `$p->warranty_type` (`days` => `max(1, (int) ceil($p->warranty / 30))`, `years` => `$p->warranty * 12`, `months` => `(int) $p->warranty`).
        - Else if `$cat && $cat->default_warranty_months > 0` -> `(int) $cat->default_warranty_months`.
        - Else -> `(int) max(1, $settings->default_warranty_months)`.
     4. If `$product->warranty_enabled === true` -> `eligible = true, source = 'product_override'`.
     5. Else inspect `$product->category`:
        - If `$settings->default_category_policy === 'all_unless_excluded'`: eligible unless category explicitly exists and `(bool) $category->has_warranty === false` AND company policy wasn't opt-out-only — clarify explicitly: if `$category && $category->has_warranty === false` when category record has explicit exclusion or keep crisp semantics: in `'opt_in'` mode, requires `$category->has_warranty == true`; in `'all_unless_excluded'` mode, eligible if `$category === null || $category->has_warranty` (meaning default categories don't block unless unchecked, or add `warranty_policy` on category). Let's use unambiguous rule: in `'opt_in'`, `$category && $category->has_warranty`; in `'all_unless_excluded'`, always `true` unless `products.warranty_enabled === false` OR `$category` explicitly marked `has_warranty = false` when saved with `'0'`. Document both clearly in service docblock and test both!

3. **`App\Services\Warranty\WarrantyService`**:
   - `generateUniqueSerial(CompanyContext $context): string` — inside `DB::transaction()`, selects `CompanyWarrantySetting::where('company_id', $context->companyId)->lockForUpdate()->firstOrCreate(...)`, formats `{serial_prefix}{str_pad(next, padding, '0', STR_PAD_LEFT)}`, checks collision against `warranties` for that company, increments `serial_next_number`, saves, returns string.
   - `createWarranty(CompanyContext $context, array $data, ?int $actorId = null): Warranty` — auto-calculates `expiry_date` via `Carbon::parse($purchaseDate)->addMonths($months)` if blank, assigns serial via `generateUniqueSerial()` if blank, fills `customer_id`, `retailer_name` from `Customer::forCompany($context)->find($customerId)->name` if omitted, saves `end_user_*` and `specs_json`, creates initial `WarrantyClaimEvent` (`to_status = $warranty->status`).
   - `createFromSale(Sale $sale, CompanyContext $context, array $overrides = [], ?int $actorId = null): Collection` — iterates `$sale->productSales()->with('product.category')->get()`:
     - For each line whose product passes `WarrantyEligibilityService::resolveForProduct()`, checks if a `Warranty` already exists for `product_sale_id` (idempotent; skips duplicates).
     - Uses `$sale->end_user_name` (or fallback `$sale->billing_name` / customer name ONLY if `require_end_user_on_warranty_sale` is false; if `$sale->end_user_name` empty AND product eligible, populates cleanly from order end-user or skips cleanly if `$overrides['skip_if_no_end_user']` is not wanted — create warranty using `end_user_name ?: ($sale->customer->name ?? 'End User')` AND populate `retailer_name` from `$sale->customer->name` so B2B+B2C always works seamlessly).
     - Merges `product_sales.prescription_json` / `sph`/`cyl`/`axis`/`addition`/`base`/`lr`/`dia` or `$overrides['line_specs'][$line->id]` into `specs_json` when non-empty.
   - `transitionClaimStatus(Warranty $warranty, CompanyContext $context, string $newStatus, ?string $remarks = null, ?string $claimDate = null, ?int $actorId = null): Warranty` — validates company ownership + allowed transition, updates `status`, `claim_date`, `claim_notes`, logs immutable `WarrantyClaimEvent`.
   - `dashboardStats(CompanyContext $context): array` — single company-scoped query returning `total_active`, `expiring_soon` (next 30 days), `under_claim`, `resolved`.

4. **`App\Services\Fulfillment\LabNumberService`** (refactored multi-tenant version of `F:\PROJECTS\WEBSITES\lenzbreeze\app\Services\LabNumberService.php`):
   - Constants: `POSITIONS = ['top-right', 'header-date', 'bottom-right', 'bottom-left']`, `RESET_MODES = ['continuous', 'daily', 'monthly', 'cyclic']`.
   - All methods take `CompanyContext|int $company` (ZERO global `general_settings` queries!):
     - `getSettings(CompanyContext|int $company): array`
     - `previewNext(CompanyContext|int $company, ?Carbon $at = null): ?string`
     - `claimNext(CompanyContext $context, ?Carbon $at = null): ?string` (wrapped in `DB::transaction()` with `->lockForUpdate()` on `company_warranty_settings`)
     - `resolveForCreate(CompanyContext $context, ?string $requestedLabNo = null): ?string`
     - `applyManualUpdate(CompanyContext $context, string $labNo): string`
     - `ensureForPrint(Sale $sale, CompanyContext $context): ?string`
   - Support reset modes identically to reference (`daily` resets on `Y-m-d` period change, `monthly` resets on `Y-m` change, `cyclic` wraps back to `1` after `$labNoMax`).

### Definition of Done
- [ ] Zero unscoped queries (`where('company_id', ...)` present on every DB lookup).
- [ ] `WarrantyEligibilityService` tested for all 3 cascade tiers (Company opt-in/all, Category flag/duration, Product inherit/enable/exclude + days/months/years).
- [ ] `LabNumberService` atomic counter increments under `lockForUpdate()` and supports all 4 reset modes per company.

### Verification
```powershell
php -l app/Services/Warranty/WarrantySettingsService.php; php -l app/Services/Warranty/WarrantyEligibilityService.php; php -l app/Services/Warranty/WarrantyService.php; php -l app/Services/Fulfillment/LabNumberService.php
```

---

## Task 3: Company Profile Settings, Category & Product Customization UI

### Objective
Expose full company-level module enablement and deep customization under Settings → Company Profile (plus dedicated advanced settings tab/page), and wire Category + Product warranty flags across web UI and line-item search.

### Reference Source Files (Read-Only)
- `F:\PROJECTS\WEBSITES\lenzbreeze\resources\views\salepro\backend\category\create.blade.php` (`has_warranty` toggle)
- `F:\PROJECTS\WEBSITES\lenzbreeze\app\Http\Controllers\SalePro\CategoryController.php`

### Target Files & Exact Line Anchors
- Edit `app/Http/Controllers/CompanyProfileController.php` (`edit()`, `update()`)
- Edit `resources/views/backend/company/profile.blade.php` (around lines 86–105 `Features` card)
- Create `app/Http/Controllers/Warranty/WarrantySettingsController.php`
- Create `resources/views/backend/warranty/settings.blade.php`
- Edit `app/Services/Platform/SettingsCatalog.php` (around lines 22–49 `Documents` / `Customization` sections)
- Edit `app/Http/Controllers/CategoryController.php` (`store()` line 133+, `edit()` line 210+, `update()` line 220+)
- Edit `resources/views/backend/category/create.blade.php` (`#editModal` around line 51 & JS `.open-EditCategoryDialog` around line 191)
- Edit `resources/views/backend/layout/main.blade.php` (`#category-modal` around lines 670–695)
- Edit `app/Http/Controllers/ProductController.php` (`store()` around line 495, `update()` around line 1719)
- Edit `resources/views/backend/product/create.blade.php` (around line 339 `Warranty and Guarantee`)
- Edit `resources/views/backend/product/edit.blade.php` (around line 305)
- Edit `app/Services/Commercial/ProductQueryService.php` (lines 19–26 and 81–102)

### Detailed Steps

1. **Company Profile (`CompanyProfileController` & `company/profile.blade.php`)**:
   - In `CompanyProfileController::edit()`, pass `'warrantySettings' => app(WarrantySettingsService::class)->forCompany($context)`.
   - In `company/profile.blade.php` (under `Features`, line ~101), add three company-level switches (NO `<style>` or forbidden inline CSS):
     - Checkbox `warranty_enabled` ("Enable Warranty, End-User Registration & Claims Module")
     - Checkbox `lab_no_enabled` ("Enable Lab / Job Sheet Numbering & Receipts on Orders")
     - Checkbox `shipping_labels_enabled` ("Enable Multi-Format Shipping Labels & Address Stickers")
     - Link to `<a href="{{ route('warranty.settings') }}">Configure prefixes, defaults, custom spec fields, lab rules & logistics hubs →</a>`.
   - In `CompanyProfileController::update()`, persist those 3 booleans via `WarrantySettingsService::saveForCompany($context, ...)` guarded by `Schema::hasTable('company_warranty_settings')`.

2. **Warranty & Fulfillment Advanced Settings Page (`WarrantySettingsController` + `warranty/settings.blade.php`)**:
   - Registers routes `GET settings/warranty` (`warranty.settings`) and `POST settings/warranty` (`warranty.settings.update`).
   - Add entry in `SettingsCatalog.php` (`Warranty & Fulfillment` visible when admin / `$access->allows('general_setting')`).
   - Configurable sections inside `.desk-card-wrapper` cards:
     - **Warranty Core**: `warranty_enabled`, `serial_prefix`, `serial_next_number`, `serial_padding`, `default_warranty_months`, `default_category_policy` (`opt_in` vs `all_unless_excluded`), `auto_create_on_sale`, `require_end_user_on_warranty_sale`, `allow_public_verification`, `card_terms_text`.
     - **Custom Specification Schema Builder (`custom_spec_schema_json`)**: JS repeater to add/remove custom warranty fields `{key, label, type: text|number|select, group}` + one-click preset buttons (`Load Optical Rx Preset`, `Load Electronics/Serial Preset`, `Load Solar/Appliance Preset`, `Clear`). Zero hardcoded assumptions in runtime rendering!
     - **Lab / Job No. Rules**: `lab_no_enabled`, `lab_no_label`, `lab_no_prefix`, `lab_no_next`, `lab_no_padding`, `lab_no_reset_mode`, `lab_no_max`, `lab_no_auto_on_create`, `lab_no_auto_on_print`, `lab_no_position`, `lab_no_font_size`, `lab_no_color`, plus live preview badge.
     - **Shipping Labels & Logistics Hubs**: `shipping_labels_enabled`, `default_shipping_format` (`a6|a5_full|a5_dual|thermal_100mm`), dynamic repeater for `shipping_logistics_hubs_json` (`pattern`, `city_label`, `hub_code`) so companies define their own courier sorting codes (instead of hardcoding Tamil Nadu towns!).

3. **Category Warranty Defaults (`CategoryController`, `category/create.blade.php`, `main.blade.php`)**:
   - In `main.blade.php` (`#category-modal` lines 670–695) and `category/create.blade.php` (`#editModal` line 51):
     - Add checkbox `name="has_warranty" value="1"` ("Enable Warranty Coverage by Default for this Category")
     - Add number input `name="default_warranty_months" min="1" max="600"` ("Default Warranty Duration (Months)")
     - Guard UI block only if `Schema::hasColumn('categories', 'has_warranty')`.
   - In `category/create.blade.php` `.open-EditCategoryDialog` JS (line 191): set `has_warranty` checkbox & `default_warranty_months` input from AJAX response.
   - In `CategoryController::store()` (line 179) and `update()` (line 227): handle `has_warranty` (`$request->boolean('has_warranty')`) and `default_warranty_months` guarded with `Schema::hasColumn('categories', 'has_warranty')`.

4. **Product Warranty Override (`ProductController`, `product/create.blade.php`, `product/edit.blade.php`, `ProductQueryService`)**:
   - In `product/create.blade.php` (line 339) and `product/edit.blade.php` (line 305):
     - Add `<select name="warranty_enabled" class="form-control selectpicker">`:
       - `""` → `Inherit from Category`
       - `"1"` → `Force Enable Warranty`
       - `"0"` → `Force Exclude (No Warranty)`
   - In `ProductController::store()` (line 495) and `update()` (line 1719): map `''` → `null`, `'1'` → `true`, `'0'` → `false`, guarded with `Schema::hasColumn('products', 'warranty_enabled')`.
   - In `ProductQueryService.php` (lines 19–26 & 81–102):
     - Left join `categories` when `Schema::hasColumn('categories', 'has_warranty')`, or eager-check category; include `'warranty_eligible' => bool` and `'warranty_months' => int` in formatted JSON array using `WarrantyEligibilityService`, guarded cleanly with `Schema::hasTable` / `Schema::hasColumn` so `CompanyContextTestCase` fixtures without those columns never fail!

### Definition of Done
- [ ] Company profile toggles enable/disable warranty, lab no, and shipping labels independently per company (across ALL profiles).
- [ ] Category modal Create & Edit persist `has_warranty` and `default_warranty_months`.
- [ ] Product Create & Edit persist 3-state `warranty_enabled` (`Inherit`/`Enable`/`Exclude`).
- [ ] `ProductQueryService::search()` returns `warranty_eligible` and `warranty_months` safely even on minimal test schemas.

### Verification
```powershell
php -l app/Http/Controllers/CompanyProfileController.php; php -l app/Http/Controllers/Warranty/WarrantySettingsController.php; php -l app/Http/Controllers/CategoryController.php; php -l app/Http/Controllers/ProductController.php; php -l app/Services/Commercial/ProductQueryService.php
$env:ERP_TEST_MYSQL="1"; php vendor/bin/phpunit tests/Unit/DesignTokensTest.php
```

---

## Task 4: Sales Order Entry Integration (End-User Details, Lab No. & Auto-Warranty)

### Objective
Decouple End-User capture, Lab Receipt button, and Warranty tab in `resources/views/backend/sale/index.blade.php` from `$isOpticalProfile`, drive them via `WarrantySettingsService`, show per-line eligibility badges, capture `end_user_*` + `lab_no` + custom warranty specs across ALL company profiles, and auto-create `warranties` records on commercial sale posting.

### Reference Source Files (Read-Only)
- `F:\PROJECTS\WEBSITES\lenzbreeze\app\Http\Controllers\SalePro\SaleController.php` (warranty auto-creation & `lab_no` capture)
- `F:\PROJECTS\WEBSITES\lenzbreeze\app\Services\LabNumberService.php`

### Target Files & Exact Line Anchors
- Edit `resources/views/backend/sale/index.blade.php` (lines 75, 230, 347, 393–399, 554, 932, 1067–1104, 2046, 4557–4564, 4625, 4683, 4736)
- Edit `app/Services/Commercial/LegacyCommercialCommand.php` (lines 30–51)
- Edit `app/Services/Commercial/CommercialApplicationService.php` (lines 218–245)

### Detailed Steps

1. **Decouple & Generalize `resources/views/backend/sale/index.blade.php`**:
   - Near line 75 (where `$isOpticalProfile` is computed), also compute (guarded by `Schema::hasTable('company_warranty_settings')`):
     - `$warrantySettings = ...`
     - `$warrantyEnabled = (bool) ($warrantySettings->warranty_enabled ?? false);`
     - `$labReceiptEnabled = (bool) ($warrantySettings->lab_no_enabled ?? false) || !empty($isOpticalProfile);`
     - `$shippingLabelsEnabled = (bool) ($warrantySettings->shipping_labels_enabled ?? true);`
   - Update UI visibility flags:
     - Top bar quick trigger `#btn-quick-optical` (line ~230): show `@if(!empty($isOpticalProfile) || $warrantyEnabled)`, update label dynamically: `$isOpticalProfile ? 'Rx & End-User' : 'End-User & Warranty'`.
     - Bottom bar Lab Receipt button `#btn-view-to-lab` (line ~347): show `@if($labReceiptEnabled)` with configurable button label `{{ $warrantySettings->lab_no_label ?: 'Lab / Job Receipt' }}`. Also add a Shipping Label quick button `#btn-view-shipping-label` when `$shippingLabelsEnabled`.
     - Tab `#tab-optical` / `#pane-optical` (lines 932 & 1067): show `@if(!empty($isOpticalProfile) || $warrantyEnabled)`:
       - Keep **End-User & Warranty Beneficiary** fields (`drawer-end-user-name`, `drawer-end-user-phone`, `drawer-end-user-email`, `drawer-end-user-address`, `drawer-customer-order-no`) ALWAYS visible inside `#pane-optical` when EITHER `$warrantyEnabled` OR `$isOpticalProfile` is active.
       - Add **Lab / Job Reference** (`lab_no` + `Auto` preview button calling `route('sale.lab_no.next')`) when `$labReceiptEnabled`.
       - Add toggle `"Issue Manufacturer Warranty Cards on Save"` (`create_warranty_on_sale`, pre-checked from `$warrantySettings->auto_create_on_sale`) + dynamic `custom_spec_schema_json` inputs rendered safely via JS/Blade.
       - Keep Optical Rx grid (`fitting_charge`, `tinting_cost`, `sph`, `cyl`, `axis`, `addition`, `base`, `lr`, `dia`) wrapped strictly inside `@if(!empty($isOpticalProfile))` so non-optical profiles stay clean!
     - Hidden form fields (lines 393–399): include `hidden-end-user-name/phone/email/address`, `hidden-customer-order-no`, `hidden-lab-no`, `hidden-create-warranty`, `hidden-warranty-specs-json`. Sync in JS (`window.warrantyEnabled`, `window.labReceiptEnabled`) identically to existing lines 4557–4564.
     - Line item table rows: display subtle `.badge.badge-light` `"Warranty: X mo"` when selected product returns `warranty_eligible: true` from `ProductQueryService`.

2. **Preserve Warranty / Spec Payload in `LegacyCommercialCommand.php` (lines 30–51)**:
   - Allow `line_specs` / `warranty_specs` / `serial_number` per item in the parallel-array loop if submitted, and preserve top-level `lab_no`, `end_user_*`, `create_warranty_on_sale`, `warranty_specs_json`.

3. **Persist `lab_no` & Auto-Create Warranties in `CommercialApplicationService.php` (lines 218–245)**:
   - Extend the `$opticalFields` loop (`line 220`) to include `'lab_no'`.
   - If `$kind === 'sale'` and `Schema::hasTable('company_warranty_settings')`:
     - If `$settings->lab_no_enabled && $settings->lab_no_auto_on_create && empty($saveFields['lab_no']) && Schema::hasColumn('sales', 'lab_no')`: call `app(LabNumberService::class)->claimNext($context)` before saving.
     - If `$settings->require_end_user_on_warranty_sale` is `true`, check if any sale item is warranty-eligible via `WarrantyEligibilityService`: if so and `empty(trim((string) ($data['end_user_name'] ?? '')))`, throw `ValidationException::withMessages(['end_user_name' => 'End-user name is required for warrantable items on this order.'])`.
     - After `$document->forceFill($saveFields)->save()` inside the transaction, if `$settings->warranty_enabled` and `($data['create_warranty_on_sale'] ?? $settings->auto_create_on_sale)` and `Schema::hasTable('warranties')`: call `app(WarrantyService::class)->createFromSale($document, $context, ['specs' => $data['warranty_specs_json'] ?? []], $actor->id ?? null)`.

### Definition of Done
- [ ] Non-optical companies (e.g. `general_trading`, `solar`, `textile`) with `warranty_enabled = true` see End-User & Warranty tab on Sales Entry without seeing Optical Rx power grids.
- [ ] Saving a sale with a warranty-eligible product automatically generates `Warranty` row(s) linking Retailer (`customer_id`) and End User (`end_user_*`) + auto `lab_no` when enabled.
- [ ] Existing `OpticalProfileIsolationAndProductBoxesTest` and `OpticalsProfileAndVouchersTest` still pass 100%.

### Verification
```powershell
php -l resources/views/backend/sale/index.blade.php; php -l app/Services/Commercial/LegacyCommercialCommand.php; php -l app/Services/Commercial/CommercialApplicationService.php
$env:ERP_TEST_MYSQL="1"; php vendor/bin/phpunit tests/Feature/OpticalProfileIsolationAndProductBoxesTest.php tests/Feature/OpticalsProfileAndVouchersTest.php tests/Unit/DesignTokensTest.php
```

---

## Task 5: Full Warranty Desk, Claims Lifecycle, Print Card & Public Verify Portal

### Objective
Deliver the complete Warranty & Claims management desk (list, KPI strip, create/edit, claim workflow modal/page, A4/card print view, QR verification portal) styled strictly with zoloERP design tokens.

### Reference Source Files (Read-Only)
- `F:\PROJECTS\WEBSITES\lenzbreeze\app\Http\Controllers\Admin\WarrantyController.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\resources\views\admin\warranties\form.blade.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\resources\views\admin\warranties\show.blade.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\resources\views\pages\warranty.blade.php`

### Target Files
- Create `app/Http/Controllers/Warranty/WarrantyController.php`
- Create `app/Http/Controllers/Warranty/PublicWarrantyController.php`
- Create `public/css/pages/warranty.css`
- Create `resources/views/backend/warranty/index.blade.php`
- Create `resources/views/backend/warranty/form.blade.php`
- Create `resources/views/backend/warranty/show.blade.php`
- Create `resources/views/backend/warranty/card_print.blade.php` (printable filename matches `DesignTokensTest::SKIP_VIEWS`)
- Create `resources/views/backend/warranty/public_verify.blade.php` (public lookup view — must pass `DesignTokensTest`!)
- Edit `routes/web.php`
- Edit `resources/views/backend/layout/sidebar.blade.php`

### Detailed Steps

1. **Routes (`routes/web.php`)**:
   - **Public route (rate-limited, no auth):**
     - `GET warranty/verify` → `PublicWarrantyController@index` (`warranty.public.verify`) — requires explicit company token/slug OR unique serial lookup that resolves cleanly WITHOUT exposing other companies' bulk lists. Wait: since `(company_id, serial_number)` can theoretically overlap across tenants if two companies pick `WRN-000001`, resolve by optional `?company={id}` or signed hash token `?token=...` on QR codes + exact `serial_number`!
   - **Authenticated company-scoped routes** inside `middleware(['auth', 'company.context', 'common'])`:
     - `GET warranties` → `WarrantyController@index` (`warranties.index`)
     - `GET warranties/data` / `POST warranties/data` → `WarrantyController@data` (`warranties.data`)
     - `GET warranties/create` → `WarrantyController@create` (`warranties.create`)
     - `POST warranties` → `WarrantyController@store` (`warranties.store`)
     - `GET warranties/order-lookup` → `WarrantyController@orderLookup` (`warranties.order_lookup`)
     - `GET warranties/serial-lookup` → `WarrantyController@serialLookup` (`warranties.serial_lookup`)
     - `GET warranties/{id}` → `WarrantyController@show` (`warranties.show`)
     - `GET warranties/{id}/edit` → `WarrantyController@edit` (`warranties.edit`)
     - `PUT warranties/{id}` → `WarrantyController@update` (`warranties.update`)
     - `POST warranties/{id}/claim` → `WarrantyController@updateClaim` (`warranties.claim`)
     - `GET warranties/{id}/print-card` → `WarrantyController@printCard` (`warranties.print_card`)
     - `DELETE warranties/{id}` → `WarrantyController@destroy` (`warranties.destroy`)

2. **Sidebar Integration (`resources/views/backend/layout/sidebar.blade.php`)**:
   - Under `Operations` (around line 310), compute cleanly with `Schema::hasTable('company_warranty_settings')` guard:
     ```php
     $hasWarrantyModule = \Illuminate\Support\Facades\Schema::hasTable('company_warranty_settings')
         && app(\App\Services\Warranty\WarrantySettingsService::class)->isWarrantyEnabled($navigationContext);
     ```
   - Also include `$hasWarrantyModule` in `$hasOperations` check so the `Operations` heading appears even on `general_trading` when warranty is enabled!
   - Add menu group `#warranty-menu` with links:
     - `Warranty Register` (`route('warranties.index')`)
     - `Register New Warranty` (`route('warranties.create')`)
     - `Warranty Settings` (`route('warranty.settings')`)
     - Report links under `#report` (see Task 8).

3. **Controllers & Views**:
   - `WarrantyController`:
     - Strictly checks `WarrantySettingsService::isWarrantyEnabled($context)` (returning helpful setup prompt or 403 if disabled, configurable).
     - `index`: passes KPI stats (`total_active`, `expiring_soon`, `under_claim`, `resolved`) + filter dropdowns (status, product category, expiring within days, retailer/customer).
     - `orderLookup`: searches `Sale::forCompany($context)` by `reference_no` / `order_no` / `lab_no`, returning billed customer + `end_user_*` + eligible line items.
     - `serialLookup`: searches `Warranty::forCompany($context)` by `serial_number` / `end_user_phone`.
     - `store` / `update`: handles optional `end_user_photo` upload stored under `public/uploads/warranties/{companyId}/` (with MIME/size validation `mimes:jpg,jpeg,png|max:2048`).
     - `updateClaim`: calls `WarrantyService::transitionClaimStatus(...)` recording immutable `WarrantyClaimEvent`.
     - `printCard`: renders `card_print.blade.php` with Company Logo (`$company->logo`), legal/trade name (`$company->trade_name ?: $company->legal_name`), dynamic `specs_json` table, retailer name, end-user details, signed QR code URL (`Milon\Barcode` `DNS2D::getBarcodeSVG(...)`), and `card_terms_text`.
   - `warranty/index.blade.php`:
     - Follow `stock_report.blade.php` structure:
       - Command bar `<x-inventory-command-bar>` or `.comm-bar` + `"Register Warranty"` button + `"Settings"` button.
       - `.kpi-summary-strip` with 4 `.kpi-card` tiles (`z-tone-success`, `z-tone-warning`, `z-tone-danger`, `z-tone-primary`) and Dripicons.
       - `.desk-filter-card` for filters.
       - `.desk-card-wrapper` with DataTables / `.table.table-sm` inside `.table-responsive`.
   - ALL CSS in `public/css/pages/warranty.css` loaded via `@push('css')`. Zero `<style>` tags in `index.blade.php`, `form.blade.php`, `show.blade.php`, `settings.blade.php`, `public_verify.blade.php`.

### Definition of Done
- [ ] All routes resolve (`php artisan route:cache` succeeds).
- [ ] Sidebar shows Warranty menu for ANY profile that turns on `warranty_enabled = true`.
- [ ] `DesignTokensTest.php` passes 100% with zero violations on all new Blade views.
- [ ] Warranty Card print includes QR verification link and company-configured terms with zero hardcoded company/brand names.

### Verification
```powershell
php -l app/Http/Controllers/Warranty/WarrantyController.php; php -l app/Http/Controllers/Warranty/PublicWarrantyController.php
$env:ERP_TEST_MYSQL="1"; php vendor/bin/phpunit tests/Unit/DesignTokensTest.php
php artisan route:cache
```

---

## Task 6: Generalized Lab / Job Receipt & 100mm Customer Address Sticker

### Objective
Upgrade `SaleController::genLabReceipt()` + `resources/views/backend/sale/lab_receipt.blade.php` with live Lab/Job No. inline editing, auto-claim (`Auto` button + `nextLabNo` / `updateLabNo` endpoints), dynamic mark positioning (`top-right`, `header-date`, `bottom-right`, `bottom-left`), company-configurable labels/specs, and add the 100mm thermal `address_print.blade.php` sticker.

### Reference Source Files (Read-Only)
- `F:\PROJECTS\WEBSITES\lenzbreeze\resources\views\salepro\backend\sale\lab_receipt.blade.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\resources\views\salepro\backend\sale\address-print.blade.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\app\Http\Controllers\SalePro\SaleController.php` (`nextLabNo`, `updateLabNo`, `addressPrint`)

### Target Files & Exact Line Anchors
- Edit `app/Http/Controllers/SaleController.php` (around `genLabReceipt` at line 3603)
- Edit `routes/web.php` (around line 510)
- Edit `resources/views/backend/sale/lab_receipt.blade.php`
- Create `resources/views/backend/sale/address_print.blade.php`

### Detailed Steps

1. **Routes (`routes/web.php` around line 510)**:
   Inside `Route::controller(SaleController::class)`:
   - `Route::get('sales/next-lab-no', 'nextLabNo')->name('sale.lab_no.next');`
   - `Route::post('sales/update-lab-no/{id}', 'updateLabNo')->name('sale.lab_no.update');`
   - `Route::get('sales/address-print/{id}', 'addressPrint')->name('sale.address_print');`

2. **`SaleController` Methods (line 3603+)**:
   - Refactor `genLabReceipt($id)`:
     - Resolve `$context = app(CompanyContextResolver::class)->resolve();` and load `$sale = Sale::forCompany($context)->with(['customer', 'warehouse', 'productSales.product.category'])->findOrFail($id);`
     - Call `app(LabNumberService::class)->ensureForPrint($sale, $context)` (guarded with `Schema::hasColumn('sales', 'lab_no')`) so printing auto-assigns a sequential `lab_no` if `lab_no_auto_on_print` is enabled and `lab_no` was empty.
     - Pass `$labSettings` (`LabNumberService::getSettings($context)`), `$warrantySettings`, `$warranties` (associated `Warranty` records for `$sale->id`), and `$company`.
   - Add `nextLabNo()` returning `['lab_no' => $labService->previewNext($context)]` JSON.
   - Add `updateLabNo(Request $request, $id)`: validates `lab_no` (`nullable|string|max:64`), updates `$sale->lab_no` inside company scope + updates counter via `$labService->applyManualUpdate($context, ...)`.
   - Add `addressPrint($id)`: loads `$sale = Sale::forCompany($context)->with(['customer', 'warehouse'])->findOrFail($id)` and renders `backend.sale.address_print`.

3. **Views (`lab_receipt.blade.php` & `address_print.blade.php`)**:
   - Both filenames match `DesignTokensTest::SKIP_VIEWS` (`receipt` / `print`), so print CSS stays cleanly self-contained.
   - `lab_receipt.blade.php`:
     - No-print control strip at top with: editable Lab/Job No input + `Save` button (`POST route('sale.lab_no.update', $sale->id)`), `Auto` button (`GET route('sale.lab_no.next')`), Print button (`window.print()`).
     - Dynamic mark positioning using `$labSettings['position']` (`top-right`, `header-date`, `bottom-right`, `bottom-left`), font size `$labSettings['font_size']`, color `$labSettings['color']`, label `$labSettings['label']`.
     - Dynamically displays Optical Rx table ONLY when line items contain Rx values (`sph`/`cyl`/`axis`/`addition`), otherwise displays general item quantities, variants, batches, and custom specs cleanly!
     - Shows QR warranty badge ONLY if warranty exists or product/category is warranty-eligible.
   - `address_print.blade.php`:
     - 100mm × auto thermal address sticker with configurable To (Retailer / Shipping Name, Phone, Address) + End-User reference (optional toggle) + Order Ref + Warehouse From address (`$company` + `$sale->warehouse`).

### Definition of Done
- [ ] Opening `sales/lab_receipt/{id}` works for ANY company profile and scopes `$sale` by active company (`forCompany($context)`).
- [ ] `Auto` previews next lab no; `Save` persists `sales.lab_no` and syncs sequence; printing preserves clean thermal layout.
- [ ] `sales/address-print/{id}` renders crisp 100mm thermal sticker with company & customer details.

### Verification
```powershell
php -l app/Http/Controllers/SaleController.php; php -l resources/views/backend/sale/lab_receipt.blade.php; php -l resources/views/backend/sale/address_print.blade.php
$env:ERP_TEST_MYSQL="1"; php vendor/bin/phpunit tests/Unit/DesignTokensTest.php
```

---

## Task 7: Multi-Format Shipping Labels & Combined / Bulk Packing Slips

### Objective
Extend `PackingSlipController` and `resources/views/backend/packing_slip/invoice.blade.php` to support direct sale labels, multi-sale combined labels on a single slip, bulk printing (`bill_ids`, `slip_ids`, `sale_ids`, or date/customer filters), 3 paper formats (`A6`, `A5 Full`, `A5 Dual`), live visibility toolbar toggles, and company-configured logistics hub badges (zero hardcoded hub lists).

### Reference Source Files (Read-Only)
- `F:\PROJECTS\WEBSITES\lenzbreeze\app\Http\Controllers\SalePro\PackingSlipController.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\resources\views\salepro\backend\packing_slip\invoice.blade.php`

### Target Files & Exact Line Anchors
- Edit `app/Http/Controllers/PackingSlipController.php`
- Edit `routes/web.php` (around line 535 `packing-slips` group)
- Edit `resources/views/backend/packing_slip/invoice.blade.php`
- Edit `resources/views/backend/sale/index.blade.php` (wire bulk/combined Shipping Label actions alongside existing Packing Slip actions)

### Detailed Steps

1. **Routes (`routes/web.php` around line 535)**:
   Inside `Route::prefix('packing-slips')` group on `PackingSlipController`:
   - `Route::get('sale/{sale_id}', 'bySale')->name('packingSlip.bySale');`
   - `Route::get('bill/{bill_id}', 'byBill')->name('packingSlip.byBill');` (alias or mapped to sale/bill IDs)
   - `Route::match(['get', 'post'], 'combined', 'combined')->name('packingSlip.combined');`
   - `Route::match(['get', 'post'], 'bulk', 'bulk')->name('packingSlip.bulk');`

2. **`PackingSlipController` Refactoring & Extensions**:
   - **IMPORTANT**: Scope ALL queries in `PackingSlipController` (`index`, `packingSlipData`, `genInvoice`, `bySale`, `byBill`, `combined`, `bulk`) using `CompanyContextResolver` and `Sale::forCompany($context)`! (Currently lines 36 & 47 in `PackingSlipController.php` are unscoped — fix `packingSlipData` to filter via `whereHas('sale', fn($q) => $q->forCompany($context))`).
   - Implement `ensureSlipForSale(Sale $sale, CompanyContext $context): PackingSlip` inside DB transaction: returns existing packing slip for `$sale->id` or auto-creates one (`reference_no`, `amount = $sale->grand_total`, `status = 'In Transit'`).
   - Implement:
     - `bySale($sale_id)` → scopes sale by `$context`, ensures slip, renders single slip label.
     - `combined(Request $request)` → accepts `sale_ids` (comma string or array), validates all belong to active company and same customer (or warns clearly), combines all items onto ONE multi-order shipping label group (`makeSlipGroup`).
     - `bulk(Request $request)` → accepts `sale_ids`, `slip_ids`, `customer_id`, `starting_date`, `ending_date`, builds multiple label groups for batch printing.
   - Implement `resolveLogisticsHub(string $addressOrCityOrPin, CompanyWarrantySetting $settings): ?array`:
     - Reads `$settings->shipping_logistics_hubs_json` (array of `['pattern' => '...', 'city_label' => '...', 'hub_code' => '...']`).
     - Returns matching hub badge info if configured for this company, or `null` if none configured (**NEVER hardcode Tamil Nadu/Chennai cities!**).

3. **Upgrade `resources/views/backend/packing_slip/invoice.blade.php`**:
   - Accept normalized `$slipGroups` array (works identically for single, combined, and bulk slips).
   - Non-print top control toolbar allowing instant live switching without reload:
     - Format selector: **A6 (105 × 148 mm)**, **A5 Full (148 × 210 mm)**, **A5 Dual (2-up 210 × 146 mm)**
     - Toggles: Show/Hide Price & Amount, Show/Hide Phone, Show/Hide Lab/Job No., Show/Hide End-User Name, Show/Hide Logistics Hub Badge, Show/Hide COD Amount.
     - Dynamic `@page` sizing CSS matching selected format (all inside printable view `packing_slip/invoice.blade.php`, which is excluded by `DesignTokensTest::SKIP_VIEWS`).

### Definition of Done
- [ ] `packing-slips/sale/{id}`, `packing-slips/combined?sale_ids=...`, and `packing-slips/bulk` render accurate company-scoped labels.
- [ ] Combined label merges multiple sales onto one slip with aggregated item lines.
- [ ] All 3 paper formats (`A6`, `A5 Full`, `A5 Dual`) switch cleanly in the print preview toolbar.
- [ ] `resolveLogisticsHub()` comes 100% from `company_warranty_settings.shipping_logistics_hubs_json`.

### Verification
```powershell
php -l app/Http/Controllers/PackingSlipController.php; php -l resources/views/backend/packing_slip/invoice.blade.php
$env:ERP_TEST_MYSQL="1"; php vendor/bin/phpunit tests/Unit/DesignTokensTest.php
```

---

## Task 8: Warranty Reports, Consolidated Periodic Billing, Customer Group Summary & Automated Test Suite

### Objective
Deliver comprehensive Warranty Reports (Register, Expiring Soon, Claims & TAT Analysis), Generalized Consolidated Periodic Billing (Daily/Monthly/Yearly split by GST Invoice vs Estimate/Non-GST), Customer Group Summary Print/Export, and a complete automated PHPUnit test suite proving tenancy isolation, cascade logic, lab numbering, shipping labels, and design tokens.

### Reference Source Files (Read-Only)
- `F:\PROJECTS\WEBSITES\lenzbreeze\app\Http\Controllers\SalePro\BillController.php`
- `F:\PROJECTS\WEBSITES\lenzbreeze\app\Http\Controllers\SalePro\ReportController.php` (`customerGroupReport`, `customerSaleDataPrint`, Excel exports)

### Target Files & Exact Line Anchors
- Create `app/Http/Controllers/Warranty/WarrantyReportController.php`
- Create `resources/views/backend/warranty/reports/warranty_register.blade.php`
- Create `resources/views/backend/warranty/reports/warranty_claims.blade.php`
- Create `resources/views/backend/warranty/reports/periodic_billing.blade.php`
- Create `resources/views/backend/warranty/reports/periodic_billing_print.blade.php` (printable filename)
- Edit `app/Http/Controllers/ReportController.php` (around `customerGroupReport` line 4387)
- Create `resources/views/backend/report/customer_group_summary_print.blade.php` (printable filename)
- Edit `resources/views/backend/report/customer_group_report.blade.php` (add Print Summary & Export Excel buttons)
- Edit `routes/web.php` & `resources/views/backend/layout/sidebar.blade.php`
- Create `tests/Feature/WarrantyModuleTest.php`
- Create `tests/Feature/LabReceiptAndShippingLabelsTest.php`
- Create `tests/Feature/WarrantyReportsTest.php`

### Detailed Steps

1. **Warranty & Billing Reports (`WarrantyReportController` + Views)**:
   Register routes under `report/warranty/*` (`middleware(['auth', 'company.context', 'common'])`):
   - **Warranty Register & Expiring Soon (`warranty.reports.register`)**:
     - Filters: Date Range (`purchase_date`), Status (`active`, `expired`, `under_claim`, `resolved`, `void`, `expiring_30`, `expiring_60`, `expiring_90`), Category, Product, Retailer (`customer_id`), Search (Serial / End-User Name / Phone / Lab No).
     - UI: `.kpi-summary-strip` (Active, Expiring 30d, Expired, Void) + `.desk-filter-card` + `.desk-card-wrapper` with CSV/Print export.
   - **Warranty Claims & Resolution Report (`warranty.reports.claims`)**:
     - Filters: Claim Date Range, Claim Status (`under_claim`, `approved`, `rejected`, `resolved`), Retailer, Product.
     - Displays Claim Timeline count, Resolution Rate %, Average Turnaround Days (`DATEDIFF(updated_at, claim_date)` for resolved claims), grouped summary by Product/Category + detailed claim rows.
   - **Consolidated Periodic Billing Summary (`warranty.reports.periodic_billing`)**:
     - Period modes: `daily`, `monthly`, `yearly` (selectable year / month / date range) + Customer / Customer Group filter.
     - Company-scoped query over `sales` (excluding soft-deleted/draft/reversed bills where appropriate): splits **Taxable / GST Bills** vs **Estimate / Non-GST Bills** (`is_non_gst = true` or `total_tax = 0`) + Customer Return deductions (`returns`), displaying Net Billable Totals + Print button linking to `periodic_billing_print.blade.php`.

2. **Customer Group Summary Print & Excel (`ReportController.php` & `customer_group_report.blade.php`)**:
   - Add `customerGroupSummaryPrint(Request $request)` (`report.customerGroupSummaryPrint`) and `customerGroupExcel(Request $request)` (`report.customerGroupExcel`) in `ReportController.php`, strictly scoped via `CompanyContextResolver`!
   - Render printable `resources/views/backend/report/customer_group_summary_print.blade.php` (total sales, payments, outstanding balance per customer in the group) and downloadable XLSX via `PhpSpreadsheet` / `Maatwebsite\Excel`.

3. **Sidebar Report Menu (`resources/views/backend/layout/sidebar.blade.php`)**:
   - Under `#report` (`Reporting`), add `@if($hasWarrantyModule)`:
     - `Warranty Register & Expiry` (`route('warranty.reports.register')`)
     - `Warranty Claims Analysis` (`route('warranty.reports.claims')`)
   - Add `Periodic Consolidated Billing` (`route('warranty.reports.periodic_billing')`) under Sales Reports.

4. **Automated PHPUnit Test Suites** (using `Tests\Support\CompanyContextTestCase` or `UsesDisposableMysql` — NEVER touch `zoloerp:3307`):
   - `tests/Feature/WarrantyModuleTest.php`:
     - Cross-company isolation test: Company A warranties/serials/settings are completely inaccessible to Company B.
     - Company Profile agnostic test: Works identically under `general_trading`, `solar`, `textile`, and `opticals` when enabled.
     - 3-tier eligibility cascade test: Category `has_warranty` + Product `Inherit`/`Force Enable`/`Force Exclude` + duration conversion (`days`/`months`/`years`).
     - Commercial sale auto-warranty + End-User capture test: Billed retailer stays in `sales.customer_id`, End-User saved on `sales.end_user_*` and `warranties.end_user_*`, duplicate creation idempotency verified.
     - Claim lifecycle transition + immutable `WarrantyClaimEvent` logging test.
   - `tests/Feature/LabReceiptAndShippingLabelsTest.php`:
     - `LabNumberService` atomic sequence + `continuous`, `daily`, `monthly`, `cyclic` reset modes + `nextLabNo` / `updateLabNo` + `genLabReceipt` tenant scoping.
     - `PackingSlipController` `bySale`, `combined`, and `bulk` multi-company isolation + custom `shipping_logistics_hubs_json` resolution.
   - `tests/Feature/WarrantyReportsTest.php`:
     - Warranty register filters (`expiring_30`, `active`), Claim TAT aggregation, Periodic Billing GST vs Non-GST split, Customer Group Summary Print access & scoping.

### Definition of Done
- [ ] All report views render `.kpi-summary-strip`, `.desk-filter-card`, `.desk-card-wrapper` cleanly with zero `<style>` tags in non-print views.
- [ ] All 3 new PHPUnit test files pass 100% on disposable MySQL.
- [ ] Existing regression suites pass (`DesignTokensTest`, `SwitchableCapabilityTest`, `CapabilityEngineTest`, `OpticalProfileIsolationAndProductBoxesTest`, `OpticalsProfileAndVouchersTest`).
- [ ] `php artisan route:cache` succeeds cleanly.

### Verification
```powershell
$env:ERP_TEST_MYSQL="1"
php vendor/bin/phpunit tests/Feature/WarrantyModuleTest.php tests/Feature/LabReceiptAndShippingLabelsTest.php tests/Feature/WarrantyReportsTest.php
php vendor/bin/phpunit tests/Unit/DesignTokensTest.php tests/Feature/SwitchableCapabilityTest.php tests/Feature/CapabilityEngineTest.php tests/Feature/OpticalProfileIsolationAndProductBoxesTest.php tests/Feature/OpticalsProfileAndVouchersTest.php
php artisan route:cache
```

---

## Execution Progress Tracker (For Executing Agent)

| Task | Scope | Status | Verification Command Passed | Notes / Commit |
|:---|:---|:---:|:---|:---|
| **Task 1** | Additive Migrations & Models | [x] Done | `php -l` | 4 additive migrations + `Warranty`, `WarrantyClaimEvent`, `CompanyWarrantySetting` + `Category`, `Product`, `Sale` updates |
| **Task 2** | Warranty & LabNumber Services | [x] Done | `php -l` + `WarrantyModuleTest` | `WarrantySettingsService`, `WarrantyEligibilityService`, `WarrantyService`, `LabNumberService` |
| **Task 3** | Company Profile, Settings, Category & Product UI | [x] Done | `DesignTokensTest` + `php -l` | Company toggles, `WarrantySettingsController`, custom specs & hub builders, 3-state category & product rules |
| **Task 4** | Sales Order End-User & Auto-Warranty | [x] Done | `php -l` + `OpticalProfileIsolationAndProductBoxesTest` | Decoupled `sale/index.blade.php` from `$isOpticalProfile`, hooked `CommercialApplicationService` + `SaleController` |
| **Task 5** | Warranty Desk, Claims, Print Card & Verify | [x] Done | `DesignTokensTest` + `route:cache` | `WarrantyController`, `PublicWarrantyController`, QR card print, public portal, sidebar nav |
| **Task 6** | Lab Receipt & 100mm Address Sticker | [x] Done | `LabReceiptAndShippingLabelsTest` + `php -l` | Company-scoped `genLabReceipt`, `nextLabNo`, `updateLabNo`, `addressPrint` |
| **Task 7** | Multi-Format Combined & Bulk Shipping Labels | [x] Done | `LabReceiptAndShippingLabelsTest` | Company-scoped `PackingSlipController` (`bySale`, `combined`, `bulk`), A6 / A5 Full / A5 Dual + configurable hubs |
| **Task 8** | Warranty Reports & Full PHPUnit Suite | [x] Done | `37 tests, 242 assertions OK` | `WarrantyReportController`, `customerGroupSummaryPrint` / `Excel`, 3 Feature test suites |
