<?php

declare(strict_types=1);

namespace App\Ai\Conversation;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Skills\CustomerMasterSkill;
use Illuminate\Validation\ValidationException;

/** Convert one question's free-text reply to validated draft inputs, never an approval. */
final class BatchQuestionInstruction
{
    public function __construct(private WorkflowDialogue $dialogue, private CustomerMasterSkill $customers) {}

    public function resolve(AiPrincipal $actor, ?string $thread, array $q, string $message): array
    {
        $text = trim($message);
        $type = $q['type'];
        $rows = $q['affected_rows'] ?? [];
        if (preg_match('/\b(?:approve|reject|post|execute|submit|delete)\b/iu', $text)) {
            $this->clarify('Use the review controls to submit or approve a draft.');
        }
        if (preg_match_all('/\b(?:row|order)\s*#?\s*(\d+)\b/iu', $text, $mentions)
            && array_diff($mentions[1], $rows)) {
            $this->clarify('That order belongs to another question. Open its question to change it.');
        }
        if (preg_match('/^(?:please )?(?:defer|skip|leave)(?: this| it)?(?: for (?:now|later))?[.!]?$/iuD', $text)) {
            return $type === 'customer_details' ? ['defer' => true] : ['answer' => 'defer'];
        }
        if ($type === 'shared') {
            if (preg_match('/^(?:yes[, ]+)?(?:the )?same customer[,: ]+(?:use (?:the )?name |named |rename (?:it )?to )([^,;\n]+)$/iuD', $text, $m)
                && !preg_match('/\b(?:and|but|except|instead|order|row)\b/iu', $m[1])) {
                return ['answer' => 'Yes', 'names' => [$rows[0] => trim($m[1])]];
            }
            // A complete, explicitly numbered list also works without a provider.
            $parts = preg_split('/[,;\n]+\s*(?=(?:order|row)\s*#?\d)/iu', $text);
            if (count($parts) === count($rows)) {
                $names = [];
                foreach ($parts as $part) {
                    if (!preg_match('/^(?:order|row)\s*#?(\d+)\s*(?:[:=]|\bis\b)\s*([^,;\n]+)$/iuD', $part, $m)
                        || preg_match('/\b(?:and|but|except|instead|order|row|skip|defer)\b/iu', $m[2])) break;
                    $names[(int) $m[1]] = trim($m[2]);
                }
                if (!array_diff($rows, array_keys($names))
                    && count(array_unique(array_map('mb_strtolower', $names))) === count($rows)) {
                    return ['answer' => 'No', 'names' => $names];
                }
            }
            if (preg_match('/^(?:please )?(?:keep (?:them|these|these orders) separate|(?:these are |they are )?(?:two )?(?:different|separate) customers|split (?:them|these orders)|no)[.!]?$/iuD', $text)) {
                return ['answer' => 'No'];
            }
            if (preg_match('/^(?:please )?(?:yes|same customer|(?:they are |these are )?the same customer|merge (?:them|these orders))[.!]?$/iuD', $text)) {
                return ['answer' => 'Yes'];
            }
        }
        if ($type === 'customer_details') {
            if (preg_match('/^\+?\d{7,15}$/D', $text)) return ['fields' => ['phone_number' => $text]];
            if (preg_match('/^(?:please )?(?:(?:set|update|change) )?(?:phone|mobile|city|email|address|name|whatsapp|gstin)\b/iu', $text)
                && !preg_match('/\b(?:row|order|skip|defer|except|instead|not)\b/iu', $text)) {
                $fields = $this->customers->parseDetails($text);
                if ($fields) return ['fields' => $fields];
            }
        }
        if (in_array($type, ['match','name'], true)
            && preg_match('/^(?:please )?(?:rename (?:it|this customer) to|(?:change|set|correct) (?:the )?(?:customer )?name to)\s+([^,;\n]+)$/iuD', $text, $m)) {
            return ['names' => [$rows[0] => trim($m[1])]];
        }
        if (($q['entity'] ?? '') === 'prescription') {
            $value = \App\Ai\Skills\OpticalPrescription::reading(preg_replace('/^(?:use|set to)\s+/i', '', $text));
            if (\App\Ai\Skills\OpticalPrescription::signedPower($value)) return ['answer' => $value];
            $this->clarify('Enter the signed value from this cell, for example −0.50 or +0.50.');
        }
        // A provider may never select a suggested identity by inference, even with one candidate.
        if (!empty($q['sku_entry']) && preg_match('/^(?:use\s+)?sku[:\s]+(.{1,80})$/iuD', $text, $typed)) {
            return ['answer' => 'sku:'.trim($typed[1])];
        }
        if (isset($q['product_context']) && (!empty($q['options']) || !empty($q['sku_entry']))) {
            $choice = preg_replace('/^(?:please )?(?:use|choose|select|confirm)\s+(?:SKU\s+)?#?/iu', '', $text);
            $skuMatches = array_keys(array_filter($q['codes'] ?? [], fn ($code) => strcasecmp($choice, (string) $code) === 0));
            if (count($skuMatches) === 1) return ['answer' => (string) $skuMatches[0]];
            foreach ($q['options'] as $id => $label) {
                if (strcasecmp($choice, $label) === 0 || strcasecmp($choice, (string) $id) === 0) {
                    return ['answer' => (string) $id];
                }
            }
            $this->clarify('Choose a displayed option or enter a SKU or family in the product search field.');
        }
        $identity = $type === 'match' || ($q['field'] ?? '') === 'product_type';
        if ($identity || $type === 'masters') {
            $choice = preg_replace('/^(?:please )?(?:use|choose|select|confirm|link(?: to)?)\s+(?:(?:customer|product type|group)\s+)?#?/iu', '', $text);
            if (isset($q['options']['none']) && preg_match('/^(?:none of these|none of them|no match|neither)[.!]?$/iuD', $choice)) {
                return ['answer' => 'none'];
            }
            foreach ($q['options'] as $id => $label) {
                if (strcasecmp($choice, $label) === 0 || strcasecmp(ltrim($choice, '#'), (string) $id) === 0) {
                    return ['answer' => (string) $id];
                }
            }
        }
        if ($type === 'detail' && !$q['options'] && preg_match('/^(?:use |set (?:it )?to )?([+-]?[\d.]+|\d{4}-\d\d-\d\d)$/iD', $text, $m)) {
            return ['answer' => $m[1]];
        }

        if (!$thread) $this->clarify();
        $plan = $this->dialogue->questionPlan($actor, $thread, $text, $q);
        if (empty($plan['ops'])) $this->clarify($plan['reply'] ?? null);
        $fields = $names = [];
        $answer = null;
        foreach ($plan['ops'] as $op) {
            $row = $op['row'];
            $value = trim($op['value']);
            if ($row && !in_array($row, $rows, true)) $this->clarify('Specify an order shown in this question.');
            if ($op['type'] === 'defer_item' && count($plan['ops']) === 1) {
                if (!preg_match('/\b(?:skip|defer|later)\b/iu', $text)) $this->clarify();
                return $type === 'customer_details' ? ['defer' => true] : ['answer' => 'defer'];
            }
            if ($value === '') $this->clarify();
            if ($op['type'] === 'answer_question' && $answer === null) {
                if ($identity) $this->clarify('Confirm a displayed match with its full label or ID, or enter a corrected name.');
                $answer = $value;
            } elseif ($op['type'] === 'update_draft_fields' && $type === 'customer_details') {
                $field = $op['field'];
                if (!in_array($field, $this->customers->allowedFields(), true) || $field === 'customer_group_id'
                    || isset($fields[$field])) $this->clarify();
                $fields[$field] = $value;
            } elseif ($op['type'] === 'update_draft_fields' && $op['field'] === 'name'
                && in_array($type, ['shared','match','name'], true)) {
                $row = $row ?: $rows[0];
                if (isset($names[$row])) $this->clarify();
                $names[$row] = $value;
            } elseif ($op['type'] === 'correct_row' && count($plan['ops']) === 1
                && $type === 'detail' && $op['field'] === $q['field'] && !$q['options']) {
                $answer = $value;
            } else {
                $this->clarify();
            }
        }
        if ($type === 'customer_details') {
            if (!$fields || $answer !== null) $this->clarify('Which customer details should I change?');
            return compact('fields');
        }
        if ($names) {
            if ($type === 'shared') {
                $split = count($names) === count($rows) && count(array_unique(array_map('mb_strtolower', $names))) === count($rows);
                if ($split && ($answer === null || strcasecmp($answer, 'No') === 0)) {
                    foreach ($rows as $number) {
                        if (!preg_match('/\b(?:order|row)\s*#?\s*'.$number.'\b/iu', $text)) $this->clarify();
                    }
                    return ['answer' => 'No', 'names' => $names];
                }
                if (count($names) !== 1 || !in_array(mb_strtolower($answer ?? ''), ['yes','same customer'], true)) {
                    $this->clarify('Should these orders share one name, or what name belongs to each order?');
                }
                return ['answer' => 'Yes', 'names' => $names];
            }
            if (count($names) !== 1 || $answer !== null) $this->clarify();
            return compact('names');
        }
        if ($answer === null) $this->clarify();
        return compact('answer');
    }

    private function clarify(?string $message = null): never
    {
        throw ValidationException::withMessages(['instruction' => $message ?: 'What should I change for the orders in this question?']);
    }
}
