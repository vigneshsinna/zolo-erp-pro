<?php

declare(strict_types=1);

namespace App\Ai\Skills;

use App\Ai\Deterministic\DeterministicReadRouter;
use App\Ai\DTOs\AiPrincipal;

/**
 * Deterministic server-side runtime skill selector supporting English, Tamil,
 * and Tanglish operational intents. Never grants unrequested privileges or
 * widens a read skill into preparation.
 */
final class RuntimeSkillSelector
{
    public function __construct(
        private readonly RuntimeSkillRegistry $registry,
        private readonly DeterministicReadRouter $deterministicRouter,
    ) {}

    /** A neutral request activates discovery only. Document text is never a source of this intent. */
    public static function requestsFulfilment(string $message): bool
    {
        return (bool) preg_match('/^(?:(?:please )?(?:create|prepare|draft) sales orders?(?: for (?:these|the) customers)?[.,;]? (?:and )?)?(?:resolve|handle|cover) (?:any |the )?(?:stock shortages?|insufficient stock)[.!]?$/iD',
            preg_replace('/\s+/', ' ', trim($message)));
    }

    /** @param array<string, mixed> $context */
    public function select(AiPrincipal $principal, string $message, array $context = []): RuntimeSkillSelection
    {
        $text = trim($message);
        $channel = (string) ($context['channel'] ?? 'sdk');
        $opticalEnabled = (bool) config('ai_business_knowledge.opticals_enabled', false)
            && (bool) ($context['is_optical'] ?? false);

        // 1. Uploaded media / OCR always enters document-intake with untrusted-data framing.
        if (!empty($context['media_ids']) || !empty($context['normalized_media_context'])) {
            $skill = $this->registry->get('document-intake');
            return new RuntimeSkillSelection(
                skillId: $skill->id,
                skillVersion: $skill->version,
                owner: $skill->owner,
                reasonCode: 'MEDIA_DOCUMENT_INTAKE',
                allowedOperations: [],
                authorizedToolKeys: [],
                instructions: $skill->instructions,
                metadata: ['untrusted_content' => true],
            );
        }

        if (self::requestsFulfilment($text)) {
            $skill = $this->registry->get('requirements-fulfilment');
            return new RuntimeSkillSelection($skill->id, $skill->version, $skill->owner,
                'DISCOVER_FULFILMENT', [], [], $skill->instructions);
        }

        // 2. Standalone exact read (no model call).
        $hasWorkflowContext = !empty($context['has_active_task']) || !empty($context['has_choice']) || !empty($context['has_voice_source']);
        $deterministic = !$hasWorkflowContext ? $this->deterministicRouter->plan($text) : null;
        if ($deterministic !== null) {
            if (($deterministic['type'] ?? null) === 'answer_memory') {
                $memorySkill = $this->registry->get(AnswerMemorySkill::SKILL_ID);
                return new RuntimeSkillSelection(
                    skillId: $memorySkill->id,
                    skillVersion: $memorySkill->version,
                    owner: $memorySkill->owner,
                    reasonCode: 'ANSWER_MEMORY_MATCH',
                    allowedOperations: ['read'],
                    authorizedToolKeys: [],
                    instructions: $memorySkill->instructions,
                );
            }
            $skill = $this->registry->get('exact-read');
            $toolFilter = isset($deterministic['tool']) ? [(string) $deterministic['tool']] : [];
            $authorized = $toolFilter === []
                ? []
                : $this->registry->resolveAuthorizedTools($skill, $principal, $channel, $opticalEnabled, $toolFilter);

            return new RuntimeSkillSelection(
                skillId: $skill->id,
                skillVersion: $skill->version,
                owner: $skill->owner,
                reasonCode: 'EXACT_READ_MATCH',
                allowedOperations: ['read'],
                authorizedToolKeys: $authorized,
                instructions: $skill->instructions,
            );
        }

        // 3. Explicit active workflow or choice stays with workflow owner.
        if (!empty($context['has_choice']) || !empty($context['has_voice_source'])) {
            $skill = $this->registry->get('workflow');
            return new RuntimeSkillSelection(
                skillId: $skill->id,
                skillVersion: $skill->version,
                owner: $skill->owner,
                reasonCode: 'WORKFLOW_CONTEXT_ACTIVE',
                allowedOperations: [],
                authorizedToolKeys: [],
                instructions: $skill->instructions,
            );
        }

        if (!$hasWorkflowContext && config('erp_ai.conversation_enabled', false)
            && config('erp_ai.preparation_handoff_enabled', false)
            && app(\App\Ai\Services\PurchasePreparationHandoffService::class)->isExplicitPreparationRequest($text)
            && app(\App\Ai\Conversation\TransactionIntentResolver::class)->resolveExplicitAction($text) === 'purchase_order.create.v1') {
            return $this->selectAgentSkill('po-prepare', 'EXPLICIT_PURCHASE_ORDER', $principal, $channel, $opticalEnabled,
                'Purchase order preparation is unavailable under your current permissions.');
        }

        // 4. Historical supplier price comparison requires a missing verified binding.
        if (preg_match('/\b(?:compare|historical|past|previous)\b.{0,40}\b(?:supplier|vendor)?\s*pric(?:e|es|ing)\b/iu', $text)) {
            $skill = $this->registry->get('purchase-review');
            return new RuntimeSkillSelection(
                skillId: $skill->id,
                skillVersion: $skill->version,
                owner: $skill->owner,
                reasonCode: 'UNBOUND_PRICE_HISTORY_CAPABILITY',
                allowedOperations: [],
                authorizedToolKeys: [],
                instructions: $skill->instructions,
                clarificationMessage: 'Historical supplier price comparison requires a verified price-history capability binding that is not currently enabled. No prices were inferred from open orders.',
                isClarification: true,
                isDegraded: true,
            );
        }

        // The register editor owns preparation. Text and OCR never authorize bulk writes.
        if (!$hasWorkflowContext && $opticalEnabled
            && preg_match('/\b(?:optical|lens|rx|lab)\s+(?:register|(?:sales\s+)?orders?|sheet|bills?|invoices?)\b/iu', $text)
            && (preg_match('/\b(?:prepare|draft|make|create|bill|invoice)\b/iu', $text)
                || (\App\Ai\Planning\BatchIntake::enabled($principal->companyId) && preg_match('/\bprocess\b/iu', $text)))) {
            $skill = $this->registry->get('optical-register-sales');
            $prompt = \App\Ai\Planning\BatchIntake::enabled($principal->companyId) && $principal->hasTool(preg_match('/\b(?:invoices?|bills?)\b/i', $text) ? 'sales_invoice.create.v1' : 'sales_order.create.v1')
                ? 'Attach the register and say “Process these orders”. I’ll check existing records, ask one question at a time and prepare eligible orders for review.'
                : $skill->fallback;
            return new RuntimeSkillSelection(
                skillId: $skill->id, skillVersion: $skill->version, owner: $skill->owner,
                reasonCode: 'OPTICAL_REGISTER_REVIEW_REQUIRED', allowedOperations: [], authorizedToolKeys: [],
                instructions: $skill->instructions, clarificationMessage: $prompt, isClarification: true,
            );
        }

        // 5. Optical-specific requests degrade cleanly when optical profile is disabled.
        if (preg_match('/\b(?:rx|lens\s+power|power\s+matrix|sph|cyl|axis|optical\s+order|prescription)\b/iu', $text)) {
            if ($opticalEnabled) {
                return $this->selectAgentSkill('optical-review', 'OPTICAL_REVIEW_MATCH', $principal, $channel, true,
                    'Optical inventory is unavailable under your current permissions.');
            }
            $skill = $this->registry->get('clarification');
            return new RuntimeSkillSelection(
                skillId: $skill->id,
                skillVersion: $skill->version,
                owner: $skill->owner,
                reasonCode: 'OPTICAL_PROFILE_DISABLED',
                allowedOperations: [],
                authorizedToolKeys: [],
                instructions: $skill->instructions,
                clarificationMessage: 'Optical prescription and lens workflows are disabled for this company profile.',
                isClarification: true,
                isDegraded: true,
            );
        }

        // 6. Inventory review (English, Tamil, and Tanglish — strictly read-only, never prepare).
        if (preg_match('/\b(?:low[\s-]+stock|reorder|stock\s+kammi(?:ya)?(?:\s+irukku)?|enna\s+order\s+pannanum|explain\s+stock|stock\s+shortage|shortage\s+items?)\b/iu', $text)
            || preg_match('/(?:இருப்பு\s+குறைவாக|பொருட்களின்\s+இருப்பு|ஸ்டாக்\s+குறைவு|குறைந்த\s+இருப்பு)/u', $text)) {
            return $this->selectAgentSkill('inventory-review', 'INVENTORY_REVIEW_MATCH', $principal, $channel, $opticalEnabled,
                'You do not currently have permission to view inventory or open-order reports.');
        }

        // 7. Sales analysis (English and Tamil).
        if (preg_match('/\b(?:explain|why|compare|analy[sz]e)\b.{0,40}\bsales?\b|\bsales?\s+(?:decline|drop|trend|comparison|down)\b/iu', $text)
            || preg_match('/(?:விற்பனை\s+குறைவு|விற்பனை\s+ஏன்|விற்பனை)/u', $text)) {
            return $this->selectAgentSkill('sales-analysis', 'SALES_ANALYSIS_MATCH', $principal, $channel, $opticalEnabled,
                'You do not currently have permission to view sales analytics.');
        }

        if (preg_match('/\b(?:payables|(?:supplier|vendor) (?:dues|balances?|outstanding))\b/iu', $text)) {
            return $this->selectAgentSkill('report-review', 'REPORT_MATCH', $principal, $channel, $opticalEnabled,
                'This report is unavailable under your current permissions.', ['payables.summary.v1']);
        }

        // 8. Finance / receivables review.
        if (preg_match('/\b(?:explain|why|breakdown|analy[sz]e)\b.{0,40}\b(?:receivables?|ageing|aging|dues|outstanding)\b|\b(?:receivables?|dues)\s+(?:analysis|explanation|why)\b/iu', $text)) {
            return $this->selectAgentSkill('finance-review', 'FINANCE_REVIEW_MATCH', $principal, $channel, $opticalEnabled,
                'You do not currently have permission to view receivables reports.');
        }

        // 9. GST review.
        if (preg_match('/\b(?:explain|breakdown|analy[sz]e)\b.{0,40}\b(?:gst|tax\s+summary|tax\s+liability)\b/iu', $text)) {
            return $this->selectAgentSkill('gst-review', 'GST_REVIEW_MATCH', $principal, $channel, $opticalEnabled,
                'You do not currently have permission to view GST summaries.');
        }

        // Keep a single report binding, including replies about verified customer and invoice IDs.
        $reportPatterns = [
            'copilot.help.v1' => '/^(?:hello|hi|help|what can you do|list (?:your capabilities|available reports)|explain available reports)[?.!]?$/iu',
            'documents.preview.v1' => '/^(?:view|show|preview|open)\s+(?:the\s+)?(?:invoice|purchase order|sales? order|document)\s+(?:#|[a-z0-9-]*\d)/iu',
            'receivables.invoice_allocations.v1' => '/\b(?:payments? (?:for|on|against) (?:this |the )?invoice|invoice allocations?)\b/iu',
            'receivables.invoices.v1' => '/\b(?:which|what|list|show|customer|those|these)\b.{0,45}\binvoices\b/iu',
            'accounting.statements.v1' => '/\b(?:balance sheet|trial balance|profit (?:and|&) loss|p&l)\b/iu',
            'knowledge.query.v1' => '/\b(?:company polic(?:y|ies)|return policy|return rules|return window|payment terms|tax profile|return panna ethana naal)\b|(?:திரும்ப வழங்கும் விதிகள்|திருப்பி அளிக்க எத்தனை நாட்கள்|நிறுவனக் கொள்கை|பணம் செலுத்தும் விதிமுறைகள்)/iu',
            'manufacturing.boms.v1' => '/\b(?:boms?|bills? of materials)\b/iu',
            'jobwork.status.v1' => '/\bjob\s*work status\b/iu',
            'orders.open.v1' => '/\b(?:open|pending)\s+(?:sales? |purchase )?orders?\b/iu',
        ];
        foreach ($reportPatterns as $key => $pattern) {
            if (preg_match($pattern, $text)) {
                return $this->selectAgentSkill('report-review', 'REPORT_MATCH', $principal, $channel, $opticalEnabled,
                    'This report is unavailable under your current permissions.', [$key]);
            }
        }

        // A short period-only reply may continue a previously authorized read.
        $previous = $context['previous_skill'] ?? null;
        if (!$hasWorkflowContext && in_array($previous, ['sales-analysis', 'finance-review', 'gst-review'], true)
            && preg_match('/^(?:(?:what about|and|for)\s+)?(?:(?:last|previous|this|current)\s+(?:month|quarter|week|year)|yesterday|today|Q[1-4](?:\s+\d{4})?)(?:\s+(?:vs\.?|and|versus|with)\s+(?:last|previous|this|current)\s+(?:month|quarter|week|year))?[?.]?$/iD', $text)) {
            return $this->selectAgentSkill($previous, 'READ_PERIOD_FOLLOW_UP', $principal, $channel, $opticalEnabled,
                'This report is unavailable under your current permissions.');
        }

        // Only clarify unmatched requests. Never turn a classifier result into an action grant.
        $clarification = null;
        if (config('ai_business_knowledge.enabled') && !$hasWorkflowContext) {
            if (preg_match('/\b(?:job[\s-]?work|dyeing|processor)\b/iu', $text)) {
                $direction = (new \App\Ai\Knowledge\JobWorkDirectionClassifier())->classify($text);
                $clarification = match ($direction['direction']) {
                    'company_owned_outward' => 'Is this company-owned material going to a processor? Confirm the job order and stage.',
                    'customer_owned_inward' => 'Is this customer-owned material? Confirm the customer job order and processing stage.',
                    default => $direction['question'],
                };
            } elseif (preg_match('/^(?:create|prepare|raise|draft|record)\b/iu', $text)) {
                $document = (new \App\Ai\Knowledge\SalesDocumentClassifier())->classify($text);
                $clarification = match ($document['classification']) {
                    'payment_receipt' => 'Which customer, invoice and payment reference should be reviewed?',
                    'sales_return' => 'Which original sales invoice and line should be reviewed for return?',
                    'quotation', 'sales_order', 'delivery_challan', 'direct_sales_invoice', 'service_sale' =>
                        'Confirm the sales document type, customer, items and quantities for review.',
                    default => null,
                };
            }
        }

        // 10. Default safe clarification for ambiguous or unmatched requests.
        $skill = $this->registry->get('clarification');
        return new RuntimeSkillSelection(
            skillId: $skill->id,
            skillVersion: $skill->version,
            owner: $skill->owner,
            reasonCode: $clarification === null ? 'AMBIGUOUS_OR_UNSUPPORTED' : 'BUSINESS_DETAILS_REQUIRED',
            allowedOperations: [],
            authorizedToolKeys: [],
            instructions: $skill->instructions,
            clarificationMessage: $clarification ?? 'Please specify whether you want a receivables, sales, inventory, GST, or open-orders summary, or state the exact action to review.',
            isClarification: true,
        );
    }

    /** Only unmatched, standalone analytical questions can incur a classifier call. */
    public function classifyRead(
        AiPrincipal $principal,
        string $text,
        RuntimeSkillSelection $fallback,
        callable $classify,
    ): RuntimeSkillSelection {
        if ($fallback->reasonCode !== 'AMBIGUOUS_OR_UNSUPPORTED'
            || !preg_match('/\b(why|how|what\s+(?:was|is|were|are)(?=.{0,64}\b(?:turnover|revenue|stock|dues|gst)\b)|compare|explain|analysis|analyse|analyze|trend|breakdown|yen|eppadi|epdi|evlo|evvalavu|ethana|ethanai)\b|ஏன்|எப்படி|ஒப்பிடு|எவ்வளவு|எத்தனை/iu', $text)
            || preg_match('/\b(create|prepare|draft|delete|update|send|approve|post|cancel|pay|transfer|purchase|supplier|vendor)\b/iu', $text)) {
            return $fallback;
        }

        $eligible = [];
        $catalog = new \App\Ai\Evaluation\SpecialistProfileCatalog($this->registry);
        foreach (['inventory', 'sales', 'finance', 'gst'] as $profile) {
            $candidate = $catalog->resolve($profile, $principal);
            if ($candidate['allowed_operations'] === ['read'] && $candidate['tool_keys'] !== []) {
                $eligible[] = $candidate['skill_id'];
            }
        }
        if (!$eligible) {
            return $fallback;
        }

        $result = $classify($eligible);
        if (!is_array($result) || array_keys($result) !== ['skill'] || !in_array($result['skill'], $eligible, true)) {
            return $fallback;
        }

        return $this->selectAgentSkill($result['skill'], 'CLASSIFIED_READ', $principal, 'sdk', false,
            'This report is unavailable under your current permissions.');
    }

    private function selectAgentSkill(
        string $skillId,
        string $reasonCode,
        AiPrincipal $principal,
        string $channel,
        bool $opticalEnabled,
        string $unauthorizedFallback,
        ?array $restrictToKeys = null,
    ): RuntimeSkillSelection {
        $skill = $this->registry->get($skillId);
        $authorized = $this->registry->resolveAuthorizedTools($skill, $principal, $channel, $opticalEnabled, $restrictToKeys);

        if ($authorized === []) {
            return new RuntimeSkillSelection(
                skillId: $skill->id,
                skillVersion: $skill->version,
                owner: 'php',
                reasonCode: $reasonCode . '_UNAUTHORIZED',
                allowedOperations: [],
                authorizedToolKeys: [],
                instructions: $skill->fallback,
                clarificationMessage: $unauthorizedFallback,
                isClarification: true,
                isDegraded: true,
            );
        }

        $context = [];
        if (config('ai_business_knowledge.enabled') && $skill->operations === ['read']) {
            try {
                $context = app(\App\Ai\Knowledge\BusinessKnowledgeContextReader::class)
                    ->forReadTools($principal, $authorized);
            } catch (\Illuminate\Auth\Access\AuthorizationException) {
                // Read permission does not imply access to business knowledge.
            }
        }

        return new RuntimeSkillSelection(
            skillId: $skill->id,
            skillVersion: $skill->version,
            owner: $skill->owner,
            reasonCode: $reasonCode,
            allowedOperations: $skill->operations,
            authorizedToolKeys: $authorized,
            instructions: $skill->instructions . ($context['reference'] ?? ''),
            metadata: $context ? ['knowledge' => $context['audit']] : [],
        );
    }
}
