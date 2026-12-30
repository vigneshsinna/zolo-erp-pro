<?php

declare(strict_types=1);

namespace App\Ai\Skills;

final class OpticalPrescription implements IndustryRequirement
{
    /** Normalize a register cell without changing the extraction or supplying a missing sign. */
    public static function reading(?string $raw): ?string
    {
        if ($raw === null) return null;
        $value = strtr(trim($raw), ['−' => '-', '－' => '-', '＋' => '+']);
        $value = preg_replace('/^([+-])\s+/u', '$1', $value);
        if (preg_match('/^(?:PL|PLANO)$/iD', $value)) return '0.00';
        if (preg_match('/^([+-]?)(\d{1,2})(\d{2})$/D', $value, $m)) {
            $value = $m[1].(int) $m[2].'.'.$m[3];
        }
        if (preg_match('/^[+-]?0{1,2}(?:\.0{1,2})?$/D', $value)) return '0.00';
        return $value;
    }

    public static function signOptions(?string $value): array
    {
        if (!preg_match('/^[+-]?(\d{1,2})(?:\.(\d{1,2}))?$/D', (string) $value, $m)) return [];
        $amount = (int) $m[1].'.'.str_pad($m[2] ?? '', 2, '0');
        if ($amount === '0.00' || (float) $amount > 50) return [];
        return ['+'.$amount => '+'.$amount, '-'.$amount => '-'.$amount];
    }

    public static function signedPower(string $value): bool
    {
        return abs((float) $value) <= 50 && preg_match('/^(?:[+-]\d{1,2}(?:\.\d{1,2})?|0(?:\.0{1,2})?)$/D', $value) === 1;
    }

    public function evidence(array $observations, array $verifiedFacts): ?array
    {
        $eyes = $observations['eyes'] ?? [];
        if (!$eyes || !isset($verifiedFacts['validated_document']) || array_diff(array_keys($eyes), ['RE', 'LE'])) {
            return null;
        }
        $powers = [];
        foreach ($eyes as $side => $line) {
            foreach (['sph', 'cyl'] as $field) {
                $value = (string) ($line[$field] ?? '');
                if (!self::signedPower($value)) {
                    return null;
                }
                $powers[$side][$field] = $value;
            }
        }

        return $powers;
    }
}
