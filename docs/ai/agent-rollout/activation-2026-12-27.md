# AI integration and local activation

[Notion architecture](https://app.notion.com/p/443663464b7781c19012e36d8b280a65?pvs=204) · [Component index](ai-components.csv) · [Live results](live-activation.csv)

## Local implementation on 27 December 2026

This snapshot covers the local working tree based on c02f908. The activation record describes a fresh Laravel process. Production settings, long-running workers and deployment are outside this verification. Tenant grants, subscription checks and branch scope still apply. The default remains read-only.

## How a turn runs

Solid paths are available locally subject to authorization. Dotted paths require another switch, owner approval or a rollback. The fixed inventory plan runs without a language model. A company policy lookup reads tenant settings independently of the static knowledge pack. The scheduler edges show registered commands. No recurring scheduler heartbeat was verified.

```mermaid
flowchart TD
  UI[Chat and workspace] --> API[AiChatController and authentication]
  Media[Voice and image intake] --> Workers[Media jobs and perception routing]
  Workers --> API
  API --> Scope[Company, actor, branch, fiscal year and thread]
  Scope --> Receipt[Atomic receipt and replay check]
  Receipt --> Router[ChatTurnOrchestrator and ChatIntentRouter]
  Receipt -. rollback .-> Legacy[Inline controller routing]
  Router --> Exact[DeterministicReadRouter]
  Router --> Guided[ConversationTurnRouter and owned tasks]
  Router --> Skill[RuntimeSkillSelector and registry]
  Guided -->|No workflow match| Skill
  Skill -->|Ambiguous eligible read| Classify[Metered read classifier]
  Classify --> Filter[Authorized skill and tools]
  Skill --> Filter
  Skill --> Clarify[Ask for missing input]
  Filter -->|Explicit PO| Guided
  Filter -->|Low stock and open POs| Plan[Validated two-step read plan]
  Filter --> Copilot[ErpCopilot]
  Plan --> Checkpoint[Checkpoint and resume remaining read]
  Checkpoint --> Reads
  Copilot --> Model[ApprovedModelGateway and credit metering]
  Classify -->|Model admission| Model
  Model -->|Copilot requests only| Tools[Scoped SDK tool calls]
  Exact --> Reads[Authorized ERP reads]
  Tools --> Reads
  Plan --> Reads
  Catalog[Shared catalog and exposure policy] --> Filter
  Catalog -->|Unscoped discovery| Tools
  Catalog --> Discovery[Capability discovery API]
  Reads --> ERP[ERP services and scoped database]
  Reads --> Settings[Company policy and branch settings]
  Guided --> Draft[Validated draft and versioned proposal]
  Draft --> Approval[Human approval and execution recheck]
  Approval --> ERP
  ERP --> Facts[Verified facts and warnings]
  Settings --> Facts
  Facts --> Verify[Evidence checks and verified summaries]
  Verify --> Reply[Answer, thread and audit]
  ERP -->|Authorized lookup| ScopedFacts[ScopedBusinessFactReader]
  ScopedFacts --> Knowledge
  Profiles[Industry, subtype and branch role] --> Knowledge[BusinessKnowledgeContextReader]
  Pack[95 definitions in registry] --> Knowledge
  Knowledge -. reviewed terms only .-> Filter
  Knowledge -. reviewed action context .-> Guided
  Pack -. reviewed processes only .-> Process[BusinessWorkflowPlanner disabled]
  Process -. independent approval per action .-> Draft
  Docs[Document retrieval and Qdrant disabled] -. separate retrieval .-> Tools
  MCP[MCP disabled] -. grant required .-> Catalog
  Timer[Laravel scheduler] --> Checkpoint
  Timer --> Rules[Scoped schedule worker]
  Rules --> Reads
  Reply --> Review[Run, usage and release review]
```

## Inventory and connections

The static index covers 521 files, including 357 in app/Ai across 32 directories. The repository file `docs/ai/agent-rollout/ai-components.csv` records paths, referenced classes, incoming references, direct switches, test references and identical files. Regenerate with `python scripts/ai_component_inventory.py`. The index uses identifier matches. Container registration, configuration, dynamic calls and similarly named classes require separate review. Code references alone cannot establish runtime traffic.

| Area | Connection and state |
|---|---|
| API, workspace, jobs and media | Routes and controllers establish the principal. Media jobs use a separate perception client. The reasoning gateway and perception selector can read platform overrides. Only text reasoning was tested against a live provider here. |
| Orchestration, conversation and deterministic reads | Receipts protect retries with a stable client turn ID. Owned workflow state and exact reads precede model fallback. A denial stays terminal. |
| Skills, agents and planning | 12 registered skills. Sales, inventory, finance, GST and report reads use authorized tools. Exact reads, workflow, document intake and clarification have distinct owners. PO preparation enters guided review. Optical review is gated. Purchase history asks for clarification because a verified price-history binding is missing. |
| Capabilities, handlers, tools and security | Exposure policy checks actor, operation and channel. Dedicated SDK tools and reads precede generic preparations under the discovery cap. Legacy SDK discovery and inline routing remain rollback paths. Stock adjustment aliases overlap and must retain separate permission checks. |
| Knowledge and evidence | Six authorized read bindings can receive bounded entity terminology. Workflow action metadata uses the current profile and subtype. The audit stores catalog, profile and source-reference hashes plus definition versions. The inventory plan consumes allowed tool keys and records the selection. Static text cannot add steps or establish amounts. |
| Registries, requirements, schemas, adapters and imports | Validation, preparation, proposal version, approval and execution remain separate. Existing ERP services own accounting, inventory and reversal behavior. Test fixtures can exercise approved writes. Live probes use read-only actors. |
| Gateway, billing, telemetry and evaluation | Admission, usage and tool records support replay and release review. Benchmark mode, tracing and Langfuse remain off locally. |
| Scheduling, communications, events and infrastructure | Schedule and recovery commands are registered. External reminders, internal event ingestion, general async execution, streaming, MCP and autonomous execution remain off. Media has its own async switch. |
| Documents and automation | Uploaded media processing is separate from indexed document retrieval. Document retrieval, Qdrant, optical triggers, lab and cross-store features remain gated. Contracts and DTOs carry scoped input and output between these components. |

## Overlap and disconnected components

The scan found no byte-identical indexed files. The two routers and discovery implementations are deliberate alternatives. Shared discovery previously truncated stock preparation tools. Prioritization now keeps dedicated tools ahead of generic setup entries without increasing the cap. The two planners have different responsibilities. One performs a bounded pair of reads. The other requires reviewed process definitions and separate approval for actions.

Ten classes have no direct non-test identifier reference in the scan. Treat them as review candidates. None was automatically removed or exposed. The release and export scripts account for two additional classes, AutonomyReleaseGate and ExecutedEvidenceReport, that have no direct application caller.

| Candidates | Decision |
|---|---|
| OpticalDeterministicTriggers, ReadDocumentKnowledge | Separate optical and document capabilities remain off. |
| ScenarioEvidenceRecorder, SpecialistProfileCatalog | Evaluation helpers. No evidence of a live chat dependency. |
| JobWorkDirectionClassifier, SalesDocumentClassifier | Standalone classifiers. Domain workflow tests do not establish chat routing through them. Automatic transaction selection remains gated. |
| VerifiedMediaAsset, CreateCompanyGroupInputSchema | Data and schema types. Confirm consumers before registration or retirement. |
| AutonomyExecutionPreflight, SetupReadinessService | No live caller identified. Preserve explicit approval and existing setup validation. |

## Knowledge and approval boundary

The registry loaded 27 entities, 24 actions, 19 relationships, 14 processes and 11 policies. All 95 are drafts. Ten direct holds and five dependent definitions need resolution. The remaining 80 await review or prerequisite checks. No owner approval was recorded. Reviewed fixture data exercised the positive path and knowledge drift rejection. Current draft content adds no model instructions. Company return rules come from settings. Missing payment terms remain unavailable.

[Knowledge approval register](https://app.notion.com/p/443663464b7781e7abc2de1763d519b8)

## Activation order and rollback

1. Applied only the local receipt and checkpoint table migrations. Enabled AI_ATOMIC_TURN_RECEIPTS_ENABLED and AI_TURN_ORCHESTRATOR_ENABLED after admission and parity tests.
2. Enabled AI_SHARED_CAPABILITY_DISCOVERY_ENABLED, AI_AGENT_PLANNER_ENABLED and AI_PLAN_CHECKPOINTS_ENABLED. Verified the inventory recovery prerequisites and tested denial, resumption and replay.
3. Enabled AI_BUSINESS_KNOWLEDGE_ENABLED and AI_BUSINESS_SEMANTIC_ENABLED. Kept the process planner, service bill, job work and optical switches off. Domain fixtures use explicit overrides.
4. Enabled AI_SCHEDULED_READ_SUMMARIES_ENABLED locally after schedule deduplication, permission revocation, rollback and outage tests. Inventory summaries are eligible. Receivables automation remains off. There were zero summary rules at activation. No rule was created. The scheduler lists plan recovery every minute and schedule dispatch every five minutes. A one-off recovery command succeeded with no pending plans. A recurring scheduler heartbeat and worker reload remain unverified.

To roll back, disable affected flags in reverse order, refresh cached configuration if used and restart affected workers. Preserve receipts, checkpoint rows, approvals and invocation ledgers. Review unfinished runs before retrying. Verify a scoped read, a denied request and a replay. No tenant setting or production flag changed in this activation.

## Evidence and limits

The combined regression run passed 138 of 139 tests. The developer engine override test returned 503 while the disposable database lacked platform_ai_settings. After confirming the migration was present, the focused run passed 18 of 18 tests with 125 assertions, including engine switching, reset, approval boundaries, scheduling and skill selection. The runs overlap. Eleven PHP files passed syntax checks.

Nine live scenarios passed across runs. Six sales and stock cases passed in the combined probe. The English policy check initially rejected a narrow space in the answer. After fixing that check and hardening policy output, all three policy cases passed together. A separate check matched the saved values from all nine responses, including the raw model drafts. A Tamil draft contained mixed-script text. The final policy template returned the supported rule in English.

Live NVIDIA Copilot used synthetic records through the local authenticated chat endpoint. Each case checked the selected skill, recorded tool, two metered reasoning steps, raw draft value, ERP fact, final answer and replay with the same run ID. No action proposal was allowed. English, Tamil and Tanglish refer to input language. Verified templates can answer in English.

| Scenario | Profile and language | Skill and single tool | Verified outcome |
|---|---|---|---|
| Branch close after returns | Textile, English | sales-analysis → sales.summary.v1 | October 2026 net ₹2,021 |
| Count across warehouses | Opticals, Tamil | inventory-review → inventory.stock_summary.v1 | 73 PCS, variance disclosed, valuation withheld |
| Net revenue | General trading, Tanglish | sales-analysis → sales.summary.v1 | October 2026 net ₹2,021 |
| Two additional revenue questions | General trading, English and Tamil | sales-analysis → sales.summary.v1 | Both ₹2,021, October only |
| Additional stock question | General trading, Tanglish | inventory-review → inventory.stock_summary.v1 | 73 PCS with variance |
| Return approval threshold | General trading, all three languages | report-review → knowledge.query.v1 | 17 days. Later returns need approval. The amount limit applies separately. |

Reproduction uses 43 units at ₹47 in October and a separate September transaction of ₹2,350. The common fixture has no returns. The optical case exercises an ordinary stock read under an optical profile. The live probe does not establish specialized lens selection, autonomous execution or correctness of every sentence in a model draft.

The English turnover question originally stopped at clarification. The classifier now accepts bounded “what was” revenue questions. The harness handles narrow spaces and subscript digits. The policy answer now renders the stored approval threshold directly, avoids invented branch counts and preserves a zero-day setting. ReturnService checks both elapsed days and amount.

Disposable MySQL scenarios covered company-owned material processing with stock capitalization, customer-owned material with charge-only billing, optical purchase order and receipt, invoice-before-receipt denial, optical sales order gates, guided PO replay and cancellation, approved quotation and sales invoice posting, supplier clarification, read-only denial and checkpoint recovery. Combined inventory and purchase order queries used two authorized reads without a provider in all three languages. These transaction tests were isolated from real company records.

## Reproduction

Use the disposable MySQL configuration in phpunit.ai.xml. The live command uses the configured NVIDIA credentials and incurs provider usage. Test company data is synthetic. The local switches are in the ignored environment file. The example file retains opt-in defaults.

```powershell
php vendor/bin/phpunit -c phpunit.ai.xml tests/Feature/Ai/Orchestration tests/Feature/Ai/Metering tests/Feature/Ai/Capabilities/SharedCapabilityDiscoveryTest.php tests/Feature/Ai/Planning  tests/Feature/Ai/Conversation/BusinessKnowledgeSupplierWorkflowTest.php tests/Feature/Ai/Conversation/UnifiedBusinessConversationTest.php tests/Feature/Ai/Knowledge tests/Feature/Ai/BusinessWorkflowApiTest.php tests/Feature/Ai/BusinessWorkflowStateMachineTest.php tests/Feature/Ai/JobWork/BothDirectionJobWorkOrchestrationTest.php tests/Feature/Ai/Optical/OpticalCommercialWorkflowParityTest.php tests/Feature/Ai/Commercial/ControlledPreparationHandoffTest.php tests/Feature/Ai/Commercial/SalesAndSettlementChatWorkflowTest.php tests/Feature/Ai/Multimodal/MediaWorkerRecoveryMysqlTest.php tests/Feature/Ai/Skills/RuntimeSkillSelectionTest.php tests/Feature/Ai/Capabilities/ReadOnlyEnforcementTest.php tests/Feature/Ai/Scheduling tests/Feature/Ai/Evaluation/BusinessKnowledgeEvaluationAndMeteringTest.php tests/Feature/Ai/PlatformAiEngineConfigTest.php tests/Unit/Ai/Multimodal/GeminiPerceptionAndRoutingTest.php tests/Feature/Ai/Evidence tests/Unit/Ai/VerifiedSummaryBuilderTest.php
php vendor/bin/phpunit -c phpunit.ai.xml --filter "PlatformAiEngineConfigTest|KnowledgePlannerHardeningTest|test_return_window|test_company_knowledge_does_not_invent_payment_terms|test_policy_queries|test_combined_inventory_review|test_classifier_cannot_expand|ScheduledReadsAndRolloutRehearsalTest" tests/Feature/Ai/PlatformAiEngineConfigTest.php tests/Feature/Ai/Knowledge/KnowledgePlannerHardeningTest.php tests/Feature/Ai/Skills/RuntimeSkillSelectionTest.php tests/Feature/Ai/OperationalAndActionProposalsTest.php tests/Feature/Ai/Scheduling
$env:ZOLO_LIVE_E2E = '1'
$env:ZOLO_CASES = 'policy-en,policy-ta,policy-mix,industry-en-sales,industry-ta-stock,industry-mix-sales,holdout-en-sales,holdout-ta-sales,holdout-mix-stock'
try {
    php vendor/bin/phpunit -c phpunit.ai.xml --filter multilingual_live tests/Feature/Ai/Skills/RuntimeSkillSelectionTest.php
} finally {
    Remove-Item Env:ZOLO_LIVE_E2E, Env:ZOLO_CASES
}
```

## Local configuration snapshot

Booleans from a fresh application process. One means enabled. Tenant-level and channel-level overrides are separate.

```text
ai_actions.foundation_enabled=1
ai_actions.execution_enabled=1
ai_autonomy.policy_management_enabled=0
ai_autonomy.automatic_execution_enabled=0
ai_business_knowledge.enabled=1
ai_business_knowledge.semantic_enabled=1
ai_business_knowledge.planner_enabled=0
ai_business_knowledge.service_bill_enabled=0
ai_business_knowledge.job_work_enabled=0
ai_business_knowledge.opticals_enabled=0
ai_business_knowledge.opticals_lab_enabled=0
ai_business_knowledge.opticals_cross_store_enabled=0
ai_business_knowledge.opticals_mcp_enabled=0
ai_capabilities.shared_discovery_enabled=1
ai_communications.reminders_enabled=0
ai_credits.enabled=1
ai_documents.enabled=0
ai_documents.qdrant.enabled=0
ai_evaluation.enabled=0
ai_events.internal_schedule_ingestion_enabled=0
ai_infrastructure.async_execution_enabled=0
ai_infrastructure.scheduling.enabled=1
ai_infrastructure.mcp.enabled=0
ai_infrastructure.mcp.governed_proposals_enabled=0
ai_infrastructure.mcp.commercial_prepare_enabled=0
ai_infrastructure.mcp.outbound.enabled=0
ai_infrastructure.langfuse.enabled=0
ai_multimodal.enabled=1
ai_multimodal.multilingual_fallback_enabled=0
ai_multimodal.remote_url_ingestion_enabled=0
ai_multimodal.async.enabled=1
erp_ai.enabled=1
erp_ai.conversation_enabled=1
erp_ai.streaming_enabled=0
erp_ai.atomic_turn_receipts_enabled=1
erp_ai.turn_orchestrator_enabled=1
erp_ai.skill_classifier_enabled=1
erp_ai.runtime_skills_enabled=1
erp_ai.agent_planner_enabled=1
erp_ai.preparation_handoff_enabled=1
erp_ai.plan_checkpoints_enabled=1
erp_ai.scheduled_read_summaries_enabled=1
erp_ai.read_only=1
erp_ai.provisioning_policy.inherit_installation_enabled=1
erp_ai.provisioning_policy.default_read_only=1
erp_ai.trace_enabled=0
95 total. 0 reviewed.
12 skills
```
