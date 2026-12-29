<?php

declare(strict_types=1);

namespace App\Ai\Conversation;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Planning\BatchIntake;
use App\Ai\Services\CanonicalActionPayload;
use App\Ai\Skills\RuntimeSkillRegistry;
use App\Ai\Skills\StockShortage;

/** Keep the decision on the original task. A choice never posts a warehouse movement. */
final class FulfilmentDialogue
{
    public function __construct(
        private readonly StockShortage $stock,
        private readonly RuntimeSkillRegistry $registry,
    ) {}

    public function project(AiPrincipal $actor, array &$state, array &$checks, array $transactions): ?array
    {
        $snapshot = $this->stock->observe($actor, $state, $checks, $transactions);
        if (!$snapshot) {
            unset($state['route_choice'], $state['recovery']);
            return null;
        }
        $snapshot['date'] = $state['date'];
        $paths = $this->registry->recoveryOptions($actor, BatchIntake::ORDER, 'verified_stock', $snapshot);
        $labels = $revisions = [];
        foreach ($paths as $id => $path) {
            $labels[$id] = $path['steps'][0]['label'].($path['preferred'] ? ' (preferred)' : '');
            $revisions[$id] = $path['revision'];
        }
        // Several paths can share the first step. Keep their answers unambiguous.
        $counts = array_count_values(array_map('mb_strtolower', $labels));
        foreach ($labels as $id => $label) {
            if ($counts[mb_strtolower($label)] > 1) {
                $labels[$id] = implode(' → ', array_column($paths[$id]['steps'], 'label')).' ('.$id.')';
            }
        }
        $revision = CanonicalActionPayload::hash([$snapshot, $revisions]);
        $state['recovery'] = ['revision' => $revision, 'waiting' => $snapshot['waiting'], 'paths' => $paths];
        $selected = $state['route_choice'] ?? null;
        if (($selected['revision'] ?? null) !== $revision) unset($state['route_choice']);
        $path = $paths[$state['route_choice']['id'] ?? ''] ?? null;
        $message = $paths
            ? 'How should I resolve the stock shortage? '.implode(' or ', $labels).'.'
            : 'No eligible fulfilment route is available for this shortage. Review stock and access in ERP.';
        if ($path) {
            $message = 'Selected route — '.implode(' → ', array_column($path['steps'], 'label'))
                .'. Use the governed ERP workflow for this route. Reopen the register after the stock movement.';
            $first = $path['requirements'][$path['steps'][0]['id']] ?? [];
            $required = array_column(array_filter($first['fields'] ?? [], fn ($field) => $field['required']), 'label');
            if ($required) $message .= ' Review '.implode(', ', $required).'.';
            if (!empty($first['sources'])) $message .= ' Available from '.implode(', ', $first['sources']).'.';
        } else {
            foreach ($paths as $option) {
                if (isset($option['steps'][0]['notice'])) $message .= ' '.$option['steps'][0]['notice'];
            }
        }
        foreach ($snapshot['waiting'] as $key) {
            unset($checks[$key]['exception'], $checks[$key]['check']);
            $checks[$key]['awaiting_receipt'] = true;
            $checks[$key]['issue'] = $message;
        }
        return ['message' => $message, 'waiting' => $snapshot['waiting'], 'items' => $snapshot['lines'],
            'options' => $path ? [] : $labels, 'revision' => $revision, 'selected' => $path,
            'status' => $path ? 'awaiting_fulfilment' : ($paths ? 'choose_route' : 'unavailable')];
    }
}
