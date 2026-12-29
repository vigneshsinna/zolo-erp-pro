@php
    $siteTitle = $general_setting->site_title ?? 'zoloERP Pro';
    $siteLogo = $general_setting->site_logo ?? 'logo.png';
    $authCssPath = public_path('css/auth.css');
    $authCssVer = file_exists($authCssPath) ? filemtime($authCssPath) : time();
    $selectedPlanCode = old('saas_plan', request('plan', $plans->first()?->code ?? 'trial'));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>{{ $siteTitle }} — Create Business Workspace</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="all,follow">
    <link rel="icon" type="image/png" href="{{ url('logo', $siteLogo) }}">
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap/css/bootstrap.min.css') }}" type="text/css">
    <link rel="stylesheet" href="{{ asset('vendor/font-awesome/css/font-awesome.min.css') }}" type="text/css">
    <link rel="stylesheet" href="{{ asset('css/auth.css') . '?v=' . $authCssVer }}" type="text/css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @include('backend.partials.display-system')
</head>
<body>
<div class="page register-page">
    <div class="container register-wide">
        <div class="form-outer">
            <div class="form-inner register-card">
                <div class="zolo-auth-logo">
                    <a href="{{ url('/') }}" class="zolo-brand-identity" title="{{ $siteTitle }}">
                        <img src="{{ asset('logo/zolo_erp_logo_dark.png') }}?v={{ $authCssVer }}"
                             alt="{{ $siteTitle }}"
                             class="zolo-auth-brand-image"
                             height="54">
                    </a>
                    <p class="zolo-auth-tagline">START YOUR TENANT WORKSPACE</p>
                </div>

                @if($errors->any())
                    <div class="auth-alert auth-alert-danger" role="alert">
                        <div class="auth-alert-icon"><i class="fa fa-exclamation-triangle"></i></div>
                        <div class="auth-alert-content">
                            <div class="auth-alert-title">Please fix the highlighted fields</div>
                            <div class="auth-alert-message">{{ $errors->first() }}</div>
                        </div>
                    </div>
                @endif

                <form method="POST" action="{{ route('register') }}" id="saas-register-form">
                    @csrf

                    <div class="register-section-title">1. Business Profile &amp; Industry Vertical</div>
                    <div class="register-grid-2">
                        <div class="form-group-modern">
                            <label for="reg-legal-name" class="modern-label">Business / Legal Name *</label>
                            <input id="reg-legal-name" type="text" name="legal_name" class="form-control modern-input" value="{{ old('legal_name') }}" required maxlength="255" placeholder="e.g. Lenzbreeze Opticals Pvt Ltd">
                        </div>
                        <div class="form-group-modern">
                            <label for="reg-trade-name" class="modern-label">Trade / Brand Name</label>
                            <input id="reg-trade-name" type="text" name="trade_name" class="form-control modern-input" value="{{ old('trade_name') }}" maxlength="255" placeholder="e.g. Lenzbreeze">
                        </div>
                        <div class="form-group-modern">
                            <label for="reg-industry" class="modern-label">Industry Vertical *</label>
                            <select id="reg-industry" name="industry" class="form-control modern-input" required>
                                @foreach($industries as $key => $label)
                                    <option value="{{ $key }}" @selected(old('industry', 'general_trading') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group-modern">
                            <label for="reg-subtype" class="modern-label">Business Type *</label>
                            <select id="reg-subtype" name="subtype" class="form-control modern-input" required></select>
                        </div>
                        <div class="form-group-modern">
                            <label for="reg-state" class="modern-label">State</label>
                            <select id="reg-state" name="state_code" class="form-control modern-input">
                                <option value="">Select State (optional)</option>
                                @foreach($states as $code => $stateName)
                                    <option value="{{ $code }}" @selected(old('state_code') === (string) $code)>{{ $code }} — {{ $stateName }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group-modern">
                            <label for="reg-gstin" class="modern-label">GSTIN (Optional)</label>
                            <input id="reg-gstin" type="text" name="gstin" class="form-control modern-input" value="{{ old('gstin') }}" maxlength="30" placeholder="e.g. 33AABCU9603R1ZM">
                        </div>
                    </div>

                    <div class="register-section-title">2. Admin Login Credentials</div>
                    <div class="register-grid-2">
                        <div class="form-group-modern">
                            <label for="reg-name" class="modern-label">Admin Full Name / Username *</label>
                            <input id="reg-name" type="text" name="name" class="form-control modern-input" value="{{ old('name') }}" required maxlength="255" placeholder="e.g. Ramesh Kumar">
                        </div>
                        <div class="form-group-modern">
                            <label for="reg-email" class="modern-label">Admin Email (Login) *</label>
                            <input id="reg-email" type="email" name="email" class="form-control modern-input" value="{{ old('email') }}" required maxlength="255" placeholder="admin@yourcompany.com">
                        </div>
                        <div class="form-group-modern">
                            <label for="reg-phone" class="modern-label">Phone Number *</label>
                            <input id="reg-phone" type="text" name="phone_number" class="form-control modern-input" value="{{ old('phone_number') }}" required maxlength="50" placeholder="+91 98765 43210">
                        </div>
                        <div class="form-group-modern">
                            <label for="reg-password" class="modern-label">Password (8+ chars) *</label>
                            <input id="reg-password" type="password" name="password" class="form-control modern-input" required minlength="8" autocomplete="new-password" placeholder="••••••••">
                        </div>
                        <div class="form-group-modern">
                            <label for="reg-password-confirm" class="modern-label">Confirm Password *</label>
                            <input id="reg-password-confirm" type="password" name="password_confirmation" class="form-control modern-input" required minlength="8" autocomplete="new-password" placeholder="••••••••">
                        </div>
                    </div>

                    <div class="register-section-title">3. Choose Subscription Plan</div>
                    <div class="register-plan-grid" id="reg-plan-grid">
                        @foreach($plans as $plan)
                            @php
                                $isTrial = $plan->code === 'trial' || $plan->billing_cycle === 'trial' || (float) $plan->price <= 0;
                                $isSelected = $selectedPlanCode === $plan->code;
                                $modCount = count($plan->modules_json ?? []);
                            @endphp
                            <label class="register-plan-card {{ $isSelected ? 'is-selected' : '' }}" data-plan-card>
                                <input type="radio"
                                       name="saas_plan"
                                       value="{{ $plan->code }}"
                                       data-trial="{{ $isTrial ? '1' : '0' }}"
                                       data-price="{{ (float) $plan->price }}"
                                       data-currency="{{ $plan->currency_code }}"
                                       data-cycle="{{ $plan->billing_cycle }}"
                                       data-name="{{ $plan->name }}"
                                       @checked($isSelected)
                                       required>
                                <span class="register-plan-badge {{ $isTrial ? '' : 'is-paid' }}">
                                    {{ $isTrial ? 'Free Trial · Instant Access' : 'Razorpay Checkout' }}
                                </span>
                                <span class="register-plan-name">{{ $plan->name }}</span>
                                <span class="register-plan-price">
                                    @if($isTrial)
                                        Free ({{ $plan->trial_days }} Days)
                                    @else
                                        {{ $plan->currency_code }} {{ number_format((float) $plan->price, 0) }} / {{ $plan->billing_cycle }}
                                    @endif
                                </span>
                                <span class="register-plan-meta">
                                    {{ $modCount }}/{{ $totalModules }} modules ·
                                    {{ $plan->max_users ?? 'Unlimited' }} users ·
                                    {{ $plan->max_branches ?? 'Unlimited' }} branches
                                    @if(($plan->ai_monthly_credits ?? 0) > 0)
                                        · {{ number_format((int) $plan->ai_monthly_credits) }} AI credits
                                    @endif
                                </span>
                            </label>
                        @endforeach
                    </div>

                    <button type="submit" class="btn btn-primary btn-block btn-modern-submit" id="reg-submit-btn">
                        <span id="reg-submit-label">Start Workspace</span>
                        <i class="fa fa-arrow-right ml-2"></i>
                    </button>
                </form>

                <p class="register-section mt-3 text-center">
                    {{ __('db.Already have an account?') }}
                    <a href="{{ url('login') }}" class="signup">{{ __('db.LogIn') }}</a>
                </p>
            </div>
        </div>
    </div>
</div>

<script src="{{ asset('vendor/jquery/jquery.min.js') }}"></script>
<script>
(function () {
    var subtypes = @json($subtypes);
    var subtypeLabels = @json($subtypeLabels);
    var initialSubtype = @json(old('subtype', ''));
    var indSel = document.getElementById('reg-industry');
    var subSel = document.getElementById('reg-subtype');

    function populateSubtypes() {
        subSel.innerHTML = '';
        var map = subtypes[indSel.value] || {};
        Object.keys(map).forEach(function (k) {
            var label = subtypeLabels[k] || k.replace(/_/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); });
            var opt = new Option(label, k);
            if (initialSubtype && initialSubtype === k) {
                opt.selected = true;
            }
            subSel.appendChild(opt);
        });
    }
    if (indSel && subSel) {
        indSel.addEventListener('change', function () {
            initialSubtype = '';
            populateSubtypes();
        });
        populateSubtypes();
    }

    var cards = Array.prototype.slice.call(document.querySelectorAll('[data-plan-card]'));
    var submitLabel = document.getElementById('reg-submit-label');

    function syncSelectedPlan() {
        cards.forEach(function (card) {
            var radio = card.querySelector('input[type="radio"]');
            var checked = radio && radio.checked;
            card.classList.toggle('is-selected', !!checked);
            if (checked && submitLabel) {
                if (radio.dataset.trial === '1') {
                    submitLabel.textContent = 'Start 14-Day Free Trial';
                } else {
                    var price = Number(radio.dataset.price || 0).toLocaleString('en-IN');
                    submitLabel.textContent = 'Continue to Razorpay (' + radio.dataset.currency + ' ' + price + '/' + radio.dataset.cycle + ')';
                }
            }
        });
    }

    cards.forEach(function (card) {
        var radio = card.querySelector('input[type="radio"]');
        if (radio) {
            radio.addEventListener('change', syncSelectedPlan);
        }
    });
    syncSelectedPlan();
})();
</script>
</body>
</html>
