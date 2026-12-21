<?php

namespace App\Http\Controllers;

use Mail;
use App\Models\ActivityLog;
use App\Mail\UserLogMessage;
use App\Mail\AdminLogMessage;
use App\Traits\FileHandleTrait;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests, FileHandleTrait;

    protected function effectiveRoleId(): int
    {
        $user = \Illuminate\Support\Facades\Auth::user();
        if (!$user) {
            return 0;
        }
        $context = request()->attributes->get(\App\Services\Platform\CompanyContext::class);
        if ($context instanceof \App\Services\Platform\CompanyContext) {
            return app(\App\Services\Platform\EffectiveEntitlementService::class)
                ->effectiveRoleId((int) $user->id, $context->companyId, $context->branchId);
        }

        return (int) $user->role_id;
    }

    public function setSuccessMessage($message)
	{
    	session()->flash('message',$message);
    	session()->flash('type','success');
        return redirect()->back();
	}

	public function setErrorMessage($message)
	{
		session()->flash('not_permitted',$message);
		session()->flash('type','danger');
        return redirect()->back();
	}

	public function createActivityLog($log_data)
	{
		$log_data['company_id'] ??= request()->attributes->get(\App\Services\Platform\CompanyContext::class)?->companyId ?? session('company_id');
		if (!\Illuminate\Support\Facades\Schema::hasColumn('activity_logs', 'company_id')) unset($log_data['company_id']);
		ActivityLog::create($log_data);
		if(isset($log_data['mail_setting']) && isset($log_data['admin_email'])) {
			$this->setMailInfo($log_data['mail_setting']);
			Mail::to($log_data['admin_email'])->send(new AdminLogMessage($log_data));
			if($log_data['user_email'])
				Mail::to($log_data['user_email'])->send(new UserLogMessage($log_data));
		}
	}
}
