<?php

declare(strict_types=1);

namespace App\Ai\Services;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\WorkflowTaskContext;
use App\Ai\Planning\BatchIntake;
use App\Ai\Registries\ActionRequirementsRegistry;
use App\Ai\Requirements\CustomerSetupRequirementsProvider;
use Illuminate\Validation\ValidationException;

final class ActionReadinessService
{
    public function __construct(private ActionRequirementsRegistry $registry, private ActionSecurity $security) {}

    public function inspect(AiPrincipal $actor, string $key, array $slots, ?string $thread = null, bool $minimal = false): array
    {
        $provider = $this->registry->get($key);
        $allowed = $key === CustomerSetupRequirementsProvider::KEY
            && in_array((string) $actor->companyId, config('erp_ai.quick_customer_companies', []), true);
        $context = new WorkflowTaskContext($actor, $this->security->context($actor), threadId: $thread,
            metadata: ['quick_create' => $minimal && $allowed]);
        $required = $optional = $fields = [];
        foreach ($provider->requirements($context, $slots) as $field) {
            $path = $field->fieldPath;
            $fields[$path] = $field->label;
            // Validate a local copy with the same ERP defaults used by the task evaluator.
            if (blank(data_get($slots, $path))) {
                $default = $field->resolveDefault($context, $slots);
                if (filled($default)) data_set($slots, $path, $default);
            }
            if (blank(data_get($slots, $path))) {
                if ($field->isRequired($slots, $context)) {
                    $required[$path] = $field->label;
                } else {
                    $optional[$path] = $field->label;
                }
            }
            if ($field->isList && is_array($slots[$path] ?? null)) {
                foreach ($slots[$path] as $i => $line) {
                    foreach ($field->itemRequirements as $child) {
                        $childPath = "{$path}.{$i}.{$child->fieldPath}";
                        $fields[$childPath] = $child->label;
                        $lineSlots = (array) $line + $slots;
                        if (blank(data_get($line, $child->fieldPath))) {
                            $default = $child->resolveDefault($context, $lineSlots);
                            if (filled($default)) {
                                data_set($slots, $childPath, $default);
                                continue;
                            }
                            $label = 'Line '.((int) $i + 1).' '.$child->label;
                            if ($child->isRequired($lineSlots, $context)) {
                                $required[$childPath] = $label;
                            } else {
                                $optional[$childPath] = $label;
                            }
                        }
                    }
                }
            }
        }
        $invalid = $required ? [] : $provider->validate($context, $slots);
        if (in_array($key, [CustomerSetupRequirementsProvider::KEY, \App\Ai\Requirements\SupplierSetupRequirementsProvider::KEY], true)) {
            $regex = \App\Support\CustomerProfileValidator::PHONE_REGEX;
            if (filled($slots['phone_number'] ?? null) && !preg_match($regex, trim((string) $slots['phone_number']))) {
                $invalid['phone_number'] = 'Provide a phone number with 7 to 15 digits.';
            }
            if (filled($slots['wa_number'] ?? null) && !preg_match($regex, trim((string) $slots['wa_number']))) {
                $invalid['wa_number'] = 'Provide a WhatsApp number with 7 to 15 digits.';
            }
        }
        return [
            'skill' => app(\App\Ai\Skills\RequirementSkills::class)->forAction($key)->id,
            'ready_to_stage' => !$required && !$invalid, 'missing_required' => array_keys($required),
            'missing_optional' => array_keys($optional),
            'missing_optional_labels' => array_values($optional),
            'invalid_fields' => $invalid,
            'fields' => $fields, 'quick_create_allowed' => $allowed,
            'next_action' => $required ? 'Provide '.implode(', ', $required).'.'
                : ($invalid ? implode(' ', $invalid) : 'Prepare a proposal for human review.'),
        ];
    }

    public function enforce(AiPrincipal $actor, string $key, array $slots, ?string $thread, bool $minimal = false): void
    {
        if (!BatchIntake::enabled($actor->companyId) || !$this->registry->has($key)) {
            return;
        }
        $check = $this->inspect($actor, $key, $slots, $thread, $minimal);
        if (!$check['ready_to_stage']) {
            throw ValidationException::withMessages($check['invalid_fields'] ?: ['requirements' => $check['next_action']]);
        }
    }
}
