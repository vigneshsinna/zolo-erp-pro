<?php

declare(strict_types=1);

namespace App\Ai\Orders;

use App\Ai\Services\AiFeatureGate;
use App\Models\Customer;
use App\Services\Platform\CapabilityService;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OrderChannels
{
    public function channel(string $number): ?array
    {
        $mapping = config('industry_orders.channels', [])[$number] ?? null;
        if (!config('industry_orders.enabled') || !is_array($mapping) || !preg_match('/^\d{1,32}$/D', $number)) {
            return null;
        }
        foreach (['company_id', 'branch_id', 'warehouse_id'] as $key) {
            if (!is_int($mapping[$key] ?? null) || $mapping[$key] < 1) return null;
        }
        $company = $mapping['company_id'];
        $branch = $mapping['branch_id'];
        $profile = DB::table('company_industry_settings')->where('company_id', $company)->first();
        $skill = $profile ? (config('industry_orders.skills')[$profile->profile_key][$profile->subtype] ?? null) : null;
        if (!$skill || !is_subclass_of($skill, IndustryOrderSkill::class)) return null;

        $site = DB::table('company_branches')->where('company_id', $company)->where('is_active', true)->find($branch);
        if (!$site || (($site->vertical_profile_key ?? null) && $site->vertical_profile_key !== $profile->profile_key)
            || ($site->access_mode ?? null) === 'suspended') return null;
        if (!DB::table('companies')->where('id', $company)->where('status', 'active')->exists()
            || !DB::table('warehouses')->where('company_id', $company)->where('branch_id', $branch)
                ->where('id', $mapping['warehouse_id'])->where('is_active', true)->exists()
            || !app(AiFeatureGate::class)->isEnabledForCompany($company)
            || !app(CapabilityService::class)->enabled('communications.whatsapp', $company)) return null;

        return [
            'company_id' => $company, 'branch_id' => $branch, 'warehouse_id' => $mapping['warehouse_id'],
            'channel_id' => $number, 'skill' => $profile->profile_key.'.'.$profile->subtype,
        ];
    }

    public function available(CompanyContext $context): array
    {
        if (!config('industry_orders.enabled') || !Schema::hasTable('ai_industry_orders')) return [];
        if (!app(CapabilityService::class)->enabled('communications.whatsapp', $context)) return [];
        $result = [];
        foreach (config('industry_orders.channels') as $number => $mapping) {
            if (($mapping['company_id'] ?? null) !== $context->companyId || ($mapping['branch_id'] ?? null) !== $context->branchId) continue;
            if ($channel = $this->channel((string) $number)) $result[] = $channel;
        }
        return $result;
    }

    public function customer(int $company, string $sender): ?Customer
    {
        $matches = $this->customerMatches($company, $sender);

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, Customer> */
    public function customerMatches(int $company, string $sender)
    {
        if (!preg_match('/^[1-9]\d{7,14}$/D', $sender)) {
            return new \Illuminate\Database\Eloquent\Collection();
        }

        return Customer::where('company_id', $company)->where('is_active', true)
            ->whereIn('wa_number', [$sender, '+'.$sender])->limit(2)->get();
    }
}
