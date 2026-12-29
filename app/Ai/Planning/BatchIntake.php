<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use App\Ai\DTOs\AiPrincipal;
use Illuminate\Support\Str;

/** Intake precedes a reviewed process. It can collect evidence but grants no action. */
final class BatchIntake
{
    public const ORDER = 'sales_order.create.v1';

    public static function action(array $intake): string
    {
        return ($intake['goal'] ?? '') === 'sales_order' ? self::ORDER : 'sales_invoice.create.v1';
    }

    /** Only explicit user instructions may add a purchasing goal to a sales register. */
    public static function requestsShortage(string $instruction): bool
    {
        return (bool) preg_match('/^(?:please )?(?:create|prepare|draft) sales orders?(?: for (?:these|the) customers)?[.,;]? if stock is insufficient,? (?:prepare|draft) (?:a )?(?:purchase order|po) for (?:the )?shortage[.]?$/iD',
            preg_replace('/\s+/', ' ', trim($instruction)));
    }

    public static function orderOnly(string $instruction): bool
    {
        if (self::requestsShortage($instruction)) return true;

        return preg_match('/\borders?\b/i', $instruction) && !preg_match('/\b(?:invoices?|bills?|purchase)\b/i', $instruction);
    }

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
        $orderOnly = self::orderOnly($instruction);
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
            'source' => $source, 'version' => 1, 'procure_shortage' => self::requestsShortage($instruction),
            'goal' => preg_match('/\b(?:invoices?|bills?)\b/i', $instruction) ? 'invoice' : ($orderOnly ? 'sales_order' : 'process'),
            'rows' => $children, 'dependencies' => $dependencies,
            'waiting' => [],
        ]];
    }
}
