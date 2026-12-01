@extends('backend.layout.main')
@section('title', 'Warranty Detail: ' . $warranty->serial_number)

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/warranty.css') }}">
@endpush

@section('content')
<x-success-message key="message" />

<section class="warranty-workspace-view">
    <div class="comm-command-bar d-print-none">
        <div class="comm-title-group">
            <h1><i class="dripicons-checkmark text-primary"></i> Warranty #{{ $warranty->serial_number }}</h1>
            <span class="{{ $warranty->status_badge_class }} ml-2">{{ $warranty->status_label }}</span>
        </div>
        <div class="comm-actions">
            <a href="{{ route('warranties.index') }}" class="btn btn-secondary btn-action-pill"><i class="dripicons-arrow-thin-left"></i> Register</a>
            <a href="{{ route('warranties.edit', $warranty->id) }}" class="btn btn-outline-info btn-action-pill"><i class="dripicons-document-edit"></i> Edit</a>
            <a href="{{ route('warranties.print_card', $warranty->id) }}" target="_blank" class="btn btn-primary btn-action-pill"><i class="dripicons-print"></i> Print Warranty Card</a>
        </div>
    </div>

    <div class="warranty-grid-2">
        <div class="warranty-section-card">
            <h2 class="warranty-section-title"><span>Coverage &amp; Product Details</span></h2>
            <dl class="warranty-detail-dl">
                <dt>Serial Number</dt><dd>{{ $warranty->serial_number }}</dd>
                <dt>Product</dt><dd>{{ $warranty->product_name }}</dd>
                <dt>Category</dt><dd>{{ $warranty->category?->name ?: '—' }}</dd>
                <dt>Order Ref</dt><dd>{{ $warranty->sale_order_no ?: ($warranty->sale?->reference_no ?: '—') }}</dd>
                @if($warranty->lab_no)
                    <dt>{{ $config->lab_no_label ?: 'Job / Lab No.' }}</dt><dd>{{ $warranty->lab_no }}</dd>
                @endif
                <dt>Purchase Date</dt><dd>{{ $warranty->purchase_date?->format('Y-m-d') }}</dd>
                <dt>Coverage Duration</dt><dd>{{ $warranty->warranty_months }} months (expires {{ $warranty->expiry_date?->format('Y-m-d') }})</dd>
                <dt>Batch / Mfg</dt><dd>{{ $warranty->batch_number ?: '—' }} @if($warranty->manufacturing_date) ({{ $warranty->manufacturing_date->format('Y-m-d') }}) @endif</dd>
                <dt>QR Verification URL</dt><dd><a href="{{ $verifyUrl }}" target="_blank" class="small">{{ $verifyUrl }}</a></dd>
            </dl>
        </div>

        <div class="warranty-section-card">
            <h2 class="warranty-section-title"><span>Retailer &amp; End-User Beneficiary</span></h2>
            @if($warranty->end_user_photo && is_file(public_path($warranty->end_user_photo)))
                <div class="mb-2">
                    <img src="{{ asset($warranty->end_user_photo) }}" alt="End User" class="warranty-photo-thumb">
                </div>
            @endif
            <dl class="warranty-detail-dl">
                <dt>End User</dt><dd>{{ $warranty->end_user_name }}</dd>
                <dt>Phone</dt><dd>{{ $warranty->end_user_phone ?: '—' }}</dd>
                <dt>Email</dt><dd>{{ $warranty->end_user_email ?: '—' }}</dd>
                <dt>Address</dt><dd>{{ $warranty->end_user_address ?: '—' }}</dd>
                <dt>Sold By (Retailer)</dt><dd>{{ $warranty->retailer_display_name }}</dd>
                <dt>Notes</dt><dd>{{ $warranty->notes ?: '—' }}</dd>
            </dl>
        </div>
    </div>

    @if(!empty($warranty->specs_json))
    <div class="warranty-section-card">
        <h2 class="warranty-section-title"><span>Recorded Technical Specifications</span></h2>
        <div class="d-flex flex-wrap gap-2">
            @foreach($warranty->specs_json as $specKey => $specVal)
                <span class="warranty-spec-pill mr-2 mb-2">
                    <strong>{{ ucwords(str_replace('_', ' ', (string) $specKey)) }}:</strong>
                    <span>{{ is_scalar($specVal) ? $specVal : json_encode($specVal) }}</span>
                </span>
            @endforeach
        </div>
    </div>
    @endif

    <div class="warranty-grid-2">
        <!-- Claim Action Form -->
        <div class="warranty-section-card">
            <h2 class="warranty-section-title"><span>Update Claim &amp; Service Status</span></h2>
            <form method="POST" action="{{ route('warranties.claim', $warranty->id) }}">
                @csrf
                <div class="row">
                    <div class="col-md-6 form-group">
                        <label>Transition Status To</label>
                        <select name="status" class="form-control form-control-sm">
                            @foreach(\App\Models\Warranty::STATUSES as $st)
                                <option value="{{ $st }}" @selected($warranty->status === $st)>{{ ucwords(str_replace('_', ' ', $st)) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6 form-group">
                        <label>Claim Date</label>
                        <input type="date" name="claim_date" class="form-control form-control-sm" value="{{ $warranty->claim_date?->format('Y-m-d') ?? date('Y-m-d') }}">
                    </div>
                    <div class="col-md-12 form-group">
                        <label>Inspection / Resolution Notes</label>
                        <textarea name="claim_notes" rows="3" class="form-control form-control-sm" placeholder="Enter claim reason, assessment, or resolution notes...">{{ $warranty->claim_notes }}</textarea>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary btn-sm"><i class="dripicons-checkmark"></i> Record Status Update</button>
            </form>
        </div>

        <!-- Claim Event History Timeline -->
        <div class="warranty-section-card">
            <h2 class="warranty-section-title"><span>Lifecycle &amp; Claim Timeline</span></h2>
            <ul class="warranty-timeline">
                @forelse($warranty->claimEvents as $event)
                    <li class="warranty-timeline-item">
                        <span class="warranty-timeline-dot"></span>
                        <div class="small font-weight-bold">
                            {{ ucwords(str_replace('_', ' ', $event->to_status)) }}
                            <span class="text-muted font-weight-normal ml-1">({{ $event->event_date?->format('Y-m-d') }})</span>
                        </div>
                        @if($event->remarks)
                            <div class="small text-muted">{{ $event->remarks }}</div>
                        @endif
                    </li>
                @empty
                    <li class="small text-muted">No lifecycle events logged yet.</li>
                @endforelse
            </ul>
        </div>
    </div>
</section>
@endsection
