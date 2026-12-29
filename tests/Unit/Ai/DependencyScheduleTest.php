<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use App\Ai\Planning\DependencySchedule;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class DependencyScheduleTest extends TestCase
{
    public function test_discovery_joins_unordered_providers_and_rejects_missing_cyclic_or_unbounded_paths(): void
    {
        $graph = new \App\Ai\Skills\RecoveryGraph();
        $edges = [
            ['id' => 'release', 'from' => 'inspected', 'to' => 'released'],
            ['id' => 'locate', 'from' => 'request', 'to' => 'lot'],
            ['id' => 'inspect', 'from' => 'lot', 'to' => 'inspected'],
        ];
        $discover = fn ($edges) => $graph->paths($edges, 'request', ['released']);
        self::assertSame(['locate.inspect.release'], array_keys($discover($edges)));
        self::assertSame([], $discover(array_slice($edges, 0, 2)));
        try {
            $discover([...$edges, ['id' => 'loop', 'from' => 'lot', 'to' => 'request']]);
            self::fail('Cycle accepted');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('Cyclic', $error->getMessage());
        }
        config(['erp_ai.composition_step_limit' => 2]);
        $this->expectException(\InvalidArgumentException::class);
        $discover($edges);
    }

    public function test_invalid_graphs_stop_before_dispatch(): void
    {
        $schedule = new DependencySchedule();
        $providers = [
            'party' => ['id' => 'resolve', 'requires' => []],
            'draft' => ['id' => 'prepare', 'requires' => ['party']],
        ];
        $a = ['key' => 'a', 'provider' => 'resolve', 'output' => 'party', 'depends_on' => [], 'rows' => ['r' => 1]];
        $b = ['key' => 'b', 'provider' => 'prepare', 'output' => 'draft', 'depends_on' => ['a'], 'rows' => ['r' => 1]];
        $this->assertSame(['a', 'b'], $schedule->validate([$b, $a], $providers));
        foreach ([
            [[['rows' => []] + $a], 'Malformed'], [[['rows' => ['r' => 0]] + $a], 'Malformed'],
            [[$a, $a], 'Duplicate'], [[['provider' => 'post.forged'] + $a], 'unknown provider'],
            [[$b], 'Missing'], [[$a, ['depends_on' => []] + $b], 'Incompatible'],
            [[['depends_on' => ['b']] + $a, $b], 'cycle'],
            [[$a, ['rows' => ['s' => 1]] + $b], 'unrelated'],
        ] as [$invalid, $reason]) {
            try {
                $schedule->validate($invalid, $providers);
                self::fail('Accepted invalid plan');
            } catch (ValidationException $e) {
                self::assertStringContainsString($reason, $e->errors()['plan'][0]);
            }
        }
        config(['erp_ai.composition_step_limit' => 1]);
        $this->expectException(ValidationException::class);
        $schedule->validate([$a, $b], $providers);
    }

    public function test_conditional_composition_requires_an_eligible_unresolved_parent_and_combined_budget(): void
    {
        $planner = app(\App\Ai\Knowledge\BusinessWorkflowPlanner::class);
        $definition = ['hash' => 'a', 'alternatives' => ['material' => 'source'], 'providers' => [
            'material' => ['id' => 'read', 'requires' => []],
            'draft' => ['id' => 'sell', 'requires' => ['material']],
        ]];
        $child = ['hash' => 'b', 'providers' => ['draft' => ['id' => 'source', 'requires' => []]]];
        $row = ['revision' => 1, 'facts' => []];
        $plan = $planner->compose($definition, ['r1' => $row, 'r2' => ['revision' => 3, 'facts' => ['material' => 9]]]);
        $fallback = fn ($target, $candidate) => $planner->composeFallback($definition, $plan, 'material',
            [$target], $candidate, 'source', $row);
        self::assertSame(['r1:material' => 1], $fallback('r1', $child)['resume_after_receipt']);
        self::assertSame(['r1' => 'blocked', 'r2' => 'ready'], $plan['outcomes']);
        foreach ([['r2', $child], ['r1', $definition], ['missing', $child]] as [$target, $candidate]) {
            try {
                $fallback($target, $candidate);
                self::fail('Accepted an invalid conditional provider.');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('plan', $e->errors());
            }
        }
        config(['erp_ai.composition_step_limit' => 4]);
        $this->expectException(ValidationException::class);
        $fallback('r1', $child);
    }

    public function test_confirmed_shared_input_does_not_share_other_requirements(): void
    {
        $definition = ['hash' => 'fixture', 'providers' => [
            'party' => ['id' => 'resolve', 'requires' => []],
            'material' => ['id' => 'resolve.material', 'requires' => []],
            'draft' => ['id' => 'prepare', 'requires' => ['party', 'material']],
        ]];
        $row = ['revision' => 2, 'shared' => ['party' => 'common'], 'facts' => ['party' => 11]];
        $other = $row;
        $row['facts']['material'] = 9;
        $plan = app(\App\Ai\Knowledge\BusinessWorkflowPlanner::class)->compose($definition, ['r2' => $row, 'r7' => $other]);
        self::assertCount(5, $plan['steps']);
        self::assertSame(['r2' => 'ready', 'r7' => 'blocked'], $plan['outcomes']);
        self::assertSame(['r2' => 2, 'r7' => 2], $plan['steps']['common:party']['rows']);
    }
}
