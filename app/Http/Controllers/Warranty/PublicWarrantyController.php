<?php

namespace App\Http\Controllers\Warranty;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Warranty;
use App\Services\Warranty\WarrantyService;
use App\Services\Warranty\WarrantySettingsService;
use App\Support\Database\SchemaCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PublicWarrantyController extends Controller
{
    public function __construct(
        private readonly WarrantySettingsService $settings,
        private readonly WarrantyService $warrantyService,
    ) {
    }

    public function verify(Request $request)
    {
        $serial = trim((string) $request->input('serial', ''));
        $companyId = $request->filled('c') ? (int) $request->input('c') : null;
        $sig = trim((string) $request->input('sig', ''));

        $warranty = null;
        $company = null;
        $config = null;
        $error = null;

        if (!app(SchemaCache::class)->hasTable(DB::connection(), 'warranties')) {
            return view('backend.warranty.public_verify', [
                'serial' => $serial,
                'warranty' => null,
                'company' => null,
                'config' => null,
                'error' => 'Warranty verification is currently unavailable.',
            ]);
        }

        if ($serial !== '') {
            if ($companyId !== null) {
                $cfg = $this->settings->forCompany($companyId);
                if (!$cfg->warranty_enabled || !$cfg->allow_public_verification) {
                    $error = 'Public warranty verification is disabled for this issuer.';
                } elseif ($sig !== '' && !$this->warrantyService->isValidVerificationToken($companyId, $serial, $sig)) {
                    $error = 'Invalid or tampered warranty verification signature.';
                } else {
                    $warranty = Warranty::withoutGlobalScopes()
                        ->where('company_id', $companyId)
                        ->where('serial_number', $serial)
                        ->with(['customer', 'product'])
                        ->first();
                    if (!$warranty) {
                        $error = 'No warranty record matched serial number "' . e($serial) . '".';
                    } else {
                        $company = Company::find($warranty->company_id);
                        $config = $cfg;
                    }
                }
            } else {
                // Manual serial lookup without QR parameter: check exact serial matches where issuer allows public lookup.
                $matches = Warranty::withoutGlobalScopes()
                    ->where('serial_number', $serial)
                    ->get(['id', 'company_id', 'serial_number']);

                $allowed = $matches->filter(function ($w) {
                    $cfg = $this->settings->forCompany((int) $w->company_id);
                    return $cfg->warranty_enabled && $cfg->allow_public_verification;
                })->values();

                if ($allowed->count() === 1) {
                    $warranty = Warranty::withoutGlobalScopes()->with(['customer', 'product'])->find($allowed->first()->id);
                    $company = Company::find($warranty->company_id);
                    $config = $this->settings->forCompany((int) $warranty->company_id);
                } elseif ($allowed->count() > 1) {
                    $error = 'Multiple issuers matched that serial format. Please scan the QR code on your printed warranty card.';
                } else {
                    $error = 'No public warranty record matched serial number "' . e($serial) . '".';
                }
            }
        }

        return view('backend.warranty.public_verify', compact('serial', 'warranty', 'company', 'config', 'error'));
    }
}
