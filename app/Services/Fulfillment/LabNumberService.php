<?php

namespace App\Services\Fulfillment;

use App\Models\CompanyWarrantySetting;
use App\Models\Sale;
use App\Models\SalesOrder;
use App\Services\Platform\CompanyContext;
use App\Services\Warranty\WarrantySettingsService;
use App\Support\Database\SchemaCache;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Company-scoped atomic Lab / Job / Tray numbering service.
 * Refactored from single-tenant general_settings to per-company `company_warranty_settings`.
 */
class LabNumberService
{
    public const POSITIONS = ['top-right', 'header-date', 'bottom-right', 'bottom-left'];
    public const RESET_MODES = ['continuous', 'daily', 'monthly', 'cyclic'];

    public function __construct(
        private readonly WarrantySettingsService $settings,
    ) {
    }

    public function hasSalesColumn(): bool
    {
        return app(SchemaCache::class)->hasColumn(DB::connection(), 'sales', 'lab_no');
    }

    public function hasSalesOrderColumn(): bool
    {
        return app(SchemaCache::class)->hasTable(DB::connection(), 'sales_orders')
            && app(SchemaCache::class)->hasColumn(DB::connection(), 'sales_orders', 'lab_no');
    }

    public function hasSettingsTable(): bool
    {
        return app(SchemaCache::class)->hasTable(DB::connection(), 'company_warranty_settings');
    }

    public function getSettings(CompanyContext|int $company): array
    {
        $cfg = $this->settings->forCompany($company);

        $resetMode = (string) ($cfg->lab_no_reset_mode ?? 'continuous');
        if (!in_array($resetMode, self::RESET_MODES, true)) {
            $resetMode = 'continuous';
        }

        $position = (string) ($cfg->lab_no_position ?? 'top-right');
        if (!in_array($position, self::POSITIONS, true)) {
            $position = 'top-right';
        }

        $fontSize = (int) ($cfg->lab_no_font_size ?? 18);
        if ($fontSize < 11 || $fontSize > 36) {
            $fontSize = 18;
        }

        $color = trim((string) ($cfg->lab_no_color ?? '#000000'));
        if (!preg_match('/^#[0-9A-Fa-f]{3,6}$/', $color)) {
            $color = '#000000';
        }

        $max = isset($cfg->lab_no_max) && (int) $cfg->lab_no_max > 0 ? (int) $cfg->lab_no_max : null;

        return [
            'enabled' => (bool) ($cfg->lab_no_enabled ?? false),
            'prefix' => (string) ($cfg->lab_no_prefix ?? ''),
            'next' => max(1, (int) ($cfg->lab_no_next ?? 1)),
            'padding' => max(0, min(8, (int) ($cfg->lab_no_padding ?? 0))),
            'reset_mode' => $resetMode,
            'max' => $max,
            'last_reset_period' => $cfg->lab_no_last_reset_period ?? null,
            'auto_on_create' => (bool) ($cfg->lab_no_auto_on_create ?? true),
            'print_on_create' => (bool) ($cfg->lab_no_print_on_create ?? false),
            'auto_on_print' => (bool) ($cfg->lab_no_auto_on_print ?? true),
            'label' => trim((string) ($cfg->lab_no_label ?? '')),
            'position' => $position,
            'font_size' => $fontSize,
            'color' => $color,
        ];
    }

    public function formatNumber(int $num, string $prefix = '', int $padding = 0): string
    {
        $digits = $padding > 0 ? str_pad((string) $num, $padding, '0', STR_PAD_LEFT) : (string) $num;

        return $prefix . $digits;
    }

    protected function resolveSequence(array $cfg, ?string $lastPeriod, ?CarbonInterface $at = null): array
    {
        $clock = $at ?: now();
        $nowDaily = $clock->format('Y-m-d');
        $nowMonthly = $clock->format('Y-m');
        $newPeriod = $lastPeriod;
        $current = max(1, (int) $cfg['next']);

        if ($cfg['reset_mode'] === 'daily' && $lastPeriod !== $nowDaily) {
            $current = 1;
            $newPeriod = $nowDaily;
        } elseif ($cfg['reset_mode'] === 'monthly' && $lastPeriod !== $nowMonthly) {
            $current = 1;
            $newPeriod = $nowMonthly;
        } elseif ($cfg['reset_mode'] === 'cyclic' && $cfg['max'] && $current > $cfg['max']) {
            $current = 1;
        }

        $nextAfter = $current + 1;
        if ($cfg['reset_mode'] === 'cyclic' && $cfg['max'] && $nextAfter > $cfg['max']) {
            $nextAfter = 1;
        }

        return [
            'current' => $current,
            'next_after' => $nextAfter,
            'period' => $newPeriod,
            'formatted' => $this->formatNumber($current, $cfg['prefix'], $cfg['padding']),
        ];
    }

    public function previewNext(CompanyContext|int $company, ?CarbonInterface $at = null): ?string
    {
        if (!$this->hasSettingsTable()) {
            return null;
        }

        $cfg = $this->getSettings($company);
        if (!$cfg['enabled']) {
            return null;
        }

        return $this->resolveSequence($cfg, $cfg['last_reset_period'], $at)['formatted'];
    }

    public function claimNext(CompanyContext $context, ?CarbonInterface $at = null): ?string
    {
        if (!$this->hasSettingsTable()) {
            return null;
        }

        return DB::transaction(function () use ($context, $at) {
            $setting = CompanyWarrantySetting::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->lockForUpdate()
                ->first();

            if (!$setting) {
                $setting = CompanyWarrantySetting::withoutGlobalScopes()->create(
                    ['company_id' => $context->companyId] + WarrantySettingsService::defaults()
                );
                $setting = CompanyWarrantySetting::withoutGlobalScopes()->whereKey($setting->id)->lockForUpdate()->firstOrFail();
            }

            $cfg = $this->getSettings($context->companyId);
            if (!$cfg['enabled']) {
                return null;
            }

            $seq = $this->resolveSequence($cfg, $setting->lab_no_last_reset_period, $at);
            $setting->lab_no_next = $seq['next_after'];
            if ($seq['period'] !== $setting->lab_no_last_reset_period) {
                $setting->lab_no_last_reset_period = $seq['period'];
            }
            $setting->save();

            return $seq['formatted'];
        });
    }

    public function resolveForCreate(
        CompanyContext $context,
        ?string $inputLabNo = null,
        ?string $autoPreview = null,
        bool $isDraft = false
    ): ?string {
        if (!$this->hasSalesColumn()) {
            return null;
        }

        $cfg = $this->getSettings($context);
        $trimmed = $this->sanitize($inputLabNo);
        $previewTrimmed = $this->sanitize($autoPreview);

        if ($trimmed === null) {
            if ($cfg['enabled'] && $cfg['auto_on_create'] && !$isDraft) {
                return $this->claimNext($context);
            }

            return null;
        }

        if ($previewTrimmed !== null && $trimmed === $previewTrimmed && $cfg['enabled']) {
            return $this->claimNext($context);
        }

        if ($cfg['enabled']) {
            $currentNext = $this->previewNext($context);
            if ($currentNext !== null && $trimmed === $currentNext) {
                $this->claimNext($context);
            }
        }

        return $trimmed;
    }

    public function applyManualUpdate(Sale|SalesOrder $record, CompanyContext $context, ?string $inputLabNo): ?string
    {
        if ((int) $record->company_id !== $context->companyId) {
            return $record->lab_no;
        }

        $trimmed = $this->sanitize($inputLabNo);
        $hasColumn = $record instanceof SalesOrder ? $this->hasSalesOrderColumn() : $this->hasSalesColumn();
        if ($hasColumn) {
            $record->lab_no = $trimmed;
            $record->save();
        }

        if ($trimmed !== null) {
            $cfg = $this->getSettings($context);
            if ($cfg['enabled']) {
                $currentNext = $this->previewNext($context);
                if ($currentNext !== null && $trimmed === $currentNext) {
                    $this->claimNext($context);
                }
            }
        }

        return $trimmed;
    }

    public function ensureOrderForPrint(SalesOrder $order, CompanyContext $context): ?string
    {
        if (!$this->hasSalesOrderColumn() || (int) $order->company_id !== $context->companyId) {
            return null;
        }

        if ($this->sanitize($order->lab_no) !== null) {
            return $order->lab_no;
        }

        $cfg = $this->getSettings($context);
        if (!$cfg['enabled'] || !$cfg['auto_on_print']) {
            return $order->lab_no;
        }

        return DB::transaction(function () use ($order, $context) {
            $lockedOrder = SalesOrder::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->lockForUpdate()
                ->find($order->id);

            if (!$lockedOrder) {
                return $order->lab_no;
            }
            if ($this->sanitize($lockedOrder->lab_no) !== null) {
                return $lockedOrder->lab_no;
            }

            $next = $this->claimNext($context);
            if ($next !== null) {
                $lockedOrder->lab_no = $next;
                $lockedOrder->save();
                $order->lab_no = $next;
            }

            return $lockedOrder->lab_no;
        });
    }

    public function ensureForPrint(Sale $sale, CompanyContext $context): ?string
    {
        if (!$this->hasSalesColumn() || (int) $sale->company_id !== $context->companyId) {
            return null;
        }

        if ($this->sanitize($sale->lab_no) !== null) {
            return $sale->lab_no;
        }

        $cfg = $this->getSettings($context);
        if (!$cfg['enabled'] || !$cfg['auto_on_print'] || (int) $sale->sale_status === 3) {
            return $sale->lab_no;
        }

        return DB::transaction(function () use ($sale, $context) {
            $lockedSale = Sale::withoutGlobalScopes()
                ->where('company_id', $context->companyId)
                ->lockForUpdate()
                ->find($sale->id);

            if (!$lockedSale) {
                return $sale->lab_no;
            }
            if ($this->sanitize($lockedSale->lab_no) !== null) {
                return $lockedSale->lab_no;
            }

            $next = $this->claimNext($context);
            if ($next !== null) {
                $lockedSale->lab_no = $next;
                $lockedSale->save();
                $sale->lab_no = $next;
            }

            return $lockedSale->lab_no;
        });
    }

    public function sanitize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, 64);
    }
}
