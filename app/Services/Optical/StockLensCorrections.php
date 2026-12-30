<?php

declare(strict_types=1);

namespace App\Services\Optical;

use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;

/** One catalogue scan. Only the server constructs proposals, from current company data. */
final class StockLensCorrections
{
    public const TABLE = 'optical_stock_corrections';

    private const LABELS = [
        'decimal' => ['Shifted decimals', 'Use the missing first value between matching powers in this row?'],
        'end' => ['Last power in a row', 'Extend the last two recorded steps to the end of each row? Check these against the stock list.'],
        'separator' => ['Mixed decimal separators', 'Use the second value from the surrounding row? The same malformed text can represent different powers.'],
        'name' => ['Incomplete name', 'Rebuild the matching name from the SKU, product type and recorded powers?'],
        'plano' => ['Conflicting PLANO names', 'Use the assigned product type for matching? The name conflicts with the type. Verify the coating against the original list.'],
    ];

    private array $proposals = [];
    private array $spheres = [];
    private array $plano = [];
    private array $mismatches = [];

    public static function source(object $p): string
    {
        return hash('sha256', json_encode($p, JSON_THROW_ON_ERROR));
    }

    /** Keep the original product untouched. A changed source invalidates its approval. */
    public static function effective(object $p, ?object $approval): object
    {
        if (!$approval) return $p;
        if (!hash_equals($approval->source_hash, self::source($p))) {
            $p->stale_correction = true;
            return $p;
        }
        $decision = json_decode($approval->decision, true, flags: JSON_THROW_ON_ERROR);
        $p->base = $decision['base'];
        $p->name = $decision['name'];
        $p->correction_id = $approval->id;
        $p->original_name = $decision['original'];
        return $p;
    }

    private static function value(int $hundredths): string
    {
        return rtrim(rtrim(sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100), '0'), '.');
    }

    private function propose(string $pattern, object $p, string $base, array $evidence, ?object $peer = null): void
    {
        if (isset($p->correction_id) || isset($p->stale_correction)) return;
        $target = clone $p;
        $target->base = $base;
        $target->name = "{$p->code}-{$p->family}-{$base}-{$p->addition}-{$p->lr}";
        if (!StockLensFamily::parse($target)) return;
        $this->proposals[$pattern][$p->id] = [
            'source' => self::source($p), 'sku' => $p->code, 'type' => $p->family,
            'original' => $p->name, 'recorded' => $p->base, 'name' => $target->name,
            'base' => $base, 'evidence' => $evidence, 'peer' => $peer?->code,
        ];
    }

    /** Only complete two-block grids qualify. Verify nearby anchors without chaining proposals. */
    public function inspectPairs(array $rows, array $range, array $grid, array $issues): void
    {
        foreach (['first', 'second'] as $block) {
            [$lo, $hi] = $range[$block];
            $anchors = $positions = [];
            for ($i = $lo; $i <= $hi; $i++) {
                $p = $rows[$i];
                [$x, $y] = $grid[$i];
                if (!StockLensFamily::parse($p)) continue;
                [$a, $b] = explode('/', $p->base);
                if (self::value($x) === $a && self::value($y) === $b) {
                    $anchors[$i] = $p;
                    $positions[$p->base] = $p;
                }
            }
            for ($i = $lo; $i <= $hi; $i++) {
                $p = $rows[$i];
                if (!isset($issues[$p->id]) || isset($anchors[$i])) continue;
                [$x, $y] = $grid[$i];
                [$a, $b] = explode('/', $p->base);
                $first = self::value($x);
                $second = self::value($y);
                $base = $first.'/'.$second;
                $end = $i === $hi || $grid[$i + 1][1] !== $y;
                $label = "{$p->code}-{$p->family}-{$p->base}-{$p->addition}-{$p->lr}";
                if ($p->name !== $label) {
                    if ($base !== $p->base || mb_strlen(trim((string) $p->name)) > 1) continue;
                    $pattern = 'name';
                } elseif ($a === '0.'.$first && $b === $second && $x % 100 === 0) {
                    $pattern = $end ? 'end' : 'decimal';
                } elseif ($a === $first && preg_match('/^\d+,\d{1,2}$/D', $b)) {
                    $pattern = 'separator';
                } else {
                    continue;
                }
                // Two adjacent damaged cells may share the same pair of intact neighbours.
                $left = isset($anchors[$i - 1]) ? $i - 1 : $i - 2;
                $right = isset($anchors[$i + 1]) ? $i + 1 : $i + 2;
                if ($end) {
                    $left = $i - 2;
                    $right = $i - 1;
                }
                if (!isset($anchors[$left], $anchors[$right])
                    || $grid[$left][1] !== $y || $grid[$right][1] !== $y) continue;
                $evidence = [];
                foreach ([$left, $right] as $j) $evidence[] = $rows[$j]->code.' · '.$rows[$j]->base;
                $this->propose($pattern, $p, $base, $evidence, $positions[$p->base] ?? null);
            }
        }
    }

    public function observeSphere(object $p, bool $valid): void
    {
        if ($p->lr !== 'SP' || !preg_match('/^(.*?)(\d{1,9})$/D', (string) $p->code, $m)) return;
        $n = (int) $m[2];
        $this->spheres[$m[1]][$n] = $p;
        if ($p->base !== 'PLANO') return;
        if ($valid && !isset($p->correction_id)) $this->plano[$p->family][$p->addition] = $p;
        elseif (preg_match('/^'.preg_quote($p->code, '/').'-(.+)-PLANO-'.preg_quote((string) $p->addition, '/').'-SP$/D', $p->original_name ?? $p->name, $label)
            && $p->family && $p->family !== $label[1]) {
            $this->mismatches[$m[1]][$p->family][$label[1]][$n] = $p;
        }
    }

    /** Require an existing counterpart under the printed type AND an adjacent matching ADD run. */
    private function inspectPlano(): void
    {
        foreach ($this->mismatches as $prefix => $types) {
            foreach ($types as $family => $labels) {
                foreach ($labels as $label => $rows) {
                    ksort($rows);
                    $length = count($rows);
                    if ($length < 2 || array_key_last($rows) - array_key_first($rows) + 1 !== $length) continue;
                    $evidence = [];
                    $power = null;
                    foreach ($rows as $n => $p) {
                        $next = $this->spheres[$prefix][$n + $length] ?? null;
                        $same = $this->plano[$label][$p->addition] ?? null;
                        if (!$next || !$same || $next->family !== $family || $next->addition !== $p->addition
                            || $next->base === 'PLANO' || !StockLensFamily::parse($next)
                            || isset($this->plano[$family][$p->addition])) continue 2;
                        $power ??= $next->base;
                        if ($power !== $next->base) continue 2;
                        $evidence[$n] = [$same->name, $next->name];
                    }
                    foreach ($rows as $n => $p) $this->propose('plano', $p, $p->base, $evidence[$n]);
                }
            }
        }
    }

    public function review(CompanyContext $ctx, int $actor, array $input, array $held): array
    {
        $this->inspectPlano();
        $groups = [];
        foreach ($this->proposals as $pattern => $proposals) {
            $rows = array_intersect_key($proposals, $held);
            if (!$rows) continue;
            [$title, $question] = self::LABELS[$pattern];
            $groups[$pattern] = compact('pattern', 'title', 'question') + [
                'count' => count($rows), 'peers' => count(array_filter(array_column($rows, 'peer'))),
            ];
        }
        if ($input['action'] === 'list') return array_values($groups);
        $pattern = $input['pattern'];
        abort_unless(isset($groups[$pattern]), 409, 'The suggestions changed. Reload the catalogue.');
        $rows = array_intersect_key($this->proposals[$pattern], $held);
        $digest = hash_hmac('sha256', json_encode([$ctx, $actor, $groups[$pattern], $rows], JSON_THROW_ON_ERROR), config('app.key'));
        if ($input['action'] === 'correction_preview') {
            return $groups[$pattern] + ['rows' => array_values($rows), 'digest' => $digest];
        }
        abort_unless($input['action'] === 'correction_confirm' && ($input['confirmed'] ?? false) === true
            && hash_equals($digest, $input['digest'] ?? ''), 409, 'The correction preview changed. Review it again.');

        // Offsets are bound to this ordered preview. The client may only remove proposals.
        $ids = array_keys($rows);
        foreach ($input['skip'] ?? [] as $offset) {
            abort_unless(is_int($offset) && isset($ids[$offset]), 422, 'Unknown correction.');
            unset($rows[$ids[$offset]]);
        }
        abort_unless($rows, 422, 'Select a correction to save.');
        foreach (array_chunk($rows, 150, true) as $batch) {
            $records = [];
            foreach ($batch as $id => $decision) {
                $records[] = [
                    'company_id' => $ctx->companyId, 'product_id' => $id, 'pattern' => $pattern,
                    'source_hash' => $decision['source'], 'decision' => json_encode($decision, JSON_THROW_ON_ERROR),
                    'confirmed_by' => $actor, 'branch_id' => $ctx->branchId, 'financial_year_id' => $ctx->financialYearId,
                    'preview_hash' => $digest, 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            DB::table(self::TABLE)->insert($records);
        }
        return ['approved' => count($rows)];
    }
}
