<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Knowledge\BusinessWorkflowPlanner;

/** Translate optical review evidence into typed inputs. A product master is never stock evidence. */
final class OpticalOrderIntake implements BatchSourceCheck
{
    public function assertCurrent(AiPrincipal $actor, \App\Models\AiMediaProcessingTask $task, object $proposal, array $definition): void
    {
        app(\App\Ai\Multimodal\Services\OpticalRegisterSales::class)
            ->assertOrderCurrent($actor, $task, $proposal, $definition);
    }

    public function project(array $definition, array &$state, array &$checks, array $transactions): array
    {
        abort_unless($definition['module'] === 'optical', 403);
        $rows = $shared = $receipts = $deferred = [];
        foreach ($state['dependencies'] as $id => $dependency) {
            if ($dependency['entity'] !== 'customer') continue;
            foreach ($dependency['members'] as $key => $revision) {
                if (!empty($dependency['deferred'])) $deferred[$key] = true;
                if (!empty($dependency['confirmed']) && count($dependency['members']) > 1) {
                    $shared[$key]['customer_id'] = $id;
                }
                if (isset($dependency['proposal'], $dependency['resource_id'])) {
                    $receipts[$key]['customer_id'] = $dependency['proposal']['id'];
                }
            }
        }
        foreach ($state['rows'] as $key => $row) {
            $check = $checks[$key] ?? [];
            $tx = $transactions[$key] ?? null;
            $lab = ($row['route'] ?? $state['route'] ?? 'stock') !== 'stock';
            $facts = ['customer_id' => $row['customer_id'] ?? null];
            if (!$lab && isset($check['check'])) {
                $facts += ['lines' => $check['preview']['lines'],
                    'warehouse_id' => $check['preview']['warehouse']['id'], 'verified_stock' => $check['demand'],
                    'validated_document' => $check['check']];
            }
            $hold = match (true) {
                $tx !== null => match ($tx['status']) {
                    'completed' => $lab ? 'waiting_for_fulfilment' : 'persisted',
                    'pending' => 'prepared',
                    'approved' => 'approved',
                    default => 'requires_reconciliation',
                },
                !empty($state['cancelled']) => 'cancelled',
                !empty($row['deferred']) || isset($deferred[$key]) => 'deferred',
                !empty($state['paused']) => 'paused',
                isset($check['awaiting_receipt']) => 'waiting_for_fulfilment',
                isset($check['exception']) => 'failed',
                $lab && isset($check['check']) => 'waiting_for_fulfilment',
                default => null,
            };
            if ($tx) {
                if (!empty($tx['receipt'])) {
                    $receipts[$key]['draft'] = $tx['id'];
                }
                if (isset($state['order_claims'][$key])) {
                    $state['order_claims'][$key]['status'] = $tx['status'];
                }
            }
            $rows[$key] = ['revision' => $row['revision'], 'facts' => $facts,
                'requested' => ['verified_stock' => !empty($state['procure_shortage']) && isset($check['awaiting_receipt'])],
                'observations' => $check['input'] ?? [], 'proposal' => $tx['id'] ?? null,
                'shared' => $shared[$key] ?? [],
                'receipts' => $receipts[$key] ?? [], 'hold' => $hold,
                'reason' => $check['exception'] ?? $check['issue'] ?? null];
        }
        $plan = app(BusinessWorkflowPlanner::class)->compose($definition, $rows);
        foreach ($plan['outcomes'] as $key => $status) {
            if ($status !== 'ready' && $status !== 'waiting_for_fulfilment') unset($checks[$key]['check']);
        }
        $state['composition'] = $plan;

        return array_count_values($plan['outcomes']);
    }
}
