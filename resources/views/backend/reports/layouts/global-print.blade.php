@php
    $letterhead ??= app(\App\Services\Reports\GlobalReportExportService::class)->letterhead(
        request()->attributes->get(\App\Services\Platform\CompanyContext::class),
        $company ?? ($activeCompany ?? null)
    );
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Report') — {{ $letterhead['name'] ?? config('app.name') }}</title>
    <link rel="stylesheet" href="{{ versioned_asset('css/zolo-tokens.css') }}">
    <link rel="stylesheet" href="{{ versioned_asset('css/erp-print.css') }}">
    @stack('css')
</head>
<body class="erp-print-doc @yield('page_class', '')">
    @hasSection('actions')
        <div class="d-print-none erp-report-screen-actions">
            @yield('actions')
        </div>
    @endif

    <div class="erp-print-header">
        <div class="erp-print-letterhead">
            @if(!empty($letterhead['logo_url']))
                <img class="erp-print-logo" src="{{ $letterhead['logo_url'] }}" alt="">
            @endif
            <div class="erp-print-company">
                <div class="erp-print-company-name">{{ $letterhead['name'] ?? config('app.name') }}</div>
                @if(!empty($letterhead['legal_name']))
                    <div class="erp-print-company-line">{{ $letterhead['legal_name'] }}</div>
                @endif
                @if(!empty($letterhead['address']))
                    <div class="erp-print-company-line">{{ $letterhead['address'] }}</div>
                @endif
                @if(!empty($letterhead['contact_line']))
                    <div class="erp-print-company-line">{{ $letterhead['contact_line'] }}</div>
                @endif
            </div>
            <div class="erp-print-stamp">
                @if(!empty($letterhead['fy']))
                    <div>{{ $letterhead['fy'] }}</div>
                @endif
                <div>Printed <span>{{ $letterhead['printed_at'] ?? now()->format('d M Y, h:i A') }}</span></div>
                @if(!empty($letterhead['printed_by']))
                    <div>By {{ $letterhead['printed_by'] }}</div>
                @endif
            </div>
        </div>
        <div class="erp-print-title">@yield('report_title', 'Report')</div>
        @hasSection('report_meta')
            <div class="erp-print-meta">@yield('report_meta')</div>
        @endif
    </div>

    @yield('before_table')

    @yield('content')

    @hasSection('end_note')
        @yield('end_note')
    @endif

    @yield('after_table')
</body>
</html>
