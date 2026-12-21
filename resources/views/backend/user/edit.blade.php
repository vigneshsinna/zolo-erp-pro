@extends('backend.layout.main') @section('content')
<x-people-command-bar active="users" />

<x-error-message key="not_permitted" />

<section class="forms">
    <div class="container-fluid">
        <div class="row">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header d-flex align-items-center">
                        <h4>{{__('db.Update User')}}</h4>
                    </div>
                    <div class="card-body">
                        <p class="italic"><small>{{__('db.The field labels marked with * are required input fields')}}.</small></p>
                        {!! Form::open(['route' => ['user.update', $lims_user_data->id], 'method' => 'put', 'files' => true]) !!}
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>{{__('db.UserName')}} *</label>
                                        <input type="text" name="name" required class="form-control" value="{{$lims_user_data->name}}">
                                        @if($errors->has('name'))
                                       <span>
                                           <strong>{{ $errors->first('name') }}</strong>
                                        </span>
                                        @endif
                                    </div>
                                    <div class="form-group">
                                        <label>{{__('db.Change Password')}}</label>
                                        <div class="input-group">
                                            <input type="password" name="password" class="form-control">
                                            <div class="input-group-append">
                                                <button id="genbutton" type="button" class="btn btn-default">{{__('db.Generate')}}</button>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-group mt-3">
                                        <label>{{__('db.Email')}} *</strong></label>
                                        <input type="email" name="email" placeholder="example@example.com" required class="form-control" value="{{$lims_user_data->email}}">
                                        @if($errors->has('email'))
                                       <span>
                                           <strong>{{ $errors->first('email') }}</strong>
                                        </span>
                                        @endif
                                    </div>
                                    <div class="form-group mt-3">
                                        <label>{{__('db.Phone Number')}} *</strong></label>
                                        <input type="text" name="phone" required class="form-control" value="{{$lims_user_data->phone}}">
                                    </div>
                                    <div class="form-group d-inline-block">
                                        @if($lims_user_data->is_active)
                                        <input class="mt-2" type="checkbox" name="is_active" value="1" checked>
                                        @else
                                        <input class="mt-2" type="checkbox" name="is_active" value="1">
                                        @endif
                                        <label class="mt-2"><strong>{{__('db.Active')}}</strong></label>
                                    </div>
                                    @if(in_array('restaurant',explode(',',$general_setting->modules)))
                                    <div class="form-group d-inline-block ml-2">
                                        @if($lims_user_data->is_active)
                                        <input class="mt-2" type="checkbox" name="service_staff" value="1" checked>
                                        @else
                                        <input class="mt-2" type="checkbox" name="service_staff" value="1">
                                        @endif
                                        <label class="mt-2"><strong>{{__('db.Waiter')}}</strong></label>
                                    </div>
                                    @endif
                                    <div class="form-group">
                                        <input type="submit" value="{{__('db.submit')}}" class="btn btn-primary">
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>{{__('db.Company Name')}}</strong></label>
                                        <input type="text" name="company_name" class="form-control" value="{{$lims_user_data->company_name}}">
                                    </div>
                                    <div class="form-group">
                                        <label>{{__('db.Role')}} *</strong></label>
                                        <input type="hidden" name="role_id_hidden" value="{{$lims_user_data->role_id}}">
                                        <select name="role_id" required class="selectpicker form-control" data-live-search="true" data-live-search-style="begins" title="Select Role...">
                                          @foreach($lims_role_list as $role)
                                              <option value="{{$role->id}}">{{$role->name}}</option>
                                          @endforeach
                                        </select>
                                    </div>
                                    <div class="form-group" id="biller-id">
                                        <label>{{__('db.Biller')}} *</strong></label>
                                        <input type="hidden" name="biller_id_hidden" value="{{$lims_user_data->biller_id}}">
                                        <select name="biller_id" class="selectpicker form-control" data-live-search="true" data-live-search-style="begins" title="Select Biller...">
                                          @foreach($lims_biller_list as $biller)
                                              <option value="{{$biller->id}}">{{$biller->name}}</option>
                                          @endforeach
                                        </select>
                                    </div>
                                    <div class="form-group" id="warehouseId">
                                        <label>{{__('db.Warehouse')}} *</strong></label>
                                        <input type="hidden" name="warehouse_id_hidden" value="{{$lims_user_data->warehouse_id}}">
                                        <select name="warehouse_id" class="selectpicker form-control" data-live-search="true" data-live-search-style="begins" title="Select Warehouse...">
                                          @foreach($lims_warehouse_list as $warehouse)
                                              <option value="{{$warehouse->id}}">{{$warehouse->name}}</option>
                                          @endforeach
                                        </select>
                                    </div>
                                    @if(!empty($can_manage_branches) && !empty($company_branches) && count($company_branches))
                                    <div class="form-group" id="branch-access">
                                        <label>Branch Access &amp; Branch Admin Role *</label>
                                        <input type="hidden" name="branch_access" value="1">
                                        <div class="table-responsive">
                                            <table class="table table-sm table-bordered mb-1">
                                                <thead>
                                                    <tr>
                                                        <th>Branch</th>
                                                        <th>Role in Branch</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                @foreach($company_branches as $branch)
                                                    @php
                                                        $checked = in_array($branch->id, $user_branch_ids);
                                                        $overrideRole = $user_branch_roles[$branch->id] ?? null;
                                                    @endphp
                                                    <tr>
                                                        <td>
                                                            <div class="custom-control custom-checkbox">
                                                                <input type="checkbox" class="custom-control-input branch-access-cb" id="branch-{{ $branch->id }}" name="branch_ids[]" value="{{ $branch->id }}" data-branch-role-target="branch-role-{{ $branch->id }}" @checked($checked)>
                                                                <label class="custom-control-label" for="branch-{{ $branch->id }}">{{ $branch->name }} <small class="text-muted">({{ $branch->code }})</small></label>
                                                            </div>
                                                        </td>
                                                        <td>
                                                            <select name="branch_roles[{{ $branch->id }}]" id="branch-role-{{ $branch->id }}" class="form-control form-control-sm" @disabled(!$checked)>
                                                                <option value="" @selected($overrideRole === null)>Inherit User Role</option>
                                                                @foreach($lims_role_list as $r)
                                                                    <option value="{{ $r->id }}" @selected($overrideRole !== null && (int) $overrideRole === (int) $r->id)>{{ (int) $r->id === 1 ? 'Branch Admin (Admin)' : $r->name }}</option>
                                                                @endforeach
                                                            </select>
                                                        </td>
                                                    </tr>
                                                @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                        <small class="text-muted">The user can open, post and report only in ticked branches. Choose <strong>Branch Admin (Admin)</strong> to make them admin of that specific branch.</small>
                                    </div>
                                    @endif
                                </div>
                            </div>
                        {!! Form::close() !!}
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

@endsection

@push('scripts')
<script type="text/javascript">
    $("ul#people").siblings('a').attr('aria-expanded','true');
    $("ul#people").addClass("show");
    $('#biller-id').hide();
    $('#warehouseId').hide();



    $('select[name=role_id]').val($("input[name='role_id_hidden']").val());
    if($('select[name=role_id]').val() > 2){
        $('#warehouseId').show();
        $('select[name=warehouse_id]').val($("input[name='warehouse_id_hidden']").val());
        $('#biller-id').show();
        $('select[name=biller_id]').val($("input[name='biller_id_hidden']").val());
    }
    $('.selectpicker').selectpicker('refresh');

    $('select[name="role_id"]').on('change', function() {
        if($(this).val() > 2){
            $('select[name="warehouse_id"]').prop('required',true);
            $('select[name="biller_id"]').prop('required',true);
            $('#biller-id').show();
            $('#warehouseId').show();
        }
        else{
            $('select[name="warehouse_id"]').prop('required',false);
            $('select[name="biller_id"]').prop('required',false);
            $('#biller-id').hide();
            $('#warehouseId').hide();
        }
    });

    $('#genbutton').on("click", function(){
      $.get('../genpass', function(data){
        $("input[name='password']").val(data);
      });
    });

    $('.branch-access-cb').on('change', function () {
        var target = $('#' + $(this).data('branch-role-target'));
        if (target.length) {
            target.prop('disabled', !this.checked);
        }
    });

</script>
@endpush
