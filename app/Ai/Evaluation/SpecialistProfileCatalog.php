<?php

declare(strict_types=1);

namespace App\Ai\Evaluation;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Skills\RuntimeSkillRegistry;

/**
 * Bounded read-only specialist profiles mapped through RuntimeSkillRegistry
 * and live CapabilityExposurePolicy (zero second permission store).
 */
final class SpecialistProfileCatalog
{
    /** @var array<string, string> */
    private const PROFILE_SKILL_MAP = [
        'sales' => 'sales-analysis',
        'inventory' => 'inventory-review',
        'finance' => 'finance-review',
        'gst' => 'gst-review',
        'purchase' => 'purchase-review',
        'document' => 'document-intake',
        'optical' => 'optical-review',
    ];

    public function __construct(
        private readonly RuntimeSkillRegistry $registry,
    ) {}

    /** @return list<string> */
    public function profiles(): array
    {
        return array_keys(self::PROFILE_SKILL_MAP);
    }

    /**
     * @return array{profile: string, skill_id: string, allowed_operations: list<string>, tool_keys: list<string>, is_degraded: bool, reason_code: string}
     */
    public function resolve(string $profileKey, AiPrincipal $principal, bool $isOpticalCompany = false): array
    {
        $key = strtolower(trim($profileKey));
        $opticalEnabled = (bool) config('ai_business_knowledge.opticals_enabled', false) && $isOpticalCompany;

        if ($key === 'optical' && !$opticalEnabled) {
            return [
                'profile' => 'optical',
                'skill_id' => 'clarification',
                'allowed_operations' => [],
                'tool_keys' => [],
                'is_degraded' => true,
                'reason_code' => 'OPTICAL_PROFILE_DISABLED',
            ];
        }

        if (!isset(self::PROFILE_SKILL_MAP[$key])) {
            return [
                'profile' => $key,
                'skill_id' => 'clarification',
                'allowed_operations' => [],
                'tool_keys' => [],
                'is_degraded' => true,
                'reason_code' => 'UNKNOWN_PROFILE',
            ];
        }

        $skill = $this->registry->get(self::PROFILE_SKILL_MAP[$key]);
        if ($skill->requiresNewBinding) {
            return [
                'profile' => $key,
                'skill_id' => $skill->id,
                'allowed_operations' => [],
                'tool_keys' => [],
                'is_degraded' => true,
                'reason_code' => 'UNBOUND_CAPABILITY',
            ];
        }

        $tools = $this->registry->resolveAuthorizedTools($skill, $principal, 'sdk', $opticalEnabled);

        return [
            'profile' => $key,
            'skill_id' => $skill->id,
            'allowed_operations' => $tools === [] && $skill->operations !== [] ? [] : $skill->operations,
            'tool_keys' => $tools,
            'is_degraded' => $tools === [] && $skill->candidateKeys !== [],
            'reason_code' => $tools === [] && $skill->candidateKeys !== [] ? 'PROFILE_UNAUTHORIZED' : 'PROFILE_RESOLVED',
        ];
    }
}
