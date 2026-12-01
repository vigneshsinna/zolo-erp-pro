<?php

namespace App\Services\Warranty;

use App\Models\CompanyWarrantySetting;
use App\Services\Platform\CompanyContext;
use App\Support\Database\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * Resolves and persists company-scoped Warranty, Lab/Job Receipt, and Shipping Label settings.
 * Zero hardcoded optical/brand defaults — every company profile configures its own rules.
 */
class WarrantySettingsService
{
    public const CATEGORY_POLICIES = [
        'opt_in' => 'Opt-In (Require Category or Product Warranty Enable)',
        'all_unless_excluded' => 'All Products Eligible Unless Excluded at Category/Product',
    ];

    public const SHIPPING_FORMATS = [
        'a6' => 'A6 / 4×6" Thermal Sticker (105 × 148 mm)',
        'a5_dual' => 'A5 Dual (2 Labels Side-by-Side, Landscape)',
        'a5_full' => 'A5 Full (1 Enlarged Label, Portrait)',
        'a5' => 'A5 (1/2 Sheet, Portrait)',
        'a4_quad' => 'A4 4-Up (4 Labels 2×2 Grid)',
        'a4' => 'A4 (1/4th Sheet, Top-Left Quadrant)',
        'a4_combo' => 'A4 (2-Up / Slip + Invoice Side-by-Side)',
        'thermal_100mm' => '100mm Thermal Sticker (A6 Compat)',
    ];

    /** Baseline in-memory defaults used before a company creates explicit customization rows. */
    public static function defaults(): array
    {
        return [
            'warranty_enabled' => false,
            'serial_prefix' => 'WRN-',
            'serial_next_number' => 1,
            'serial_padding' => 6,
            'default_warranty_months' => 12,
            'default_category_policy' => 'opt_in',
            'auto_create_on_sale' => true,
            'require_end_user_on_warranty_sale' => false,
            'allow_public_verification' => true,
            'custom_spec_schema_json' => [],
            'card_terms_text' => "1. This manufacturer warranty covers verified manufacturing defects during the stated coverage period.\n2. Damage from misuse, unauthorized repair, or accidental breakage is excluded.\n3. Present the warranty serial number or QR verification code when raising a service claim.",
            'lab_no_enabled' => false,
            'lab_no_prefix' => '',
            'lab_no_next' => 1,
            'lab_no_padding' => 0,
            'lab_no_reset_mode' => 'continuous',
            'lab_no_max' => null,
            'lab_no_last_reset_period' => null,
            'lab_no_auto_on_create' => true,
            'lab_no_print_on_create' => false,
            'lab_no_auto_on_print' => true,
            'lab_no_label' => '',
            'lab_no_position' => 'top-right',
            'lab_no_font_size' => 18,
            'lab_no_color' => '#000000',
            'shipping_labels_enabled' => true,
            'bulk_print_enabled' => false,
            'default_shipping_format' => 'a6',
            'shipping_logistics_hubs_json' => [],
        ];
    }

    public function hasTable(): bool
    {
        return app(SchemaCache::class)->hasTable(DB::connection(), 'company_warranty_settings');
    }

    public function hasColumn(string $column): bool
    {
        return $this->hasTable()
            && app(SchemaCache::class)->hasColumn(DB::connection(), 'company_warranty_settings', $column);
    }

    private function persistedDefaults(): array
    {
        $defaults = self::defaults();
        if (!$this->hasColumn('bulk_print_enabled')) {
            unset($defaults['bulk_print_enabled']);
        }
        if (!$this->hasColumn('lab_no_print_on_create')) {
            unset($defaults['lab_no_print_on_create']);
        }

        return $defaults;
    }

    public function companyId(CompanyContext|int $company): int
    {
        return $company instanceof CompanyContext ? $company->companyId : $company;
    }

    public function forCompany(CompanyContext|int $company): CompanyWarrantySetting
    {
        $companyId = $this->companyId($company);

        if (!$this->hasTable()) {
            return new CompanyWarrantySetting(['company_id' => $companyId] + self::defaults());
        }

        $record = CompanyWarrantySetting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->first();

        if (!$record) {
            return CompanyWarrantySetting::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $companyId],
                $this->persistedDefaults()
            );
        }

        return $record;
    }

    public function isWarrantyEnabled(CompanyContext|int|null $company): bool
    {
        if (!$company || !$this->hasTable()) {
            return false;
        }

        return (bool) $this->forCompany($company)->warranty_enabled;
    }

    public function isLabNoEnabled(CompanyContext|int|null $company): bool
    {
        if (!$company || !$this->hasTable()) {
            return false;
        }

        return (bool) $this->forCompany($company)->lab_no_enabled;
    }

    public function isShippingLabelsEnabled(CompanyContext|int|null $company): bool
    {
        if (!$company) {
            return false;
        }
        if (!$this->hasTable()) {
            return true;
        }

        return (bool) $this->forCompany($company)->shipping_labels_enabled;
    }

    public function isBulkPrintEnabled(CompanyContext|int|null $company): bool
    {
        if (!$company || !$this->hasTable()) {
            return false;
        }

        return (bool) ($this->forCompany($company)->bulk_print_enabled ?? false);
    }

    public function saveForCompany(CompanyContext $context, array $input): CompanyWarrantySetting
    {
        if (!$this->hasTable()) {
            return new CompanyWarrantySetting(['company_id' => $context->companyId] + self::defaults());
        }

        return DB::transaction(function () use ($context, $input) {
            $setting = CompanyWarrantySetting::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->lockForUpdate()
                ->first();

            if (!$setting) {
                $setting = new CompanyWarrantySetting(['company_id' => $context->companyId] + $this->persistedDefaults());
            }

            $payload = [];

            foreach ([
                'warranty_enabled',
                'auto_create_on_sale',
                'require_end_user_on_warranty_sale',
                'allow_public_verification',
                'lab_no_enabled',
                'lab_no_auto_on_create',
                'lab_no_print_on_create',
                'lab_no_auto_on_print',
                'shipping_labels_enabled',
                'bulk_print_enabled',
            ] as $boolField) {
                if (array_key_exists($boolField, $input)) {
                    if ($boolField === 'bulk_print_enabled' && !$this->hasColumn('bulk_print_enabled')) {
                        continue;
                    }
                    if ($boolField === 'lab_no_print_on_create' && !$this->hasColumn('lab_no_print_on_create')) {
                        continue;
                    }
                    $payload[$boolField] = (bool) $input[$boolField];
                }
            }

            if (array_key_exists('serial_prefix', $input)) {
                $prefix = trim((string) ($input['serial_prefix'] ?? ''));
                $payload['serial_prefix'] = mb_substr($prefix !== '' ? $prefix : 'WRN-', 0, 24);
            }
            if (array_key_exists('serial_next_number', $input)) {
                $payload['serial_next_number'] = max(1, (int) $input['serial_next_number']);
            }
            if (array_key_exists('serial_padding', $input)) {
                $payload['serial_padding'] = max(0, min(10, (int) $input['serial_padding']));
            }
            if (array_key_exists('default_warranty_months', $input)) {
                $payload['default_warranty_months'] = max(1, min(600, (int) $input['default_warranty_months']));
            }
            if (array_key_exists('default_category_policy', $input)) {
                $policy = (string) $input['default_category_policy'];
                $payload['default_category_policy'] = array_key_exists($policy, self::CATEGORY_POLICIES) ? $policy : 'opt_in';
            }
            if (array_key_exists('card_terms_text', $input)) {
                $payload['card_terms_text'] = $input['card_terms_text'];
            }
            if (array_key_exists('custom_spec_schema_json', $input)) {
                $payload['custom_spec_schema_json'] = $this->normalizeSpecSchema($input['custom_spec_schema_json']);
            }

            if (array_key_exists('lab_no_prefix', $input)) {
                $payload['lab_no_prefix'] = mb_substr(trim((string) ($input['lab_no_prefix'] ?? '')), 0, 30);
            }
            if (array_key_exists('lab_no_next', $input)) {
                $payload['lab_no_next'] = max(1, (int) $input['lab_no_next']);
            }
            if (array_key_exists('lab_no_padding', $input)) {
                $payload['lab_no_padding'] = max(0, min(8, (int) $input['lab_no_padding']));
            }
            if (array_key_exists('lab_no_reset_mode', $input)) {
                $mode = (string) $input['lab_no_reset_mode'];
                $payload['lab_no_reset_mode'] = in_array($mode, ['continuous', 'daily', 'monthly', 'cyclic'], true) ? $mode : 'continuous';
            }
            if (array_key_exists('lab_no_max', $input)) {
                $max = $input['lab_no_max'];
                $payload['lab_no_max'] = is_numeric($max) && (int) $max > 0 ? (int) $max : null;
            }
            if (array_key_exists('lab_no_label', $input)) {
                $payload['lab_no_label'] = mb_substr(trim((string) ($input['lab_no_label'] ?? '')), 0, 40);
            }
            if (array_key_exists('lab_no_position', $input)) {
                $pos = (string) $input['lab_no_position'];
                $payload['lab_no_position'] = in_array($pos, ['top-right', 'header-date', 'bottom-right', 'bottom-left'], true) ? $pos : 'top-right';
            }
            if (array_key_exists('lab_no_font_size', $input)) {
                $payload['lab_no_font_size'] = max(11, min(36, (int) $input['lab_no_font_size']));
            }
            if (array_key_exists('lab_no_color', $input)) {
                $color = trim((string) ($input['lab_no_color'] ?? '#000000'));
                $payload['lab_no_color'] = preg_match('/^#[0-9A-Fa-f]{3,6}$/', $color) ? $color : '#000000';
            }

            if (array_key_exists('default_shipping_format', $input)) {
                $fmt = (string) $input['default_shipping_format'];
                $payload['default_shipping_format'] = array_key_exists($fmt, self::SHIPPING_FORMATS) ? $fmt : 'a6';
            }
            if (array_key_exists('shipping_logistics_hubs_json', $input)) {
                $payload['shipping_logistics_hubs_json'] = $this->normalizeLogisticsHubs($input['shipping_logistics_hubs_json']);
            }

            $setting->forceFill($payload + ['company_id' => $context->companyId])->save();

            return $setting->refresh();
        });
    }

    /** Optional industry starter templates loaded on explicit admin request in Settings UI. */
    public static function presetSpecTemplates(): array
    {
        return [
            'opticals' => [
                'label' => 'Optical & Eyewear Rx Specs',
                'fields' => [
                    ['key' => 'right_eye_sph', 'label' => 'Right Eye SPH', 'type' => 'text', 'group' => 'Right Eye (OD)'],
                    ['key' => 'right_eye_cyl', 'label' => 'Right Eye CYL', 'type' => 'text', 'group' => 'Right Eye (OD)'],
                    ['key' => 'right_eye_axis', 'label' => 'Right Eye AXIS', 'type' => 'number', 'group' => 'Right Eye (OD)'],
                    ['key' => 'right_eye_add', 'label' => 'Right Eye ADD', 'type' => 'text', 'group' => 'Right Eye (OD)'],
                    ['key' => 'left_eye_sph', 'label' => 'Left Eye SPH', 'type' => 'text', 'group' => 'Left Eye (OS)'],
                    ['key' => 'left_eye_cyl', 'label' => 'Left Eye CYL', 'type' => 'text', 'group' => 'Left Eye (OS)'],
                    ['key' => 'left_eye_axis', 'label' => 'Left Eye AXIS', 'type' => 'number', 'group' => 'Left Eye (OS)'],
                    ['key' => 'left_eye_add', 'label' => 'Left Eye ADD', 'type' => 'text', 'group' => 'Left Eye (OS)'],
                    ['key' => 'pupillary_distance', 'label' => 'Pupillary Distance (PD)', 'type' => 'text', 'group' => 'Lens & Fitting'],
                    ['key' => 'lens_type', 'label' => 'Lens Design / Type', 'type' => 'text', 'group' => 'Lens & Fitting'],
                    ['key' => 'lens_coating', 'label' => 'Coating / Treatment', 'type' => 'text', 'group' => 'Lens & Fitting'],
                    ['key' => 'lens_index', 'label' => 'Refractive Index', 'type' => 'text', 'group' => 'Lens & Fitting'],
                ],
            ],
            'electronics_serial' => [
                'label' => 'Electronics & Appliance Specs',
                'fields' => [
                    ['key' => 'model_number', 'label' => 'Model Number', 'type' => 'text', 'group' => 'Hardware'],
                    ['key' => 'device_imei', 'label' => 'Hardware Serial / IMEI', 'type' => 'text', 'group' => 'Hardware'],
                    ['key' => 'firmware_revision', 'label' => 'Firmware / Revision', 'type' => 'text', 'group' => 'Hardware'],
                    ['key' => 'installer_name', 'label' => 'Authorized Dealer / Installer', 'type' => 'text', 'group' => 'Installation'],
                ],
            ],
            'solar_energy' => [
                'label' => 'Solar, Inverter & Battery Systems',
                'fields' => [
                    ['key' => 'rated_capacity', 'label' => 'Rated Capacity (kW / Ah)', 'type' => 'text', 'group' => 'System Rating'],
                    ['key' => 'inverter_serial', 'label' => 'Inverter / Controller Serial', 'type' => 'text', 'group' => 'System Rating'],
                    ['key' => 'site_location', 'label' => 'Installation Site / Grid Ref', 'type' => 'text', 'group' => 'Commissioning'],
                    ['key' => 'commissioning_date', 'label' => 'Commissioning Date', 'type' => 'date', 'group' => 'Commissioning'],
                ],
            ],
            'general_equipment' => [
                'label' => 'General Commercial Product Specs',
                'fields' => [
                    ['key' => 'part_model', 'label' => 'Part / Model Reference', 'type' => 'text', 'group' => 'Specifications'],
                    ['key' => 'lot_grade', 'label' => 'Quality Grade / Lot', 'type' => 'text', 'group' => 'Specifications'],
                    ['key' => 'installation_notes', 'label' => 'Commissioning / Handling Notes', 'type' => 'text', 'group' => 'Specifications'],
                ],
            ],
        ];
    }

    private function normalizeSpecSchema(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $seen = [];
        $out = [];
        foreach ($raw as $field) {
            if (!is_array($field)) {
                continue;
            }
            $label = trim((string) ($field['label'] ?? ''));
            $key = trim((string) ($field['key'] ?? ''));
            if ($key === '' && $label !== '') {
                $key = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $label) ?: '');
                $key = trim($key, '_');
            } else {
                $key = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $key) ?: '');
            }
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $type = in_array($field['type'] ?? 'text', ['text', 'number', 'date'], true) ? $field['type'] : 'text';
            $out[] = [
                'key' => mb_substr($key, 0, 64),
                'label' => mb_substr($label !== '' ? $label : ucwords(str_replace('_', ' ', $key)), 0, 100),
                'type' => $type,
                'group' => mb_substr(trim((string) ($field['group'] ?? 'Specifications')), 0, 80) ?: 'Specifications',
            ];
        }

        return $out;
    }

    private function normalizeLogisticsHubs(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $hub) {
            if (!is_array($hub)) {
                continue;
            }
            $pattern = trim((string) ($hub['pattern'] ?? ''));
            $hubCode = trim((string) ($hub['hub_code'] ?? ''));
            $cityLabel = trim((string) ($hub['city_label'] ?? ''));
            if ($pattern === '' || ($hubCode === '' && $cityLabel === '')) {
                continue;
            }
            $out[] = [
                'pattern' => mb_substr($pattern, 0, 120),
                'city_label' => mb_substr($cityLabel !== '' ? $cityLabel : $hubCode, 0, 80),
                'hub_code' => mb_substr($hubCode !== '' ? $hubCode : strtoupper($cityLabel), 0, 32),
            ];
        }

        return $out;
    }
}
