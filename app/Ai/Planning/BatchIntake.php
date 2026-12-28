<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use App\Ai\DTOs\AiPrincipal;
use Illuminate\Support\Str;

/** Intake precedes a reviewed process. It can collect evidence but grants no action. */
final class BatchIntake
{
    public static function enabled(int $companyId): bool
    {
        return config('erp_ai.guided_workflows', false)
            && config('erp_ai.conversation_enabled', false)
            && in_array((string) $companyId, config('erp_ai.guided_companies', []), true);
    }

    /** Source positions are stable within one immutable extraction, including unnumbered entries. */
    public function begin(AiPrincipal $principal, string $source, array $rows, string $instruction): array
    {
        if (!self::enabled($principal->companyId) || !$rows || count($rows) > 100
            || !preg_match('/^\s*(?:please\s+)?(?:process|prepare|draft|create)\b/i', $instruction)
            || preg_match('/\b(?:only|do not|don.t|without|read.only)\b/i', $instruction)) {
            return [];
        }
        $children = [];
        foreach (array_keys($rows) as $index) {
            $children['row-'.$index] = ['id' => (string) Str::uuid(), 'revision' => 1, 'state' => 'resolving'];
        }

        $dependencies = [];
        foreach (['customer', 'supplier', 'product'] as $entity) {
            foreach ($rows as $index => $row) {
                $name = trim((string) ($row[$entity] ?? ''));
                if ($name === '' && ($entity !== 'customer' || array_key_exists('supplier', $row))) {
                    continue;
                }
                if ($name === '') {
                    $dependencies['unknown-'.$index] = ['entity' => 'customer', 'members' => ['row-'.$index => 1]];
                    continue;
                }
                // Group candidates only. A repeated name is not proof of a shared identity.
                $key = $entity.'-'.hash('sha256', mb_strtolower(preg_replace('/\s+/u', ' ', $name)));
                $dependencies[$key]['entity'] = $entity;
                $dependencies[$key]['members']['row-'.$index] = 1;
            }
        }

        return ['intake' => [
            'source' => $source, 'version' => 1,
            'goal' => preg_match('/\b(?:invoices?|bills?)\b/i', $instruction) ? 'invoice' : 'process',
            'rows' => $children, 'dependencies' => $dependencies,
            'waiting' => [],
        ]];
    }
}
