<?php
$general_setting = DB::table('general_settings')->latest()->first();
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
    <title>{{ $siteTitle }} — {{ __('db.Register') }}</title>
    <meta name="description" content="Create your zoloERP account">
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
    <main class="auth-viewport register-page">
      <div class="auth-shell auth-shell--wide">
        <aside class="auth-rail" aria-label="Account provisioning guide">
          <div>
            <a href="{{ url('/') }}" class="auth-rail-brand" title="{{ $siteTitle }}">
              <img src="{{ asset('logo/zolo_erp_logo_dark.png') }}?v={{ $authCssVer }}"
                   alt="{{ $siteTitle }}"
                   class="auth-rail-logo"
                   height="44">
            </a>
            <p class="auth-rail-tagline">BUSINESS MADE SIMPLE</p>

            <div class="auth-rail-summary">
              <h2 class="auth-rail-heading">Provision User Access</h2>
              <p class="auth-rail-copy">Request a staff, warehouse, or customer portal account linked cleanly to your organization.</p>

              <ul class="auth-rail-list">
                <li>
                  <span class="auth-rail-list-icon"><i class="fa fa-shield" aria-hidden="true"></i></span>
                  <div>
                    <strong>Role-Based Assignment</strong>
                    <span>Select the operational role matching your responsibilities</span>
                  </div>
                </li>
                <li>
                  <span class="auth-rail-list-icon"><i class="fa fa-map-marker" aria-hidden="true"></i></span>
                  <div>
                    <strong>Branch &amp; Warehouse Binding</strong>
                    <span>Operational users link directly to assigned locations</span>
                  </div>
                </li>
                <li>
                  <span class="auth-rail-list-icon"><i class="fa fa-check" aria-hidden="true"></i></span>
                  <div>
                    <strong>Administrator Approval</strong>
                    <span>New accounts activate once verified by your admin team</span>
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
              <h1 class="auth-title">{{ __('db.Register') }}</h1>
              <p class="auth-subtitle">Complete your account details and role assignment below.</p>
            </div>
            <a href="{{ url('login') }}" class="auth-switch-link">
              <i class="fa fa-sign-in" aria-hidden="true"></i>
              <span>{{ __('db.LogIn') }}</span>
            </a>
          </div>

          @if($errors->any())
            <div class="auth-alert auth-alert-danger alert-dismissible fade show" role="alert">
              <div class="auth-alert-icon"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i></div>
              <div class="auth-alert-content">
                <div class="auth-alert-title">Please check the form fields</div>
                <div class="auth-alert-message">{{ $errors->first() }}</div>
              </div>
              <button type="button" class="close auth-alert-close" data-dismiss="alert" aria-label="Close">
                <span aria-hidden="true">&times;</span>
              </button>
            </div>
          @endif

          <form method="POST" action="{{ route('register') }}" id="register-form">
            @csrf

            <div class="auth-section-label">Account Details</div>
            <div class="row">
              <div class="col-md-6">
                <div class="form-group-modern">
                  <label for="register-username" class="modern-label">{{ __('db.UserName') }}<span class="req">*</span></label>
                  <div class="input-icon-wrapper">
                    <i class="fa fa-user input-icon" aria-hidden="true"></i>
                    <input id="register-username"
                           type="text"
                           name="name"
                           required
                           value="{{ old('name') }}"
                           autocomplete="username"
                           placeholder="Choose a username"
                           class="form-control modern-input {{ $errors->has('name') ? 'is-invalid' : '' }}">
                  </div>
                  @if ($errors->has('name'))
                    <span class="auth-field-error">{{ $errors->first('name') }}</span>
                  @endif
                </div>
              </div>

              <div class="col-md-6">
                <div class="form-group-modern">
                  <label for="register-email" class="modern-label">{{ __('db.Email') }}<span class="req">*</span></label>
                  <div class="input-icon-wrapper">
                    <i class="fa fa-envelope-o input-icon" aria-hidden="true"></i>
                    <input id="register-email"
                           type="email"
                           name="email"
                           required
                           value="{{ old('email') }}"
                           autocomplete="email"
                           placeholder="name@company.com"
                           class="form-control modern-input {{ $errors->has('email') ? 'is-invalid' : '' }}">
                  </div>
                  @if ($errors->has('email'))
                    <span class="auth-field-error">{{ $errors->first('email') }}</span>
                  @endif
                </div>
              </div>

              <div class="col-md-6">
                <div class="form-group-modern">
                  <label for="register-phone" class="modern-label">{{ __('db.Phone Number') }}<span class="req">*</span></label>
                  <div class="input-icon-wrapper">
                    <i class="fa fa-phone input-icon" aria-hidden="true"></i>
                    <input id="register-phone"
                           type="text"
                           name="phone_number"
                           required
                           value="{{ old('phone_number') }}"
                           autocomplete="tel"
                           placeholder="+91 98765 43210"
                           class="form-control modern-input {{ $errors->has('phone_number') ? 'is-invalid' : '' }}">
                  </div>
                  @if ($errors->has('phone_number'))
                    <span class="auth-field-error">{{ $errors->first('phone_number') }}</span>
                  @endif
                </div>
              </div>

              <div class="col-md-6">
                <div class="form-group-modern">
                  <label for="register-company" class="modern-label">{{ __('db.Company Name') }}</label>
                  <div class="input-icon-wrapper">
                    <i class="fa fa-building-o input-icon" aria-hidden="true"></i>
                    <input id="register-company"
                           type="text"
                           name="company_name"
                           value="{{ old('company_name') }}"
                           autocomplete="organization"
                           placeholder="Organization name (optional)"
                           class="form-control modern-input {{ $errors->has('company_name') ? 'is-invalid' : '' }}">
                  </div>
                  @if ($errors->has('company_name'))
                    <span class="auth-field-error">{{ $errors->first('company_name') }}</span>
                  @endif
                </div>
              </div>
            </div>

            <div class="auth-section-label">Role &amp; Workspace Scope</div>
            <div class="row">
              <div class="col-12">
                <div class="form-group-modern">
                  <label for="role-id" class="modern-label">{{ __('db.Role') }}<span class="req">*</span></label>
                  <div class="input-icon-wrapper">
                    <i class="fa fa-id-badge input-icon" aria-hidden="true"></i>
                    <select required name="role_id" id="role-id" class="form-control modern-select {{ $errors->has('role_id') ? 'is-invalid' : '' }}">
                      <option value="">Select Role*</option>
                      @foreach($lims_role_list as $role)
                        <option value="{{ $role->id }}" @selected((string) old('role_id') === (string) $role->id)>{{ $role->name }}</option>
                      @endforeach
                    </select>
                  </div>
                  @if ($errors->has('role_id'))
                    <span class="auth-field-error">{{ $errors->first('role_id') }}</span>
                  @endif
                </div>
              </div>

              <div class="col-md-6" id="biller-id">
                <div class="form-group-modern">
                  <label for="register-biller" class="modern-label">{{ __('db.Biller') }}<span class="req">*</span></label>
                  <div class="input-icon-wrapper">
                    <i class="fa fa-briefcase input-icon" aria-hidden="true"></i>
                    <select id="register-biller" name="biller_id" class="form-control modern-select {{ $errors->has('biller_id') ? 'is-invalid' : '' }}">
                      <option value="">Select Biller*</option>
                      @foreach($lims_biller_list as $biller)
                        <option value="{{ $biller->id }}" @selected((string) old('biller_id') === (string) $biller->id)>{{ $biller->name }} ({{ $biller->phone_number }})</option>
                      @endforeach
                    </select>
                  </div>
                </div>
              </div>

              <div class="col-md-6" id="warehouse-id">
                <div class="form-group-modern">
                  <label for="register-warehouse" class="modern-label">{{ __('db.Warehouse') }}<span class="req">*</span></label>
                  <div class="input-icon-wrapper">
                    <i class="fa fa-archive input-icon" aria-hidden="true"></i>
                    <select id="register-warehouse" name="warehouse_id" class="form-control modern-select {{ $errors->has('warehouse_id') ? 'is-invalid' : '' }}">
                      <option value="">Select Warehouse*</option>
                      @foreach($lims_warehouse_list as $warehouse)
                        <option value="{{ $warehouse->id }}" @selected((string) old('warehouse_id') === (string) $warehouse->id)>{{ $warehouse->name }}</option>
                      @endforeach
                    </select>
                  </div>
                </div>
              </div>
            </div>

            <div id="customer-section" class="auth-inset-panel">
              <div class="auth-inset-panel-title">
                <i class="fa fa-address-card-o" aria-hidden="true"></i>
                <span>Customer Profile Details</span>
              </div>
              <div class="row">
                <div class="col-md-6">
                  <div class="form-group-modern">
                    <label for="customer-name" class="modern-label">{{ __('db.name') }}<span class="req">*</span></label>
                    <input id="customer-name" type="text" name="customer_name" value="{{ old('customer_name') }}" placeholder="Full billing name" class="form-control modern-input customer-field">
                  </div>
                </div>

                <div class="col-md-6">
                  <div class="form-group-modern">
                    <label for="customer-group-id" class="modern-label">{{ __('db.Customer Group') }}<span class="req">*</span></label>
                    <select id="customer-group-id" name="customer_group_id" class="form-control modern-select customer-field">
                      <option value="">Select customer group*</option>
                      @foreach($lims_customer_group_list as $customer_group)
                        <option value="{{ $customer_group->id }}" @selected((string) old('customer_group_id') === (string) $customer_group->id)>{{ $customer_group->name }}</option>
                      @endforeach
                    </select>
                  </div>
                </div>

                <div class="col-md-6">
                  <div class="form-group-modern">
                    <label for="customer-tax-number" class="modern-label">{{ __('db.Tax Number') }}</label>
                    <input id="customer-tax-number" type="text" name="tax_no" value="{{ old('tax_no') }}" placeholder="GSTIN / Tax ID (optional)" class="form-control modern-input">
                  </div>
                </div>

                <div class="col-md-6">
                  <div class="form-group-modern">
                    <label for="customer-address" class="modern-label">{{ __('db.Address') }}<span class="req">*</span></label>
                    <input id="customer-address" type="text" name="address" value="{{ old('address') }}" placeholder="Street address" class="form-control modern-input customer-field">
                  </div>
                </div>

                <div class="col-md-6">
                  <div class="form-group-modern">
                    <label for="customer-city" class="modern-label">{{ __('db.City') }}<span class="req">*</span></label>
                    <input id="customer-city" type="text" name="city" value="{{ old('city') }}" placeholder="City" class="form-control modern-input customer-field">
                  </div>
                </div>

                <div class="col-md-6">
                  <div class="form-group-modern">
                    <label for="customer-state" class="modern-label">{{ __('db.State') }}</label>
                    <input id="customer-state" type="text" name="state" value="{{ old('state') }}" placeholder="State" class="form-control modern-input">
                  </div>
                </div>

                <div class="col-md-6">
                  <div class="form-group-modern">
                    <label for="customer-postal" class="modern-label">{{ __('db.Postal Code') }}</label>
                    <input id="customer-postal" type="text" name="postal_code" value="{{ old('postal_code') }}" placeholder="Postal / PIN code" class="form-control modern-input">
                  </div>
                </div>

                <div class="col-md-6">
                  <div class="form-group-modern">
                    <label for="customer-country" class="modern-label">{{ __('db.Country') }}</label>
                    <input id="customer-country" type="text" name="country" value="{{ old('country') }}" placeholder="Country" class="form-control modern-input">
                  </div>
                </div>
              </div>
            </div>

            <div class="auth-section-label">Security</div>
            <div class="row">
              <div class="col-md-6">
                <div class="form-group-modern">
                  <label for="password" class="modern-label">{{ __('db.Password') }}<span class="req">*</span></label>
                  <div class="input-icon-wrapper input-icon-wrapper--password">
                    <i class="fa fa-lock input-icon" aria-hidden="true"></i>
                    <input id="password"
                           type="password"
                           name="password"
                           required
                           autocomplete="new-password"
                           placeholder="Create a password"
                           class="form-control modern-input {{ $errors->has('password') ? 'is-invalid' : '' }}">
                    <button type="button" class="password-toggle-btn" data-toggle-target="#password" aria-label="Toggle password visibility" title="Toggle password visibility">
                      <i class="fa fa-eye-slash" aria-hidden="true"></i>
                    </button>
                  </div>
                  @if ($errors->has('password'))
                    <span class="auth-field-error">{{ $errors->first('password') }}</span>
                  @endif
                </div>
              </div>

              <div class="col-md-6">
                <div class="form-group-modern">
                  <label for="password-confirm" class="modern-label">{{ __('db.Confirm Password') }}<span class="req">*</span></label>
                  <div class="input-icon-wrapper input-icon-wrapper--password">
                    <i class="fa fa-lock input-icon" aria-hidden="true"></i>
                    <input id="password-confirm"
                           type="password"
                           name="password_confirmation"
                           required
                           autocomplete="new-password"
                           placeholder="Repeat your password"
                           class="form-control modern-input">
                    <button type="button" class="password-toggle-btn" data-toggle-target="#password-confirm" aria-label="Toggle password visibility" title="Toggle password visibility">
                      <i class="fa fa-eye-slash" aria-hidden="true"></i>
                    </button>
                  </div>
                </div>
              </div>
            </div>

            <button id="register" type="submit" class="btn btn-primary btn-block btn-modern-submit">
              <span>{{ __('db.Register') }}</span>
              <i class="fa fa-arrow-right" aria-hidden="true"></i>
            </button>
          </form>

          <p class="register-section">
            {{ __('db.Already have an account') }}?
            <a href="{{ url('login') }}" class="signup">{{ __('db.LogIn') }}</a>
          </p>

          <div class="auth-mobile-footer">
            &copy; {{ date('Y') }} {{ $general_setting->developed_by ?? 'zoloERP Pro' }}. All rights reserved.
          </div>
        </section>
      </div>
    </main>

    <script type="text/javascript" src="{{ asset($assetPrefix . 'vendor/jquery/jquery.min.js') }}"></script>
    <script type="text/javascript" src="{{ asset($assetPrefix . 'vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
    <script type="text/javascript">
      @if($isLandlord)
        numberOfUserAccount = <?php echo json_encode($numberOfUserAccount ?? 0) ?>;
        $.ajax({
          type: 'GET',
          async: false,
          url: '{{ route("package.fetchData", $general_setting->package_id) }}',
          success: function(data) {
            if (data['number_of_user_account'] > 0 && data['number_of_user_account'] <= numberOfUserAccount) {
              localStorage.setItem("message", "You don't have permission to create another user account as you already exceed the limit! Subscribe to another package if you wants more!");
              location.href = "{{ route('user.index') }}";
            }
          }
        });
      @endif

      function syncRoleFields(animate) {
        var roleVal = $("#role-id").val();
        var duration = animate ? 200 : 0;

        if (roleVal === '5') {
          $("#customer-section").stop(true, true).show(duration);
          $(".customer-field").prop('required', true);
          $("#biller-id, #warehouse-id").stop(true, true).hide(duration);
          $("select[name='biller_id'], select[name='warehouse_id']").prop('required', false);
        } else if (roleVal && Number(roleVal) > 2) {
          $("#customer-section").stop(true, true).hide(duration);
          $(".customer-field").prop('required', false);
          $("#biller-id, #warehouse-id").stop(true, true).show(duration);
          $("select[name='biller_id'], select[name='warehouse_id']").prop('required', true);
        } else {
          $("#biller-id, #warehouse-id, #customer-section").stop(true, true).hide(duration);
          $("select[name='biller_id'], select[name='warehouse_id']").prop('required', false);
          $(".customer-field").prop('required', false);
        }
      }

      syncRoleFields(false);
      $("#role-id").on("change", function() {
        syncRoleFields(true);
      });

      $('.password-toggle-btn[data-toggle-target]').on('click', function() {
        var targetSelector = $(this).data('toggle-target');
        var field = $(targetSelector);
        var icon = $(this).find('i');
        if (field.attr('type') === 'password') {
          field.attr('type', 'text');
          icon.removeClass('fa-eye-slash').addClass('fa-eye');
        } else {
          field.attr('type', 'password');
          icon.removeClass('fa-eye').addClass('fa-eye-slash');
        }
      });
    </script>
  </body>
</html>
