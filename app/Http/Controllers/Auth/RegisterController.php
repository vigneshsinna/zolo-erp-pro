<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Platform\SaasPlan;
use App\Models\Platform\SaasRegistrationOrder;
use App\Services\Industry\IndustryCatalog;
use App\Services\Platform\CapabilityCatalog;
use App\Services\Platform\LicenseService;
use App\Services\Platform\TenantRegistrationService;
use App\Services\Tax\Gstin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class RegisterController extends Controller
{
    protected $redirectTo = '/select-company';

    public function __construct(
        private TenantRegistrationService $registration,
        private LicenseService $licenses,
    ) {
        $this->middleware('guest');
    }

    public function showRegistrationForm()
    {
        $this->licenses->ensurePlansSeeded();

        $general_setting = Cache::remember('general_setting', 60 * 60 * 24 * 365, function () {
            return Schema::hasTable('general_settings')
                ? DB::table('general_settings')->latest()->first()
                : null;
        });

        $plans = Schema::hasTable('saas_plans')
            ? SaasPlan::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()
            : collect();

        return view('backend.auth.register', [
            'general_setting' => $general_setting,
            'plans' => $plans,
            'industries' => collect(CapabilityCatalog::PROFILES)->map(fn ($p) => $p[0])->all(),
            'subtypes' => IndustryCatalog::SUBTYPES,
            'subtypeLabels' => IndustryCatalog::SUBTYPE_LABELS,
            'states' => array_diff_key(Gstin::$states, ['97' => 1]),
            'totalModules' => count(CapabilityCatalog::DEFINITIONS),
        ]);
    }

    public function register(Request $request)
    {
        $result = $this->registration->startRegistration($request->all());

        if (!$result['requires_payment']) {
            Auth::login($result['user']);
            $request->session()->regenerate();
            $request->session()->forget(['company_id', 'branch_id', 'financial_year_id']);

            return redirect()->route('company.select')
                ->with('message', 'Welcome to zoloERP! Your 14-day free trial workspace is ready.');
        }

        return redirect()->route('register.payment', ['orderToken' => $result['order']->order_token]);
    }

    public function showPayment(string $orderToken)
    {
        $order = SaasRegistrationOrder::with('plan')
            ->where('order_token', $orderToken)
            ->firstOrFail();

        if ($order->status === 'completed') {
            return redirect()->route('login')
                ->with('message', 'Payment already verified and workspace activated. Please sign in with ' . $order->admin_email . '.');
        }

        $creds = $this->registration->resolveRazorpayCredentials();
        $general_setting = Schema::hasTable('general_settings')
            ? DB::table('general_settings')->latest()->first()
            : null;

        return view('backend.auth.register_payment', [
            'order' => $order,
            'plan' => $order->plan,
            'razorpayKey' => $creds['key'],
            'amountMinor' => (int) round(((float) $order->amount) * 100),
            'industries' => collect(CapabilityCatalog::PROFILES)->map(fn ($p) => $p[0])->all(),
            'subtypeLabel' => IndustryCatalog::subtypeLabel($order->subtype),
            'general_setting' => $general_setting,
        ]);
    }

    public function verifyPayment(Request $request)
    {
        $data = $request->validate([
            'order_token' => 'required|string|max:64',
            'razorpay_order_id' => 'required|string|max:100',
            'razorpay_payment_id' => 'required|string|max:100',
            'razorpay_signature' => 'required|string|max:255',
        ]);

        try {
            $result = $this->registration->completePaidRegistration(
                $data['order_token'],
                $data['razorpay_order_id'],
                $data['razorpay_payment_id'],
                $data['razorpay_signature']
            );
        } catch (ValidationException $e) {
            if ($request->expectsJson()) {
                return response()->json(['status' => 'failed', 'errors' => $e->errors()], 422);
            }
            return redirect()->route('register.payment', ['orderToken' => $data['order_token']])
                ->withErrors($e->errors());
        }

        Auth::login($result['user']);
        $request->session()->regenerate();
        $request->session()->forget(['company_id', 'branch_id', 'financial_year_id']);

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'redirect' => route('company.select'),
                'company_id' => $result['company']->id,
                'license_key' => $result['license']->license_key,
            ]);
        }

        return redirect()->route('company.select')
            ->with('message', 'Payment confirmed! Your ' . ($result['license']->plan?->name ?? 'SaaS') . ' workspace is active.');
    }
}
