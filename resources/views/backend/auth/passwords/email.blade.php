<?php
$general_setting ??= DB::table('general_settings')->latest()->first();
$isLandlord = (bool) config('database.connections.zoloerp_landlord');
$assetPrefix = $isLandlord ? '../../' : '';
$authCssPath = public_path('css/auth.css');
$authCssVer = file_exists($authCssPath) ? filemtime($authCssPath) : time();
$siteTitle = $general_setting->site_title ?? 'zoloERP Pro';
$siteLogo = $general_setting->site_logo ?? 'zolo_erp_logo.png';
?>
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
  <head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>{{ $siteTitle }} — Reset Password</title>
    <meta name="description" content="Reset your zoloERP account password">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="all,follow">
    <link rel="manifest" href="{{ url('manifest.json') }}">
    <link rel="icon" type="image/png" href="{{ $isLandlord ? url('../../logo', $siteLogo) : url('logo', $siteLogo) }}" />
    <link rel="stylesheet" href="{{ asset($assetPrefix . 'vendor/bootstrap/css/bootstrap.min.css') }}" type="text/css">
    <link rel="preload" href="{{ asset($assetPrefix . 'vendor/font-awesome/css/font-awesome.min.css') }}" as="style" onload="this.onload=null;this.rel='stylesheet'">
    <noscript><link href="{{ asset($assetPrefix . 'vendor/font-awesome/css/font-awesome.min.css') }}" rel="stylesheet"></noscript>
    <link rel="stylesheet" href="{{ asset($assetPrefix . 'css/auth.css') . '?v=' . $authCssVer }}" id="theme-stylesheet" type="text/css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
      @include('backend.partials.display-system')
</head>
  <body class="zolo-auth-body">
    <main class="auth-viewport login-page">
      <div class="auth-shell">
        <aside class="auth-rail" aria-label="Account recovery">
          <div>
            <a href="{{ url('/') }}" class="auth-rail-brand" title="{{ $siteTitle }}">
              <img src="{{ asset('logo/zolo_erp_logo_dark.png') }}?v={{ $authCssVer }}"
                   alt="{{ $siteTitle }}"
                   class="auth-rail-logo"
                   height="44">
            </a>
            <p class="auth-rail-tagline">BUSINESS MADE SIMPLE</p>

            <div class="auth-rail-summary">
              <h2 class="auth-rail-heading">Account Recovery</h2>
              <p class="auth-rail-copy">Enter your registered email address to receive a password reset link.</p>
            </div>
          </div>

          <div class="auth-rail-footer">
            &copy; {{ date('Y') }} <strong>{{ $general_setting->developed_by ?? 'zoloERP Pro' }}</strong>. All rights reserved.
          </div>
        </aside>

        <section class="auth-workspace">
          <div class="auth-mobile-brand">
            <a href="{{ url('/') }}" class="auth-rail-brand" title="{{ $siteTitle }}">
              <img src="{{ asset('logo/zolo_erp_logo.png') }}?v={{ $authCssVer }}"
                   alt="{{ $siteTitle }}"
                   class="auth-mobile-logo"
                   height="36">
            </a>
            <span class="auth-mobile-tag">BUSINESS MADE SIMPLE</span>
          </div>

          <div class="auth-form-head">
            <div>
              <h1 class="auth-title">{{ __('db.Forgot Password?') }}</h1>
              <p class="auth-subtitle">We will send reset instructions to your email address.</p>
            </div>
            <a href="{{ url('login') }}" class="auth-switch-link">
              <i class="fa fa-arrow-left" aria-hidden="true"></i>
              <span>{{ __('db.LogIn') }}</span>
            </a>
          </div>

          @if(session()->has('delete_message'))
            <div class="auth-alert auth-alert-danger alert-dismissible fade show" role="alert">
              <div class="auth-alert-icon"><i class="fa fa-trash" aria-hidden="true"></i></div>
              <div class="auth-alert-content">
                <div class="auth-alert-message">{{ session()->get('delete_message') }}</div>
              </div>
              <button type="button" class="close auth-alert-close" data-dismiss="alert" aria-label="Close">
                <span aria-hidden="true">&times;</span>
              </button>
            </div>
          @endif

          @if(session()->has('message') || session()->has('status'))
            <div class="auth-alert auth-alert-success alert-dismissible fade show" role="alert">
              <div class="auth-alert-icon"><i class="fa fa-check-circle" aria-hidden="true"></i></div>
              <div class="auth-alert-content">
                <div class="auth-alert-message">{!! session()->get('message') ?? session()->get('status') !!}</div>
              </div>
              <button type="button" class="close auth-alert-close" data-dismiss="alert" aria-label="Close">
                <span aria-hidden="true">&times;</span>
              </button>
            </div>
          @endif

          @if(session()->has('not_permitted'))
            <div class="auth-alert auth-alert-danger alert-dismissible fade show" role="alert">
              <div class="auth-alert-icon"><i class="fa fa-ban" aria-hidden="true"></i></div>
              <div class="auth-alert-content">
                <div class="auth-alert-message">{{ session()->get('not_permitted') }}</div>
              </div>
              <button type="button" class="close auth-alert-close" data-dismiss="alert" aria-label="Close">
                <span aria-hidden="true">&times;</span>
              </button>
            </div>
          @endif

          <form method="POST" action="{{ route('password.email') }}" id="login-form">
            @csrf

            <div class="form-group-modern">
              <label for="email" class="modern-label">{{ __('db.Email') }}<span class="req">*</span></label>
              <div class="input-icon-wrapper">
                <i class="fa fa-envelope-o input-icon" aria-hidden="true"></i>
                <input id="email"
                       type="email"
                       name="email"
                       required
                       class="form-control modern-input {{ $errors->has('email') ? 'is-invalid' : '' }}"
                       value="{{ old('email') }}"
                       autocomplete="email"
                       placeholder="name@company.com"
                       autofocus>
              </div>
              @if ($errors->has('email'))
                <span class="auth-field-error">{{ $errors->first('email') }}</span>
              @endif
            </div>

            <button type="submit" class="btn btn-primary btn-block btn-modern-submit">
              <span>{{ ucfirst(__('db.submit')) }}</span>
              <i class="fa fa-arrow-right" aria-hidden="true"></i>
            </button>
          </form>

          @if(($general_setting->disable_signup ?? 0) == 0)
            <p class="register-section">
              {{ __('db.Do not have an account?') }}
              <a href="{{ url('register') }}" class="signup">{{ __('db.Register') }}</a>
            </p>
          @endif

          <div class="auth-mobile-footer">
            &copy; {{ date('Y') }} {{ $general_setting->developed_by ?? 'zoloERP Pro' }}. All rights reserved.
          </div>
        </section>
      </div>
    </main>

    <script type="text/javascript" src="{{ asset($assetPrefix . 'vendor/jquery/jquery.min.js') }}"></script>
    <script type="text/javascript" src="{{ asset($assetPrefix . 'vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
  </body>
</html>
