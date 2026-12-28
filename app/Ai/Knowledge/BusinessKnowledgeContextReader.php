<?php

declare(strict_types=1);

namespace App\Ai\Knowledge;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Services\ActionSecurity;
use Illuminate\Auth\Access\AuthorizationException;

/** Produces safe, reviewed static metadata plus scoped facts. Never executes an action. */
final class BusinessKnowledgeContextReader
{
    public function __construct(
        private readonly BusinessKnowledgeRegistry $registry,
        private readonly ScopedBusinessFactReader $facts,
        private readonly ActionSecurity $security,
    ) {}

    public function forAction(AiPrincipal $principal, string $actionKey): array
    {
        $this->ensureEnabled($principal);
        // A public action key is not enough; assert permissions/feature/tenant on every request.
        $this->security->definition($actionKey, $principal);
        $industry = app(IndustryContextResolver::class)->resolve($this->security->context($principal));

        return [
            'action_key' => $actionKey,
            'knowledge_hash' => $this->registry->versionHash(),
            'definitions' => array_map(static fn (KnowledgeDefinition $d): array => [
                'id' => $d->id, 'version' => $d->version, 'status' => $d->status,
                'summary' => $d->summary, 'source_refs' => $d->sourceRefs,
            ], $this->registry->forAction($actionKey, reviewedOnly: true,
                profile: $industry['profile'], subtype: $industry['subtype'])),
            'source' => 'reviewed_business_knowledge',
            'writes_executed' => false,
        ];
    }

    public function forProfile(AiPrincipal $principal, ?string $actionKey = null, bool $reviewedOnly = true): array
    {
        $this->ensureEnabled($principal);
        $context = $this->security->context($principal);
        if ($actionKey !== null) {
            $this->security->definition($actionKey, $principal);
        }
        $industry = app(IndustryContextResolver::class)->resolve($context);
        $definitions = $this->registry->forProfile($industry['profile'], $industry['subtype'], $reviewedOnly);

        return [
            'profile' => $industry['profile'],
            'subtype' => $industry['subtype'],
            'branch_role' => $industry['branch_role'],
            'profile_revision_hash' => $industry['profile_revision_hash'],
            'knowledge_hash' => $this->registry->versionHash(),
            'definitions' => array_map(static fn (KnowledgeDefinition $d): array => [
                'id' => $d->id,
                'kind' => $d->kind,
                'version' => $d->version,
                'status' => $d->status,
                'summary' => $d->summary,
                'source_refs' => $d->sourceRefs,
            ], $definitions),
            'source' => 'reviewed_business_knowledge',
            'writes_executed' => false,
        ];
    }

    /** Only descriptive entities for the already authorized reads. No process or action text. */
    public function forReadTools(AiPrincipal $principal, array $authorized): array
    {
        $bindings = [
            'sales.summary.v1' => ['sales_invoice', 'credit_note'],
            'inventory.stock_summary.v1' => ['product', 'warehouse', 'unit'],
            'orders.open.v1' => ['purchase_order', 'sales_order'],
            'receivables.outstanding.v1' => ['customer', 'payment_receipt'],
            'payables.summary.v1' => ['supplier', 'purchase_bill'],
            'tax.gst_summary.v1' => ['tax_profile'],
        ];
        $ids = [];
        foreach ($authorized as $key) {
            if ($principal->hasTool($key)) {
                foreach ($bindings[$key] ?? [] as $entity) {
                    $ids["entity.{$entity}.v1"] = true;
                }
            }
        }
        if (!$ids) {
            return [];
        }

        $profile = $this->forProfile($principal, reviewedOnly: true);
        $versions = $terms = $sourceHashes = [];
        foreach ($profile['definitions'] as $definition) {
            $id = $definition['id'];
            if ($definition['kind'] === 'entity' && isset($ids[$id])) {
                $sourceHashes[$id] = hash('sha256', json_encode($definition['source_refs'], JSON_THROW_ON_ERROR));
                $versions[$id] = $definition['version'];
                $terms[$id] = mb_substr($definition['summary'], 0, 240);
            }
        }

        return $terms ? [
            'reference' => "\nReviewed terminology only. Use tool results for facts. "
                . json_encode($terms, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'audit' => [
                'knowledge_hash' => $profile['knowledge_hash'],
                'profile_revision_hash' => $profile['profile_revision_hash'],
                'source_hashes' => $sourceHashes,
                'versions' => $versions,
            ],
        ] : [];
    }

    public function fact(AiPrincipal $principal, string $kind, int|string $id): array
    {
        $this->ensureEnabled($principal);
        $envelope = $this->facts->find($principal, $kind, $id);
        return $envelope + ['knowledge_hash' => $this->registry->versionHash(), 'writes_executed' => false];
    }

    private function ensureEnabled(AiPrincipal $principal): void
    {
        if (!config('ai_business_knowledge.enabled', false)) {
            throw new AuthorizationException('Business knowledge is disabled.');
        }
        $this->security->assertEnabled($principal);
    }
}
