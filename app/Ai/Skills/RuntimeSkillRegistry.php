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

            if ($requiredProfile !== null && $requiredProfile !== 'optical') {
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
