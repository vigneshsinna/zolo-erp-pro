<?php

declare(strict_types=1);

namespace App\Ai\Planning;

use App\Ai\Capabilities\CapabilityCatalog;
use App\Ai\DTOs\AiPrincipal;
use InvalidArgumentException;

/**
 * Validates plan bounds, acyclic dependencies, tool existence, prohibited input
 * fields, skill allowlist, and principal authorization before any step executes.
 */
final class AgentPlanValidator
{
    private const PROHIBITED_INPUT_KEYS = [
        'sql', 'php', 'raw_query', 'company_id', 'branch_id', 'user_id', 'actor_id', 'financial_year_id',
    ];

    public function __construct(
        private readonly CapabilityCatalog $catalog,
        private readonly \App\Ai\Services\ErpToolExecutor $executor,
        private readonly \App\Ai\Skills\RuntimeSkillRegistry $skills,
    ) {}

    /**
     * @param ?list<string> $skillAllowedTools
     * @return list<AgentPlanStep> Topologically ordered steps
     */
    public function validate(AgentPlan $plan, AiPrincipal $principal, ?array $skillAllowedTools = null): array
    {
        if (strtolower($plan->allowedOperation) !== 'read') {
            throw new InvalidArgumentException('READ_ONLY_PLAN_REQUIRED: Only read plans are permitted in the agent planner.');
        }

        if (!$principal->allowsOperation('read') || $plan->version !== 1 || $plan->maxToolCalls < 1 || $plan->maxWallSeconds < 1) {
            throw new InvalidArgumentException('INVALID_PLAN_SCOPE: Invalid scope, version or budget.');
        }
        $skill = $this->skills->get($plan->skillId);
        if ($skill->owner !== 'agent' || $skill->operations !== ['read']) {
            throw new InvalidArgumentException('INVALID_SKILL: A read-only agent skill is required.');
        }
        $eligible = $this->skills->resolveAuthorizedTools($skill, $principal, 'sdk',
            opticalEnabled: (bool) config('ai_business_knowledge.opticals_enabled'), restrictToKeys: $skillAllowedTools);
        $cap = min($plan->maxSteps, (int) config('erp_ai.agent_max_plan_steps', 4));
        if ($plan->steps === [] || count($plan->steps) > $cap) {
            throw new InvalidArgumentException("INVALID_PLAN_SIZE: Plan must contain between 1 and {$cap} steps.");
        }

        $byKey = [];
        foreach ($plan->steps as $step) {
            if (!$step instanceof AgentPlanStep || !preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D', $step->stepKey) || isset($byKey[$step->stepKey])) {
                throw new InvalidArgumentException('INVALID_STEP_KEY: Invalid or duplicate step key.');
            }
            if (strtolower($step->operation) !== 'read') {
                throw new InvalidArgumentException("FORBIDDEN_STEP_OPERATION: Step [{$step->stepKey}] must be read-only.");
            }
            if ($this->catalog->find($step->toolKey, 'read') === null) {
                throw new InvalidArgumentException("UNKNOWN_TOOL: Tool [{$step->toolKey}] is not an implemented read capability.");
            }
            if (!in_array($step->toolKey, $eligible, true)) {
                throw new InvalidArgumentException("TOOL_OUTSIDE_SKILL: Tool [{$step->toolKey}] is outside skill [{$plan->skillId}].");
            }
            if (!$principal->hasTool($step->toolKey)) {
                throw new InvalidArgumentException("TOOL_UNAUTHORIZED: Principal lacks permission for [{$step->toolKey}].");
            }
            $badInputs = array_intersect(array_map('strtolower', array_keys($step->input)), self::PROHIBITED_INPUT_KEYS);
            if ($badInputs !== []) {
                throw new InvalidArgumentException('PROHIBITED_INPUT: Step contains forbidden input keys.');
            }
            if (!$this->executor->acceptsReadInput($step->toolKey, $step->input)) {
                throw new InvalidArgumentException('INVALID_STEP_INPUT: Read parameters do not match the authorized schema.');
            }
            $byKey[$step->stepKey] = $step;
        }

        foreach ($byKey as $step) {
            foreach ($step->dependsOn as $dep) {
                if (!is_string($dep) || !isset($byKey[$dep])) {
                    throw new InvalidArgumentException('UNKNOWN_DEPENDENCY: An input step is missing.');
                }
            }
        }

        $ordered = [];
        $state = []; // 1 = visiting, 2 = visited
        $visit = static function (string $key) use (&$visit, &$byKey, &$state, &$ordered): void {
            if (($state[$key] ?? 0) === 2) {
                return;
            }
            if (($state[$key] ?? 0) === 1) {
                throw new InvalidArgumentException("PLAN_CYCLE_DETECTED: Cyclic dependency detected at step [{$key}].");
            }
            $state[$key] = 1;
            foreach ($byKey[$key]->dependsOn as $dep) {
                $visit($dep);
            }
            $state[$key] = 2;
            $ordered[] = $byKey[$key];
        };

        foreach (array_keys($byKey) as $key) {
            $visit($key);
        }

        return $ordered;
    }
}
