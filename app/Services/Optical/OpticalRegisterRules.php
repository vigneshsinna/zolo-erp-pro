<?php

declare(strict_types=1);

namespace App\Services\Optical;

use App\Models\Customer;
use App\Models\ProductType;
use App\Services\Commercial\ProductAliasService;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Suggestions from approved register corrections never change party or product masters. */
final class OpticalRegisterRules
{
    public static function key(string $text): string
    {
        return ProductAliasService::normalize(preg_replace('/[^\pL\pM\pN]+/u', ' ', $text));
    }

    public static function aliasKey(string $text): string
    {
        $key = self::key($text);
        return mb_strlen($key) <= 120 ? $key : '';
    }

    public function approved(CompanyContext $context)
    {
        return DB::table('optical_register_matches as m')->join('ai_action_proposals as p', 'p.id', '=', 'm.proposal_id')
            ->where('p.company_id', $context->companyId)->where('p.branch_id', $context->branchId)
            ->where('m.company_id', $context->companyId)->where('m.branch_id', $context->branchId)
            ->where('p.version', 1)->whereNotNull('m.approved_at')->whereNotNull('m.approved_by')
            ->whereIn('p.status', ['approved', 'executing', 'completed'])
            ->whereNull('m.revoked_at');
    }

    public function revokeAlias(CompanyContext $context, int $matchId, int $actorId, string $reason): bool
    {
        $exists = DB::table('optical_register_matches as m')
            ->join('ai_action_proposals as p', 'p.id', '=', 'm.proposal_id')
            ->where('m.id', $matchId)
            ->where('m.company_id', $context->companyId)->where('m.branch_id', $context->branchId)
            ->where('p.company_id', $context->companyId)
            ->where('p.branch_id', $context->branchId)
            ->whereNull('m.revoked_at')
            ->exists();
        if (! $exists) {
            return false;
        }

        return DB::table('optical_register_matches')
            ->where('id', $matchId)
            ->whereNull('revoked_at')
            ->update([
                'revoked_by' => $actorId,
                'revoked_at' => now('UTC'),
                'revocation_reason' => mb_substr(trim($reason), 0, 200),
            ]) > 0;
    }

    public function customers(CompanyContext $context, string $text)
    {
        $key = self::key($text);
        $prior = $key === '' ? [] : $this->approved($context)->where('m.customer_key', $key)->distinct()->pluck('m.customer_id')->all();
        $tokens = array_slice(array_filter(explode(' ', $key), fn ($s) => mb_strlen($s) > 1 && $s !== 'online'), 0, 8);
        return Customer::where('company_id', $context->companyId)->where('is_active', true)
            ->when($text !== '', function ($q) use ($text, $tokens, $prior) {
                $q->where(function ($q) use ($text, $tokens, $prior) {
                    $q->whereIn('id', $prior)->orWhere('tax_no', $text)->orWhere('phone_number', $text);
                    if ($tokens) {
                        $q->orWhere(function ($q) use ($tokens) {
                            foreach ($tokens as $token) {
                                $q->where(fn ($q) => $q->where('name', 'like', "%$token%")->orWhere('city', 'like', "%$token%")
                                    ->orWhere('company_name', 'like', "%$token%")->orWhere('search_alias', 'like', "%$token%"));
                            }
                        });
                    }
                });
            })->when($prior, fn ($q) => $q->orderByRaw('id in ('.implode(',', array_map('intval', $prior)).') desc'))
            ->orderBy('name')->limit(25)->get(['id', 'name', 'city', 'company_name'])
            ->each(fn ($c) => $c->prior_match = in_array($c->id, $prior));
    }

    public function customerPool(CompanyContext $context): Collection
    {
        return Customer::where('company_id', $context->companyId)->where('is_active', true)
            ->get(['id', 'name', 'city', 'company_name']);
    }

    public function typePool(CompanyContext $context): Collection
    {
        if (!Schema::hasTable('product_types')) {
            return collect();
        }
        return ProductType::where('company_id', $context->companyId)
            ->when(Schema::hasColumn('product_types', 'is_active'), fn ($q) => $q->where('is_active', true))
            ->orderBy('name')->get(['id', 'name']);
    }

    public function resolveCustomer(CompanyContext $context, string $text, Collection $pool): array
    {
        $key = self::key($text);
        $approved = $key !== '' && Schema::hasTable('optical_register_matches')
            ? $this->approved($context)->where('m.customer_key', $key)->distinct()->pluck('m.customer_id')->map(fn ($id) => (int) $id)->all()
            : [];
        return OpticalNameMatcher::resolve($text, $pool, 'customer', $approved);
    }

    public function resolveType(CompanyContext $context, string $text, Collection $pool): array
    {
        $key = self::key($text);
        $approved = [];
        if ($key !== '' && $pool->isNotEmpty() && Schema::hasTable('optical_register_matches')) {
            $query = $this->approved($context)->where('m.type_key', $key);
            if (Schema::hasColumn('optical_register_matches', 'product_type_id')) {
                // Never redirect a learned type if a SKU is reclassified later.
                $approved = $query->whereNotNull('m.product_type_id')->distinct()->pluck('m.product_type_id')->all();
            } elseif (Schema::hasColumn('products', 'product_type_id')) {
                // During a rolling upgrade, existing stock links are suggestions only.
                $approved = $query->join('products as item', 'item.id', '=', 'm.product_id')
                    ->where('item.company_id', $context->companyId)->where('item.is_active', true)
                    ->whereNotNull('item.product_type_id')->distinct()->pluck('item.product_type_id')->all();
            }
        }
        $approved = array_map('intval', $approved);
        return OpticalNameMatcher::resolve($text, $pool, 'product_type', $approved);
    }

    public function suggestCustomers(CompanyContext $context, string $text, int $limit = 3, ?Collection $pool = null): array
    {
        $result = OpticalNameMatcher::resolve($text, $pool ?? $this->customerPool($context));
        return array_slice($result['candidates'], 0, max(1, $limit));
    }

    public function plans(CompanyContext $context, int $customer, int $product, string $date, float $qty): array
    {
        $query = DB::table('discount_plan_customers as c')
            ->join('discount_plans as p', 'p.id', '=', 'c.discount_plan_id')
            ->join('discount_plan_discounts as l', 'l.discount_plan_id', '=', 'p.id')
            ->join('discounts as d', 'd.id', '=', 'l.discount_id')
            ->where('c.customer_id', $customer)->where('p.is_active', true)->where('d.is_active', true)
            ->where('d.valid_from', '<=', $date)->where('d.valid_till', '>=', $date)
            ->where('d.minimum_qty', '<=', $qty)->where('d.maximum_qty', '>=', $qty);
        foreach (['c', 'p', 'l', 'd'] as $alias) $query->where($alias.'.company_id', $context->companyId);
        $day = (new \DateTimeImmutable($date))->format('D');
        return $query->orderBy('d.id')->get(['d.*'])->filter(fn ($d) =>
            in_array($day, explode(',', $d->days)) && in_array($d->type, ['flat', 'percentage'])
            && ($d->applicable_for === 'All' || in_array((string) $product, array_map('trim', explode(',', (string) $d->product_list)), true))
        )->values()->all();
    }

    public function prices(CompanyContext $context, int $customer, array $lens, string $date, float $qty, bool $history): array
    {
        $base = (float) $lens['price'];
        $options = [];
        if ($base > 0) {
            $options['list'] = ['label' => $lens['source'], 'amount' => (string) $base];
            foreach ($this->plans($context, $customer, $lens['product_id'], $date, $qty) as $plan) {
                $rate = round($base - ($plan->type === 'flat' ? $plan->value : $base * $plan->value / 100), 4);
                if ($rate > 0 && $rate <= $base) $options['plan-'.$plan->id] = ['label' => 'Plan · '.$plan->name, 'amount' => (string) $rate];
            }
        }
        if ($history) {
            $last = DB::table('sales as s')->join('product_sales as l', 'l.sale_id', '=', 's.id')
                ->where('s.company_id', $context->companyId)->where('l.company_id', $context->companyId)
                ->where('s.branch_id', $context->branchId)->where('s.customer_id', $customer)
                ->where('l.product_id', $lens['product_id'])->where('l.sale_unit_id', $lens['unit_id'])
                ->whereNull('l.variant_id')->whereNull('s.deleted_at')->whereNull('s.reversed_at')
                ->whereNotNull('s.posted_at')->where('s.sale_status', 1)->whereDate('s.created_at', '<=', $date)
                ->where('l.net_unit_price', '>', 0)->whereRaw('l.qty > coalesce(l.return_qty,0)')
                ->orderByDesc('s.created_at')->orderByDesc('l.id')->first(['l.net_unit_price', 's.created_at']);
            if ($last) $options['history'] = ['label' => 'Last sale · '.substr($last->created_at, 0, 10), 'amount' => (string) $last->net_unit_price];
        }
        return $options;
    }

    public function hints(array $order): array
    {
        $qty = strtolower(preg_replace('/\s+/', '', $order['qty'] ?? ''));
        $pairs = match (true) {
            preg_match('/^(?:1\/2|½)[lr]?$/u', $qty) === 1 => 0.5,
            preg_match('/^([1-9]\d?)?(?:p|pr|pair|pairs)$/', $qty, $m) === 1 => (float) ($m[1] ?? 1),
            default => null,
        };
        $finish = trim($order['finish'] ?? '');
        return [
            'pairs' => $pairs,
            'side' => preg_match('/^(?:1\/2|½)([lr])$/u', $qty, $side) ? strtoupper($side[1]).'E' : null,
            'diameter' => preg_match('/^(\d{2})(?:\s|mm|$)/i', $finish, $m) ? $m[1] : null,
            'family' => preg_match('/^prog\b/i', $order['type'] ?? '') ? 'Progressive' : null,
        ];
    }
}
