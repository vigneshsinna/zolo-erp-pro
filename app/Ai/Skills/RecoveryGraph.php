<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Ai\Capabilities\CapabilityCatalog;
use App\Ai\DTOs\AiPrincipal;
use App\Ai\Registries\ActionRequirementsRegistry;
use App\Ai\Services\PrepareOperationGuard;
use App\Services\Industry\IndustryCatalog;
use App\Services\Platform\CapabilityService;
use App\Services\Platform\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/** 5B. Join reviewed transitions by type. Paths describe possibilities, never executable commands. */
final class RecoveryGraph
{
    public function definitions(array $industry): array
    {
        $providers = config('ai_runtime_skills.recovery_providers', []);
        foreach (config('ai_runtime_skills.industry_modules', []) as $module) {
            if (!CapabilityComposition::applies($module, $industry) || (isset($module['flag']) && !config($module['flag']))) continue;
            $extra = $module['recovery_providers'] ?? [];
            if (array_intersect_key($providers, $extra)) throw new InvalidArgumentException('Duplicate recovery provider.');
            $providers += $extra;
        }
        if (count($providers) > 64) throw new InvalidArgumentException('Recovery provider limit exceeded.');
        foreach ($providers as $id => $entry) {
            if (!is_string($id) || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $id) || !is_array($entry)) {
                throw new InvalidArgumentException('Invalid recovery provider.');
            }
            foreach (['from', 'to', 'action', 'skill', 'label'] as $field) {
                if (!is_string($entry[$field] ?? null) || trim($entry[$field]) === '') {
                    throw new InvalidArgumentException('Missing recovery provider field '.$field);
                }
            }
            if (isset($entry['condition']) && !is_a($entry['condition'], RecoveryCondition::class, true)) {
                throw new InvalidArgumentException('Unreviewed recovery condition.');
            }
        }
        return $providers;
    }

    public function eligible(RuntimeSkillRegistry $registry, AiPrincipal $actor, CompanyContext $context, array $industry,
        string $channel, array $entries, array $allowed): array
    {
        $edges = [];
        $features = IndustryCatalog::SUBTYPES[$industry['profile']][$industry['subtype']] ?? [];
        foreach ($entries as $id => $entry) {
            $key = $entry['action'];
            $skill = $registry->get($entry['skill']);
            if ($skill->requiresNewBinding || ($skill->candidateKeys && (!in_array($key, $skill->candidateKeys, true)
                || !in_array('prepare', $skill->operations, true)))) continue;
            $module = null;
            if ($skill->requiredProfile) {
                $module = config('ai_runtime_skills.industry_modules')[$skill->requiredProfile] ?? null;
                if (!$module || !CapabilityComposition::applies($module, $industry)
                    || (isset($module['flag']) && !config($module['flag']))) continue;
            }
            if (isset($entry['capability']) && (!in_array($entry['capability'], $features, true)
                || !config('operations.enabled') || !app(CapabilityService::class)->enabled($entry['capability'], $context))) continue;
            $descriptor = $allowed[$key] ?? null;
            if (isset($entry['register_route'])) {
                // Register-only actions must belong to the active industry adapter. Never override a denied tool.
                if (!in_array($channel, ['rest', 'sdk', 'internal'], true)
                    || app(ActionRequirementsRegistry::class)->has($key)
                    || !is_a($module['batch_skill'] ?? '', \App\Ai\Contracts\BatchIndustrySkillInterface::class, true)
                    || !in_array($key, app($module['batch_skill'])->supportedActions(), true)
                    || !is_a($entry['condition'] ?? '', RegisterRecoveryCondition::class, true)
                    || !app($entry['condition'])->supports($key, $entry['register_route'], $industry)) continue;
                try {
                    app(PrepareOperationGuard::class)->assertAllowed($actor, $key, $channel);
                } catch (AuthorizationException) {
                    continue;
                }
                $descriptor = app(CapabilityCatalog::class)->find($key, 'prepare');
            }
            if (!$descriptor || $descriptor->lifecycle !== 'active' || !$descriptor->requiresHumanApproval
                || !$descriptor->reviewReference || array_filter($descriptor->featureDependencies, fn ($flag) => !config($flag))) continue;
            $edges[$id] = ['id' => $id, 'version' => $skill->version, 'review' => $descriptor->reviewReference,
                'contract' => $descriptor->commandContractHash] + $entry;
        }
        ksort($edges);
        return $edges;
    }

    /** Reject incomplete routes and cycles before any child plan is bound. */
    public function paths(array $edges, string $from, array $targets): array
    {
        $paths = [];
        $budget = min(256, (int) config('erp_ai.composition_step_limit', 1000));
        $walk = function (string $type, array $steps, array $visited) use (&$walk, &$paths, &$budget, $edges, $targets) {
            if (isset($visited[$type]) || count($steps) > 8 || --$budget < 0) {
                throw new InvalidArgumentException('Cyclic or excessive recovery graph.');
            }
            if ($steps && in_array($type, $targets, true)) {
                $paths[implode('.', array_column($steps, 'id'))] = $steps;
                return;
            }
            $visited[$type] = true;
            foreach ($edges as $edge) {
                if ($edge['from'] === $type) $walk($edge['to'], [...$steps, $edge], $visited);
            }
        };
        $walk($from, [], []);
        return $paths;
    }
}
