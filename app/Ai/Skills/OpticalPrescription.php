<?php

declare(strict_types=1);

namespace App\Ai\Skills;

final class OpticalPrescription implements IndustryRequirement
{
    public static function signedPower(string $value): bool
    {
        return preg_match('/^(?:[+-]\d{1,2}(?:\.\d{1,2})?|0(?:\.0{1,2})?)$/D', $value) === 1;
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
