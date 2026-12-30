@extends('backend.layout.main')

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/industry-orders.css') }}">
@endpush

@section('content')
<div class="container-fluid py-3 industry-orders">
    <div class="comm-bar mb-3 d-flex flex-wrap align-items-center">
        <h4 class="mr-auto mb-0">WhatsApp orders</h4>
        @if($replicaEnabled ?? false)
            <a class="btn btn-outline-primary mr-2" href="{{ route('ai.orders.replica') }}">
                <i class="dripicons-message mr-1" aria-hidden="true"></i>WhatsApp Replica
            </a>
        @endif
        <a class="btn btn-light" href="{{ route('ai.workspace') }}">Copilot</a>
        <a class="btn btn-outline-primary ml-2" href="{{ route('ai.orders.index', ['archive' => (int) !$archive]) }}">
            {{ $archive ? 'Open orders' : 'History' }}
        </a>
    </div>
    @if(session('order_notice'))
        <div class="alert alert-{{ session('order_notice_type', 'success') }}" role="status">{{ session('order_notice') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
    @endif
    <p class="text-muted">
        {{ $archive ? 'Submitted invoices and dismissed requests' : 'Check each request against the original. Missing customers or products require separate approval before billing. Approval posts a credit sale.' }}
        @if($autoSendEnabled ?? false)
            <strong>Auto-send PDF is enabled after approval.</strong>
        @endif
    </p>
    @forelse($orders as $order)
        @php
            $action = fn ($operation) => route('ai.orders.update', ['id' => $order->id, 'operation' => $operation, 'page' => $orders->currentPage()]);
            $review = $order->review;
            $extraction = $order->extraction;
            $missingMeta = (array) ($order->missing_masters ?? []);
            $editable = in_array($order->status, ['extracted', 'reviewed'], true);
            $money = fn ($value) => '₹'.number_format((float) $value, 2);
            $badgeTone = match ($order->status) {
                'needs_customer' => 'warning',
                'reviewed', 'posted' => 'primary',
                'accepted', 'sent', 'delivered', 'read' => 'success',
                'unknown', 'failed' => 'danger',
                default => 'secondary',
            };
            $statusLabel = $order->status === 'needs_customer' ? 'Needs customer' : ucfirst($order->status);
            $pendingProposal = $missingMeta['proposal'] ?? null;
            $formRows = $missingMeta['lines'] ?? $review['lines'] ?? $extraction['items'] ?? [];
        @endphp
        <div class="mb-3">
        <article class="desk-card-wrapper p-3">
            <div class="d-flex flex-wrap align-items-center mb-2">
                <h5 class="mb-0 mr-2">{{ $order->customer_id ? ($customers[$order->customer_id] ?? 'Customer unavailable') : 'Unmatched WhatsApp Sender' }}</h5>
                <span class="badge badge-{{ $badgeTone }}">{{ $statusLabel }}</span>
                <span class="ml-auto text-muted">{{ $order->created_at->format('d M Y, H:i') }} · +{{ $order->sender }}</span>
            </div>
            @if($order->message['text'])<p class="text-break">{{ $order->message['text'] }}</p>@endif
            @if($order->kind !== 'text')
                <p><a target="_blank" rel="noopener" href="{{ route('ai.orders.media', $order->id) }}">Open original {{ $order->kind }}</a></p>
            @endif
            @if($order->last_error)
                <div class="alert alert-warning mb-2">{{ $order->last_error }}</div>
            @endif

            {{-- Gate 1: Missing Customer Creation --}}
            @if($order->status === 'needs_customer')
                <section class="wa-master-panel p-3 mb-2">
                    <h6 class="mb-1">
                        <i class="dripicons-user mr-1" aria-hidden="true"></i>
                        {{ ($missingMeta['reason'] ?? '') === 'ambiguous_customer' ? 'Multiple customers share this WhatsApp number' : 'Customer not found in ERP' }}
                    </h6>
                    <p class="small text-muted mb-2">
                        WhatsApp number <strong>+{{ $order->sender }}</strong> is not linked to a unique active customer in this company.
                        Create the customer (approval required) before reading or billing this order.
                    </p>
                    @if($pendingProposal && ($pendingProposal['action_key'] ?? '') === 'setup.customer.create.v1')
                        @php($pv = (array) ($pendingProposal['preview'] ?? []))
                        <div class="alert alert-info mb-2">
                            <strong>Pending approval — New Customer:</strong>
                            {{ $pv['name'] ?? '' }} · {{ $pv['city'] ?? '' }}, {{ $pv['state'] ?? '' }} ·
                            GST: {{ ($pv['gst_registration_type'] ?? 'unregistered') === 'registered' ? ($pv['tax_no'] ?? '') : 'Unregistered' }} ·
                            Credit limit: {{ $money($pv['credit_limit'] ?? 0) }} / {{ $pv['credit_days'] ?? 0 }} days ·
                            WA: {{ $pv['wa_number'] ?? '+'.$order->sender }}
                        </div>
                        @if(in_array('ai.action.approve', $allowed, true))
                            <form method="post" action="{{ $action('customer_approve') }}" class="d-inline">
                                @csrf
                                <input type="hidden" name="proposal_id" value="{{ $pendingProposal['id'] }}">
                                <button class="btn btn-primary btn-sm" type="submit">Approve &amp; create customer</button>
                            </form>
                        @endif
                    @elseif(in_array('customers-add', $allowed, true))
                        <form method="post" action="{{ $action('customer_prepare') }}">
                            @csrf
                            <div class="form-row">
                                <label class="col-md-4 col-12">Customer name *
                                    <input class="form-control form-control-sm" name="name" required value="{{ old('name') }}" placeholder="e.g. Kaveri Mart">
                                </label>
                                <label class="col-md-4 col-12">Customer group *
                                    <select class="form-control form-control-sm" name="customer_group_id" required>
                                        @foreach($customerGroups as $g)
                                            <option value="{{ $g->id }}">{{ $g->name }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="col-md-4 col-12">Phone number *
                                    <input class="form-control form-control-sm" name="phone_number" required value="{{ old('phone_number', '+'.$order->sender) }}">
                                </label>
                            </div>
                            <div class="form-row">
                                <label class="col-md-4 col-12">Email *
                                    <input class="form-control form-control-sm" type="email" name="email" required value="{{ old('email') }}" placeholder="owner@store.test">
                                </label>
                                <label class="col-md-4 col-12">Address *
                                    <input class="form-control form-control-sm" name="address" required value="{{ old('address') }}" placeholder="Street / Market address">
                                </label>
                                <label class="col-md-2 col-6">City *
                                    <input class="form-control form-control-sm" name="city" required value="{{ old('city') }}">
                                </label>
                                <label class="col-md-2 col-6">Postal code *
                                    <input class="form-control form-control-sm" name="postal_code" required value="{{ old('postal_code') }}">
                                </label>
                            </div>
                            <div class="form-row">
                                <label class="col-md-3 col-6">State *
                                    <select class="form-control form-control-sm" name="state" required>
                                        @foreach($states as $st)
                                            <option value="{{ $st }}" @if(old('state', $companyState ?? '') === $st) selected @endif>{{ $st }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="col-md-2 col-6">Country *
                                    <input class="form-control form-control-sm" name="country" required value="India">
                                </label>
                                <label class="col-md-2 col-6">GST status *
                                    <select class="form-control form-control-sm" name="gst_registration_type">
                                        <option value="unregistered">Unregistered</option>
                                        <option value="registered">Registered</option>
                                    </select>
                                </label>
                                <label class="col-md-2 col-6">GSTIN (if reg.)
                                    <input class="form-control form-control-sm" name="tax_no" maxlength="15" value="{{ old('tax_no') }}">
                                </label>
                                <label class="col-md-2 col-6">Credit limit *
                                    <input class="form-control form-control-sm" type="number" step="0.01" min="0" name="credit_limit" required value="{{ old('credit_limit', '25000') }}">
                                </label>
                                <label class="col-md-1 col-6">Days *
                                    <input class="form-control form-control-sm" type="number" min="0" name="credit_days" required value="{{ old('credit_days', '15') }}">
                                </label>
                            </div>
                            <button class="btn btn-primary btn-sm mt-2" type="submit">Prepare new customer proposal</button>
                        </form>
                    @else
                        <p class="small text-danger mb-0">You need customer creation access to add this customer.</p>
                    @endif
                </section>
            @endif

            @if($editable)
                @if(!empty($extraction['notes']))<p>Customer notes from AI · {{ $extraction['notes'] }}</p>@endif
                <p class="text-muted">Payment request · {{ ucfirst($extraction['payment'] ?? 'unspecified') }}. This workflow bills on credit only.</p>

                @if(!empty($missingMeta['created_products']))
                    <div class="alert alert-success py-2">
                        Created product(s):
                        @foreach($missingMeta['created_products'] as $cp)
                            <strong>{{ $cp['name'] }} ({{ $cp['code'] }})</strong>@if(!$loop->last), @endif
                        @endforeach
                        — <a href="{{ url('adjustments/create') }}">Add opening stock</a> or <a href="{{ url('purchases/create') }}">record purchase</a> before billing.
                    </div>
                @endif

                @if($order->status === 'extracted')
                    <form method="post" action="{{ $action('review') }}" class="mb-2">
                        @csrf
                        <input type="hidden" name="order_id" value="{{ $order->id }}">
                        @foreach($formRows as $i => $row)
                            <div class="form-row">
                                @foreach(['product' => 'Product name or SKU', 'quantity' => 'Quantity', 'unit' => 'Unit', 'pack_size' => 'Units per pack'] as $field => $label)
                                    <label class="{{ $field === 'product' ? 'col-md-6 col-12' : 'col-md-2 col-4' }}">{{ $label }}
                                        <input class="form-control" name="items[{{ $i }}][{{ $field }}]"
                                            value="{{ old('order_id') === $order->id ? old('items.'.$i.'.'.$field) : ($row[$field] ?? '') }}"
                                            @if(in_array($field, ['quantity','pack_size'])) type="number" min="1" @endif
                                            @if($field !== 'pack_size') required @endif>
                                    </label>
                                @endforeach
                            </div>
                        @endforeach
                        <button class="btn btn-primary mt-2" type="submit">Check stock, credit and GST</button>
                    </form>

                    {{-- Gate 1: Missing Product Creation --}}
                    @if(!empty($missingMeta['missing']) || ($pendingProposal && ($pendingProposal['action_key'] ?? '') === 'setup.product.create.v1'))
                        <section class="wa-master-panel p-3 mt-2">
                            <h6 class="mb-1"><i class="dripicons-box mr-1" aria-hidden="true"></i>Missing product(s) — create before billing</h6>
                            @if($pendingProposal && ($pendingProposal['action_key'] ?? '') === 'setup.product.create.v1')
                                @php($pv = (array) ($pendingProposal['preview'] ?? []))
                                <div class="alert alert-info mb-2">
                                    <strong>Pending approval — New Product:</strong>
                                    {{ $pv['name'] ?? '' }} · SKU: {{ $pv['code'] ?? 'Auto' }} ·
                                    Cost: {{ $money($pv['cost'] ?? 0) }} · Price: {{ $money($pv['price'] ?? 0) }} ·
                                    HSN: {{ $pv['hsn_code'] ?? '—' }}
                                </div>
                                @if(in_array('ai.action.approve', $allowed, true))
                                    <form method="post" action="{{ $action('product_approve') }}">
                                        @csrf
                                        <input type="hidden" name="proposal_id" value="{{ $pendingProposal['id'] }}">
                                        <button class="btn btn-primary btn-sm" type="submit">Approve &amp; create product</button>
                                    </form>
                                @endif
                            @elseif(in_array('products-add', $allowed, true))
                                @foreach((array) ($missingMeta['missing'] ?? []) as $mp)
                                    <form method="post" action="{{ $action('product_prepare') }}" class="mb-2">
                                        @csrf
                                        <input type="hidden" name="line_index" value="{{ $mp['line_index'] }}">
                                        <div class="form-row">
                                            <label class="col-md-3 col-12">Product name *
                                                <input class="form-control form-control-sm" name="name" required value="{{ $mp['product'] }}">
                                            </label>
                                            <label class="col-md-2 col-6">SKU / Code
                                                <input class="form-control form-control-sm" name="code" placeholder="Auto">
                                            </label>
                                            <label class="col-md-1 col-6">Base unit *
                                                <select class="form-control form-control-sm" name="unit_id" required>
                                                    @php($defaultUnit = strtoupper((string) ($mp['unit'] ?? '')))
                                                    @foreach($units as $u)
                                                        <option value="{{ $u->id }}" @if(($defaultUnit && str_starts_with(strtoupper($u->unit_code), $defaultUnit)) || (!$defaultUnit && strtoupper($u->unit_code) === 'PCS')) selected @elseif(in_array($defaultUnit, ['PC','BAR','BOTTLE','PK','PACK'], true) && strtoupper($u->unit_code) === 'PCS') selected @endif>{{ $u->unit_code }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                            <label class="col-md-2 col-6">Category *
                                                <select class="form-control form-control-sm" name="category_id" required>
                                                    @foreach($categories as $cat)
                                                        <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                            <label class="col-md-2 col-6">GST category *
                                                <select class="form-control form-control-sm" name="tax_category_id" required>
                                                    @foreach($taxCategories as $tc)
                                                        <option value="{{ $tc->id }}">{{ $tc->name }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                            <label class="col-md-2 col-6">HSN *
                                                <input class="form-control form-control-sm" name="hsn_code" required placeholder="e.g. 2202">
                                            </label>
                                        </div>
                                        <div class="form-row align-items-end">
                                            <label class="col-md-2 col-6">Cost price *
                                                <input class="form-control form-control-sm" type="number" step="0.01" min="0" name="cost" required value="0">
                                            </label>
                                            <label class="col-md-2 col-6">Selling price *
                                                <input class="form-control form-control-sm" type="number" step="0.01" min="0.01" name="price" required>
                                            </label>
                                            <div class="col-md-4 col-12 mb-2">
                                                <button class="btn btn-outline-primary btn-sm" type="submit">Prepare product proposal</button>
                                            </div>
                                        </div>
                                    </form>
                                @endforeach
                            @else
                                <p class="small text-danger mb-0">You need product creation access to add missing items.</p>
                            @endif
                        </section>
                    @endif
                @endif
            @endif
            @if($review && !in_array($order->status, ['dismissed','extracted','needs_customer'], true))
                <div>
                @php($invoice = $review['preview'])
                <h6 class="mt-3">{{ $invoice['warehouse']['name'] }} · {{ $invoice['date'] }} · Credit sale</h6>
                <div class="table-responsive">
                    <table class="table table-sm order-lines">
                        <thead><tr><th>Product</th><th>Available at review</th><th>Base qty</th><th>Unit price</th><th>GST</th><th>Total</th></tr></thead>
                        <tbody>
                        @foreach($invoice['items'] as $i => $line)
                            <tr>
                                <td data-label="Product"><div>{{ $line['product_name'] }} · {{ $line['product_code'] }}
                                    @foreach($review['stock'][$i]['batches'] as $batch)
                                        <small class="d-block">Batch {{ $batch['batch_no'] }} · {{ $batch['qty_base'] }} units · expires {{ $batch['expired_date'] }}</small>
                                    @endforeach
                                </div></td>
                                <td data-label="Available at review">{{ $review['stock'][$i]['available'] }}</td>
                                <td data-label="Base qty">{{ $line['qty'] }}</td>
                                <td data-label="Unit price">{{ $money($line['net_unit_price']) }}</td>
                                <td data-label="GST">{{ $money($line['tax_amount']) }}</td>
                                <td data-label="Total">{{ $money($line['line_total']) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="order-summary">Outstanding before sale {{ $money($review['credit']['outstanding']) }} · Available credit
                    {{ $review['credit']['available_credit'] === null ? 'No limit set' : $money($review['credit']['available_credit']) }}
                    · GST {{ $money($invoice['totals']['tax_total']) }} · <strong>Bill total {{ $money($invoice['totals']['grand_total']) }}</strong>
                    @if(isset($review['slots']['due_date'])) · Due {{ $review['slots']['due_date'] }} @endif
                </p>
                </div>
            @endif
            @if(in_array($order->status, ['unknown','failed','sending','uploading']))
                <div class="alert alert-warning">Check WhatsApp delivery before taking further action. Do not post another invoice.</div>
            @endif
            <div class="order-actions d-flex flex-wrap align-items-center mt-2">
                @if($order->status === 'posting')
                    <form method="post" action="{{ $action('reconcile') }}">@csrf<button class="btn btn-outline-primary">Check posting receipt</button></form>
                @endif
                @if($order->status === 'reviewed')
                    <form method="post" action="{{ $action('edit') }}">
                        @csrf<input type="hidden" name="review_token" value="{{ $order->review_token }}">
                        <button class="btn btn-outline-primary">Edit and recheck</button>
                    </form>
                @endif
                @if($order->status === 'new' || ($order->status === 'reading' && $order->updated_at->lt(now()->subMinutes(10))))
                    <form method="post" action="{{ $action('read') }}">@csrf<button class="btn btn-primary">Read order with AI</button></form>
                @endif
                @if($order->status === 'reviewed' && (int) $order->reviewer_id === $actor->actorId && (int) $order->financial_year_id === $actor->financialYearId && in_array('ai.action.approve', $allowed, true))
                    <form method="post" action="{{ $action('approve') }}">
                        @csrf<input type="hidden" name="review_token" value="{{ $order->review_token }}">
                        <button class="btn btn-primary">
                            {{ ($autoSendEnabled ?? false) ? 'Approve, post & send PDF' : 'Approve and post' }} {{ $money($invoice['totals']['grand_total']) }}
                        </button>
                    </form>
                @endif
                @if($order->sale_id)
                    <a class="btn btn-outline-primary mr-2" target="_blank" rel="noopener" href="{{ url('compliance/documents/sale/'.$order->sale_id.'/print?output=pdf') }}">View invoice PDF</a>
                    @if($order->status === 'posted' && in_array('documents-dispatch', $allowed, true))
                        <form method="post" action="{{ $action('send') }}">@csrf<button class="btn btn-primary">Send PDF to +{{ $order->sender }}</button></form>
                    @endif
                @elseif($editable || in_array($order->status, ['new', 'needs_customer'], true))
                    <form method="post" action="{{ $action('dismiss') }}">@csrf<button class="btn btn-light">Dismiss</button></form>
                @endif
            </div>
        </article>
        </div>
    @empty
        <div class="desk-card-wrapper p-4 text-center">{{ $archive ? 'No order history yet.' : 'No open WhatsApp orders for this branch.' }}</div>
    @endforelse
    {{ $orders->links() }}
</div>
@endsection
