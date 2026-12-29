@php
    $siteTitle = $general_setting->site_title ?? 'zoloERP Pro';
    $siteLogo = $general_setting->site_logo ?? 'logo.png';
    $authCssPath = public_path('css/auth.css');
    $authCssVer = file_exists($authCssPath) ? filemtime($authCssPath) : time();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $siteTitle }} — Complete Plan Payment</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="{{ url('logo', $siteLogo) }}">
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap/css/bootstrap.min.css') }}" type="text/css">
    <link rel="stylesheet" href="{{ asset('vendor/font-awesome/css/font-awesome.min.css') }}" type="text/css">
    <link rel="stylesheet" href="{{ asset('css/auth.css') . '?v=' . $authCssVer }}" type="text/css">
    @include('backend.partials.display-system')
</head>
<body>
<div class="page register-page">
    <div class="container">
        <div class="form-outer">
            <div class="form-inner register-card">
                <div class="zolo-auth-logo">
                    <a href="{{ url('/') }}" class="zolo-brand-identity" title="{{ $siteTitle }}">
                        <img src="{{ asset('logo/zolo_erp_logo_dark.png') }}?v={{ $authCssVer }}"
                             alt="{{ $siteTitle }}"
                             class="zolo-auth-brand-image"
                             height="50">
                    </a>
                    <p class="zolo-auth-tagline">COMPLETE SUBSCRIPTION PAYMENT</p>
                </div>

                @if($errors->any())
                    <div class="auth-alert auth-alert-danger" role="alert">
                        <div class="auth-alert-icon"><i class="fa fa-exclamation-triangle"></i></div>
                        <div class="auth-alert-content">
                            <div class="auth-alert-title">Payment Verification Failed</div>
                            <div class="auth-alert-message">{{ $errors->first() }}</div>
                        </div>
                    </div>
                @endif

                <div class="register-summary-box">
                    <div class="register-summary-row">
                        <span class="register-summary-label">Company</span>
                        <span class="register-summary-val">{{ $order->legal_name }}</span>
                    </div>
                    <div class="register-summary-row">
                        <span class="register-summary-label">Industry Vertical</span>
                        <span class="register-summary-val">{{ $industries[$order->industry] ?? ucfirst($order->industry) }} · {{ $subtypeLabel }}</span>
                    </div>
                    <div class="register-summary-row">
                        <span class="register-summary-label">Admin Login</span>
                        <span class="register-summary-val">{{ $order->admin_name }} ({{ $order->admin_email }})</span>
                    </div>
                    <div class="register-summary-row">
                        <span class="register-summary-label">Subscription Plan</span>
                        <span class="register-summary-val">{{ $plan?->name ?? 'SaaS Plan' }} ({{ ucfirst($order->billing_cycle) }})</span>
                    </div>
                    <div class="register-summary-row">
                        <span class="register-summary-label">Payable Total</span>
                        <span class="register-summary-val">{{ $order->currency_code }} {{ number_format((float) $order->amount, 2) }}</span>
                    </div>
                </div>

                <form method="POST" action="{{ route('register.verify_payment') }}" id="rzp-verify-form">
                    @csrf
                    <input type="hidden" name="order_token" value="{{ $order->order_token }}">
                    <input type="hidden" name="razorpay_order_id" id="rzp_order_id" value="{{ $order->razorpay_order_id }}">
                    <input type="hidden" name="razorpay_payment_id" id="rzp_payment_id" value="">
                    <input type="hidden" name="razorpay_signature" id="rzp_signature" value="">
                </form>

                <button type="button" class="btn btn-primary btn-block btn-modern-submit" id="rzp-pay-btn" @disabled(empty($razorpayKey) || empty($order->razorpay_order_id))>
                    <i class="fa fa-lock mr-2"></i>
                    <span>Pay {{ $order->currency_code }} {{ number_format((float) $order->amount, 0) }} via Razorpay</span>
                </button>

                <p class="register-section mt-3 text-center">
                    Workspace is activated automatically immediately after Razorpay confirms payment.
                    <br>
                    <a href="{{ route('register') }}" class="signup">Back to Registration</a>
                </p>
            </div>
        </div>
    </div>
</div>

<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
(function () {
    var payBtn = document.getElementById('rzp-pay-btn');
    if (!payBtn) return;

    payBtn.addEventListener('click', function () {
        if (typeof Razorpay === 'undefined') {
            alert('Razorpay Checkout SDK could not load. Please check your internet connection.');
            return;
        }
        var options = {
            key: @json($razorpayKey),
            amount: @json($amountMinor),
            currency: @json($order->currency_code),
            name: @json($siteTitle),
            description: @json(($plan?->name ?? 'SaaS Subscription') . ' (' . ucfirst($order->billing_cycle) . ')'),
            order_id: @json($order->razorpay_order_id),
            prefill: {
                name: @json($order->admin_name),
                email: @json($order->admin_email),
                contact: @json($order->admin_phone)
            },
            theme: { color: '#7d287e' },
            handler: function (response) {
                document.getElementById('rzp_order_id').value = response.razorpay_order_id || @json($order->razorpay_order_id);
                document.getElementById('rzp_payment_id').value = response.razorpay_payment_id;
                document.getElementById('rzp_signature').value = response.razorpay_signature;
                document.getElementById('rzp-verify-form').submit();
            }
        };
        var rzp = new Razorpay(options);
        rzp.open();
    });
})();
</script>
</body>
</html>
