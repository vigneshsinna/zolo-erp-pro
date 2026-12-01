@extends('backend.layout.main')
@section('content')

<x-success-message key="message" />
<x-error-message key="not_permitted" />

<section class="forms">
    <div class="container-fluid">
        <div class="card">
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between py-2">
                <div>
                    <h4 class="mb-0 font-weight-bold"><i class="dripicons-box text-primary mr-1"></i> {{ __('db.Packing Slip') }}</h4>
                    <small class="text-muted">Dispatch packing slips, bulk thermal/A5/A4 shipping labels &amp; challan creation</small>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <a href="{{ route('sales.index') }}" class="btn btn-secondary btn-sm">
                        <i class="dripicons-cart"></i> View Orders
                    </a>
                    <button id="bulk-print-slips-btn" type="button" class="btn btn-primary btn-sm">
                        <i class="dripicons-print"></i> Bulk Print Labels
                    </button>
                    <button id="combined-print-slips-btn" type="button" class="btn btn-secondary btn-sm">
                        <i class="dripicons-stack"></i> Combined Label
                    </button>
                    <form action="{{ route('challan.create') }}" method="POST" id="challan-form" class="m-0">
                        @csrf
                        <input type="hidden" name="packing_slip_id">
                        <button id="create-challan-btn" type="submit" class="btn btn-secondary btn-sm">
                            <i class="dripicons-plus"></i> Create Challan
                        </button>
                    </form>
                </div>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table id="packing-slip-table" class="table table-striped">
                        <thead>
                            <tr>
                                <th class="not-exported"></th>
                                <th>{{ __('db.reference') }}</th>
                                <th>{{ __('db.Sale Reference') }}</th>
                                <th>{{ __('db.Delivery Reference') }}</th>
                                <th>{{ __('db.product_list') }}</th>
                                <th>{{ __('db.Amount') }}</th>
                                <th>{{ __('db.status') }}</th>
                                <th class="not-exported">{{ __('db.Option') }}</th>
                            </tr>
                        </thead>
                    </table>
                </div>
            </div>
        </div>
    </div>
</section>

@endsection

@push('scripts')
<script type="text/javascript">
    $("ul#sale").siblings('a').attr('aria-expanded', 'true');
    $("ul#sale").addClass("show");
    $("ul#sale #dispatch-menu").addClass("active");

    var packing_slip_id = [];
    var slipSelectionOrder = [];

    function confirmDelete() {
        return confirm("Are you sure want to delete?");
    }

    function collectSelectedIds(attrName) {
        var checkedMap = {};
        $('#packing-slip-table tbody input.dt-checkboxes:checked, #packing-slip-table tbody input[type="checkbox"]:checked').each(function () {
            var $tr = $(this).closest('tr');
            var slipId = parseInt($(this).val() || $tr.attr('data-id') || $tr.data('id'), 10);
            var targetId = attrName === 'sale_id'
                ? parseInt($tr.attr('data-sale-id') || $tr.data('sale-id'), 10)
                : slipId;
            if (slipId > 0 && targetId > 0) {
                checkedMap[slipId] = targetId;
            }
        });

        var ordered = [];
        $.each(slipSelectionOrder, function (_, sid) {
            var val = checkedMap[sid];
            if (val && ordered.indexOf(val) === -1) {
                ordered.push(val);
            }
        });
        $.each(checkedMap, function (_, val) {
            if (val && ordered.indexOf(val) === -1) {
                ordered.push(val);
            }
        });
        return ordered;
    }

    $(document).on('change', '#packing-slip-table tbody input.dt-checkboxes, #packing-slip-table tbody input:checkbox', function () {
        var $tr = $(this).closest('tr');
        var id = parseInt($(this).val() || $tr.attr('data-id') || $tr.data('id'), 10);
        if (id > 0) {
            if ($(this).is(':checked')) {
                if (slipSelectionOrder.indexOf(id) === -1) {
                    slipSelectionOrder.push(id);
                }
            } else {
                var idx = slipSelectionOrder.indexOf(id);
                if (idx !== -1) {
                    slipSelectionOrder.splice(idx, 1);
                }
            }
        }
        var checkedCount = $('#packing-slip-table tbody input[type="checkbox"]:checked').length;
        $('#create-challan-btn').prop('disabled', checkedCount === 0);
    });

    $(document).on('click', '#bulk-print-slips-btn', function () {
        var ids = collectSelectedIds('id');
        if (!ids.length) {
            alert('Please select at least one packing slip using the checkboxes.');
            return;
        }
        window.open("{{ route('packingSlip.bulk') }}?slip_ids=" + encodeURIComponent(ids.join(',')), '_blank');
    });

    $(document).on('click', '#combined-print-slips-btn', function () {
        var saleIds = collectSelectedIds('sale_id');
        if (!saleIds.length) {
            alert('Please select at least one packing slip using the checkboxes.');
            return;
        }
        window.open("{{ route('packingSlip.combined') }}?sale_ids=" + encodeURIComponent(saleIds.join(',')), '_blank');
    });

    $(document).ready(function () {
        $('#create-challan-btn').prop('disabled', true);
    });

    $.ajaxSetup({
        headers: {
            'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
        }
    });

    $(document).on('submit', '#challan-form', function () {
        packing_slip_id = collectSelectedIds('id');
        $("input[name=packing_slip_id]").val(packing_slip_id.toString());
    });

    $('#packing-slip-table').DataTable({
        "processing": true,
        "serverSide": true,
        "ajax": {
            url: "packing-slips/packing-slip-data",
            dataType: "json",
            type: "post"
        },
        "createdRow": function (row, data) {
            $(row).attr('data-id', data['id']);
            $(row).attr('data-sale-id', data['sale_id'] || '');
            $(row).attr('data-customer-id', data['customer_id'] || '');
            $(row).attr('data-customer-name', data['customer_name'] || '');
            $(row).find('input.dt-checkboxes').val(data['id']).attr('data-id', data['id']);
        },
        "columns": [
            {"data": "id"},
            {"data": "reference"},
            {"data": "sale_reference"},
            {"data": "delivery_reference"},
            {"data": "item_list"},
            {"data": "amount"},
            {"data": "status"},
            {"data": "options"}
        ],
        order: [['1', 'desc']],
        'columnDefs': [
            { "orderable": false, 'targets': [2, 3, 4, 5, 6, 7] },
            {
                'render': function (data, type, row) {
                    if (type === 'display') {
                        var sid = (row && row.id) ? row.id : data;
                        return '<div class="checkbox"><input type="checkbox" class="dt-checkboxes" value="' + sid + '" data-id="' + sid + '"><label></label></div>';
                    }
                    return data;
                },
                'checkboxes': {
                    'selectRow': true,
                    'selectAllRender': '<div class="checkbox"><input type="checkbox" class="dt-checkboxes"><label></label></div>'
                },
                'targets': [0]
            }
        ],
        'select': { style: 'multi', selector: 'td:first-child' },
        'lengthMenu': [[50, 100, 150], [50, 100, 150]],
        dom: '<"row"lfB>rtip',
        buttons: [
            { extend: 'pdf', text: 'PDF', exportOptions: { columns: ':visible:not(.not-exported)', rows: ':visible' } },
            { extend: 'csv', text: 'CSV', exportOptions: { columns: ':visible:not(.not-exported)', rows: ':visible' } },
            { extend: 'print', text: 'Print', exportOptions: { columns: ':visible:not(.not-exported)', rows: ':visible' } },
            { extend: 'colvis', text: 'Column visibility', columns: ':gt(0)' }
        ]
    });
</script>
@endpush
