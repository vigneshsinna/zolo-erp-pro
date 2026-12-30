<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Services\Optical\OpticalCatalogService;
use App\Services\Optical\OpticalRegisterRules;
use App\Services\Optical\OpticalSpecNormalizer;
use App\Services\Platform\CompanyContext;
use Illuminate\Support\Facades\DB;

/** Rank catalogue suggestions without relaxing stock prescriptions or lab eligibility. */
final class OpticalSkuMatcher
{
    public function __construct(
        private OpticalCatalogService $catalog,
        private OpticalBaseProducts $bases,
        private OpticalRegisterRules $rules,
    ) {}

    public function choices(CompanyContext $context, int $customer, string $eye, array $line, bool $stock, bool $lab): array
    {
        $text = trim((string) ($line['query'] ?? ''));
        if ($text === '') return [];
        $spec = OpticalSpecNormalizer::normalizeSpec(array_intersect_key($line, array_flip([
            'sph', 'cyl', 'axis', 'addition', 'dia', 'base_curve',
        ])), true)['canonical'];
        $matches = [];
        $lookup = function (string $query) use (&$matches, $context, $customer, $eye, $spec, $line, $stock, $lab) {
            if ($stock) {
                foreach ($this->catalog->saleCandidates($context, $query, $eye[0], $spec, $customer, suggest: true) as $item) {
                    $matches['stock:'.$item['id']] = [
                        'code' => $item['code'], 'label' => implode(' · ', array_filter([
                            $item['code'], 'Stock', $item['name'], $item['spec']['coating'], $item['unit'],
                        ])),
                    ];
                }
            }
            if ($lab) {
                $search = ['query' => $query] + array_diff_key($line, array_flip(['product_id', 'product_type_id']));
                foreach ($this->bases->candidates($context, $customer, $eye, $search, suggest: true) as $item) {
                    $matches['base:'.$item['id']] = [
                        'code' => $item['code'], 'label' => implode(' · ', array_filter([
                            $item['code'], 'Lab base', $item['name'], $item['lr'],
                            filled($item['base']) ? 'Base '.$item['base'] : null,
                            filled($item['addition']) ? 'ADD '.$item['addition'] : null,
                            filled($item['dia']) ? 'Ø '.$item['dia'].' mm' : null,
                        ])),
                    ];
                }
            }
        };
        $lookup($text);
        $exact = array_filter($matches, static fn ($item) => strcasecmp($text, $item['code']) === 0);
        if ($exact) return $exact;
        // An inactive or incompatible code must never be treated as a family name.
        if (DB::table('products')->where('company_id', $context->companyId)->where('code', $text)->exists()) return [];
        if (!$matches) {
            $types = $this->rules->resolveType($context, $text, $this->rules->typePool($context));
            foreach (array_slice($types['candidates'], 0, 3) as $type) $lookup($type['name']);
            if (!$matches) {
                $tokens = array_filter(explode(' ', OpticalRegisterRules::key($text)), fn ($v) => mb_strlen($v) >= 3);
                foreach (array_slice(array_unique($tokens), 0, 3) as $token) {
                    if (strcasecmp($token, $text) !== 0) $lookup($token);
                }
            }
        }
        // A typo in a code or family can still leave a useful prefix or suffix.
        // Keep the optical constraints in the original lookups and only offer close spellings.
        if (!$matches && mb_strlen($text) >= 5 && preg_match('/^[a-z0-9 -]+$/iD', $text)) {
            $length = max(3, intdiv(strlen($text), 2));
            foreach (array_unique([substr($text, 0, $length), substr($text, -$length)]) as $part) {
                $lookup($part);
            }
            foreach ($matches as $key => $item) {
                $distance = levenshtein(strtolower($text), strtolower($item['code']));
                foreach (explode(' · ', $item['label']) as $word) {
                    $distance = min($distance, levenshtein(strtolower($text), strtolower(substr($word, 0, strlen($text)))));
                }
                if ($distance > max(1, intdiv(strlen($text), 5))) unset($matches[$key]);
            }
        }
        $finish = trim((string) ($line['finish'] ?? ''));
        foreach ($matches as &$item) {
            $item['rank'] = (stripos($item['code'], $text) === 0 ? 2 : 0)
                + ($finish !== '' && mb_stripos($item['label'], $finish) !== false ? 1 : 0);
        }
        unset($item);
        uasort($matches, static fn ($a, $b) => $b['rank'] <=> $a['rank']);
        return array_slice($matches, 0, 6, true);
    }
}
