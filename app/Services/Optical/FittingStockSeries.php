<?php

declare(strict_types=1);

namespace App\Services\Optical;

/**
 * Check unsigned CYL catalogues with two repeating blocks of powers.
 * Sequence is a consistency check only. Never derive a power or sign from a SKU.
 */
final class FittingStockSeries
{
    private array $series = [];

    public function __construct(private ?StockLensCorrections $corrections = null) {}

    public function add(object $product): void
    {
        $layout = str_contains((string) $product->base, '/') ? 'pair' : 'cylinder';
        $this->series[$layout][$product->family ?? ''][] = $product;
    }

    /** Each power is an unsigned magnitude in hundredths. */
    private function magnitude(string $value): ?int
    {
        if (!preg_match('/^(\d{1,2})(?:\.(\d{1,2}))?$/D', $value, $m)) return null;
        $n = 100 * (int) $m[1] + (int) str_pad($m[2] ?? '', 2, '0');
        return $n > 0 && $n <= 5000 ? $n : null;
    }

    private function check(array $rows, bool $paired): ?array
    {
        $numbers = $start = [];
        $prefix = null;
        foreach ($rows as $p) {
            if (!preg_match('/^(.*?)(\d{1,9})$/D', $p->code, $m)) return null;
            $prefix ??= $m[1];
            if ($prefix !== $m[1] || isset($numbers[(int) $m[2]])) return null;
            $numbers[(int) $m[2]] = $p;
        }
        ksort($numbers);
        $first = array_key_first($numbers);
        $last = array_key_last($numbers);
        if ($last - $first + 1 !== count($numbers)) return null;

        $anchor = $numbers[$first]->base;
        $steps = array_map($this->magnitude(...), explode('/', (string) $anchor));
        if (count($steps) !== ($paired ? 2 : 1) || in_array(null, $steps, true)) return null;
        foreach ($numbers as $no => $p) {
            if ($p->base === $anchor) $start[] = $no;
        }
        if (count($start) !== 2) return null;
        $range = ['prefix' => $prefix, 'first' => [$first, $start[1] - 1], 'second' => [$start[1], $last]];
        $accepted = $issues = $grid = [];
        foreach (['first', 'second'] as $block) {
            [$lo, $hi] = $range[$block];
            $x = $y = 0;
            $seen = [];
            for ($i = $lo; $i <= $hi; $i++) {
                $p = $numbers[$i];
                $v = array_map($this->magnitude(...), explode('/', (string) $p->base));
                if (count($v) !== count($steps)) return null;
                if ($v[0] === $steps[0] && (!$paired || $v[1] === ($y + 1) * $steps[1])) {
                    if ($x === 1) return null;
                    $x = 0;
                    $y++;
                }
                $x++;
                if ($paired && $this->corrections) {
                    $grid[$i] = [$x * $steps[0], $y * $steps[1]];
                }
                // Hold BOTH rows when a damaged value repeats an apparently valid one.
                $signature = implode('/', $v);
                $repeat = isset($seen[$signature]);
                if ($repeat && isset($accepted[$seen[$signature]])) {
                    unset($accepted[$seen[$signature]]);
                    $issues[$seen[$signature]] = 'Repeated power in the same block';
                }
                $seen[$signature] = $p->id;
                $matches = $v[0] === $x * $steps[0] && (!$paired || $v[1] === $y * $steps[1]);
                if (!$matches && $x <= 2) return null;
                $issue = match (true) {
                    in_array(null, $v, true) => 'Invalid power format',
                    !$matches => 'Power breaks the sequence. Check the decimal point',
                    $repeat => 'Repeated power in the same block',
                    !StockLensFamily::parse($p) => 'Check the name and product attributes',
                    default => null,
                };
                if ($issue) $issues[$p->id] = $issue;
                else $accepted[$p->id] = $block;
            }
            if ($x < 2 || !$y || !in_array($block, $accepted, true)) return null;
        }
        if ($grid && $issues) {
            $this->corrections->inspectPairs($numbers, $range, $grid, $issues);
        }
        return [$range, $accepted, $issues];
    }

    public function reviewedRows(): \Generator
    {
        foreach ($this->series as $layout => $families) {
            foreach ($families as $rows) {
                [$range, $accepted, $issues] = $this->check($rows, $layout === 'pair') ?? [null, [], []];
                foreach ($rows as $p) {
                    yield [$p, $accepted[$p->id] ?? null, $range, $issues[$p->id] ?? 'Unverified SKU block'];
                }
            }
        }
    }
}
