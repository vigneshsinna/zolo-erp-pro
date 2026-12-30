<?php

declare(strict_types=1);

namespace App\Ai\Requirements;

use App\Ai\Adapters\CustomerSetupPreviewAdapter;
use App\Ai\Contracts\ActionRequirementsProviderInterface;
use App\Ai\DTOs\ActionFieldRequirement;
use App\Ai\DTOs\WorkflowTaskContext;
use App\Ai\Registries\ActionCapabilityRegistry;
use App\Ai\Schemas\CreateCustomerInputSchema;
use App\Services\Tax\Gstin;
use App\Support\CustomerProfileValidator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CustomerSetupRequirementsProvider implements ActionRequirementsProviderInterface
{
    public const KEY = 'setup.customer.create.v1';

    public function actionKey(): string
    {
        return self::KEY;
    }

    public function requirements(WorkflowTaskContext $context, array $currentSlots = []): array
    {
        $requirements = [];
        $labels = app(\App\Ai\Skills\CustomerMasterSkill::class)->fieldLabels();
        $quickCreate = !empty($context->metadata['quick_create']);
        $mandatory = array_flip(CustomerProfileValidator::MANDATORY_FIELDS);

        foreach (array_keys((new CreateCustomerInputSchema())->rules()) as $field) {
            $label = $labels[$field] ?? ucfirst(str_replace('_', ' ', $field));
            $defaultResolver = match ($field) {
                'gst_registration_type' => static fn (): string => 'registered',
                'country' => static fn (): string => 'India',
                'state' => static function (WorkflowTaskContext $ctx, array $slots): ?string {
                    $taxNo = strtoupper(trim((string) ($slots['tax_no'] ?? '')));
                    return strlen($taxNo) >= 2 ? (Gstin::$states[substr($taxNo, 0, 2)] ?? null) : null;
                },
                default => null,
            };
            $requirements[] = new ActionFieldRequirement(
                fieldPath: $field,
                label: $label,
                requiredWhen: static function (array $slots) use ($field, $quickCreate, $mandatory): bool {
                    if ($field === 'name' || $field === 'customer_group_id') {
                        return true;
                    }
                    $regType = CustomerProfileValidator::resolveRegistrationType($slots);
                    if ($field === 'tax_no') {
                        return $regType !== 'unregistered' && !$quickCreate;
                    }
                    return !$quickCreate && isset($mandatory[$field]);
                },
                defaultPolicy: $defaultResolver,
            );
        }
        return $requirements;
    }

    public function validate(WorkflowTaskContext $context, array $resolvedInputs): array
    {
        try {
            $slots = Validator::make($resolvedInputs, (new CreateCustomerInputSchema())->rules())->validate();
            $regType = CustomerProfileValidator::resolveRegistrationType($resolvedInputs);
            if ($regType !== 'unregistered' && filled($slots['tax_no'] ?? null)) {
                $gstinError = Validator::make(['tax_no' => $slots['tax_no']], ['tax_no' => Gstin::rule()])->errors()->first('tax_no');
                if ($gstinError !== '') {
                    return ['tax_no' => $gstinError];
                }
            }
            $definition = app(ActionCapabilityRegistry::class)->get(self::KEY);
            $preview = app(CustomerSetupPreviewAdapter::class)->preview($definition, $slots + ['gst_registration_type' => $regType], $context->context);
            return $preview->preview['is_existing']
                ? ['name' => 'A matching customer already exists. Enter a different name or correct the GSTIN.']
                : [];
        } catch (ValidationException $error) {
            return array_map(fn (array $messages): string => $messages[0], $error->errors());
        }
    }
}
