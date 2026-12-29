<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Ai\Capabilities\CapabilityCatalog;
use App\Ai\Capabilities\CapabilityExposurePolicy;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\DTOs\AiTurnScope;
use InvalidArgumentException;

/**
 * Loads and validates code-governed runtime skills against CapabilityCatalog.
 * Rejects duplicate IDs, invalid versions, forbidden operations, and unknown mandatory keys.
 */
final class RuntimeSkillRegistry
{
    /** @var array<string, RuntimeSkill>|null */
    private ?array $skills = null;

    /**
     * @param ?list<array<string, mixed>> $rawSkills
     */
    public function __construct(
        private readonly CapabilityCatalog $catalog,
        private readonly CapabilityExposurePolicy $exposurePolicy,
        private readonly ?array $rawSkills = null,
    ) {}

    /** @return array<string, RuntimeSkill> */
    public function all(): array
    {
        if ($this->skills !== null) {
            return $this->skills;
        }

        $entries = $this->rawSkills ?? (array) config('ai_runtime_skills.skills', []);
        $indexed = [];

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new InvalidArgumentException('Runtime skill definition must be an array.');
            }

            $id = trim((string) ($entry['id'] ?? ''));
            $version = $entry['version'] ?? null;
            $owner = trim((string) ($entry['owner'] ?? ''));
            $operations = array_values(array_map('strtolower', array_map('strval', (array) ($entry['operations'] ?? []))));
            $candidateKeys = array_values(array_unique(array_map('strval', (array) ($entry['candidate_keys'] ?? []))));
            $instructions = trim((string) ($entry['instructions'] ?? ''));
            $fallback = trim((string) ($entry['fallback'] ?? ''));
            $requiresNewBinding = (bool) ($entry['requires_new_binding'] ?? false);
            $requiredProfile = isset($entry['required_profile']) && is_string($entry['required_profile']) && $entry['required_profile'] !== ''
                ? $entry['required_profile']
                : null;

            if ($id === '' || isset($indexed[$id])) {
                throw new InvalidArgumentException("Duplicate or empty runtime skill ID [{$id}].");
            }
            if (!is_int($version) || $version < 1) {
                throw new InvalidArgumentException("Runtime skill [{$id}] requires a positive integer version.");
            }
            if (!in_array($owner, ['php', 'workflow', 'agent', 'media'], true)) {
                throw new InvalidArgumentException("Runtime skill [{$id}] has unsupported owner [{$owner}].");
            }
            foreach ($operations as $op) {
                if (in_array($op, AiTurnScope::FORBIDDEN_OPERATIONS, true) || !in_array($op, AiTurnScope::VALID_OPERATIONS, true)) {
                    throw new InvalidArgumentException("Runtime skill [{$id}] declares forbidden or invalid operation [{$op}].");
                }
            }
            if ($requiresNewBinding && $candidateKeys !== []) {
                throw new InvalidArgumentException("Runtime skill [{$id}] requiring a new binding must not declare active candidate keys.");
            }

            if ($requiredProfile !== null && !isset(config('ai_runtime_skills.industry_modules', [])[$requiredProfile])) {
                throw new InvalidArgumentException("Unknown profile for runtime skill [{$id}].");
            }
            if ($candidateKeys !== [] && count($operations) !== 1) {
                throw new InvalidArgumentException("Tool-bearing skill [{$id}] requires exactly one operation.");
            }
            $expectedOp = count($operations) === 1 ? $operations[0] : null;
            foreach ($candidateKeys as $key) {
                if ($this->catalog->find($key, $expectedOp) === null) {
                    throw new InvalidArgumentException("Runtime skill [{$id}] references unknown capability key [{$key}].");
                }
            }

            $indexed[$id] = new RuntimeSkill(
                id: $id,
                version: $version,
                owner: $owner,
                operations: $operations,
                candidateKeys: $candidateKeys,
                instructions: $instructions,
                fallback: $fallback,
                requiresNewBinding: $requiresNewBinding,
                requiredProfile: $requiredProfile,
            );
        }

        return $this->skills = $indexed;
    }

    public function composition(AiPrincipal $actor, string $action, string $channel = 'rest',
        ?\App\Ai\Infrastructure\McpClientGrant $grant = null): array
    {
        return (new CapabilityComposition($this->exposurePolicy))
            ->discover($this, $actor, $action, $channel, $grant);
    }

    /** Match currently permitted transitions to scoped stock observations. No actions run here. */
    public function recoveryOptions(AiPrincipal $actor, string $goal, string $output, array $snapshot,
        string $channel = 'rest', ?\App\Ai\Infrastructure\McpClientGrant $grant = null): array
    {
        $definition = $this->composition($actor, $goal, $channel, $grant);
        $context = app(\App\Ai\Services\ActionSecurity::class)->context($actor);
        $industry = app(\App\Ai\Knowledge\IndustryContextResolver::class)->resolve($context);
        $options = [];
        if (empty($snapshot['lines']) || !is_array($snapshot['lines']) || empty($snapshot['warehouse'])
            || !is_string($snapshot['date'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $snapshot['date'])
            || !checkdate((int) substr($snapshot['date'], 5, 2), (int) substr($snapshot['date'], 8), (int) substr($snapshot['date'], 0, 4))) return [];
        $ids = array_column($snapshot['lines'], 'product_id');
        if (count($ids) > 200 || count($ids) !== count($snapshot['lines'])
            || !\App\Models\Warehouse::where(['company_id' => $context->companyId, 'branch_id' => $context->branchId,
                'is_active' => true, 'id' => $snapshot['warehouse']])->exists()
            || \App\Models\Product::where(['company_id' => $context->companyId, 'is_active' => true])
                ->whereIn('id', $ids)->count() !== count($ids)) return [];
        foreach ($snapshot['lines'] as $line) {
            if (!is_numeric($line['qty'] ?? null) || !is_finite((float) $line['qty']) || $line['qty'] <= 0) return [];
        }
        $requirements = app(\App\Ai\Registries\ActionRequirementsRegistry::class);
        $task = new \App\Ai\DTOs\WorkflowTaskContext($actor, $context);
        foreach ($definition['paths'][$output] ?? [] as $id => $steps) {
            $observations = [];
            foreach ($steps as $step) {
                if ($requirements->has($step['action'])) {
                    foreach ($requirements->get($step['action'])->requirements($task) as $field) {
                        if (!$field->sensitive) $observations[$step['id']]['fields'][] = [
                            'path' => $field->fieldPath, 'type' => $field->dataType, 'label' => $field->label,
                            'required' => $field->isRequired([], $task),
                        ];
                    }
                }
                if (!isset($step['condition'])) continue;
                $match = app($step['condition'])->inspect($context, $industry, $snapshot);
                if ($match === null) continue 2;
                $observations[$step['id']] = ($observations[$step['id']] ?? []) + $match;
            }
            $fields = array_flip(['id', 'action', 'label', 'from', 'to', 'skill', 'version', 'register_route', 'notice']);
            $options[$id] = [
                'steps' => array_map(fn ($step) => array_intersect_key($step, $fields), $steps),
                'requirements' => $observations,
                'preferred' => ($industry['settings']['fulfilment_preference'] ?? null) === $steps[0]['id'],
                'revision' => \App\Ai\Services\CanonicalActionPayload::hash([$definition['hash'], $steps, $observations, $snapshot]),
            ];
        }
        return $options;
    }

    /** Bind only a live, complete provider path. An explicit request cannot widen eligibility. */
    public function bindRecovery(array $definition, string $output, string $action, callable $supports): array
    {
        unset($definition['alternatives'][$output], $definition['route_revision'][$output]);
        // A static adapter cannot attest snapshot-dependent conditions. Leave those for live discovery.
        $paths = array_filter($definition['paths'][$output] ?? [], fn ($steps) => $steps[0]['action'] === $action
            && !array_column($steps, 'condition') && $supports($steps));
        if (count($paths) === 1) {
            $definition['alternatives'][$output] = $action;
            $definition['route_revision'][$output] = \App\Ai\Services\CanonicalActionPayload::hash(reset($paths));
        }
        return $definition;
    }

    public function get(string $id): RuntimeSkill
    {
        $all = $this->all();
        if (!isset($all[$id])) {
            throw new InvalidArgumentException("Unknown runtime skill [{$id}].");
        }

        return $all[$id];
    }

    /**
     * Intersect skill candidate keys with live exposure policy, profile, and channel.
     *
     * @return list<string>
     */
    public function resolveAuthorizedTools(
        RuntimeSkill $skill,
        AiPrincipal $principal,
        string $channel = 'sdk',
        bool $opticalEnabled = false,
        ?array $restrictToKeys = null,
    ): array {
        if ($skill->requiresNewBinding || $skill->candidateKeys === []) {
            return [];
        }
        if ($principal->turnScope && (($principal->turnScope->channel !== '' && $principal->turnScope->channel !== $channel)
            || array_diff($skill->operations, $principal->turnScope->allowedOperations))) {
            return [];
        }
        if ($skill->requiredProfile !== null) {
            $module = config('ai_runtime_skills.industry_modules', [])[$skill->requiredProfile] ?? null;
            $context = app(\App\Ai\Services\ActionSecurity::class)->context($principal);
            $industry = app(\App\Ai\Knowledge\IndustryContextResolver::class)->resolve($context);
            if (!$module || !CapabilityComposition::applies($module, $industry)
                || (isset($module['flag']) && !config($module['flag']))) {
                return [];
            }
        }
        if ($skill->requiredProfile === 'optical' && !$opticalEnabled) {
            return [];
        }

        $candidates = $restrictToKeys !== null
            ? array_values(array_intersect($skill->candidateKeys, $restrictToKeys))
            : $skill->candidateKeys;
        if ($candidates === []) {
            return [];
        }

        $operationFilter = count($skill->operations) === 1 ? $skill->operations[0] : null;
        $scoped = $principal->withTurnScope(new AiTurnScope(
            channel: $channel,
            allowedOperations: $skill->operations,
            readOnly: !in_array('prepare', $skill->operations, true),
            skillId: $skill->id,
        ));
        $eligible = $this->exposurePolicy->discover($scoped, $channel, limit: 50, operation: $operationFilter);

        $authorized = [];
        foreach ($eligible as $descriptor) {
            if (!$opticalEnabled && str_starts_with($descriptor->capabilityKey, 'optical.')) {
                continue;
            }
            if (in_array($descriptor->capabilityKey, $candidates, true)) {
                $authorized[] = $descriptor->capabilityKey;
            }
        }

        return array_values(array_unique($authorized));
    }
}
