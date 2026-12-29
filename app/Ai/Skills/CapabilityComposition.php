<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Ai\Capabilities\CapabilityExposurePolicy;
use App\Ai\DTOs\AiPrincipal;
use InvalidArgumentException;

/** 5B discovery and composition. Only reviewed configuration can contribute requirements. */
final class CapabilityComposition
{
    public function __construct(
        private readonly CapabilityExposurePolicy $exposurePolicy,
    ) {}

    public static function applies(array $module, array $industry): bool
    {
        return in_array($industry['profile'], $module['profiles'], true)
            && (!isset($module['subtypes']) || in_array($industry['subtype'], $module['subtypes'], true))
            && (!isset($module['roles']) || in_array($industry['branch_role'], $module['roles'], true));
    }

    /** Bind a register adapter only after resolving the authenticated company's profile. */
    public function batchSkill(AiPrincipal $actor, string $action): \App\Ai\Contracts\BatchIndustrySkillInterface
    {
        $context = app(\App\Ai\Services\ActionSecurity::class)->context($actor);
        $industry = app(\App\Ai\Knowledge\IndustryContextResolver::class)->resolve($context);
        $match = null;
        foreach (config('ai_runtime_skills.industry_modules', []) as $module) {
            if (empty($module['batch_skill']) || !self::applies($module, $industry)) {
                continue;
            }
            if (!is_a($module['batch_skill'], \App\Ai\Contracts\BatchIndustrySkillInterface::class, true)) {
                throw new InvalidArgumentException('Invalid batch skill binding.');
            }
            $candidate = app($module['batch_skill']);
            if (!in_array($action, $candidate->supportedActions(), true)) {
                continue;
            }
            abort_if($match || (isset($module['flag']) && !config($module['flag'])), 403);
            $match = $candidate;
        }
        abort_unless($match, 403, 'No reviewed batch skill is available for this document.');

        return $match;
    }

    /**
     * Internal, code-owned requirement graph. Each output has one authoritative
     * verifier. A permitted master proposal is an alternative to lookup, never
     * evidence for a verified ID. No model-supplied operation names or facts.
     */
    public function discover(RuntimeSkillRegistry $repository, AiPrincipal $actor, string $action, string $channel = 'rest',
        ?\App\Ai\Infrastructure\McpClientGrant $grant = null): array
    {
        $context = app(\App\Ai\Services\ActionSecurity::class)->context($actor);
        $industry = app(\App\Ai\Knowledge\IndustryContextResolver::class)->resolve($context);
        if ($actor->turnScope !== null && $actor->turnScope->channel !== '') {
            $channel = $actor->turnScope->channel;
        }
        if ($channel === 'mcp' && (!$grant || $grant->principal->actorId !== $actor->actorId
            || $grant->principal->companyId !== $actor->companyId || $grant->principal->branchId !== $actor->branchId
            || $grant->principal->financialYearId !== $actor->financialYearId)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('A matching MCP client grant is required.');
        }
        $templates = config('ai_runtime_skills.composition', []);
        if (!isset($templates[$action])) {
            throw new InvalidArgumentException('Unregistered composition goal.');
        }
        $template = $templates[$action];
        $bindings = config('ai_runtime_skills.evidence_providers', []);
        $matched = null;
        $industryBindings = [];
        foreach (config('ai_runtime_skills.industry_modules', []) as $name => $module) {
            $extension = $module['actions'][$action] ?? null;
            if (!$extension || !self::applies($module, $industry)) {
                continue;
            }
            if (isset($module['flag']) && !config($module['flag'])) {
                throw new \Illuminate\Auth\Access\AuthorizationException('The applicable industry module is disabled.');
            }
            if ($matched !== null || array_intersect_key($bindings, $module['providers'])
                || array_intersect_key($template['checks'], $extension['checks'])) {
                throw new InvalidArgumentException('Conflicting industry requirements.');
            }
            $matched = $name;
            $sourceCheck = $extension['batch_source_check'] ?? null;
            $batchSkill = $module['batch_skill'] ?? null;
            if ($sourceCheck !== null && !is_a($sourceCheck, BatchSourceCheck::class, true)) {
                throw new InvalidArgumentException('Invalid batch source check.');
            }
            foreach ($extension['checks'] as $output => [$id]) {
                $binding = $module['providers'][$id] ?? null;
                if (!$binding || $binding[0] !== $output || !is_a($binding[1], IndustryRequirement::class, true)) {
                    throw new InvalidArgumentException('Invalid industry evidence contract.');
                }
                $industryBindings[$id] = $binding;
            }
            $bindings += $industryBindings;
            $template['checks'] += $extension['checks'];
            foreach ($extension['recovery_targets'] ?? [] as $output => $targets) {
                if (!isset($template['recovery'][$output]) || !is_array($targets) || !array_is_list($targets)
                    || array_filter($targets, fn ($target) => !is_string($target) || trim($target) === '')) {
                    throw new InvalidArgumentException('Invalid industry recovery targets.');
                }
                $template['recovery'][$output]['targets'] = array_merge($template['recovery'][$output]['targets'], $targets);
            }
            $template['line_inputs'] = array_merge($template['line_inputs'], $extension['line_inputs']);
            $template['skill'] = $extension['skill'];
        }
        $party = $template['party'];
        if (!in_array($party, ['customer', 'supplier'], true)) {
            throw new InvalidArgumentException('Unregistered party lookup.');
        }
        $skill = $repository->get($template['skill']);
        $eligible = [];
        $graph = app(RecoveryGraph::class);
        $entries = empty($template['recovery']) ? [] : $graph->definitions($industry);
        $keys = [$action, "setup.{$party}.create.v1", 'setup.product.create.v1', ...array_column($entries, 'action')];
        foreach ($this->exposurePolicy->discover($actor, $channel, $grant, operation: 'prepare', keys: $keys) as $candidate) {
            $eligible[$candidate->capabilityKey] = $candidate;
        }
        $descriptor = $eligible[$action] ?? null;
        if (!$descriptor || !$descriptor->reviewReference || !$descriptor->requiresHumanApproval
            || ($skill->requiredProfile !== null && $skill->requiredProfile !== $matched)
            || app(\App\Ai\Services\AiFeatureGate::class)->isReadOnly($actor->companyId)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Document preparation is unavailable in the current scope.');
        }
        $types = [
            $party.'_id' => ['id' => 'resolve.'.$party, 'requires' => []],
            'warehouse_id' => ['id' => 'resolve.warehouse', 'requires' => []],
            'lines' => ['id' => 'resolve.products', 'requires' => []],
        ];
        foreach ($template['checks'] as $output => [$provider, $requires]) {
            if (isset($types[$output]) || in_array($output, ['validated_document', 'draft'], true)) {
                throw new InvalidArgumentException('Conflicting output definition.');
            }
            if (($bindings[$provider][0] ?? null) !== $output || !class_exists($bindings[$provider][1])) {
                throw new InvalidArgumentException('Unknown or incompatible evidence provider.');
            }
            $types[$output] = ['id' => $provider, 'requires' => $requires];
        }
        $types['lines']['requires'] = $template['line_inputs'];
        $types['validated_document'] = ['id' => $action.'.requirements', 'requires' => array_keys($types)];
        $types['draft'] = ['id' => $action, 'requires' => ['validated_document']];
        $alternatives = [];
        foreach ([$party.'_id' => $party, 'lines' => 'product'] as $output => $entity) {
            $master = $eligible["setup.{$entity}.create.v1"] ?? null;
            if ($master && $master->reviewReference && $master->requiresHumanApproval) {
                $alternatives[$output] = $master->capabilityKey;
            }
        }
        $paths = [];
        if ($entries) {
            $edges = $graph->eligible($repository, $actor, $context, $industry, $channel, $entries, $eligible);
            foreach ($template['recovery'] as $output => $contract) {
                if (!isset($types[$output]) || isset($alternatives[$output])) {
                    throw new InvalidArgumentException('Invalid recovery target.');
                }
                $paths[$output] = $graph->paths($edges, $contract['from'], $contract['targets']);
            }
        }
        $hash = hash('sha256', json_encode([$action, $types, $matched, $bindings, $sourceCheck ?? null, $batchSkill ?? null, $descriptor->commandContractHash,
            $descriptor->reviewReference, $skill->id, $skill->version, $industry['profile_revision_hash'],
            $actor->companyId, $actor->branchId, $actor->financialYearId], JSON_THROW_ON_ERROR));

        return ['hash' => $hash, 'module' => $matched, 'batch_source_check' => $sourceCheck ?? null,
            'providers' => $types, 'alternatives' => $alternatives,
            'conditional' => array_keys($template['recovery'] ?? []), 'paths' => $paths,
            'skill' => $skill->id, 'version' => $skill->version, 'owner' => $descriptor->owner,
            'source' => $descriptor->reviewReference, 'permissions' => $descriptor->permissions];
    }

    /** A document cannot supply its own specialist verdict, even under the right field name. */
    public function evidenceFor(array $definition, array $row): array
    {
        $facts = $row['facts'] ?? [];
        unset($facts['draft']);
        $module = $definition['module'] ?? null;
        if ($module === null) {
            return $facts;
        }
        $modules = config('ai_runtime_skills.industry_modules', []);
        if (!isset($modules[$module])) {
            throw new InvalidArgumentException('Unknown industry module.');
        }
        $observed = $facts;
        foreach ($modules[$module]['providers'] as [$type]) {
            if (isset($definition['providers'][$type])) {
                unset($observed[$type]);
            }
        }
        foreach ($modules[$module]['providers'] as $id => [$type, $class]) {
            if (($definition['providers'][$type]['id'] ?? null) !== $id) {
                continue;
            }
            if (!is_a($class, IndustryRequirement::class, true)) {
                throw new InvalidArgumentException('Industry evidence binding has changed.');
            }
            $facts[$type] = app($class)->evidence($row['observations'] ?? [], $observed);
        }

        return $facts;
    }
}
