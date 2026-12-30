<style>{!! file_get_contents(base_path('Modules/LensDesk/workspace.css')) !!}
{!! file_get_contents(base_path('Modules/LensDesk/bill-cards.css')) !!}
{!! file_get_contents(base_path('Modules/LensDesk/bill-sheet.css')) !!}</style>
<dialog id="ld-recovery" aria-labelledby="ld-recovery-title" class="p-0 border-0 rounded shadow">
    <div class="modal-content">
        <div class="modal-header">
            <h2 class="h5 modal-title" id="ld-recovery-title">Review order</h2>
            <button type="button" class="close" aria-label="Close" data-dismiss-desk>&times;</button>
        </div>
        <div class="modal-body">
            <p id="ld-recovery-message"></p>
            <div id="ld-recovery-body"></div>
            <p class="text-danger mb-0" role="alert" id="ld-recovery-error"></p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-dismiss-desk>Back to form</button>
            <div id="ld-recovery-actions"></div>
        </div>
    </div>
</dialog>
<script data-stock="{{ route('lensdesk.stock') }}" data-preview="{{ route('lensdesk.preview') }}"
        data-recent="{{ route('lensdesk.recent') }}" data-sales="{{ route('sales.index') }}"
        data-history="{{ route('lensdesk.history',['id'=>0]) }}" data-category="{{ route('lensdesk.gst.category') }}"
        data-options="{{ route('lensdesk.gst.options') }}" data-save="{{ route('lensdesk.gst.save') }}"
        data-settings="{{ route('settings.gst') }}" data-dues="{{ route('dues.settle') }}" data-batch="{{ route('dues.batchSettle') }}"
        data-mappings="{{ route('accounting.semantic-mappings') }}"
        data-delivery="{{ route('lensdesk.gst.delivery') }}"
        data-sheet-scope="{{ $sheetScope ?? '' }}" data-bill-scope="{{ $billScope ?? '' }}" data-today="{{ today()->toDateString() }}">
{!! file_get_contents(base_path('Modules/LensDesk/js/recovery.js')) !!}
{!! file_get_contents(base_path('Modules/LensDesk/js/workspace.js')) !!}
{!! file_get_contents(base_path('Modules/LensDesk/js/billing.js')) !!}
{!! file_get_contents(base_path('Modules/LensDesk/js/bill-cards.js')) !!}
{!! file_get_contents(base_path('Modules/LensDesk/js/bill-sheet.js')) !!}
</script>
