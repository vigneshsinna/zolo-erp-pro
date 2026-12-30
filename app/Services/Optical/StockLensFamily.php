<?php

declare(strict_types=1);

namespace App\Services\Optical;

use Illuminate\Validation\ValidationException;

/** Recognize only verified catalogue layouts. No prescription or model input enters this parser. */
final class StockLensFamily
{
    public const SOURCE = 'stock_family_v1';

    public static function parse(object $p): ?array
    {
        if (!$p->family || !$p->code || $p->type !== 'standard' || $p->is_variant || $p->is_batch || $p->is_imei
            || !preg_match('/^\d{1,2}(?:\.\d{1,2})?$/D', (string) $p->addition)) return null;

        $type = trim($p->family);
        $suffix = "{$p->base}-{$p->addition}-{$p->lr}";
        if (!str_starts_with($p->name, $p->code.'-') || !str_ends_with($p->name, $suffix)) return null;
        $label = substr($p->name, strlen($p->code) + 1, -strlen($suffix));
        if (!preg_match('/^(.+)-(Plus|Minus)?$/uD', $label, $m)) return null;
        $word = $m[2] ?? '';
        $label = $m[1];
        $values = explode('/', (string) $p->base);
        foreach ($values as $value) {
            if ($value === 'PLANO' && count($values) === 1) continue;
            if (!preg_match('/^\d{1,2}(?:\.\d{1,2})?$/D', $value) || (float) $value <= 0 || (float) $value > 50) return null;
        }
        $axis = $side = null;
        $layout = 'sphere';
        $title = $type;
        if (preg_match('/^(\d{1,3})(?:-([RL]))?$/D', (string) $p->lr, $m)) {
            $axis = $m[1];
            $side = $m[2] ?? null;
            if ($type !== $label || !str_ends_with($type, '-'.$axis.'°') || (int) $axis > 180
                || count($values) > 2 || $p->base === 'PLANO') return null;
            $layout = count($values) === 2 ? 'pair' : 'cylinder';
            $title = implode('-', array_slice(explode('-', $type), 0, 2));
        } elseif ($p->lr === 'CYL' && $type === $label && !$word && (float) $p->addition === 0.0
            && count($values) <= 2 && $p->base !== 'PLANO') {
            $layout = count($values) === 2 ? 'pair' : 'cylinder';
            $title = explode('-', $type)[0].($layout === 'pair' ? ' SPH / CYL' : ' CYL only');
        } elseif ($word || count($values) !== 1) {
            return null;
        } elseif (in_array($p->lr, ['R', 'L'], true)) {
            $side = $p->lr;
            if ($label !== $type) $title .= ' ('.$label.')';
        } elseif ($p->lr === 'SPH' && $type === $label && (float) $p->addition === 0.0) {
            $title = explode('-', $type)[0].' SPH';
        } elseif ($p->lr !== 'SP' || $type !== $label) {
            return null;
        }
        if (!in_array($p->lr, ['SPH', 'CYL'], true) && (float) $p->addition <= 0) return null;
        $key = hash('sha256', json_encode([$title, $layout, (bool) $word, $side !== null, $axis !== null,
            $axis === null && !$side ? $p->lr : null], JSON_THROW_ON_ERROR));
        $bucket = $word ?: 'power';
        return compact('key', 'title', 'layout', 'bucket', 'side', 'axis', 'values');
    }

    public static function options(string $layout): array
    {
        return match ($layout) {
            'pair' => ['++' => 'SPH +  /  CYL +', '+-' => 'SPH +  /  CYL −',
                '-+' => 'SPH −  /  CYL +', '--' => 'SPH −  /  CYL −'],
            'cylinder' => ['+' => 'SPH 0.00  /  CYL +', '-' => 'SPH 0.00  /  CYL −'],
            'sphere' => ['+' => 'SPH +  /  CYL 0.00', '-' => 'SPH −  /  CYL 0.00'],
        };
    }

    public static function spec(object $p, array $parsed, array $answers): ?array
    {
        if (!isset($parsed['bucket'])) return null;
        $fitting = $p->lr === 'CYL';
        if ($fitting && (!in_array($parsed['bucket'], ['first', 'second'], true)
            || ($answers['axis'] ?? null) !== 'F')) return null;
        $signs = $answers[$parsed['bucket']] ?? null;
        if (!$signs || !isset(self::options($parsed['layout'])[$signs])) return null;
        $v = $parsed['values'];
        $sph = $cyl = '0.00';
        if ($parsed['layout'] === 'pair') {
            if (!in_array($answers['order'] ?? null, ['SC', 'CS'], true)) return null;
            if ($answers['order'] === 'CS') $v = array_reverse($v);
            $sph = $signs[0].$v[0];
            $cyl = $signs[1].$v[1];
        } elseif ($parsed['layout'] === 'cylinder') {
            $cyl = $signs.$v[0];
        } elseif ($v[0] !== 'PLANO') {
            $sph = $signs.$v[0];
        }
        try {
            return OpticalSpecNormalizer::normalizeSpec([
                'lens_family' => $p->family, 'sph' => $sph, 'cyl' => $cyl, 'axis' => $parsed['axis'],
                'lr' => $parsed['side'], 'addition' => ($p->lr === 'SPH' || $fitting) ? null : $p->addition,
                'dia' => $p->dia,
            ], requireClinicalAxis: !$fitting);
        } catch (ValidationException) {
            return null;
        }
    }
}
