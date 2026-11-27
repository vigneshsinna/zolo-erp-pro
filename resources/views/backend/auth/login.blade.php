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
    <title>{{ $siteTitle }} — {{ __('db.LogIn') }}</title>
    <meta name="description" content="Sign in to your zoloERP workspace">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="all,follow">
    <link rel="manifest" href="{{ url('manifest.json') }}">
    <link rel="icon" type="image/png" href="{{ $isLandlord ? url('../../logo', $siteLogo) : url('logo', $siteLogo) }}" />
    <link rel="stylesheet" href="{{ asset($assetPrefix . 'vendor/bootstrap/css/bootstrap.min.css') }}" type="text/css">
    <link rel="preload" href="{{ asset($assetPrefix . 'vendor/font-awesome/css/font-awesome.min.css') }}" as="style" onload="this.onload=null;this.rel='stylesheet'">
    <noscript><link href="{{ asset($assetPrefix . 'vendor/font-awesome/css/font-awesome.min.css') }}" rel="stylesheet"></noscript>
    <link rel="stylesheet" href="{{ asset($assetPrefix . 'css/auth.css') . '?v=' . $authCssVer }}" id="theme-stylesheet" type="text/css">

    @if(!empty($general_setting->font_css))
      {!! $general_setting->font_css !!}
    @else
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    @endif

    @if(!empty($general_setting->auth_css))
      {!! $general_setting->auth_css !!}
    @endif
  </head>
  <body class="zolo-auth-body">
    <main class="auth-viewport login-page">
      <div class="auth-shell">
        <aside class="auth-rail" aria-label="Workspace overview">
          <div>
            <a href="{{ url('/') }}" class="auth-rail-brand" title="{{ $siteTitle }}">
              <img src="{{ asset('logo/zolo_erp_logo_dark.png') }}?v={{ $authCssVer }}"
                   alt="{{ $siteTitle }}"
                   class="auth-rail-logo"
                   height="44">
            </a>
            <p class="auth-rail-tagline">BUSINESS MADE SIMPLE</p>

            <div class="auth-rail-summary">
              <h2 class="auth-rail-heading">Enterprise Operations &amp; Accounting</h2>
              <p class="auth-rail-copy">Unified multi-company workspace for billing, inventory movement, manufacturing, and GST compliance.</p>

              <ul class="auth-rail-list">
                <li>
                  <span class="auth-rail-list-icon"><i class="fa fa-building-o" aria-hidden="true"></i></span>
                  <div>
                    <strong>Company &amp; Branch Isolation</strong>
                    <span>Role-scoped access across every entity and warehouse</span>
                  </div>
                </li>
                <li>
                  <span class="auth-rail-list-icon"><i class="fa fa-file-text-o" aria-hidden="true"></i></span>
                  <div>
                    <strong>Commercial &amp; GST Ledgers</strong>
                    <span>Double-entry vouchers, ageing, and A4 tax documents</span>
                  </div>
                </li>
                <li>
                  <span class="auth-rail-list-icon"><i class="fa fa-cubes" aria-hidden="true"></i></span>
                  <div>
                    <strong>Inventory, Job Work &amp; Production</strong>
                    <span>Live stock valuation, lot tracking, and dispatch control</span>
                  </div>
                </li>
              </ul>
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
              <h1 class="auth-title">{{ __('db.LogIn') }}</h1>
              <p class="auth-subtitle">Enter your username or email to access your workspace.</p>
            </div>
            @if(($general_setting->disable_signup ?? 0) == 0)
              <a href="{{ url('register') }}" class="auth-switch-link">
                <span>{{ __('db.Register') }}</span>
                <i class="fa fa-arrow-right" aria-hidden="true"></i>
              </a>
            @endif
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

          @if(session()->has('message'))
            <div class="auth-alert auth-alert-success alert-dismissible fade show" role="alert">
              <div class="auth-alert-icon"><i class="fa fa-check-circle" aria-hidden="true"></i></div>
              <div class="auth-alert-content">
                <div class="auth-alert-message">{!! session()->get('message') !!}</div>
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

          @if(session()->has('error'))
            <div class="auth-alert auth-alert-danger alert-dismissible fade show" role="alert">
              <div class="auth-alert-icon"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i></div>
              <div class="auth-alert-content">
                <div class="auth-alert-title">Sign In Failed</div>
                <div class="auth-alert-message">{{ session()->get('error') }}</div>
              </div>
              <button type="button" class="close auth-alert-close" data-dismiss="alert" aria-label="Close">
                <span aria-hidden="true">&times;</span>
              </button>
            </div>
          @endif

          <form method="POST" action="{{ route('login') }}" id="login-form">
            @csrf
            <div class="form-group-modern">
              <label for="login-username" class="modern-label">{{ __('db.UserName') }} or {{ __('db.Email') }}</label>
              <div class="input-icon-wrapper">
                <i class="fa fa-user input-icon" aria-hidden="true"></i>
                <input id="login-username"
                       type="text"
                       name="name"
                       required
                       class="form-control modern-input {{ $errors->has('name') ? 'is-invalid' : '' }}"
                       placeholder="e.g. admin or admin@admin.com"
                       value="{{ old('name') }}"
                       autocomplete="username"
                       autofocus>
              </div>
              @if ($errors->has('name'))
                <span class="auth-field-error">{{ $errors->first('name') }}</span>
              @endif
            </div>

            <div class="form-group-modern">
              <div class="d-flex justify-content-between align-items-center mb-1">
                <label for="login-password" class="modern-label mb-0">{{ __('db.Password') }}</label>
                @if(($general_setting->disable_forgot_password ?? 0) == 0)
                  <a href="{{ route('password.request') }}" class="forgot-pass-inline">{{ __('db.Forgot Password?') }}</a>
                @endif
              </div>
              <div class="input-icon-wrapper input-icon-wrapper--password">
                <i class="fa fa-lock input-icon" aria-hidden="true"></i>
                <input id="login-password"
                       type="password"
                       name="password"
                       required
                       class="form-control modern-input {{ $errors->has('password') ? 'is-invalid' : '' }}"
                       placeholder="Enter your password"
                       autocomplete="current-password">
                <button type="button" id="togglePassword" class="password-toggle-btn" aria-label="Toggle password visibility" title="Toggle password visibility">
                  <i class="fa fa-eye-slash" aria-hidden="true"></i>
                </button>
              </div>
              @if ($errors->has('password'))
                <span class="auth-field-error">{{ $errors->first('password') }}</span>
              @endif
            </div>

            <button type="submit" class="btn btn-primary btn-block btn-modern-submit" id="login-submit-btn">
              <span>{{ __('db.LogIn') }}</span>
              <i class="fa fa-arrow-right" aria-hidden="true"></i>
            </button>
          </form>

          @if(($general_setting->disable_signup ?? 0) == 0)
            <p class="register-section">
              {{ __('db.Do not have an account?') }}
              <a href="{{ url('register') }}" class="signup">{{ __('db.Register') }}</a>
            </p>
          @endif

          @if(!config('app.user_verified') && !$isLandlord)
            <div class="auth-demo-dock switch-theme" id="switch-theme">
              <div class="demo-label">
                <i class="fa fa-key mr-1" aria-hidden="true"></i> Quick Fill Credentials
              </div>
              <div class="demo-buttons">
                <button type="button" data-page="back_admin" data-env=".env" class="btn btn-sm demo-btn demo-btn-admin" title="Default username: admin, password: admin">Admin</button>
                <button type="button" data-page="back_staff" data-env=".env" class="btn btn-sm demo-btn demo-btn-staff">Staff</button>
                <button type="button" data-page="back_customer" data-env=".env" class="btn btn-sm demo-btn demo-btn-customer">Customer</button>
              </div>
            </div>
          @endif

          <div class="auth-mobile-footer">
            &copy; {{ date('Y') }} {{ $general_setting->developed_by ?? 'zoloERP Pro' }}. All rights reserved.
          </div>
        </section>
      </div>
    </main>

    <script type="text/javascript" src="{{ asset($assetPrefix . 'vendor/jquery/jquery.min.js') }}"></script>
    <script type="text/javascript" src="{{ asset($assetPrefix . 'vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
    <script>
      @if($isLandlord)
        if (localStorage.getItem("message")) {
          alert(localStorage.getItem("message"));
          localStorage.removeItem("message");
        }
        numberOfUserAccount = <?php echo json_encode($numberOfUserAccount ?? 0) ?>;
        $.ajax({
          type: 'GET',
          async: false,
          url: '{{ route("package.fetchData", $general_setting->package_id) }}',
          success: function(data) {
            if (data['number_of_user_account'] > 0 && data['number_of_user_account'] <= numberOfUserAccount) {
              $(".register-section, .auth-switch-link").addClass('d-none');
            }
          }
        });
      @endif

      $("div.auth-alert-success").delay(5000).slideUp(400);

      $('#togglePassword').on('click', function() {
        var passwordField = $("#login-password");
        var icon = $(this).find("i");
        if (passwordField.attr("type") === "password") {
          passwordField.attr("type", "text");
          icon.removeClass("fa-eye-slash").addClass("fa-eye");
        } else {
          passwordField.attr("type", "password");
          icon.removeClass("fa-eye").addClass("fa-eye-slash");
        }
      });

      function setEnvCookie(cookieValue) {
        var cookieName = "env_name";
        var expireDays = 1;
        var date = new Date();
        date.setTime(date.getTime() + (expireDays * 24 * 60 * 60 * 1000));
        var expires = "; expires=" + date.toUTCString();
        document.cookie = cookieName + "=" + cookieValue + expires + "; path=/";
      }

      $('.demo-btn').on('click', function(e) {
        e.preventDefault();
        setEnvCookie($(this).data('env'));
        if ($(this).data('env') === '.env.ecom' && $(this).data('page') === 'ecom_front') {
          window.open("{{ url('/') }}", "_blank");
          return;
        }
        if ($(this).data('page') === 'back_staff') {
          $("input[name='name']").val('staff');
          $("input[name='password']").val('staff');
        } else if ($(this).data('page') === 'back_customer') {
          $("input[name='name']").val('james');
          $("input[name='password']").val('james');
        } else {
          $("input[name='name']").val('admin');
          $("input[name='password']").val('admin');
        }
        var form = $('#login-form');
        if ($(this).attr('href')) {
          form.attr('action', $(this).attr('href'));
        }
        form.submit();
      });
    </script>
  </body>
</html>
