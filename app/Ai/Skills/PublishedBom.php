<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Models\Operations\Bom;
use App\Services\Platform\CompanyContext;

final class PublishedBom implements RecoveryCondition
{
    public function inspect(CompanyContext $context, array $industry, array $snapshot): ?array
    {
        $date = $snapshot['date'];
        $ids = array_column($snapshot['lines'], 'product_id');
        $boms = Bom::forCompany($context)->where('status', 'published')->whereIn('product_id', $ids)
            ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderBy('id')->get(['id', 'product_id'])->groupBy('product_id');
        return $boms->count() === count($ids) ? ['boms' => $boms->map(fn ($rows) => $rows->pluck('id')->all())->all()] : null;
    }
}
