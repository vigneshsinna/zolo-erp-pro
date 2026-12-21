@extends('backend.layout.main') @section('content')

@push('css')
<link rel="stylesheet" href="{{ versioned_asset('css/pages/user-index.css') }}">
@endpush

<x-success-message key="message1" />
<x-success-message key="message2" />
<x-error-message key="message3" />
<x-error-message key="not_permitted" />

@if(session()->has('message1'))
    <div class="alert alert-success alert-dismissible text-center"><button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button>{!! session()->get('message1') !!}</div>
@endif
@if(session()->has('message2'))
    <div class="alert alert-success alert-dismissible text-center"><button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button>{{ session()->get('message2') }}</div>
@endif
@if(session()->has('message3'))
    <div class="alert alert-danger alert-dismissible text-center"><button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button>{{ session()->get('message3') }}</div>
@endif
@if(session()->has('not_permitted'))
    <div class="alert alert-danger alert-dismissible text-center"><button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button>{{ session()->get('not_permitted') }}</div>
@endif

<x-people-command-bar active="users">
    @if(in_array("users-add", $all_permission))
        <a href="{{route('user.create')}}" class="btn btn-primary"><i class="dripicons-plus"></i> {{__('db.Add User')}}</a>
    @endif
</x-people-command-bar>

<section class="section-workspace-view">
    <div class="table-responsive">
        <table id="user-table" class="table">
            <thead>
                <tr>
                    <th class="not-exported"></th>
                    <th>{{__('db.UserName')}}</th>
                    <th>{{__('db.Email')}}</th>
                    <th>{{__('db.Company Name')}}</th>
                    <th>{{__('db.Phone Number')}}</th>
                    <th>{{__('db.Role')}}</th>
                    <th>{{__('db.status')}}</th>
                    <th class="not-exported">{{__('db.action')}}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($lims_user_list as $key=>$user)
                <tr data-id="{{$user->id}}">
                    <td>{{$key}}</td>
                    <td>{{ $user->name }}</td>
                    <td>{{ $user->email}}</td>
                    <td>{{ $user->company_name}}</td>
                    <td>{{ $user->phone}}</td>
                    @php
                        $role = isset($rolesById) ? $rolesById->get($user->role_id) : DB::table('roles')->find($user->role_id);
                        $userBranchGrants = isset($userBranchesMap) ? $userBranchesMap->get($user->id, collect()) : collect();
                    @endphp
                    <td>
                        <span>{{ $role->name ?? ('Role #'.$user->role_id) }}</span>
                        @if(!empty($companyOwnerUserId) && (int) $user->id === (int) $companyOwnerUserId)
                            <span class="badge badge-primary ml-1">Subscriber Owner</span>
                        @endif
                        @if($userBranchGrants->isNotEmpty() && isset($companyBranchesById) && $companyBranchesById->isNotEmpty())
                            <div class="mt-1">
                                @foreach($userBranchGrants as $grant)
                                    @php
                                        $brObj = $companyBranchesById->get($grant->branch_id);
                                        $ovRoleId = property_exists($grant, 'role_id_override') ? $grant->role_id_override : null;
                                        $ovRoleObj = ($ovRoleId !== null && isset($rolesById)) ? $rolesById->get($ovRoleId) : null;
                                        $ovLabel = $ovRoleObj ? ((int) $ovRoleId === 1 ? 'Branch Admin' : $ovRoleObj->name) : null;
                                    @endphp
                                    @if($brObj)
                                        <span class="badge {{ in_array((int) $ovRoleId, [1, 2], true) ? 'badge-info' : 'badge-light' }} mr-1">{{ $brObj->code }}@if($ovLabel) · {{ $ovLabel }}@endif</span>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </td>
                    <td class="text-center">
                        <div class="custom-control custom-switch">
                            <input type="checkbox"
                                class="custom-control-input user-status-toggle"
                                id="switch_{{ $user->id }}"
                                data-id="{{ $user->id }}"
                                {{ $user->is_active ? 'checked' : '' }}>
                            <label class="custom-control-label" for="switch_{{ $user->id }}"></label>
                        </div>
                    </td>
                    <td>
                        <div class="btn-group">
                            <button type="button" class="btn btn-default btn-sm dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">{{__('db.action')}}
                                <span class="caret"></span>
                                <span class="sr-only">Toggle Dropdown</span>
                            </button>
                            <ul class="dropdown-menu edit-options dropdown-menu-right dropdown-default" user="menu">
                                @if(in_array("users-edit", $all_permission))
                                <li>
                                	<a href="{{ route('user.edit', $user->id) }}" class="btn btn-link"><i class="dripicons-document-edit"></i> {{__('db.edit')}}</a>
                                </li>
                                @endif
                                <li class="divider"></li>
                                @if(in_array("users-delete", $all_permission))
                                {{ Form::open(['route' => ['user.destroy', $user->id], 'method' => 'DELETE'] ) }}
                                <li>
                                    <button type="submit" class="btn btn-link" onclick="return confirmDelete()"><i class="dripicons-trash"></i> {{__('db.delete')}}</button>
                                </li>
                                {{ Form::close() }}
                                @endif
                            </ul>
                        </div>
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>


@endsection

@push('scripts')
<script type="text/javascript">

    $("ul#people").siblings('a').attr('aria-expanded','true');
    $("ul#people").addClass("show");
    $("ul#people #user-list-menu").addClass("active");

    @if(config('database.connections.zoloerp_landlord'))
        if(localStorage.getItem("message")) {
            alert(localStorage.getItem("message"));
            localStorage.removeItem("message");
        }
        numberOfUserAccount = <?php echo json_encode($numberOfUserAccount)?>;
        $.ajax({
            type: 'GET',
            async: false,
            url: '{{route("package.fetchData", $general_setting->package_id)}}',
            success: function(data) {
                if(data['number_of_user_account'] > 0 && data['number_of_user_account'] <= numberOfUserAccount) {
                    $("a.add-user-btn").addClass('d-none');
                }
            }
        });
    @endif

    var user_id = [];
    var user_verified = <?php echo json_encode(config('app.user_verified')) ?>;
    var all_permission = <?php echo json_encode($all_permission) ?>;

    $.ajaxSetup({
        headers: {
            'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
        }
    });

	function confirmDelete() {
	    if (confirm("Are you sure want to delete?")) {
	        return true;
	    }
	    return false;
	}

    $('#user-table').DataTable( {
        "order": [],
        'language': {
            'lengthMenu': '_MENU_ {{__("db.records per page")}}',
             "info":      '<small>{{__("db.Showing")}} _START_ - _END_ (_TOTAL_)</small>',
            "search":  '{{__("db.Search")}}',
            'paginate': {
                    'previous': '<i class="dripicons-chevron-left"></i>',
                    'next': '<i class="dripicons-chevron-right"></i>'
            }
        },
        'columnDefs': [
            {
                "orderable": false,
                'targets': [0, 7]
            },
            {
                'render': function(data, type, row, meta){
                    if(type === 'display'){
                        data = '<div class="checkbox"><input type="checkbox" class="dt-checkboxes"><label></label></div>';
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
        'select': { style: 'multi',  selector: 'td:first-child'},
        'lengthMenu': [[10, 25, 50, -1], [10, 25, 50, "All"]],
        dom: '<"row"lfB>rtip',
        buttons: [
            {
                extend: 'pdf',
                text: '<i title="export to pdf" class="fa fa-file-pdf-o"></i>',
                exportOptions: {
                    columns: ':visible:Not(.not-exported)',
                    rows: ':visible'
                },
            },
            {
                extend: 'excel',
                text: '<i title="export to excel" class="dripicons-document-new"></i>',
                exportOptions: {
                    columns: ':visible:Not(.not-exported)',
                    rows: ':visible'
                },
            },
            {
                extend: 'csv',
                text: '<i title="export to csv" class="fa fa-file-text-o"></i>',
                exportOptions: {
                    columns: ':visible:Not(.not-exported)',
                    rows: ':visible'
                },
            },
            {
                extend: 'print',
                text: '<i title="print" class="fa fa-print"></i>',
                exportOptions: {
                    columns: ':visible:Not(.not-exported)',
                    rows: ':visible'
                },
            },
            {
                text: '<i title="delete" class="dripicons-cross"></i>',
                className: 'buttons-delete',
                action: function ( e, dt, node, config ) {

                    if (user_verified !== '1') {
                        alert('This feature is disable for demo!');
                        return;
                    }

                    let selectedRows = [];

                    $('#user-table tbody input.dt-checkboxes:checked').each(function () {
                        let row = $(this).closest('tr');
                        user_id.push(row.data('id'));
                        selectedRows.push(row);
                    });

                    if (!user_id.length) {
                        alert('No user is selected!');
                        return;
                    }

                    if (!confirm("Are you sure want to delete?")) return;

                    $.ajax({
                        type: 'POST',
                        url: 'user/deletebyselection',
                        data: {
                            userIdArray: user_id
                        },
                        success: function (data) {
                            // ✅ Remove only checked rows
                            selectedRows.forEach(function(row){
                                dt.row(row).remove();
                            });

                            dt.draw(false);
                            alert(data);
                        }
                    });


                }
            },
            {
                extend: 'colvis',
                text: '<i title="column visibility" class="fa fa-eye"></i>',
                columns: ':gt(0)'
            },
        ],
    });

    if(all_permission.indexOf("users-delete") == -1)
        $('.buttons-delete').addClass('d-none');
</script>

<script>
    $(document).on('change', '.user-status-toggle', function() {
        let userId = $(this).data('id');
        let isActive = $(this).is(':checked') ? 1 : 0;

        $.ajax({
            url: "{{ route('user.toggleStatus') }}", // create this route in your controller
            type: "POST",
            data: {
                _token: "{{ csrf_token() }}",
                id: userId,
                is_active: isActive
            },
            success: function(response) {
                var success = '<div class="alert alert-success alert-dismissible text-center"><button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button>' + response.message + '</div>';

                $('#content').prepend(success);
            },
            error: function(xhr) {
                var error = '<div class="alert alert-success alert-dismissible text-center"><button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button>Someting went wrong</div>';

                $('#content').prepend(error);
            }
        });
    });
</script>

@endpush
