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
        data-today="{{ today()->toDateString() }}">
{!! file_get_contents(base_path('Modules/LensDesk/js/recovery.js')) !!}
</script>
