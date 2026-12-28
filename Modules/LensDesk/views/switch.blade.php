<script data-mode="{{ isset($simple) ? 'default' : 'simple' }}"
        data-preferred="{{ ($simple ?? false) ? 'simple' : 'default' }}"
        data-save="{{ route('lensdesk.preference') }}"
        data-default="{{ route('commercial.optical.order_sheet.index', ['desk' => 'default']) }}"
        data-simple="{{ route('lensdesk.create') }}">
{!! file_get_contents(base_path('Modules/LensDesk/js/switch.js')) !!}
</script>
@include('lensdesk::recovery')
