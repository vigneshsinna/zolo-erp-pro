<?php

declare(strict_types=1);

namespace App\Services\Optical;

use Illuminate\Support\Collection;

/** Scores rank suggestions only. Only a unique, deterministic match can supply an ID. */
final class OpticalNameMatcher
{
    private const TYPE_NAMES = ['prog' => 'progressive'];

    /**
     * @param 'customer'|'product_type'|'brand' $entity
     * @param list<int> $approved
     * @return array{id: ?int, status: string, candidates: list<array{id: int, name: string, city: string, reason: string, score: float}>}
     */
    public static function resolve(string $text, Collection $pool, string $entity = 'customer', array $approved = []): array
    {
        $key = OpticalRegisterRules::key($text);
        $customer = $entity === 'customer';
        $exact = $aliases = $similar = [];
        if ($key !== '' && mb_strlen($key) <= 120) {
            foreach ($pool as $item) {
                $name = OpticalRegisterRules::key($item->name);
                $city = $customer ? OpticalRegisterRules::key($item->city ?? '') : '';
                $id = (int) $item->id;
                $candidate = ['id' => $id, 'name' => $item->name, 'city' => $item->city ?? ''];
                if ($key === $name || ($city !== '' && $key === $name.' '.$city)) {
                    $exact[$id] = $candidate + ['reason' => 'Exact name', 'score' => 1.0];
                } elseif (in_array($id, $approved, true)) {
                    $aliases[$id] = $candidate + ['reason' => 'Previously approved', 'score' => 1.0];
                } elseif ($entity === 'product_type' && (self::TYPE_NAMES[$key] ?? null) === $name) {
                    $exact[$id] = $candidate + ['reason' => 'Optical abbreviation', 'score' => 1.0];
                } elseif (!$exact && !$aliases) {
                    $score = self::similarity($key, $name, $city, !$customer);
                    if ($score !== null) {
                        $similar[$id] = $candidate + ['reason' => 'Similar spelling', 'score' => round($score, 3)];
                    }
                }
            }
        }
        if (count($exact) === 1 && !$aliases) {
            return ['id' => array_key_first($exact), 'status' => 'exact', 'candidates' => []];
        }
        uasort($similar, static fn ($a, $b) => $b['score'] <=> $a['score'] ?: $a['id'] <=> $b['id']);
        $choices = ($exact + $aliases) ?: $similar;
        return ['id' => null, 'status' => $choices ? 'needs_confirmation' : 'unmatched',
            'candidates' => array_values($choices)];
    }

    private static function similarity(string $key, string $name, string $city, bool $type): ?float
    {
        if ($name === '' || mb_strlen($name) > 160 || preg_replace('/\D/', '', $key) !== preg_replace('/\D/', '', $name)) {
            return null;
        }
        $location = false;
        if (!$type) {
            // A locality or suffix on its own supplies no business-name evidence.
            if ($key === $city || str_ends_with($name, ' '.$key) || str_ends_with($key, ' '.$name)) {
                return null;
            }
            if ($city !== '' && str_ends_with($key, ' '.$city)) {
                $key = mb_substr($key, 0, -mb_strlen($city) - 1);
                if (str_ends_with($name, ' '.$city)) {
                    $name = mb_substr($name, 0, -mb_strlen($city) - 1);
                }
                $location = true;
            }
            $left = explode(' ', $key);
            $right = explode(' ', $name);
            while (count($left) > 1 && count($right) > 1 && end($left) === end($right)) {
                array_pop($left);
                array_pop($right);
                $location = true;
            }
            $key = implode('', $left);
            $name = implode('', $right);
        } else {
            // Protect short design and coating codes even inside longer type names.
            $codes = static fn ($s) => array_values(array_filter(explode(' ', $s), fn ($v) => mb_strlen($v) <= 3));
            if ($codes($key) !== $codes($name)) {
                return null;
            }
        }
        $size = max(mb_strlen($key), mb_strlen($name));
        if (mb_strlen($key) < 0.5 * $size || mb_strlen($name) < 0.5 * $size) {
            return null;
        }
        if (min(mb_strlen($key), mb_strlen($name)) < ($type ? 5 : 4)) {
            return null;
        }
        $grams = static function (string $value): array {
            $characters = mb_str_split($value);
            $result = [];
            for ($i = 2, $n = count($characters); $i < $n; $i++) {
                $result[$characters[$i - 2].$characters[$i - 1].$characters[$i]] = true;
            }
            return $result;
        };
        $a = $grams($key);
        $b = $grams($name);
        $dice = 2 * count(array_intersect_key($a, $b)) / (count($a) + count($b));
        // PHP's levenshtein counts bytes. Use character trigrams alone for non-ASCII names.
        $score = preg_match('/[^\x00-\x7f]/', $key.$name)
            ? $dice : 0.8 * (1 - levenshtein($key, $name) / $size) + 0.2 * $dice;
        // These cutoffs govern recall only. Neither threshold can trigger a binding.
        $minimum = match (true) {
            $type => 0.78,
            $location && $dice >= 0.20 => 0.49,
            default => 0.70,
        };
        if ($score < $minimum) {
            return null;
        }
        return min(0.99, $score + ($location ? 0.08 : 0));
    }
}
