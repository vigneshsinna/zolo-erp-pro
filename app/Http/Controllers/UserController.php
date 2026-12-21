<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Roles;
use App\Models\Biller;
use App\Models\Warehouse;
use App\Models\CustomerGroup;
use App\Models\Customer;
use DB;
use Auth;
use Hash;
use Keygen;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use App\Mail\UserDetails;
use Mail;
use App\Models\MailSetting;

class UserController extends Controller
{
    use \App\Traits\MailInfo;

    public function index()
    {
        $role = Role::find($this->effectiveRoleId());
        if($role && $role->hasPermissionTo('users-index')){
            $permissions = Role::findByName($role->name)->permissions;
            foreach ($permissions as $permission)
                $all_permission[] = $permission->name;
            // Only the active company's users; other companies' staff stay private.
            $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
            $companyUsersQuery = User::where('is_deleted', false)
                ->when($context && \Illuminate\Support\Facades\Schema::hasTable('company_user'), fn ($q) => $q->whereIn('id', \Illuminate\Support\Facades\DB::table('company_user')->where('company_id', $context->companyId)->select('user_id')))
                ->when(!\App\Services\Platform\MenuSwitches::isDeveloper() && \Illuminate\Support\Facades\Schema::hasColumn('users', 'is_developer'), fn ($q) => $q->where('is_developer', false));
            $lims_user_list = (clone $companyUsersQuery)->get();
            $numberOfUserAccount = (clone $companyUsersQuery)->where('is_active', true)->count();

            $rolesById = DB::table('roles')->get()->keyBy('id');
            $companyBranchesById = collect();
            $userBranchesMap = collect();
            $companyOwnerUserId = null;

            if ($context instanceof \App\Services\Platform\CompanyContext) {
                if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'owner_user_id')) {
                    $ownerVal = DB::table('companies')->where('id', $context->companyId)->value('owner_user_id');
                    $companyOwnerUserId = $ownerVal !== null ? (int) $ownerVal : null;
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('company_branches')) {
                    $companyBranchesById = DB::table('company_branches')
                        ->where('company_id', $context->companyId)
                        ->get(['id', 'code', 'name'])
                        ->keyBy('id');
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('company_user_branches')) {
                    $cubCols = ['user_id', 'branch_id'];
                    if (\Illuminate\Support\Facades\Schema::hasColumn('company_user_branches', 'role_id_override')) {
                        $cubCols[] = 'role_id_override';
                    }
                    $userBranchesMap = DB::table('company_user_branches')
                        ->where('company_id', $context->companyId)
                        ->when(\Illuminate\Support\Facades\Schema::hasColumn('company_user_branches', 'is_active'), fn ($q) => $q->where('is_active', true))
                        ->get($cubCols)
                        ->groupBy('user_id');
                }
            }

            return view('backend.user.index', compact('lims_user_list', 'all_permission', 'numberOfUserAccount', 'rolesById', 'companyBranchesById', 'userBranchesMap', 'companyOwnerUserId'));
        }
        else
            return redirect()->back()->with('not_permitted', __('db.Sorry! You are not allowed to access this module'));
    }

    public function create()
    {
        $role = Role::find($this->effectiveRoleId());
        if($role && $role->hasPermissionTo('users-add')){
            $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
            $lims_role_list = Roles::where('is_active', true)->get();
            $lims_biller_list = Biller::where('is_active', true)->get();
            $lims_warehouse_list = Warehouse::where('is_active', true)
                ->when($context, fn ($q) => $q->where('company_id', $context->companyId)->whereIn('branch_id', app(\App\Services\Platform\BranchAccess::class)->authorizedBranchIds($context)))
                ->get();
            $lims_customer_group_list = CustomerGroup::where('is_active', true)->get();
            $numberOfUserAccount = User::where('is_deleted', false)->where('is_active', true)
                ->when($context && \Illuminate\Support\Facades\Schema::hasTable('company_user'), fn ($q) => $q->whereIn('id', \Illuminate\Support\Facades\DB::table('company_user')->where('company_id', $context->companyId)->select('user_id')))
                ->when(\Illuminate\Support\Facades\Schema::hasColumn('users', 'is_developer'), fn ($q) => $q->where('is_developer', false))
                ->count();
            $can_manage_branches = $context instanceof \App\Services\Platform\CompanyContext && $this->canManageBranchRoles($context);
            $company_branches = ($can_manage_branches && \Illuminate\Support\Facades\Schema::hasTable('company_branches'))
                ? DB::table('company_branches')
                    ->where('company_id', $context->companyId)
                    ->where('is_active', true)
                    ->whereIn('id', $this->manageableBranchIds($context) ?: [0])
                    ->orderBy('id')
                    ->get(['id', 'code', 'name'])
                : collect();
            $active_branch_id = $context instanceof \App\Services\Platform\CompanyContext ? $context->branchId : null;
            return view('backend.user.create', compact('lims_role_list', 'lims_biller_list', 'lims_warehouse_list', 'lims_customer_group_list', 'numberOfUserAccount', 'company_branches', 'can_manage_branches', 'active_branch_id'));
        }
        else
            return redirect()->back()->with('not_permitted', __('db.Sorry! You are not allowed to access this module'));
    }

    public function generatePassword()
    {
        $id = Keygen::numeric(6)->generate();
        return $id;
    }

    public function store(Request $request)
    {
        $this->validate($request, [
            'name' => [
                'max:255',
                    Rule::unique('users')->where(function ($query) {
                    return $query->where('is_deleted', false);
                }),
            ],
            'email' => [
                'email',
                'max:255',
                    Rule::unique('users')->where(function ($query) {
                    return $query->where('is_deleted', false);
                }),
            ],
        ]);

        if($request->role_id == 5) {
            $this->validate($request, [
                'phone_number' => [
                    'max:255',
                        Rule::unique('customers')->where(function ($query) {
                        return $query->where('is_active', 1);
                    }),
                ],
            ]);
        }
        $data = $request->all();
        $message = 'User created successfully';
        $mail_setting = MailSetting::latest()->first();
        if($mail_setting) {
            $this->setMailInfo($mail_setting);
            try {
                Mail::to($data['email'])->send(new UserDetails($data));
            }
            catch(\Exception $e){
                $message = 'User created successfully. Please setup your <a href="setting/mail_setting">mail setting</a> to send mail.';
            }
        }
        if(!isset($data['is_active']))
            $data['is_active'] = false;
        $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
        if ($context instanceof \App\Services\Platform\CompanyContext && $data['is_active']) {
            app(\App\Services\Platform\LicenseService::class)->assertCanAddUser($context->companyId);
        }
        $data['is_deleted'] = false;
        $data['password'] = bcrypt($data['password']);
        $data['phone'] = $data['phone_number'];
        $user_data = User::create($data);
        if ($request->boolean('branch_access') && $context instanceof \App\Services\Platform\CompanyContext && $this->canManageBranchRoles($context)) {
            \Illuminate\Support\Facades\DB::table('company_user')->updateOrInsert(
                ['company_id' => $context->companyId, 'user_id' => $user_data->id],
                ['is_default' => true, 'updated_at' => now(), 'created_at' => now()]
            );
            $this->syncBranchAccess($user_data->id, (array) $request->input('branch_ids', []), (array) $request->input('branch_roles', []));
        } else {
            $this->grantCompanyAccess($user_data);
        }
        if($data['role_id'] == 5) {
            $data['user_id'] = $user_data->id;
            $data['name'] = $data['customer_name'];
            $data['phone_number'] = $data['phone'];
            $data['is_active'] = true;
            Customer::create($data);
        }
        return redirect('user')->with('message1', $message);
    }

    /** A user created inside a company context joins that company with the creator's branch grants. */
    private function grantCompanyAccess(User $user): void
    {
        $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
        if (!$context) {
            return;
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($user, $context) {
            \Illuminate\Support\Facades\DB::table('company_user')->updateOrInsert(
                ['company_id' => $context->companyId, 'user_id' => $user->id], ['is_default' => true, 'updated_at' => now(), 'created_at' => now()]);
            $branches = \Illuminate\Support\Facades\DB::table('company_user_branches')->where('company_id', $context->companyId)
                ->where('user_id', Auth::id())->pluck('branch_id');
            foreach ($branches as $branchId) {
                \Illuminate\Support\Facades\DB::table('company_user_branches')->updateOrInsert(
                    ['company_id' => $context->companyId, 'user_id' => $user->id, 'branch_id' => $branchId], ['updated_at' => now(), 'created_at' => now()]);
            }
        });
        \App\Services\Platform\CompanyDirectoryService::clearCache();
    }

    public function edit($id)
    {
        $role = Role::find($this->effectiveRoleId());
        if($role && $role->hasPermissionTo('users-edit')){
            $lims_user_data = $this->companyUser($id);
            $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
            $lims_role_list = Roles::where('is_active', true)->get();
            $lims_biller_list = Biller::where('is_active', true)->get();
            $lims_warehouse_list = Warehouse::where('is_active', true)
                ->when($context, fn ($q) => $q->where('company_id', $context->companyId)->whereIn('branch_id', app(\App\Services\Platform\BranchAccess::class)->authorizedBranchIds($context)))
                ->get();
            [$company_branches, $user_branch_ids, $user_branch_roles] = $this->branchAccess($lims_user_data->id);
            $can_manage_branches = $context instanceof \App\Services\Platform\CompanyContext && $this->canManageBranchRoles($context);
            return view('backend.user.edit', compact('lims_user_data', 'lims_role_list', 'lims_biller_list', 'lims_warehouse_list', 'company_branches', 'user_branch_ids', 'user_branch_roles', 'can_manage_branches'));
        }
        else
            return redirect()->back()->with('not_permitted', __('db.Sorry! You are not allowed to access this module'));
    }

    public function update(Request $request, $id)
    {
        if(!config('app.user_verified'))
            return redirect()->back()->with('not_permitted', __('db.This feature is disable for demo!'));

        $this->validate($request, [
            'name' => [
                'max:255',
                Rule::unique('users')->ignore($id)->where(function ($query) {
                    return $query->where('is_deleted', false);
                }),
            ],
            'email' => [
                'email',
                'max:255',
                    Rule::unique('users')->ignore($id)->where(function ($query) {
                    return $query->where('is_deleted', false);
                }),
            ],
        ]);

        $lims_user_data = $this->companyUser($id);
        $input = $request->except('password', 'branch_ids', 'branch_roles', 'branch_access');
        if(!isset($input['is_active']))
            $input['is_active'] = false;
        if(!empty($request['password']))
            $input['password'] = bcrypt($request['password']);
        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $lims_user_data, $input) {
            $lims_user_data->update($input);
            if ($request->boolean('branch_access')) {
                $this->syncBranchAccess(
                    $lims_user_data->id,
                    (array) $request->input('branch_ids', []),
                    (array) $request->input('branch_roles', [])
                );
            }
        });

        \App\Services\Platform\CompanyDirectoryService::clearCache();
        cache()->forget('user_role');
        return redirect('user')->with('message2', __('db.Data updated successfullly'));
    }

    public function toggleStatus(Request $request)
    {
        if(!config('app.user_verified'))
            return redirect()->back()->with('not_permitted', __('db.This feature is disable for demo!'));
        
        $user = $this->companyUser($request->id);

        if ($request->boolean('is_active') && !$user->is_active && !($user->is_developer ?? false)) {
            $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
            if ($context instanceof \App\Services\Platform\CompanyContext) {
                app(\App\Services\Platform\LicenseService::class)->assertCanAddUser($context->companyId);
            }
        }
        $user->is_active = $request->boolean('is_active');
        $user->save();
        \App\Services\Platform\CompanyDirectoryService::clearCache();

        return response()->json(['success' => true, 'message' => 'User status updated successfully.']);
    } 

    public function superadminProfile($id)
    {
        abort_unless(\App\Services\Platform\MenuSwitches::isDeveloper() || (int) $id === (int) Auth::id(), 403);
        $lims_user_data = User::findOrFail($id);
        return view('landlord.profile', compact('lims_user_data'));
    }

    public function profile($id)
    {
        $lims_user_data = $this->guardSelfOrDeveloper($id);
        return view('backend.user.profile', compact('lims_user_data'));
    }

    public function profileUpdate(Request $request, $id)
    {
        if(!config('app.user_verified'))
            return redirect()->back()->with('not_permitted', __('db.This feature is disable for demo!'));

        $input = $request->only(['name', 'email', 'phone', 'company_name']);
        $lims_user_data = $this->guardSelfOrDeveloper($id);
        $lims_user_data->update($input);
        return redirect()->back()->with('message3', __('db.Data updated successfullly'));
    }

    public function changePassword(Request $request, $id)
    {
        if(!config('app.user_verified'))
            return redirect()->back()->with('not_permitted', __('db.This feature is disable for demo!'));

        $input = $request->all();
        $lims_user_data = $this->guardSelfOrDeveloper($id);
        if($input['new_pass'] != $input['confirm_pass'])
            return redirect("user/" .  "profile/" . $id )->with('message2', __("db.Please Confirm your new password"));

        if (Hash::check($input['current_pass'], $lims_user_data->password)) {
            $lims_user_data->password = bcrypt($input['new_pass']);
            $lims_user_data->save();
        }
        else {
            return redirect("user/" .  "profile/" . $id )->with('message1', __("db.Current Password does not match"));
        }
        auth()->logout();
        return redirect('/');
    }

    public function deleteBySelection(Request $request)
    {
        $user_id = (array) $request['userIdArray'];
        
        foreach ($user_id as $id) {
            $lims_user_data = $this->companyUser($id);
            $lims_user_data->is_deleted = true;
            $lims_user_data->is_active = false;
            $lims_user_data->save();
        }
        return 'User deleted successfully!';
    }

    public function destroy($id)
    {
        if(!config('app.user_verified'))
            return redirect()->back()->with('not_permitted', __('db.This feature is disable for demo!'));

        $lims_user_data = $this->companyUser($id);
        $lims_user_data->is_deleted = true;
        $lims_user_data->is_active = false;
        $lims_user_data->save();
        if(Auth::id() == $id){
            auth()->logout();
            return redirect('/login');
        }
        else
            return redirect('user')->with('message3', __('db.Data deleted successfullly'));
    }

    public function notificationUsers()
    {
        $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
        $query = DB::table('users')
            ->where('is_active', true)
            ->where('is_deleted', false)
            ->where('id', '!=', \Auth::user()->id)
            ->where('role_id', '!=', '5');
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'is_developer')) {
            $query->where('is_developer', false);
        }
        if ($context instanceof \App\Services\Platform\CompanyContext && \Illuminate\Support\Facades\Schema::hasTable('company_user')) {
            $query->whereIn('id', DB::table('company_user')->where('company_id', $context->companyId)
                ->when(\Illuminate\Support\Facades\Schema::hasColumn('company_user', 'is_active'), fn ($q) => $q->where('is_active', true))
                ->select('user_id'));
        } else {
            $query->whereRaw('1 = 0');
        }
        $notification_users = $query->get();

        $html = '';
        foreach($notification_users as $user){
            $html .='<option value="'.$user->id.'">'.$user->name . ' (' . $user->email. ')'.'</option>';
        }

        return response()->json($html);
    }

    public function allUsers()
    {
        $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
        $query = DB::table('users')
            ->where('is_active', true)
            ->where('is_deleted', false);
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'is_developer')) {
            $query->where('is_developer', false);
        }
        if ($context instanceof \App\Services\Platform\CompanyContext && \Illuminate\Support\Facades\Schema::hasTable('company_user')) {
            $query->whereIn('id', DB::table('company_user')->where('company_id', $context->companyId)
                ->when(\Illuminate\Support\Facades\Schema::hasColumn('company_user', 'is_active'), fn ($q) => $q->where('is_active', true))
                ->select('user_id'));
        } else {
            $query->whereRaw('1 = 0');
        }
        $lims_user_list = $query->get();

        $html = '';
        foreach($lims_user_list as $user){
            $html .='<option value="'.$user->id.'">'.$user->name . ' (' . $user->phone. ')'.'</option>';
        }

        return response()->json($html);
    }

    private function guardSelfOrDeveloper(int|string $id): User
    {
        abort_unless((int) $id === (int) Auth::id() || \App\Services\Platform\MenuSwitches::isDeveloper(), 403,
            'You can only view or update your own user profile.');
        $user = User::findOrFail($id);
        $this->guardDeveloper($user);

        return $user;
    }
    /** A user can be viewed or changed only from a company the user belongs to. */
    /** Only a developer may change a developer login (an admin cannot edit, block or delete it). */
    private function guardDeveloper(?User $user): void
    {
        abort_if($user && ($user->is_developer ?? false) && !\App\Services\Platform\MenuSwitches::isDeveloper(), 403,
            'This is a developer login. Only a developer can change it.');
    }

    private function companyUser($id): User
    {
        $user = User::findOrFail($id);
        $this->guardDeveloper($user);
        $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
        if ($context && \Illuminate\Support\Facades\Schema::hasTable('company_user')) {
            abort_unless(\Illuminate\Support\Facades\DB::table('company_user')->where('company_id', $context->companyId)->where('user_id', $user->id)->exists(), 404);
        }
        return $user;
    }

    private function canManageBranchRoles(\App\Services\Platform\CompanyContext $context): bool
    {
        $user = Auth::user();
        if (!$user) {
            return false;
        }
        if (\App\Services\Platform\MenuSwitches::isDeveloper($user)) {
            return true;
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'owner_user_id')) {
            $ownerId = DB::table('companies')->where('id', $context->companyId)->value('owner_user_id');
            if ($ownerId !== null && (int) $ownerId === (int) $user->id) {
                return true;
            }
        }

        return app(\App\Services\Platform\CompanyContextResolver::class)->canManageFinancialYears((int) $user->id, $context->companyId, $context->branchId);
    }

    /** @return list<int> */
    private function manageableBranchIds(\App\Services\Platform\CompanyContext $context): array
    {
        $user = Auth::user();
        if (!$user || !\Illuminate\Support\Facades\Schema::hasTable('company_branches')) {
            return [];
        }

        $isOwnerOrTenantAdmin = \App\Services\Platform\MenuSwitches::isDeveloper($user);
        if (!$isOwnerOrTenantAdmin && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'owner_user_id')) {
            $ownerId = DB::table('companies')->where('id', $context->companyId)->value('owner_user_id');
            if ($ownerId !== null && (int) $ownerId === (int) $user->id) {
                $isOwnerOrTenantAdmin = true;
            }
        }
        if (!$isOwnerOrTenantAdmin && \Illuminate\Support\Facades\Schema::hasTable('company_user')) {
            $cuCols = ['role_id_override'];
            if (\Illuminate\Support\Facades\Schema::hasColumn('company_user', 'seat_type')) {
                $cuCols[] = 'seat_type';
            }
            $membership = DB::table('company_user')->where('company_id', $context->companyId)->where('user_id', $user->id)->first($cuCols);
            if ($membership) {
                $seatType = property_exists($membership, 'seat_type') ? $membership->seat_type : null;
                $companyRoleOverride = $membership->role_id_override !== null ? (int) $membership->role_id_override : null;
                if ($seatType === 'tenant_admin' || (in_array((int) $user->role_id, [1, 2], true) && ($companyRoleOverride === null || in_array($companyRoleOverride, [1, 2], true)))) {
                    $isOwnerOrTenantAdmin = true;
                }
            }
        }

        if ($isOwnerOrTenantAdmin) {
            return DB::table('company_branches')
                ->where('company_id', $context->companyId)
                ->where('is_active', true)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return array_values(array_map('intval', app(\App\Services\Platform\BranchAccess::class)->authorizedBranchIds($context)));
    }

    /** @return array{0: \Illuminate\Support\Collection, 1: list<int>, 2: array<int, ?int>} the active company's manageable branches, user grants, and per-branch role overrides */
    private function branchAccess(int $userId): array
    {
        $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
        if (!$context || !\Illuminate\Support\Facades\Schema::hasTable('company_user_branches')) {
            return [collect(), [], []];
        }
        $manageable = $this->manageableBranchIds($context);
        $branches = DB::table('company_branches')
            ->where('company_id', $context->companyId)
            ->where('is_active', true)
            ->whereIn('id', $manageable ?: [0])
            ->orderBy('id')
            ->get(['id', 'code', 'name']);

        $hasRoleOverrideCol = \Illuminate\Support\Facades\Schema::hasColumn('company_user_branches', 'role_id_override');
        $grantRows = DB::table('company_user_branches')
            ->where('company_id', $context->companyId)
            ->where('user_id', $userId)
            ->get($hasRoleOverrideCol ? ['branch_id', 'role_id_override'] : ['branch_id']);

        $branchIds = $grantRows->pluck('branch_id')->map(fn ($id) => (int) $id)->all();
        $branchRoles = [];
        foreach ($grantRows as $row) {
            $branchRoles[(int) $row->branch_id] = ($hasRoleOverrideCol && $row->role_id_override !== null)
                ? (int) $row->role_id_override
                : null;
        }

        return [$branches, $branchIds, $branchRoles];
    }

    /** Branch grants & optional Branch Admin role overrides; restricted strictly to manageable branches of the active company. */
    private function syncBranchAccess(int $userId, array $branchIds, array $branchRoles = []): void
    {
        $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
        if (!$context) return;
        abort_unless($this->canManageBranchRoles($context), 403, 'Company administrator or subscriber owner required to change branch access.');
        $valid = collect($this->manageableBranchIds($context));
        $chosen = collect($branchIds)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
        if ($chosen->isEmpty() || $chosen->diff($valid)->isNotEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['branch_ids' => 'Tick at least one authorized branch of this company.']);
        }

        $activeRoleIds = DB::table('roles')
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('roles', 'is_active'), fn ($q) => $q->where('is_active', true))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $table = DB::table('company_user_branches');
        $existingIds = (clone $table)->where('company_id', $context->companyId)->where('user_id', $userId)
            ->pluck('branch_id')->map(fn ($id) => (int) $id)->all();

        $licenses = app(\App\Services\Platform\LicenseService::class);
        foreach ($chosen as $branchId) {
            if (!in_array($branchId, $existingIds, true)) {
                $licenses->assertCanAddUserToBranch($context->companyId, $branchId);
            }
        }

        $hasRoleOverrideCol = \Illuminate\Support\Facades\Schema::hasColumn('company_user_branches', 'role_id_override');
        $hasActiveCol = \Illuminate\Support\Facades\Schema::hasColumn('company_user_branches', 'is_active');

        // Only remove grants within the actor's manageable branches so branch admins never revoke foreign branches.
        (clone $table)->where('company_id', $context->companyId)->where('user_id', $userId)
            ->whereIn('branch_id', $valid->all())
            ->whereNotIn('branch_id', $chosen->all())
            ->delete();

        foreach ($chosen as $branchId) {
            $payload = ['updated_at' => now(), 'created_at' => now()];
            if ($hasActiveCol) {
                $payload['is_active'] = true;
            }
            if ($hasRoleOverrideCol && array_key_exists($branchId, $branchRoles)) {
                $rawRole = $branchRoles[$branchId];
                if ($rawRole === null || $rawRole === '') {
                    $payload['role_id_override'] = null;
                } else {
                    $roleIdInt = (int) $rawRole;
                    if (!in_array($roleIdInt, $activeRoleIds, true)) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['branch_roles' => 'Invalid branch role selected.']);
                    }
                    $payload['role_id_override'] = $roleIdInt;
                }
            }
            (clone $table)->updateOrInsert(
                ['company_id' => $context->companyId, 'user_id' => $userId, 'branch_id' => $branchId],
                $payload
            );
        }

        app(\App\Services\Platform\BranchAccess::class)->forget();
        app(\App\Services\Platform\EffectiveEntitlementService::class)->bumpVersion($context->companyId);
        \App\Services\Platform\CompanyDirectoryService::clearCache();
    }
}
