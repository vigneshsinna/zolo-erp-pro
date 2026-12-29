@extends('backend.layout.main')
@section('content')
<div id="ld-stock" class="container-fluid py-3">
    <div class="comm-bar d-flex flex-wrap align-items-center mb-3">
        <h1 class="h4 mr-auto">Lens stock &amp; prices</h1>
        @if($report)<a class="btn btn-link" href="{{ route('report.stock') }}">ERP stock report</a>@endif
        <a class="btn btn-primary" href="{{ route('lensdesk.create') }}">Create Order</a>
    </div>
    @if(session('lens_result'))<p class="alert alert-success">{{ session('lens_result') }}</p>@endif
    @if($errors->any())
        <div class="alert alert-danger" role="alert" id="ld-stock-error">
            @foreach($errors->all() as $message)<div>{{ $message }}</div>@endforeach
            <a download="lens-errors.txt" href="data:text/plain;charset=utf-8,{{ rawurlencode(implode(PHP_EOL,$errors->all())) }}">Download errors</a>
        </div>
    @endif
    @if($report || $purchase)
    <form class="desk-filter-card d-print-none p-3 mb-3">
        <div class="form-row align-items-end">
            <label class="col-md-3">Warehouse<select class="form-control" name="warehouse">
                @foreach($warehouses as $key=>$name)<option value="{{ $key }}" @selected($key==$warehouse)>{{ $name }}</option>@endforeach
            </select></label>
            @if($report)
                <label class="col-md-2">From<input class="form-control" name="from" type="date" value="{{ $from }}"></label>
                @foreach(['brand','lens','base','addition','eye'] as $f)
                    <label class="col">{{ ucfirst($f) }}<input class="form-control" name="{{ $f }}" value="{{ request($f) }}"></label>
                @endforeach
            @endif
            <button class="btn btn-primary mb-2">Apply</button>
        </div>
    </form>
    @endif
    @if($manage || $receive)
    <div class="desk-card-wrapper p-3 mb-3">
        <h2 class="h5">Spreadsheet import</h2>
        <p>Use the Data sheet. Enter dates as YYYY-MM-DD text. Use one existing ERP SKU per blank. Receiving requires a posted supplier bill with unreceived pieces.</p>
        @foreach(['master'=>'Blank SKU master','prices'=>'Customer prices','blank'=>'Blank shipment','finished'=>'Finished prescriptions'] as $type=>$title)
            @continue(in_array($type,['master','prices']) ? !$manage : !$receive)
            <details class="mb-2"><summary>{{ $title }}</summary>
                <a href="{{ route('lensdesk.template',$type) }}">Download XLSX template</a>
                <form method="post" action="{{ route('lensdesk.preview') }}" enctype="multipart/form-data" class="form-row align-items-end">
                    @csrf
                    <input type="hidden" name="kind" value="{{ $type }}">
                    <label class="col-md-3">Workbook<input type="file" required class="form-control-file" name="file" accept=".xlsx"></label>
                    @if(in_array($type,['blank','finished']))
                        <input type="hidden" name="warehouse" value="{{ $warehouse }}">
                        <label class="col-md-3">Supplier<select class="form-control" name="supplier" required>
                            @foreach($suppliers as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach
                        </select></label>
                        <label class="col-md-2">Bill reference<input class="form-control" name="bill" required></label>
                        <label class="col-md-2">Received<input class="form-control" name="date" required type="date" value="{{ today()->toDateString() }}"></label>
                    @endif
                    <button class="btn btn-primary mb-2">Preview</button>
                </form>
            </details>
        @endforeach
    </div>
    @endif
    @if($purchase && $warehouse)
    <div class="desk-card-wrapper p-3 mb-3">
        <h2 class="h5">Third-party order eyes awaiting a LensDesk receipt</h2>
        <p>Check existing receipts and cancellations in ERP before receiving. Outsourced eyes require a matching receipt before billing or dispatch when receiving is enabled.</p>
        @unless($receive)<p class="badge badge-secondary">Read only</p>@endunless
        <div class="table-responsive"><table class="table table-sm">
            <thead><tr><th>Order / line</th><th>Supplier</th><th>Lens / eye</th><th>SPH / CYL / AXIS / ADD</th><th>Receipt</th></tr></thead>
            <tbody>
            @foreach($pending as $link)
                @continue(!isset($link->row))
                <tr><td>{{ $link->row[0] }} / {{ $link->item_id }}</td><td>{{ $suppliers[$link->supplier_id] ?? $link->supplier_id }}</td>
                    <td>{{ implode(' · ', array_slice($link->row,2,3)) }}</td><td>{{ implode(' / ', array_slice($link->row,5,4)) }}</td>
                    <td>@if($receive)
                        <form class="form-inline" method="post" action="{{ route('lensdesk.preview') }}">
                            @csrf
                            <input type="hidden" name="kind" value="finished">
                            <input type="hidden" name="supplier" value="{{ $link->supplier_id }}">
                            <input type="hidden" name="warehouse" value="{{ $warehouse }}">
                            @foreach($link->row as $value)<input type="hidden" name="eye[]" value="{{ $value }}">@endforeach
                            <input name="bill" class="form-control form-control-sm" placeholder="Bill reference" aria-label="Bill reference" required>
                            <input type="date" name="date" class="form-control form-control-sm" value="{{ today()->toDateString() }}" aria-label="Received" required>
                            <button class="btn btn-sm btn-primary">Review receipt</button>
                        </form>
                    @else Awaiting review @endif</td></tr>
            @endforeach
            </tbody>
        </table></div>{{ $pending->links() }}
    </div>
    @endif
    @if($report && $warehouse)
    <div class="desk-card-wrapper p-3 mb-3">
        <h2 class="h5">Mapped blank lenses</h2>
        <div class="table-responsive"><table class="table table-sm">
            <thead><tr><th>Mapping ID</th><th>SKU</th><th>Brand / Product</th><th>Base / ADD / Eye</th><th>Opening</th><th>In</th><th>Out</th><th>On hand</th><th>Available</th>@if($manage)<th>Value</th>@endif</tr></thead>
            <tbody>
            @forelse($skus as $sku)
                @php
                    $balance = $balances[$sku->product_id] ?? [];
                    $movement = $movements[$sku->product_id] ?? null;
                    $physical = $balance['on_hand'] ?? 0;
                @endphp
                <tr><td>{{ $sku->id }}</td><td>{{ $products->get($sku->product_id)?->code }}</td>
                    <td>{{ $sku->brand }} / {{ $sku->lens }}</td><td>{{ $sku->base }} / {{ $sku->addition }} / {{ $sku->eye }}</td>
                    <td>{{ $movement->opening ?? 0 }}</td><td>{{ $movement->incoming ?? 0 }}</td><td>{{ $movement->outgoing ?? 0 }}</td>
                    <td>{{ \App\Support\LedgerAmount::decimal($physical) }}</td>
                    <td>{{ ($balance['unreconciled'] ?? false) ? 'Check ledger' : \App\Support\LedgerAmount::decimal($physical - ($balance['reserved'] ?? 0)) }}</td>
                    @if($manage)<td>{{ \App\Support\LedgerAmount::decimal($balance['value'] ?? 0) }}</td>@endif
                </tr>
            @empty<tr><td colspan="10">No mapped blanks found.</td></tr>@endforelse
            </tbody>
        </table></div>{{ $skus->links() }}
    </div>
    @endif
    @if($manage)
    <div class="desk-card-wrapper p-3">
        <h2 class="h5">Customer pair rates</h2>
        <form class="form-inline mb-2"><input class="form-control" name="filter" value="{{ request('filter') }}" aria-label="Customer name" placeholder="Customer name"><button class="btn btn-link">Find</button></form>
        <div class="table-responsive"><table class="table table-sm">
            <thead><tr><th>Customer ID</th><th>Customer</th><th>SKU</th><th>Pair rate</th><th>From</th><th>To</th></tr></thead>
            <tbody>@foreach($prices as $p)<tr><td>{{ $p->customer_id }}</td><td>{{ $p->name }}</td><td>{{ $p->code }}</td><td>{{ $p->rate }}</td><td>{{ $p->starts }}</td><td>{{ $p->ends }}</td></tr>@endforeach</tbody>
        </table></div>{{ $prices->links() }}
    </div>
    @endif
</div>
@endsection
