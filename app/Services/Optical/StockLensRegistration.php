<?php

declare(strict_types=1);

namespace App\Services\Optical;

use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Insert-only import of the legacy Stock Lens catalogue. A slash never propagates a sign. */
final class StockLensRegistration
{
    private function specification(object $p): array|string
    {
        if (!$p->family || !$p->code || $p->type !== 'standard' || $p->is_variant || $p->is_batch || $p->is_imei) {
            return 'unsupported_product';
        }
        if (!preg_match('/^SP-([RL])$/D', (string) $p->lr, $side)) {
            if (str_contains((string) $p->base, '/')) return 'unverified_power_pair';
            if (preg_match('/^\d+-[RL]$/D', (string) $p->lr)) return 'unverified_axis_power';
            return 'unverified_format';
        }
        if (!\Illuminate\Support\Str::startsWith($p->family, config('ai_runtime_skills.industry_modules.optical.signed_sphere_prefixes', []))
            || !preg_match('/^(?:PLANO|\d{1,2}(?:\.\d{1,2})?)$/D', (string) $p->base)
            || !preg_match('/^\d{1,2}(?:\.\d{1,2})?$/D', (string) $p->addition)
            || (float) $p->addition <= 0) {
            return 'unverified_format';
        }

        // Match every component. Family names can themselves contain "Minus/Plus".
        $prefix = "{$p->code}-{$p->family}-";
        $suffix = "{$p->base}-{$p->addition}-{$p->lr}";
        $sign = match ($p->name) {
            $prefix.'Plus'.$suffix => '+',
            $prefix.'Minus'.$suffix => '-',
            default => null,
        };
        if (!$sign) return 'unverified_name_or_sign';

        try {
            // In this SP-R/SP-L layout base is the spherical magnitude. No axis or base curve.
            return OpticalSpecNormalizer::normalizeSpec([
                'lens_family' => $p->family,
                'lens_form' => 'finished_stock',
                'sph' => $p->base === 'PLANO' ? 'PLANO' : $sign.$p->base,
                'cyl' => '0.00',
                'lr' => $side[1],
                'addition' => $p->addition,
                'dia' => $p->dia,
            ], true);
        } catch (ValidationException) {
            return 'invalid_specification';
        }
    }

    public function products(int $company): \Illuminate\Database\Query\Builder
    {
        return DB::table('products as p')
            ->join('categories as c', fn ($j) => $j->on('c.id', '=', 'p.category_id')->on('c.company_id', '=', 'p.company_id'))
            ->leftJoin('product_types as t', fn ($j) => $j->on('t.id', '=', 'p.product_type_id')
                ->on('t.company_id', '=', 'p.company_id')->where('t.is_active', true))
            ->where('p.company_id', $company)->where('p.is_active', true)
            ->where('c.name', config('ai_runtime_skills.industry_modules.optical.stock_category'))->where('c.is_active', true)
            ->select(['p.id', 'p.code', 'p.name', 'p.type', 'p.is_variant', 'p.is_batch', 'p.is_imei',
                'p.lr', 'p.base', 'p.addition', 'p.dia', 't.name as family'])->orderBy('p.id');
    }

    /** Exclude stale imports after a product edit, even if the identity itself is unchanged. */
    public function currentCandidates(int $company, \Illuminate\Support\Collection $lenses): \Illuminate\Support\Collection
    {
        $imports = $lenses->filter(static fn ($lens) =>
            in_array(json_decode((string) $lens->raw_spec_json, true)['source'] ?? null,
                ['stock_lens_sp_v1', StockLensFamily::SOURCE], true));
        if ($imports->isEmpty()) return $lenses;
        $products = $this->products($company)->whereIn('p.id', $imports->pluck('product_id'))->get()->keyBy('id');
        $corrected = $imports->filter(static fn ($lens) =>
            isset(json_decode((string) $lens->raw_spec_json, true)['product']['correction_id']));
        $approvals = $corrected->isEmpty() ? collect() : DB::table(StockLensCorrections::TABLE)
            ->where('company_id', $company)->whereIn('product_id', $corrected->pluck('product_id'))->get()->keyBy('product_id');
        return $lenses->filter(function ($lens, $key) use ($imports, $products, $approvals) {
            if (!$imports->has($key)) return true;
            $p = $products->get($lens->product_id);
            if (!$p) return false;
            $raw = json_decode((string) $lens->raw_spec_json, true);
            if ($raw['source'] === StockLensFamily::SOURCE) {
                if (isset($raw['product']['correction_id'])) {
                    $approval = $approvals->get($p->id);
                    if (!$approval || $approval->id !== $raw['product']['correction_id']) return false;
                    $p = StockLensCorrections::effective(clone $p, $approval);
                    if (isset($p->stale_correction)) return false;
                }
                $parsed = StockLensFamily::parse($p);
                if (!$parsed || $parsed['key'] !== $raw['family_key'] || $p->code !== $raw['product']['code']) return false;
                if ($raw['product']['family'] !== $p->family || $raw['product']['name'] !== $p->name) return false;
                $parsed['bucket'] = $raw['bucket'];
                $spec = StockLensFamily::spec($p, $parsed, $raw['answers']);
            } else {
                $spec = $this->specification($p);
            }
            if (!is_array($spec) || $spec['signature'] !== $lens->spec_signature) return false;
            $lens->verified_import = true;
            $lens->fitting_axis = $p->lr === 'CYL' && ($raw['answers']['axis'] ?? null) === 'F';
            return true;
        })->values();
    }

    public function run(CompanyContext $context, int $actor, ?string $apply = null, ?callable $report = null): array
    {
        return DB::transaction(function () use ($context, $actor, $apply, $report) {
            $company = $context->companyId;
            $existing = $signatures = $pending = $counts = [];
            $record = static function ($p, string $status, array $spec = []) use (&$counts, $report) {
                $counts[$status] = ($counts[$status] ?? 0) + 1;
                if ($report) $report($p, $status, $spec);
            };
            $identities = DB::table('optical_lens_identities')->where('company_id', $company);
            if ($apply !== null) $identities->lockForUpdate();
            foreach ($identities->select('product_id', 'spec_signature')->cursor() as $identity) {
                $existing[$identity->product_id] = $signatures[$identity->spec_signature] = true;
            }
            $products = $this->products($company);
            if ($apply !== null) $products->lockForUpdate();
            foreach ($products->cursor() as $p) {
                $spec = $this->specification($p);
                if (is_string($spec)) {
                    $record($p, $spec);
                    continue;
                }
                $signature = $spec['signature'];
                if (isset($existing[$p->id]) || isset($signatures[$signature])) {
                    $record($p, isset($existing[$p->id]) ? 'already_registered' : 'signature_conflict', $spec['canonical']);
                    $signatures[$signature] = true;
                    continue;
                }
                if (isset($pending[$signature])) {
                    $signatures[$signature] = true;
                    $record($p, 'signature_conflict', $spec['canonical']);
                    continue;
                }
                $pending[$signature] = [$p, $spec['canonical']];
            }

            $rows = [];
            foreach ($pending as $signature => [$p, $canonical]) {
                if (isset($signatures[$signature])) {
                    $record($p, 'signature_conflict', $canonical);
                    continue;
                }
                $record($p, $apply === null ? 'ready' : 'registered', $canonical);
                $rows[] = $canonical + [
                    'company_id' => $company, 'product_id' => $p->id, 'variant_id' => null,
                    'spec_signature' => $signature, 'is_active' => true,
                    'raw_spec_json' => json_encode(['source' => 'stock_lens_sp_v1', 'actor_id' => $actor,
                        'product' => $p], JSON_THROW_ON_ERROR),
                ];
            }
            $digest = hash('sha256', json_encode([$company, $actor, $rows], JSON_THROW_ON_ERROR));
            if ($apply !== null) {
                if (!hash_equals($digest, $apply)) {
                    throw ValidationException::withMessages(['apply' => 'Catalogue changed or invalid digest. Run the preview again.']);
                }
                $time = now();
                foreach (array_chunk($rows, 250) as $chunk) {
                    DB::table('optical_lens_identities')->insert(array_map(
                        static fn ($row) => $row + ['created_at' => $time, 'updated_at' => $time], $chunk));
                }
            }
            return ['counts' => $counts, 'total' => array_sum($counts), 'digest' => $digest];
        });
    }
}
