@extends('backend.layout.main')
@section('content')
<div class="container-fluid py-3">
    <div class="comm-bar mb-3"><h1 class="h4">LensDesk settings</h1></div>
    @if(session('lens_result'))<p role="status" class="alert alert-success">{{ session('lens_result') }}</p>@endif
    <div class="desk-card-wrapper p-3">
        <p>Simple order entry for optical branches in this company
            <span class="badge {{ $enabled ? 'badge-success' : 'badge-secondary' }}">{{ $enabled ? 'Enabled' : 'Disabled' }}</span>
        </p>
        <p>Default stays available. Each operator can choose a view on the Fast Order Sheet. Disabling LensDesk keeps saved orders and preferences and turns off add-on receiving.</p>
        <form method="post" action="{{ route('lensdesk.settings.update') }}">
            @csrf
            <input type="hidden" name="scope" value="{{ $scope }}">
            <input type="hidden" name="enabled" value="{{ $enabled ? 0 : 1 }}">
            <button class="btn {{ $enabled ? 'btn-outline-danger' : 'btn-primary' }}">{{ $enabled ? 'Disable LensDesk' : 'Enable LensDesk' }}</button>
            @if($enabled)<a class="btn btn-primary" href="{{ route('lensdesk.create') }}">Open Simple</a>@endif
            <a class="btn btn-link" href="{{ route('commercial.optical.order_sheet.index',['desk'=>'default']) }}">Open Default</a>
        </form>
    </div>
</div>
@endsection
