<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Warranty Verification Portal</title>
    <link rel="stylesheet" href="{{ versioned_asset('vendor/bootstrap/css/bootstrap.min.css') }}" type="text/css">
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/warranty.css') }}" type="text/css">
    @include('backend.partials.display-system')
</head>
<body class="warranty-verify-shell">
    <div class="warranty-verify-box">
        <div class="warranty-section-card text-center mb-3">
            @if($company && $company->logo && is_file(public_path($company->logo)))
                <img src="{{ asset($company->logo) }}" alt="{{ $company->trade_name ?: $company->legal_name }}" class="mb-2" height="44">
            @endif
            <h1 class="h4 font-weight-bold mb-1">
                {{ $company ? ($company->trade_name ?: $company->legal_name) . ' — Warranty Verification' : 'Manufacturer Warranty Verification' }}
            </h1>
            <p class="small text-muted mb-3">Enter your warranty serial number or scan the QR code printed on your certificate.</p>

            <form method="GET" action="{{ route('warranty.public.verify') }}" class="form-inline justify-content-center">
                @if(request()->filled('c'))
                    <input type="hidden" name="c" value="{{ request('c') }}">
                @endif
                @if(request()->filled('sig'))
                    <input type="hidden" name="sig" value="{{ request('sig') }}">
                @endif
                <input type="text" name="serial" class="form-control mr-2 mb-2" value="{{ $serial }}" placeholder="Enter Warranty Serial No." required>
                <button type="submit" class="btn btn-primary mb-2">Verify Warranty</button>
            </form>

            @if($error)
                <div class="alert alert-danger mt-3 mb-0 text-left small">{{ $error }}</div>
            @endif
        </div>

        @if($warranty)
        <div class="warranty-section-card">
            <h2 class="warranty-section-title">
                <span>Certificate #{{ $warranty->serial_number }}</span>
                <span class="{{ $warranty->status_badge_class }}">{{ $warranty->status_label }}</span>
            </h2>

            <div class="warranty-grid-2">
                <div>
                    <dl class="warranty-detail-dl">
                        <dt>Product</dt><dd>{{ $warranty->product_name }}</dd>
                        <dt>Issued To</dt><dd>{{ $warranty->end_user_name }}</dd>
                        <dt>Sold By</dt><dd>{{ $warranty->retailer_display_name }}</dd>
                        <dt>Order Ref</dt><dd>{{ $warranty->sale_order_no ?: '—' }}</dd>
                    </dl>
                </div>
                <div>
                    <dl class="warranty-detail-dl">
                        <dt>Purchase Date</dt><dd>{{ $warranty->purchase_date?->format('d-M-Y') }}</dd>
                        <dt>Valid Until</dt><dd>{{ $warranty->expiry_date?->format('d-M-Y') }}</dd>
                        <dt>Duration</dt><dd>{{ $warranty->warranty_months }} Months</dd>
                        @if($warranty->lab_no)
                            <dt>{{ $config?->lab_no_label ?: 'Reference No.' }}</dt><dd>{{ $warranty->lab_no }}</dd>
                        @endif
                    </dl>
                </div>
            </div>

            @if(!empty($warranty->specs_json))
                <hr>
                <div class="d-flex flex-wrap">
                    @foreach($warranty->specs_json as $k => $v)
                        <span class="warranty-spec-pill mr-2 mb-2">
                            <strong>{{ ucwords(str_replace('_', ' ', (string) $k)) }}:</strong>
                            <span>{{ is_scalar($v) ? $v : json_encode($v) }}</span>
                        </span>
                    @endforeach
                </div>
            @endif

            @if($config?->card_terms_text)
                <hr>
                <p class="small text-muted mb-0">{{ $config->card_terms_text }}</p>
            @endif
        </div>
        @endif
    </div>
</body>
</html>
