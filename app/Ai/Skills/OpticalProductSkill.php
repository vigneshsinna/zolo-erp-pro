<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Services\Optical\FittingStockSeries;
use App\Services\Optical\StockLensCorrections;
use App\Services\Optical\StockLensFamily;
use App\Services\Optical\StockLensRegistration;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Catalogue-only component of optical-register-sales. Documents never supply rules. */
final class OpticalProductSkill
{
    public const TABLE = 'optical_stock_family_rules';

    public function __construct(private StockLensRegistration $catalogue) {}

    /** Learn numeric ranges only from repeated specifications with a consistent separation.
     * The operator must confirm each block independently, including the sign.
     */
    private function ranges(array $series): ?array
    {
        $low = $high = $delta = null;
        $prefix = null;
        $numbers = [];
        foreach ($series as $codes) {
            if (count($codes) > 2) return null;
            $pair = [];
            foreach ($codes as $code) {
                if (!preg_match('/^(.*?)(\d{1,9})$/D', $code, $m)) return null;
                $prefix ??= $m[1];
                if ($m[1] !== $prefix || isset($numbers[(int) $m[2]])) return null;
                $numbers[(int) $m[2]] = true;
                $pair[] = (int) $m[2];
            }
            if (count($pair) !== 2) continue;
            sort($pair);
            $delta ??= $pair[1] - $pair[0];
            if ($pair[1] - $pair[0] !== $delta) return null;
            $low = max($low ?? $pair[0], $pair[0]);
            $high = min($high ?? $pair[1], $pair[1]);
        }
        if ($low === null || $low + 1 !== $high || min(array_keys($numbers)) + $delta !== $high
            || count($numbers) !== max(array_keys($numbers)) - min(array_keys($numbers)) + 1) return null;
        return ['prefix' => $prefix, 'first' => [min(array_keys($numbers)), $low],
            'second' => [$high, max(array_keys($numbers))]];
    }

    private function bucket(object $p, array $parsed, array $definition): ?string
    {
        if (!in_array($p->family, $definition['types'], true)) return null;
        if (!$definition['ranges']) return $parsed['bucket'];
        $range = $definition['ranges'][$p->family] ?? null;
        if (!$range || !preg_match('/^(.*?)(\d{1,9})$/D', $p->code, $m) || $range['prefix'] !== $m[1]) return null;
        foreach (['first', 'second'] as $key) {
            if ($m[2] >= $range[$key][0] && $m[2] <= $range[$key][1]) return $key;
        }
        return null;
    }

    private function discover(int $company, bool $lock, ?string $only): array
    {
        $groups = $series = $held = $selected = [];
        $query = $this->catalogue->products($company);
        if ($lock) $query->lockForUpdate();
        $suggestions = $only === null ? new StockLensCorrections() : null;
        $approvals = DB::table(StockLensCorrections::TABLE)->where('company_id', $company);
        if ($lock) $approvals->lockForUpdate();
        $approved = $approvals->get()->keyBy('product_id');
        $fitting = new FittingStockSeries($suggestions);
        foreach ($query->cursor() as $p) {
            $p = StockLensCorrections::effective($p, $approved->get($p->id));
            if (isset($p->stale_correction)) {
                if ($only === null) $held[$p->id] = ['Product changed since correction approval', $p];
                continue;
            }
            if ($p->lr === 'CYL') {
                $fitting->add($p);
                continue;
            }
            $parsed = StockLensFamily::parse($p);
            $suggestions?->observeSphere($p, (bool) $parsed);
            if (!$parsed) {
                if ($only === null) $held[$p->id] = ['Check the name, type and attributes', $p];
                continue;
            }
            $key = $parsed['key'];
            if ($only !== null && $only !== $key) continue;
            if ($only !== null) $selected[] = json_encode($p, JSON_THROW_ON_ERROR);
            $group = &$groups[$key];
            $group ??= ['key' => $key, 'title' => $parsed['title'], 'layout' => $parsed['layout'],
                'sided' => $parsed['side'] !== null, 'types' => [], 'ranges' => [], 'count' => 0, 'samples' => []];
            $group['types'][$p->family] = true;
            $group['count']++;
            $bucket = $parsed['bucket'];
            $sample = ['sku' => $p->code, 'name' => $p->name, 'base' => $p->base, 'lr' => $p->lr, 'add' => $p->addition];
            if ($bucket === 'power') {
                $signature = json_encode([$p->base, $p->lr, $p->addition, $p->dia], JSON_THROW_ON_ERROR);
                $series[$key][$p->family][$signature][] = $p->code;
            }
            // Prefer different magnitudes to make the field order visible.
            $score = $p->base === 'PLANO' ? 0 : count(array_unique($parsed['values']));
            if ($score > ($group['samples'][$bucket]['score'] ?? -1)) {
                $group['samples'][$bucket] = $sample + ['score' => $score];
            }
            unset($group);
        }
        foreach ($fitting->reviewedRows() as [$p, $bucket, $range, $reason]) {
            if (!$bucket) {
                if ($only === null) $held[$p->id] = [$reason, $p];
                continue;
            }
            $parsed = StockLensFamily::parse($p);
            $key = $parsed['key'];
            if ($only !== null && $only !== $key) continue;
            if ($only !== null) $selected[] = json_encode($p, JSON_THROW_ON_ERROR);
            $group = &$groups[$key];
            $group ??= ['key' => $key, 'title' => $parsed['title'], 'layout' => $parsed['layout'],
                'sided' => false, 'axis_mode' => 'fitting', 'types' => [], 'ranges' => [], 'count' => 0, 'samples' => []];
            $group['types'][$p->family] = true;
            $group['ranges'][$p->family] = $range;
            $group['count']++;
            $score = count(array_unique($parsed['values']));
            if ($score > ($group['samples'][$bucket]['score'] ?? -1)) {
                $group['samples'][$bucket] = ['sku' => $p->code, 'name' => $p->name, 'base' => $p->base,
                    'lr' => $p->lr, 'add' => $p->addition, 'score' => $score];
            }
            unset($group);
        }
        foreach ($groups as $key => &$group) {
            $group['types'] = array_keys($group['types']);
            sort($group['types']);
            if (!isset($series[$key])) continue;
            $combined = [];
            foreach ($series[$key] as $rows) {
                foreach ($rows as $codes) $combined[] = $codes;
            }
            $sharedRange = $this->ranges($combined);
            foreach ($series[$key] as $type => $rows) {
                if (max(array_map('count', $rows)) < 2) continue;
                $range = $sharedRange ?? $this->ranges($rows);
                if (!$range) {
                    $group['blocked'] = true;
                    break;
                }
                $group['ranges'][$type] = $range;
            }
            if ($group['ranges'] && count($group['ranges']) !== count($group['types'])) $group['blocked'] = true;
            if ($group['ranges'] && empty($group['blocked'])) {
                $group['samples'] = [];
                foreach ($series[$key] as $type => $rows) {
                    foreach ($rows as $signature => $codes) {
                        [$base, $lr, $add] = json_decode($signature, true);
                        if (count($codes) !== 2 || $base === 'PLANO') continue;
                        natsort($codes);
                        foreach (array_values($codes) as $i => $code) {
                            $group['samples'][$i ? 'second' : 'first'] = ['sku' => $code, 'name' => $type,
                                'base' => $base, 'lr' => $lr, 'add' => $add];
                        }
                        if (count(array_unique(explode('/', $base))) > 1 || $group['layout'] !== 'pair') break 2;
                    }
                }
                if (!$group['samples']) $group['blocked'] = true;
            }
        }
        unset($group);
        return [$groups, $held, $selected, $suggestions];
    }

    private function questions(array $group): array
    {
        $questions = [];
        if ($group['layout'] === 'pair') {
            $questions['order'] = ['message' => 'Which power comes first in the Base field?',
                'options' => ['SC' => 'SPH / CYL', 'CS' => 'CYL / SPH'], 'sample' => reset($group['samples'])];
        }
        foreach ($group['samples'] as $bucket => $sample) {
            $scope = match ($bucket) {
                'Plus', 'Minus' => 'the '.$bucket.' prefix',
                'first', 'second' => 'the '.$bucket.' SKU block of each type',
                default => 'this product type',
            };
            $questions[$bucket] = ['message' => 'Which powers apply to '.$scope.'?',
                'options' => StockLensFamily::options($group['layout']), 'sample' => $sample];
        }
        return $questions;
    }

    public function review(CompanyContext $ctx, int $actor, array $input): array
    {
        return DB::transaction(function () use ($ctx, $actor, $input) {
            $company = $ctx->companyId;
            $apply = in_array($input['action'], ['confirm', 'correction_confirm'], true);
            $key = $input['family'] ?? null;
            $rules = DB::table(self::TABLE)->where('company_id', $company);
            if ($apply) $rules->lockForUpdate();
            $saved = $rules->get()->keyBy('family_key');
            [$groups, $held, $selected, $suggestions] = $this->discover($company, $apply, $key);
            $registered = $signatures = [];
            $lenses = DB::table('optical_lens_identities')->where('company_id', $company);
            if ($apply) $lenses->lockForUpdate();
            foreach ($lenses->select('product_id', 'spec_signature')->cursor() as $lens) {
                $registered[$lens->product_id] = $signatures[$lens->spec_signature] = true;
                unset($held[$lens->product_id]);
            }
            if (in_array($input['action'], ['correction_preview', 'correction_confirm'], true)) {
                return $suggestions->review($ctx, $actor, $input, $held);
            }
            $scope = static fn (array $g) => hash_hmac('sha256',
                json_encode([$ctx, $actor, $g], JSON_THROW_ON_ERROR), config('app.key'));
            if ($input['action'] === 'list') {
                $items = [];
                $excluded = count($held);
                $checks = [];
                foreach ($held as [$reason, $p]) {
                    $checks[$reason] ??= ['reason' => $reason, 'count' => 0, 'sku' => $p->code,
                        'name' => $p->name, 'type' => $p->family, 'base' => $p->base];
                    $checks[$reason]['count']++;
                }
                foreach ($groups as $id => $group) {
                    if (!empty($group['blocked'])) {
                        $excluded += $group['count'];
                        $checks[] = ['reason' => 'Unverified blocks for '.$group['title'], 'count' => $group['count']];
                        continue;
                    }
                    $group['scope'] = $scope($group);
                    $group['questions'] = $this->questions($group);
                    $group['saved'] = isset($saved[$id])
                        ? array_intersect_key(json_decode($saved[$id]->answers, true)['choices'], $group['questions']) : null;
                    $items[] = $group;
                }
                usort($items, fn ($a, $b) => $b['count'] <=> $a['count']);
                return ['families' => $items, 'excluded' => $excluded, 'checks' => array_values($checks),
                    'corrections' => $suggestions->review($ctx, $actor, $input, $held)];
            }

            $group = $groups[$key] ?? null;
            abort_if(!$group || !empty($group['blocked']), 409, 'This product family changed. Reload the catalogue.');
            abort_unless(hash_equals($scope($group), $input['scope'] ?? ''), 409, 'The family scope changed. Reload the catalogue.');
            $choices = $input['choices'] ?? [];
            $questions = $this->questions($group);
            if (count($questions) !== count($choices)) $this->invalid();
            foreach ($questions as $field => $q) {
                if (!isset($q['options'][$choices[$field] ?? ''])) $this->invalid();
            }
            if (($group['axis_mode'] ?? null) === 'fitting') {
                if ($choices['first'] === $choices['second']) {
                    throw ValidationException::withMessages(['choices' => 'The two blocks would overlap. Check the signs or defer this family.']);
                }
                $choices['axis'] = 'F';
            }
            ksort($choices);
            $definition = ['skill' => 'optical-register-sales', 'version' => 1, 'key' => $key, 'title' => $group['title'],
                'layout' => $group['layout'], 'types' => $group['types'], 'ranges' => $group['ranges'], 'choices' => $choices];
            if (isset($saved[$key])) {
                $stored = json_decode($saved[$key]->answers, true, flags: JSON_THROW_ON_ERROR);
                abort_if($stored != $definition, 409, 'This rule is already saved. Review the saved scope before making changes.');
            }
            $pending = $conflicts = $examples = [];
            $existing = $invalid = 0;
            $hash = hash_init('sha256', HASH_HMAC, config('app.key'));
            hash_update($hash, json_encode([$ctx, $actor, $definition, $saved[$key]->id ?? null], JSON_THROW_ON_ERROR));
            foreach ($selected as $json) {
                $p = json_decode($json);
                $parsed = StockLensFamily::parse($p);
                $parsed['bucket'] = $this->bucket($p, $parsed, $definition);
                $spec = StockLensFamily::spec($p, $parsed, $choices);
                hash_update($hash, $json);
                if (!$spec) { $invalid++; continue; }
                $sig = $spec['signature'];
                if (isset($registered[$p->id])) {
                    $existing++;
                    $signatures[$sig] = true;
                    continue;
                }
                if (isset($signatures[$sig]) || isset($pending[$sig])) {
                    $signatures[$sig] = true;
                    $conflicts[] = $p->code;
                    continue;
                }
                $pending[$sig] = $json;
            }
            foreach ($pending as $sig => $json) {
                $p = json_decode($json);
                if (isset($signatures[$sig])) {
                    $conflicts[] = $p->code;
                    unset($pending[$sig]);
                    continue;
                }
                hash_update($hash, $sig);
                $parsed = StockLensFamily::parse($p);
                $bucket = $parsed['bucket'] = $this->bucket($p, $parsed, $definition);
                if (!isset($examples[$bucket]) || $p->code === $group['samples'][$bucket]['sku']) {
                    $examples[$bucket] = ['sku' => $p->code, 'base' => $p->base, 'bucket' => $bucket]
                        + StockLensFamily::spec($p, $parsed, $choices)['canonical'];
                }
            }
            $result = ['ready' => count($pending), 'existing' => $existing, 'invalid' => $invalid,
                'conflicts' => count($conflicts), 'conflict_skus' => array_slice($conflicts, 0, 6),
                'examples' => array_values($examples)];
            hash_update($hash, json_encode($result, JSON_THROW_ON_ERROR));
            $digest = hash_final($hash);
            if (!$apply) return $result + ['digest' => $digest];
            abort_unless($pending && hash_equals($digest, $input['digest'] ?? ''), 409,
                'The preview changed. Check the products again before registering.');
            $ruleId = $saved[$key]->id ?? DB::table(self::TABLE)->insertGetId([
                'company_id' => $company, 'family_key' => $key, 'answers' => json_encode($definition, JSON_THROW_ON_ERROR),
                'confirmed_by' => $actor, 'branch_id' => $ctx->branchId, 'financial_year_id' => $ctx->financialYearId,
                'initial_count' => count($pending), 'preview_hash' => $digest, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $chunk = [];
            foreach ($pending as $json) {
                $chunk[] = $this->identity($company, $actor, $ruleId, $definition, json_decode($json));
                if (count($chunk) === 200) {
                    DB::table('optical_lens_identities')->insert($chunk);
                    $chunk = [];
                }
            }
            if ($chunk) DB::table('optical_lens_identities')->insert($chunk);
            return $result + ['registered' => count($pending)];
        });
    }

    /** Only match the approved type, layout and scope. New types require a fresh review. */
    public function onCreated(\App\Models\Product $product): void
    {
        $company = (int) $product->company_id;
        $actor = (int) auth()->id();
        if (!$actor || !$company || !$product->product_type_id || !$product->lr
            || !\Illuminate\Support\Facades\Schema::hasTable(self::TABLE)) return;
        $p = $this->catalogue->products($company)->where('p.id', $product->id)->first();
        // CYL blocks need their neighbours checked together. A lone inserted row cannot qualify.
        if (!$p || $p->lr === 'CYL' || !($parsed = StockLensFamily::parse($p))) return;
        $rule = DB::table(self::TABLE)->where('company_id', $company)->where('family_key', $parsed['key'])->first();
        if (!$rule) return;
        $ctx = app(\App\Services\Platform\CompanyContextResolver::class)->forActor(userId: $actor);
        if ($ctx->companyId !== $company || !app(\App\Ai\Knowledge\IndustryContextResolver::class)->isOptical($ctx)
            || app(\App\Ai\Services\AiFeatureGate::class)->isReadOnly($company)
            || !app(\App\Ai\Services\AiFeatureGate::class)->isMultimodalEnabledForCompany($company)
            || !app(\App\Services\Commercial\CommercialPermission::class)->allows('products-edit', $ctx, $actor)) return;
        app(\App\Services\Platform\CompanyContextResolver::class)->assertWriteAllowed($ctx, $actor);
        $definition = json_decode($rule->answers, true, flags: JSON_THROW_ON_ERROR);
        if ($definition['version'] !== 1 || $definition['skill'] !== 'optical-register-sales') return;
        DB::transaction(function () use ($company, $actor, $rule, $definition, $p) {
            $current = $this->catalogue->products($company)->where('p.id', $p->id)->lockForUpdate()->first();
            if (!$current || !($row = $this->identity($company, $actor, $rule->id, $definition, $current))) return;
            if (DB::table('optical_lens_identities')->where('company_id', $company)
                ->where(fn ($q) => $q->where('product_id', $current->id)->orWhere('spec_signature', $row['spec_signature']))
                ->lockForUpdate()->exists()) return;
            DB::table('optical_lens_identities')->insert($row);
        });
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['choices' => 'Choose one displayed answer for each question.']);
    }

    private function identity(int $company, int $actor, int $rule, array $definition, object $p): ?array
    {
        $parsed = StockLensFamily::parse($p);
        if (!$parsed || $parsed['key'] !== $definition['key']) return null;
        $parsed['bucket'] = $this->bucket($p, $parsed, $definition);
        $spec = StockLensFamily::spec($p, $parsed, $definition['choices']);
        if (!$spec) return null;
        return $spec['canonical'] + [
            'company_id' => $company, 'product_id' => $p->id, 'variant_id' => null, 'is_active' => true,
            'spec_signature' => $spec['signature'], 'created_at' => now(), 'updated_at' => now(),
            'raw_spec_json' => json_encode(['source' => StockLensFamily::SOURCE, 'actor_id' => $actor,
                'rule_id' => $rule, 'family_key' => $definition['key'], 'bucket' => $parsed['bucket'],
                'answers' => $definition['choices'], 'product' => $p], JSON_THROW_ON_ERROR),
        ];
    }
}
