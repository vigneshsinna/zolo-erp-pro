<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use App\Ai\Knowledge\BusinessKnowledgeRegistry;
use App\Ai\Knowledge\KnowledgeDefinitionValidator;
use InvalidArgumentException;
use Tests\TestCase;

final class BusinessKnowledgeRegistryTest extends TestCase
{
    public function test_catalog_loads_but_drafts_cannot_be_used_as_reviewed_actions(): void
    {
        $catalog = new BusinessKnowledgeRegistry;
        $this->assertNotNull($catalog->find('entity.supplier.v1'));
        $this->assertNull($catalog->find('entity.supplier.v1', reviewedOnly: true));
        $this->assertSame([], $catalog->forAction('purchase_order.create.v1'));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $catalog->versionHash());
    }

    public function test_duplicate_id_fails(): void
    {
        [$doc, $manifest] = $this->files();
        $doc['definitions'][] = $doc['definitions'][0];
        $this->expectException(InvalidArgumentException::class);
        (new KnowledgeDefinitionValidator)->validate($doc, $manifest, base_path());
    }

    public function test_broken_relationship_fails(): void
    {
        [$doc, $manifest] = $this->files();
        foreach ($doc['definitions'] as &$row) {
            if ($row['kind'] === 'relationship') {
                $row['to'] = 'entity.missing.v1';
                break;
            }
        }
        unset($row);
        $this->expectException(InvalidArgumentException::class);
        (new KnowledgeDefinitionValidator)->validate($doc, $manifest, base_path());
    }

    public function test_process_cycle_fails(): void
    {
        [$doc, $manifest] = $this->files();
        foreach ($doc['definitions'] as &$row) {
            if ($row['id'] === 'process.purchase_to_pay.v1') {
                $row['steps'][0]['depends_on'] = ['bill'];
                break;
            }
        }
        unset($row);
        $this->expectException(InvalidArgumentException::class);
        (new KnowledgeDefinitionValidator)->validate($doc, $manifest, base_path());
    }

    public function test_unreviewed_signoff_cannot_be_forged_by_changing_status(): void
    {
        [$doc, $manifest] = $this->files();
        $doc['definitions'][0]['status'] = 'reviewed';
        $this->expectException(InvalidArgumentException::class);
        (new KnowledgeDefinitionValidator)->validate($doc, $manifest, base_path());
    }

    public function test_profile_lookup_never_inherits_a_different_optical_subtype(): void
    {
        $registry = new BusinessKnowledgeRegistry;
        $this->assertNull($registry->profileDefinition('opticals'));
        $this->assertFalse($registry->profileDefinition('opticals', 'wholesale_distributor')['supports_lab']);
        $this->assertTrue($registry->profileDefinition('opticals', 'lens_manufacturing')['supports_lab']);
        $this->assertNull($registry->profileDefinition('opticals', 'unknown'));
        $this->assertSame('trading', $registry->profileDefinition('general_trading')['subtype']);
    }

    public function test_review_register_and_erp_bindings_cover_the_complete_pack(): void
    {
        config(['ai_business_knowledge.service_bill_enabled' => true, 'ai_business_knowledge.job_work_enabled' => true]);
        $this->app->forgetInstance(\App\Ai\Registries\ActionCapabilityRegistry::class);
        $actions = app(\App\Ai\Registries\ActionCapabilityRegistry::class);
        $registry = new BusinessKnowledgeRegistry;
        $definitions = $registry->all();
        $dir = resource_path('ai/knowledge/');
        $review = json_decode(file_get_contents($dir.'governance/review-manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $ids = [];
        foreach ($review['pending_owner_signoff'] as $file) {
            foreach (json_decode(file_get_contents($dir.$file), true, flags: JSON_THROW_ON_ERROR)['definitions'] as $row) {
                if ($row['status'] === 'draft') {
                    $ids[] = $row['id'];
                }
            }
        }
        $this->assertEqualsCanonicalizing(array_keys(array_filter($definitions, fn ($d) => $d->status === 'draft')), $ids);
        foreach ($review['holds'] as $id => $reason) {
            $this->assertNotEmpty($reason);
            $this->assertArrayHasKey($id, $definitions);
            $this->assertFalse($definitions[$id]->isReviewed(), $id);
        }
        foreach ($definitions as $id => $definition) {
            $data = $definition->data;
            $this->assertNotEmpty($definition->rollbackPolicy(), $id);
            foreach ($definition->impactedWorkflows() as $process) {
                $this->assertSame('process', $definitions[$process]->kind, $id);
            }
            if ($definition->kind === 'action') {
                $binding = $actions->get($data['action_key']);
                $this->assertTrue($binding->requiresApproval, $id);
                $this->assertSame('explicit_per_action', $data['approval'], $id);
                foreach ([$binding->previewAdapterClass, $binding->commandAdapterClass, $binding->inputSchemaClass] as $class) {
                    $this->assertContains(lcfirst(str_replace('\\', '/', $class)).'.php', $definition->sourceRefs, $id);
                }
            }
            if ($definition->kind === 'policy') {
                $this->assertContains($data['enforcer_ref'], $definition->sourceRefs, $id);
            }
            if ($definition->kind === 'process') {
                $keys = array_unique(array_column($data['steps'], 'action_key'));
                $this->assertEqualsCanonicalizing($keys, $definition->requiresCapabilities(), $id);
                foreach ($keys as $key) {
                    $this->assertContains($id, $definitions['action.'.$key]->impactedWorkflows(), $id);
                }
            }
        }
    }

    private function files(): array
    {
        $dir = base_path('resources/ai/knowledge/');
        return [
            json_decode((string) file_get_contents($dir.'definitions.json'), true, flags: JSON_THROW_ON_ERROR),
            json_decode((string) file_get_contents($dir.'source_manifest.json'), true, flags: JSON_THROW_ON_ERROR),
        ];
    }
}
