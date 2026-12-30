<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Services\Commercial\ProductAliasService;
use App\Services\Optical\OpticalRegisterRules;
use App\Services\Optical\OpticalSpecNormalizer;
use App\Services\Platform\CompanyContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A base product identifies a custom job. Only a registered finished lens can satisfy a stock sale. */
final class OpticalBaseProducts
{
    private function eligible(CompanyContext $context, string $eye, array $line): Builder
    {
        $side = $eye[0];
        $spec = OpticalSpecNormalizer::normalizeSpec(array_intersect_key($line, array_flip(['addition', 'dia', 'base_curve'])))['canonical'];
        $query = DB::table('products as p')
            ->leftJoin('product_types as t', fn ($join) => $join->on('t.id', '=', 'p.product_type_id')
                ->where('t.company_id', $context->companyId)->where('t.is_active', true))
            ->where('p.company_id', $context->companyId)->where('p.is_active', true)->where('p.type', 'standard')
            ->where(fn ($q) => $q->whereNull('p.product_type_id')->orWhereNotNull('t.id'))
            ->where(fn ($q) => $q->whereNull('p.lr')->orWhereIn('p.lr', ['', $side, $eye, $side === 'R' ? 'OD' : 'OS', 'Pair', 'OU']))
            ->whereNotExists(fn ($q) => $q->from('categories as c')
                ->whereColumn('c.id', 'p.category_id')->whereColumn('c.company_id', 'p.company_id')
                ->where('c.name', config('ai_runtime_skills.industry_modules.optical.stock_category')))
            ->whereNotExists(fn ($q) => $q->from('optical_lens_identities as i')
                ->whereColumn('i.product_id', 'p.id')->where('i.company_id', $context->companyId)
                ->where('i.is_active', true)->where('i.lens_form', 'finished_stock'))
            ->select(['p.id', 'p.name', 'p.code', 'p.lr', 'p.base', 'p.addition', 'p.dia', 't.name as product_type']);
        // Legacy master attributes are text. Match equivalent decimal spellings without coercing codes like B to zero.
        foreach (['addition' => 'addition', 'dia' => 'dia', 'base' => 'base_curve'] as $column => $field) {
            $value = $spec[$field];
            if ($value === null && $field !== 'addition') continue;
            $query->where(function ($q) use ($column, $value) {
                $q->whereNull("p.$column")->orWhere("p.$column", '');
                if ($value === null) return;
                $decimal = ltrim((string) $value, '+');
                $plain = str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
                $forms = [$plain];
                $parts = explode('.', $plain);
                $fraction = $parts[1] ?? '';
                for ($places = strlen($fraction) + 1; $places <= 4; $places++) {
                    $forms[] = $parts[0].'.'.str_pad($fraction, $places, '0');
                }
                if (!str_starts_with($plain, '-')) $forms = array_merge($forms, array_map(fn ($f) => '+'.$f, $forms));
                $q->orWhereIn("p.$column", $forms);
            });
        }
        return $query;
    }

    public function candidates(CompanyContext $context, int $customer, string $eye, array $line, bool $suggest = false): array
    {
        $text = trim((string) ($line['query'] ?? ''));
        if ($text === '') return [];
        $query = $this->eligible($context, $eye, $line);
        // Revalidate a confirmed SKU by primary key against the same constraints as the original search.
        if (isset($line['product_id'])) $query->where('p.id', $line['product_id']);
        if (isset($line['product_type_id'])) {
            $query->where('p.product_type_id', $line['product_type_id']);
        } elseif (DB::table('products')->where('company_id', $context->companyId)->where('code', $text)->exists()) {
            // Even an incompatible or inactive code must not silently fall through to a similar product name.
            $query->where('p.code', $text);
        } else {
            $alias = app(ProductAliasService::class)->visible($context, 'customer', $customer)
                ->where('normalized_name', ProductAliasService::normalize($text))->select('product_id');
            $tokens = explode(' ', OpticalRegisterRules::key($text));
            $query->where(function ($q) use ($text, $alias, $tokens, $suggest) {
                $q->whereIn('p.id', $alias);
                if ($suggest) $q->orWhere('p.code', 'like', '%'.addcslashes($text, '\\%_').'%');
                if (empty($tokens[0])) return;
                $q->orWhere(function ($match) use ($tokens) {
                    foreach (array_unique($tokens) as $token) {
                        $match->where(function ($word) use ($token) {
                            $word->where('p.name', 'like', "%$token%")->orWhere('t.name', 'like', "%$token%");
                            if (in_array(mb_strtolower($token), ['prog', 'pro'], true)) {
                                $word->orWhere('t.name', 'like', 'progressive%');
                            }
                        });
                    }
                });
            });
        }
        return $query->orderByRaw('CASE WHEN p.name = ? THEN 0 ELSE 1 END', [$text])
            ->orderBy('p.id')->limit(7)->get()->map(fn ($item) => (array) $item)->all();
    }

    public function verified(CompanyContext $context, string $eye, array $line): array
    {
        $product = $this->eligible($context, $eye, $line)->where('p.id', $line['product_id'])->first();
        if (!$product) {
            throw ValidationException::withMessages(['product_id' => 'The base SKU is unavailable or incompatible. Review the product again.']);
        }
        return (array) $product;
    }
}
