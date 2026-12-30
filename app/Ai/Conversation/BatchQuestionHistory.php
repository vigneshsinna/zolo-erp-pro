<?php

declare(strict_types=1);

namespace App\Ai\Conversation;

use App\Ai\DTOs\AiPrincipal;
use Illuminate\Support\Facades\DB;

/** Task-local answers and server-only checkpoints. A revision never grants approval. */
final class BatchQuestionHistory
{
    public static function record(array &$state, array $question, string $answer, ?array $before = null, ?array $meta = null): void
    {
        $label = $answer;
        $options = $question['options'] ?? [];
        $selected = null;
        foreach ($options as $id => $option) {
            if ((!array_is_list($options) && strcasecmp((string) $id, $answer) === 0)
                || strcasecmp($option, $answer) === 0) {
                $selected = (string) $id;
                $label = $option;
                break;
            }
        }
        if (count($options) === 1 && in_array(mb_strtolower(trim($answer)), ['yes', 'use the default customer group', 'yes, use the default customer group'], true)) {
            $selected = (string) array_key_first($options);
            $label = reset($options);
        }
        if ($question['type'] === 'shared' && $selected === null) {
            $selected = match (mb_strtolower(trim($answer, " .!"))) {
                'yes', 'same', 'same customer', 'yes, same customer', 'ஆம்', 'ஆமாம்', 'aama', 'aamam', 'ama' => '0',
                'no', 'different', 'different customers', 'இல்லை', 'illai', 'illa' => '1',
                default => null,
            };
        }
        $extraMeta = $meta ? array_intersect_key($meta, array_flip(['source', 'memory_id', 'memory_scope', 'memory_key'])) : [];
        $state['question_history'][] = [
            'type' => $question['type'], 'field' => $question['field'] ?? null,
            'message' => $question['message'], 'answer' => $label,
            'affected_rows' => $question['affected_rows'] ?? [],
        ] + ($options ? ['options' => $options, 'selected_option' => $selected] : [])
            + array_intersect_key($question, ['instruction' => true, 'entity' => true, 'product_context' => true, 'memory_key' => true])
            + $extraMeta
            + ($before === null ? [] : ['before' => $before]);
    }

    public static function open(array $state, array $links): bool
    {
        if ($links || !empty($state['answers_submitted']) || !empty($state['waiting']) || !empty($state['paused'])
            || !empty($state['cancelled']) || isset($state['procurement']['link'])) return false;
        foreach ($state['dependencies'] as $dep) {
            if (isset($dep['proposal'])) return false;
        }
        return true;
    }

    public static function display(array $history, bool $open): array
    {
        return array_map(static function (array $entry) use ($open) {
            $entry['editable'] = $open && (in_array($entry['type'], ['shared', 'match', 'name', 'masters'], true)
                || isset($entry['before'])
                || ($entry['source'] ?? null) === 'answer_memory');
            unset($entry['before']);
            return $entry;
        }, $history);
    }

    private const OPTICAL_FIELDS = ['route', 'type_choice', 'verified_source', 'eyes', 'retry_stock', 'sku_search', 'product_search', 'custom_only', 'family_draft', 'deferred'];

    // Never restore customer IDs, row identity, approval metadata or alias consent from history.
    public static function before(array $state, array $q): ?array
    {
        if ($q['type'] === 'detail') {
            $key = $q['key'];
            if ((in_array($q['field'] ?? null, ['product_type', 'lab_route'], true) || !empty($q['sku_entry'])) && count($q['affected_rows'] ?? []) > 1) {
                $rows = [];
                foreach ($q['affected_rows'] as $number) {
                    $rowKey = 'row-'.($number - 1);
                    if (isset($state['rows'][$rowKey])) {
                        $rows[$rowKey] = array_intersect_key($state['rows'][$rowKey], array_flip(self::OPTICAL_FIELDS));
                    }
                }
                return ['routes' => $rows];
            }
            return $key === '' ? ['global' => $q['field']] : [
                'key' => $key, 'row' => array_intersect_key($state['rows'][$key], array_flip(self::OPTICAL_FIELDS)),
            ];
        }
        if ($q['type'] === 'fulfilment') {
            $rows = array_intersect_key($state['rows'], array_flip($state['recovery']['waiting']));
            return ['routes' => array_map(static fn ($row) => array_intersect_key($row, array_flip(self::OPTICAL_FIELDS)), $rows)];
        }
        if ($q['type'] === 'shortage') return ['procurement' => $state['procurement']];
        return null;
    }

    /** Rewind only dependent decisions. The caller first previews on a copy, then validates the replacement under lock. */
    public static function reopen(array &$state, int $index): array
    {
        $history = $state['question_history'];
        $entry = $history[$index];
        $orders = $entry['affected_rows'];
        $type = $entry['type'];
        $rows = array_fill_keys(array_map(static fn ($n) => 'row-'.($n - 1), $orders), true);
        $optical = isset($entry['before']);
        if (!empty($entry['memory_scope']) && !empty($entry['memory_key'])) {
            $state['memory_ignored'][$entry['memory_scope'].':'.$entry['memory_key']] = true;
        }
        unset($state['undo'], $state['undo_rows']);
        foreach (array_reverse($history, true) as $i => $prior) {
            $before = $prior['before'] ?? null;
            if (!$before) continue;
            if ($optical && $i < $index) continue;
            // Changing a customer does not change a verified reading on the source document.
            if (!$optical && in_array($prior['entity'] ?? '', ['source', 'prescription'], true)) continue;
            if (!$optical && ($type === 'masters' || (!isset($rows[$before['key'] ?? ''])
                && !array_intersect_key($rows, $before['routes'] ?? []) && !isset($before['procurement'])))) continue;
            if (isset($before['global'])) {
                unset($state[$before['global']]);
            } elseif (isset($before['procurement'])) {
                $state['procurement'] = $before['procurement'];
            } else {
                if (isset($before['routes']) && ($prior['type'] ?? null) === 'fulfilment') {
                    unset($state['route_choice'], $state['procurement'], $state['recovery']);
                    $state['procure_shortage'] = false;
                }
                foreach ($before['routes'] ?? [$before['key'] => $before['row']] as $key => $values) {
                    $fields = array_flip(self::OPTICAL_FIELDS);
                    $state['rows'][$key] = array_diff_key($state['rows'][$key], $fields) + array_intersect_key($values, $fields);
                    $state['rows'][$key]['revision']++;
                    unset($state['rows'][$key]['remember']);
                    self::syncMembers($state, $key);
                }
            }
            unset($history[$i]);
        }
        if ($optical) {
            $state['question_history'] = array_values($history);
            return $entry;
        }

        $members = $targets = [];
        foreach ($state['dependencies'] as $key => $dependency) {
            if ($dependency['entity'] !== 'customer' || !array_intersect_key($dependency['members'], $rows)) continue;
            abort_if(array_diff_key($dependency['members'], $rows), 409, 'Customer grouping has changed. Refresh the register.');
            $members += $dependency['members'];
            $targets[$key] = $dependency;
        }
        abort_unless($members && !array_diff_key($rows, $members), 409);
        $key = array_key_first($targets);
        unset($history[$index], $state['masters_deferred']);
        if ($type === 'masters') {
            foreach ($targets as $target => $dep) {
                abort_if(isset($dep['resource_id']), 409);
                unset($state['dependencies'][$target]['details']['customer_group_id']);
            }
            $entry['targets'] = array_map(static fn ($dep) => $dep['details']['name'] ?? '', $targets);
        } else {
            abort_if(count($targets) > 1 && $type !== 'shared', 409);
            foreach ($targets as $target => $dep) unset($state['dependencies'][$target]);
            if (count($targets) > 1) $key = preg_replace('/-row-\d+$/', '', $key);
            abort_if(isset($state['dependencies'][$key]), 409);
            $state['dependencies'][$key] = ['entity' => 'customer', 'members' => $members,
                'confirmed' => $type !== 'shared' && count($members) > 1];
            $entry['key'] = $key;
            foreach ($members as $row => $revision) {
                abort_if(in_array($state['rows'][$row]['state'], ['completed', 'cancelled'], true), 409);
                unset($state['rows'][$row]['customer_id'], $state['rows'][$row]['remember'], $state['rows'][$row]['deferred']);
                if ($type === 'shared' && count($targets) > 1) unset($state['rows'][$row]['corrected_name']);
                $state['rows'][$row]['state'] = 'resolving';
                $state['rows'][$row]['revision']++;
                self::syncMembers($state, $row);
            }
            foreach ($history as $i => $prior) {
                if (!array_intersect($orders, $prior['affected_rows'])) continue;
                if ($prior['type'] === 'masters') {
                    $remaining = array_values(array_diff($prior['affected_rows'], $orders));
                    if ($remaining) {
                        $history[$i]['affected_rows'] = $remaining;
                        $history[$i]['message'] = self::groupQuestion($remaining);
                        continue;
                    }
                } elseif (!in_array($prior['type'], ['match', 'customer_details', 'defer'], true)
                    && !($type === 'shared' && $prior['type'] === 'name')) continue;
                unset($history[$i]);
            }
        }
        $state['question_history'] = array_values($history);
        return $entry;
    }

    private static function syncMembers(array &$state, string $row): void
    {
        foreach ($state['dependencies'] as &$dep) {
            if (isset($dep['members'][$row])) $dep['members'][$row] = $state['rows'][$row]['revision'];
        }
    }

    private static function orderLabel(array $orders): string
    {
        return (count($orders) === 1 ? 'order ' : 'orders ').implode(', ', $orders);
    }

    private static function groupQuestion(array $orders): string
    {
        return 'Which customer group should I use for '.self::orderLabel($orders).'?';
    }

    /** Older tasks retain decisions without a transcript. Only report facts present in the saved state. */
    public static function savedDecisions(AiPrincipal $actor, array $view): array
    {
        $entries = $groups = $linked = [];
        foreach ($view['shared_customers'] as $customer) {
            if (!in_array($customer['status'], ['confirmed', 'linked', 'deferred'], true)) continue;
            $entries[] = [
                'type' => 'shared', 'message' => 'Rows '.implode(', ', $customer['orders']).' say “'.$customer['name'].'”. Is this the same customer?',
                'affected_rows' => $customer['orders'], 'options' => ['Yes', 'No'],
                'selected_option' => $customer['status'] === 'deferred' ? null : '0',
                'answer' => $customer['status'] === 'deferred' ? 'Deferred' : 'Same customer',
            ];
        }
        foreach ($view['extracted_orders'] as $row) {
            $number = $row['index'] + 1;
            if ($row['customer_id'] && $row['linked_customer']) {
                $id = $row['customer_id'];
                $group = $row['customer_key'] ?? $row['row_key'];
                $linked[$group] ??= ['type' => 'match', 'ocr_name' => $row['ocr_customer'], 'message' => $row['ocr_customer'],
                    'answer' => $row['linked_customer'].' #'.$id, 'affected_rows' => [],
                    'selected_option' => (string) $id, 'options' => [$id => $row['linked_customer'].' #'.$id, 'none' => 'None of these']];
                $linked[$group]['affected_rows'][] = $number;
            } elseif ($row['ocr_customer'] !== $row['customer']) {
                $prompt = $row['ocr_customer'] !== ''
                    ? "Which customer name should I use for order {$number} (sheet says “{$row['ocr_customer']}”)?"
                    : "What is the full customer name for order {$number}?";
                $entries[] = ['type' => 'name', 'message' => $prompt, 'answer' => $row['customer'], 'affected_rows' => [$number]];
            }
        }
        foreach ($linked as &$item) {
            sort($item['affected_rows']);
            $item['message'] = 'Which customer matches “'.$item['ocr_name'].'” on '.self::orderLabel($item['affected_rows']).'?';
            unset($item['ocr_name']);
        }
        unset($item);
        foreach ($view['missing_customers'] as $item) {
            if ($id = $item['details']['customer_group_id'] ?? null) {
                $groups[$id] = array_merge($groups[$id] ?? [], $item['orders']);
            }
        }
        if ($groups) {
            $names = DB::table('customer_groups')->where('company_id', $actor->companyId)
                ->where('is_active', true)->orderBy('id')->limit(25)->pluck('name', 'id')->all();
            foreach ($groups as $group => $numbers) {
                sort($numbers);
                $entries[] = ['type' => 'masters', 'message' => self::groupQuestion($numbers), 'affected_rows' => $numbers,
                    'answer' => ($names[$group] ?? 'Group').' #'.$group, 'selected_option' => (string) $group,
                    'options' => $names + [$group => 'Group #'.$group]];
            }
        }
        return array_map(static fn ($entry) => $entry + ['reconstructed' => true], array_merge($entries, array_values($linked)));
    }
}
