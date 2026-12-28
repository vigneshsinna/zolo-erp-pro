<?php

namespace Tests\Unit\Ai;

use App\Ai\Conversation\ConversationQuestionPlanner;
use Tests\TestCase;

final class GuidedQuestionTest extends TestCase
{
    public function test_shared_dependencies_preserve_source_boundaries_and_independent_revisions(): void
    {
        config(['erp_ai.guided_workflows' => true, 'erp_ai.guided_companies' => ['8'], 'erp_ai.conversation_enabled' => true]);
        $actor = new \App\Ai\DTOs\AiPrincipal(1, 8, 2, 3);
        $intake = new \App\Ai\Planning\BatchIntake();
        $rows = [
            ['supplier' => 'Acme Textile', 'product' => 'Cotton'],
            ['supplier' => 'ACME  TEXTILE', 'product' => 'Silk'],
            ['supplier' => 'Other', 'product' => 'Cotton'],
        ];
        foreach (['Review this', 'Process only for reading', 'Do not prepare', ''] as $read) {
            $this->assertSame([], $intake->begin($actor, 'source', $rows, $read));
        }
        $state = $intake->begin($actor, 'source', $rows, 'Prepare these bills')['intake'];
        $this->assertCount(4, $state['dependencies']);
        $shared = array_filter($state['dependencies'], fn ($dep) => count($dep['members']) === 2);
        $this->assertSame(['supplier', 'product'], array_column($shared, 'entity'));
        $dependencies = app(\App\Ai\Planning\BatchDependencies::class);
        $dependencies->bind($state, array_key_first($shared), 10, []);
        $dependencies->bind($state, array_key_last($shared), 20, ['row-2' => 'protected']);
        $this->assertSame(10, $state['rows']['row-0']['supplier_id']);
        $this->assertSame(10, $state['rows']['row-1']['supplier_id']);
        $this->assertSame(20, $state['rows']['row-0']['product_id']);
        $this->assertArrayNotHasKey('product_id', $state['rows']['row-1']);
        $this->assertArrayNotHasKey('product_id', $state['rows']['row-2']);
        $this->assertSame([3, 2, 1], array_column($state['rows'], 'revision'));
    }

    public function test_stepwise_skill_preserves_other_issues_and_skips_blocked_fields(): void
    {
        config(['erp_ai.guided_workflows' => true, 'erp_ai.guided_companies' => ['8'], 'erp_ai.conversation_enabled' => true]);
        $planner = new ConversationQuestionPlanner();
        foreach (['supplier_id', 'customer_id', 'source_warehouse_id', 'bom_id', 'payment_account_id'] as $field) {
            $state = ['status' => 'needs_input', 'required_inputs' => [
                ['field' => 'price', 'status' => 'blocked_by_dependency'],
                ['field' => $field, 'status' => 'missing'],
                ['field' => 'notes', 'status' => 'unverified'],
            ]];
            $next = $planner->guide(['company_id' => 8], $state);
            $this->assertSame($field, $next['question']['field']);
            $this->assertCount(3, $next['required_inputs']);
            $this->assertSame($state, $planner->guide(['company_id' => 9], $state));
            unset($state['required_inputs'][1]);
            $this->assertSame('notes', $planner->guide(['company_id' => 8], $state)['question']['field']);
        }
    }
}
