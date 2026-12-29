<?php

declare(strict_types=1);

namespace App\Ai\Requirements;

use App\Ai\Adapters\CustomerUpdatePreviewAdapter;
use App\Ai\Contracts\ActionRequirementsProviderInterface;
use App\Ai\DTOs\ActionFieldRequirement;
use App\Ai\DTOs\WorkflowTaskContext;
use App\Ai\Registries\ActionCapabilityRegistry;
use App\Ai\Schemas\UpdateCustomerInputSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CustomerUpdateRequirementsProvider implements ActionRequirementsProviderInterface
{
    public const KEY = 'setup.customer.update.v1';

    public function actionKey(): string
    {
        return self::KEY;
    }

    public function requirements(WorkflowTaskContext $context, array $currentSlots = []): array
    {
        $requirements = [];
        $labels = app(\App\Ai\Skills\CustomerMasterSkill::class)->fieldLabels();
        foreach (array_keys((new UpdateCustomerInputSchema())->rules()) as $field) {
            $label = $labels[$field] ?? ucfirst(str_replace('_', ' ', $field));
            $requirements[] = new ActionFieldRequirement(
                fieldPath: $field,
                label: $label,
                requiredWhen: fn (): bool => $field === 'customer_id',
            );
        }

        return $requirements;
    }

    public function validate(WorkflowTaskContext $context, array $resolvedInputs): array
    {
        try {
            $slots = Validator::make($resolvedInputs, (new UpdateCustomerInputSchema())->rules())->validate();
            $definition = app(ActionCapabilityRegistry::class)->get(self::KEY);
            app(CustomerUpdatePreviewAdapter::class)->preview($definition, $slots, $context->context);

            return [];
        } catch (ValidationException $error) {
            return array_map(fn (array $messages): string => $messages[0], $error->errors());
        }
    }
}
