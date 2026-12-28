@extends('backend.layout.main')
@section('content')
<div class="container-fluid py-3">
    <div class="comm-bar"><h1 class="h4">Review {{ $kind }} import · {{ count($plan) }} rows</h1></div>
    @isset($data['bill'])
        <p>Supplier #{{ $data['supplier'] }} · Bill {{ $data['bill'] }} · Warehouse #{{ $data['warehouse'] }} · Received {{ $data['date'] }} · {{ array_sum(array_column($plan,'quantity')) }} pieces</p>
        <p class="alert alert-warning">Confirming posts inventory receipts against the bill. Verify the physical lenses and supplier costs first.</p>
    @endisset
    <div class="desk-card-wrapper p-3">
        <div class="table-responsive"><table class="table table-sm">
            <thead><tr><th>Row</th>@foreach(\Modules\LensDesk\Workbook::HEADERS[$kind] as $h)<th>{{ $h }}</th>@endforeach<th>Matched record</th>
                @isset($data['bill'])<th>Bill line</th><th>Unit cost</th>@endisset
            </tr></thead>
            <tbody>@foreach($data['rows'] as $index=>$row)
                @php($match = $plan[$loop->index])
                <tr><td>{{ $index }}</td>@foreach($row as $v)<td>{{ $v }}</td>@endforeach<td>{{ $match['label'] }}</td>
                    @isset($data['bill'])<td>{{ $match['purchase_line_id'] }}</td><td>{{ $match['unit_cost'] }}</td>@endisset
                </tr>
            @endforeach</tbody>
        </table></div>
        <form method="post" action="{{ route('lensdesk.confirm',$id) }}">
            @csrf
            <a class="btn btn-outline-secondary" href="{{ route('lensdesk.stock') }}">Cancel</a>
            <button class="btn btn-primary">{{ isset($data['bill']) ? 'Confirm receipt' : 'Confirm import' }}</button>
        </form>
    </div>
</div>
@endsection
