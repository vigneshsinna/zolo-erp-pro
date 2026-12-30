@extends('backend.layout.main')

@push('css')
    <link rel="stylesheet" href="{{ versioned_asset('css/pages/industry-orders.css') }}">
@endpush

@section('content')
<div class="container-fluid py-3 industry-orders">
    <div class="comm-bar mb-3 d-flex flex-wrap align-items-center">
        <div class="mr-auto">
            <h4 class="mb-0">WhatsApp Replica Sandbox</h4>
            <small class="text-muted">Channel #{{ $channel['channel_id'] }} · Branch {{ $channel['branch_id'] }} · Warehouse {{ $channel['warehouse_id'] }} · Signed local webhook emulator</small>
        </div>
        <a class="btn btn-primary mr-2" href="{{ route('ai.orders.index') }}">Open order inbox</a>
        <a class="btn btn-light" href="{{ route('ai.workspace') }}">Copilot</a>
    </div>

    @if(session('replica_notice'))
        <div class="alert alert-success" role="status">{{ session('replica_notice') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
    @endif

    <div class="desk-card-wrapper p-3 mb-3">
        <h5 class="mb-2">Send simulated inbound WhatsApp order</h5>
        <p class="small text-muted mb-3">
            Posts through the real HMAC-SHA256 signed <code>/api/v1/orders/whatsapp/webhook</code> endpoint.
            Use an existing customer WhatsApp number or enter a new number to test missing-customer creation.
        </p>
        <form method="post" action="{{ route('ai.orders.replica.inbound') }}" enctype="multipart/form-data">
            @csrf
            <div class="form-row">
                <label class="col-md-4 col-12">Customer WhatsApp number *
                    <input class="form-control" name="sender_phone" list="replica-known-phones" required
                        value="{{ old('sender_phone', $customers->first()?->wa_number ?? '919876543210') }}"
                        placeholder="919876543210">
                    <datalist id="replica-known-phones">
                        @foreach($customers as $c)
                            <option value="{{ ltrim((string) $c->wa_number, '+') }}">{{ $c->name }} ({{ $c->wa_number }})</option>
                        @endforeach
                    </datalist>
                </label>
                <label class="col-md-2 col-12">Message type *
                    <select class="form-control" name="kind" id="replica-kind">
                        <option value="text">Text message</option>
                        <option value="image">Order image (PNG/JPG)</option>
                    </select>
                </label>
                <label class="col-md-6 col-12">Attach image (when type = image)
                    <input class="form-control-file mt-1" type="file" name="media_file" accept="image/png,image/jpeg">
                </label>
            </div>
            <div class="form-group">
                <label class="d-block">Message text / image caption
                    <textarea class="form-control" name="text" rows="2" placeholder="Please bill 2 cases of 24 Pepsi 500 ml and 6 bars Milk chocolate 40 g on credit.">{{ old('text') }}</textarea>
                </label>
            </div>
            <button class="btn btn-primary" type="submit">
                <i class="dripicons-export mr-1" aria-hidden="true"></i>Simulate inbound WhatsApp message
            </button>
        </form>
    </div>

    @forelse($threads as $phone => $messages)
        <section class="desk-card-wrapper p-3 mb-3">
            <div class="d-flex flex-wrap align-items-center mb-3">
                @php($phoneStr = (string) $phone)
                <h5 class="mb-0 mr-2">+{{ $phoneStr }}</h5>
                @php($matched = $customers->first(fn ($c) => ltrim((string) $c->wa_number, '+') === $phoneStr))
                <span class="badge badge-{{ $matched ? 'success' : 'warning' }}">
                    {{ $matched ? $matched->name : 'New / Unmatched sender' }}
                </span>
                <span class="ml-auto small text-muted">{{ count($messages) }} message(s)</span>
            </div>
            @foreach($messages as $m)
                @php($isOut = ($m['direction'] ?? '') === 'out')
                <div class="wa-thread-bubble {{ $isOut ? 'wa-thread-out' : 'wa-thread-in' }}">
                    <div class="d-flex flex-wrap align-items-center mb-1 wa-thread-meta">
                        <strong>{{ $isOut ? 'ERP Business (Outbound)' : 'Customer (Inbound)' }}</strong>
                        <span class="ml-2 badge badge-{{ ($m['status'] ?? '') === 'read' || ($m['status'] ?? '') === 'delivered' ? 'success' : 'secondary' }}">
                            {{ ucfirst((string) ($m['status'] ?? 'received')) }}
                        </span>
                        <span class="ml-auto">{{ date('d M Y, H:i:s', (int) ($m['timestamp'] ?? time())) }}</span>
                    </div>
                    @if(!empty($m['text']))
                        <p class="mb-1 text-break">{{ $m['text'] }}</p>
                    @endif
                    @if(!empty($m['caption']))
                        <p class="mb-1 text-break">{{ $m['caption'] }}</p>
                    @endif
                    @if(($m['type'] ?? '') === 'image' && !empty($m['media_id']))
                        <div class="mt-2">
                            <a target="_blank" rel="noopener" href="{{ route('ai.orders.replica.media', $m['media_id']) }}">
                                <img class="wa-replica-thumb" src="{{ route('ai.orders.replica.media', $m['media_id']) }}" alt="Inbound WhatsApp order image">
                            </a>
                        </div>
                    @endif
                    @if(($m['type'] ?? '') === 'document' && !empty($m['media_id']))
                        <div class="mt-2 d-flex flex-wrap align-items-center order-actions">
                            <a class="btn btn-outline-primary btn-sm" target="_blank" rel="noopener"
                               href="{{ route('ai.orders.replica.media', $m['media_id']) }}">
                                <i class="dripicons-document mr-1" aria-hidden="true"></i>Open {{ $m['filename'] ?? 'invoice.pdf' }}
                            </a>
                            @if(!empty($m['wamid']))
                                <form method="post" action="{{ route('ai.orders.replica.status') }}">
                                    @csrf
                                    <input type="hidden" name="wamid" value="{{ $m['wamid'] }}">
                                    <input type="hidden" name="status" value="delivered">
                                    <button class="btn btn-light btn-sm" type="submit">Mark delivered</button>
                                </form>
                                <form method="post" action="{{ route('ai.orders.replica.status') }}">
                                    @csrf
                                    <input type="hidden" name="wamid" value="{{ $m['wamid'] }}">
                                    <input type="hidden" name="status" value="read">
                                    <button class="btn btn-light btn-sm" type="submit">Mark read</button>
                                </form>
                            @endif
                        </div>
                    @endif
                </div>
            @endforeach
        </section>
    @empty
        <div class="desk-card-wrapper p-4 text-center text-muted">
            No WhatsApp replica messages yet. Send a text or image order above to test the complete workflow.
        </div>
    @endforelse
</div>
@endsection
