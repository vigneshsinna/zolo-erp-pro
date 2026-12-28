# zoloERP Level 4 implementation plan

**Decision proposed on 28 December 2026** · [Target specification](zoloERP_LEVEL_4_AUTONOMOUS_AI_SPECIFICATION.md) · [Delivery sequence](#delivery-sequence) · [Acceptance cases](#acceptance-cases)

Keep the existing architecture. Give the shared ERP workflow responsibility for finishing a request across messages, orders and approvals. The first proof is one uploaded register with ten independent orders in a company with no matching customers or stock lenses. The second proof is a supplier bill without a purchase order where company policy permits it.

**Success for the operator** means staying in chat, confirming only business decisions, uncertain facts and required approvals. No reselecting a newly created customer. No opening ten rows to run stock or price checks. A request to prepare invoices ends at validated proposals. Creating a lab job, dispatching it and posting an invoice are separate outcomes.

## What changes for the operator

| Moment | Working tree today | Proposed behavior |
|---|---|---|
| Upload | The media worker separates optical rows and stops for review. | Keep the original and each row. If the user requested processing, start or resume one scoped workflow. A request to read the sheet remains read-only. |
| No matches | The desk exposes missing customers and lenses per order. | Group likely repeated references. Ask which refer to the same customer. Collect required missing fields once and offer permitted master proposals. |
| Approval | Individual workflows can resume after master creation. | Use the verified master receipt to update every still-valid dependent order. Run the next checks automatically. |
| Review | Opening a row starts its search. The user requests checks and confirms preparation. | Show shared questions in chat, with affected rows and source references. Keep the desk for comparison, bulk corrections and exceptions. |
| Completion | Row proposals are linked to media results. | Report distinct counts for prepared proposals, records actually created, waiting orders and exceptions. Show links and next actions. |

### Example conversation

Illustrative only. The counts below describe a synthetic acceptance fixture.


> **User** — Prepare invoices from this sheet.

> **Copilot** — I found 10 orders. No customer or stock lens matched. Are these custom lab orders or stock sales? Rows 2 and 7 both say “Nila Optical”. Do they belong to the same customer?

> **User** — Custom lab orders. Yes, same customer. Use our configured defaults.

> **Copilot** — Lab jobs need review before billing. Should I prepare the lab jobs first? I can use the configured customer group. Row 4 needs the sign on the right-eye power.

> **User** — Prepare the jobs. Leave row 4 for later.

> **Copilot** — Review the missing customer records here. I’ll resume the linked orders after each approved creation.

After required facts, checks and master approvals, a possible result is **9 lab proposals ready for review, 1 order deferred, 0 jobs created, 0 invoices posted**. A signed job approval changes only that job's result after the ERP returns a verified receipt. Keep the original invoice goal visible as waiting for fulfilment unless the user changes it.

## Architecture to retain

```mermaid
flowchart TD
    Entry["Chat, upload or confirmed voice"] --> Route["Existing turn routing and media intake"]
    Route -->|Read only| Read["Existing deterministic reads and bounded read planner"]
    Route -->|Confirmed business goal| Plan["BusinessWorkflowPlanner and BusinessWorkflowProgress"]
    Model["Approved model gateway and shared budget"] -.->|Extraction or ambiguous intent| Route
    Plan --> Resolve["Shared entity resolution and workflow tasks"]
    Skills["Runtime skills and reviewed industry knowledge"] --> Resolve
    Resolve -->|Missing facts| Ask["Grouped chat questions or optional Order Desk"]
    Ask -->|Validated correction| Plan
    Resolve -->|Eligible operations| Registry["Scoped capability and action registries"]
    MCP["MCP clients with explicit grants"] --> Registry
    Registry -->|Read and validate| ERP["Authoritative ERP services"]
    Registry -->|Prepare| Proposal["Versioned proposal and preview"]
    Proposal -->|Explicit signed approval| Executor["ApprovedActionExecutor"]
    Executor --> ERP
    ERP -->|Evidence and receipts| Plan
    Plan --> View["Live progress, exceptions and record links"]
```

Keep agent and model entry points. Do not add an agent, an optical execution engine or an internal MCP network hop. The PHP workflow owns state. Both agent entry points must use the same scoped state, knowledge, allowed tools and metering if they participate. Neither receives independent authority. Existing intent parsers and classifiers remain helpers.

## Evidence and gaps

Source inspection of local `main` at `c02f908d3212a8f930e53c22672a03cd0577e714`, also the local `origin/main` reference. The checkout includes substantial uncommitted work, including the register reviewer, lab adapter, register migration and target spec. The SHA alone does not reproduce this review. The code graph predates those changes. Current files take precedence. **Implemented** means code exists, **partial** means a missing connection, **missing** refers to the inspected path, and **unverified** requires runtime or owner evidence.

| Area | Status and source | Change |
|---|---|---|
| Agents and routing | **Partial.** [Chat controller](../app/Http/Controllers/Api/V1/AiChatController.php#L1417) constructs [ErpCopilot](../app/Ai/Agents/ErpCopilot.php). [DeepSeekAgent](../app/Ai/Agents/DeepSeekAgent.php#L98) is a provider wrapper used by the [CLI command](../app/Console/Commands/AiDeepSeekCommand.php#L57). Two cooperating order agents are unverified. | Keep current roles. Add task binding to [turn routing](../app/Ai/Orchestration/ChatTurnOrchestrator.php#L29). Do not assume DeepSeek owns OCR or order execution. |
| Media handoff | **Missing in the register path.** [Worker](../app/Ai/Multimodal/Services/MediaProcessingOrchestrator.php#L132) explicitly skips validation and preparation. [Bridge](../app/Ai/Multimodal/Services/NormalizedInputWorkflowBridge.php#L88) rejects combining rows. [Snapshot](../app/Ai/Multimodal/Services/MediaProcessingTaskService.php#L907) returns matches and row states. | Attach a parent workflow after authorized intake. Preserve the single-invoice guard, extraction revision, source expiry and read-only fallback. |
| Planning | **Implemented for declared processes, partial for batches.** [BusinessWorkflowPlanner](../app/Ai/Knowledge/BusinessWorkflowPlanner.php#L100), [progress](../app/Ai/Knowledge/BusinessWorkflowProgress.php#L30) and [schema](../database/migrations/2026_11_20_235002_create_ai_business_workflows_tables.php) already persist dependencies, revisions and evidence. [AiAgentOrchestrator](../app/Ai/Planning/AiAgentOrchestrator.php#L23) is a bounded read planner. | Add repeatable order instances and shared dependencies to business workflows. Keep read planner read-only. Use [checkpoints](../app/Ai/Planning/PlanCheckpointService.php) for leases and recovery only. |
| Matching, corrections and masters | **Partial.** [Batch lookup](../app/Ai/Services/BatchRecordResolutionService.php), [master approval and continuation](../app/Ai/Services/DependentMasterOrchestrator.php#L251), [conversation continuation](../app/Ai/Conversation/ConversationMasterContinuation.php) and [versioned tasks](../app/Ai/Services/WorkflowTaskStateService.php) exist. | Reuse one confirmed master across orders. Add structured grouped questions, affected-order revisions and receipt-based continuation. |
| Optical rules | **Partial.** [Register review](../app/Ai/Multimodal/Services/OpticalRegisterSales.php#L46) supports search, check and prepare. [Rules](../app/Services/Optical/OpticalRegisterRules.php) supply suggestions and price options. [Skill selector](../app/Ai/Skills/RuntimeSkillSelector.php#L107) currently returns clarification with no authorized operations. | Extract common server validation used by the desk and workflow. Replace the [desk-only fallback](../config/ai_runtime_skills.php#L49) only for eligible workflows. Preserve all confirmation and permission checks. |
| Tool and model controls | **Implemented in existing paths.** [MCP discovery](../app/Ai/Infrastructure/McpController.php#L97), [action registry](../app/Ai/Registries/ActionCapabilityRegistry.php#L163), [model gateway](../app/Ai/Gateway/ApprovedModelGateway.php#L276). | Intersect principal, channel, turn, operation, profile and active grants before discovery and again at invocation. Verify parity across SDK, MCP and internal calls. |
| Writes | **Implemented per action.** [Approval](../app/Ai/Services/ActionApprovalService.php#L56), [executor](../app/Ai/Services/ApprovedActionExecutor.php#L28), [sale](../app/Ai/Adapters/CommercialDocumentAdapter.php#L188), [lab jobs](../app/Ai/Adapters/OpticalLabAdapter.php#L78) and [execution policy](../app/Ai/Services/AutonomyPolicyService.php#L80). | Preparation stops before execution. The invoice command creates a sale. Never use it to save a draft. Preserve signed authorization for each write. |
| Chat and desk | **Partial.** [Lens panel](../resources/views/backend/ai/partials/optical_lens_panel.blade.php#L32) already starts hidden. [Order Desk](../public/js/ai-media-input.js#L755) opens on demand. [Manual controls](../public/js/ai-media-input.js#L1058) still drive checks. | Reuse both interfaces. Move responsibility for running checks to the server. Show contextual controls only. |
| Operations | **Unverified.** [Recent review](ai/agent-rollout/component-review-2026-12-28.md) and [activation notes](ai/agent-rollout/activation-2026-12-27.md) are prior evidence. | Verify effective switches, persistent worker, scheduler heartbeat, receipt recovery and company permissions in staging. |

### Resolve before enabling a workflow

1. **Process review.** [Optical stock and lab processes](../resources/ai/knowledge/industries/opticals/processes.json#L36), [Rx action](../resources/ai/knowledge/industries/opticals/actions.json#L5) and [sales invoice action](../resources/ai/knowledge/core/actions.json#L21) are drafts. The planner allows preview but refuses to start unreviewed processes. Obtain owner review of the required versions and dependencies. Never promote definitions automatically.
2. **Lab sequence.** The [lab process](../resources/ai/knowledge/industries/opticals/processes.json#L98) names sales order, QC, dispatch and invoice. The register uses `optical.rx_batch.create.v1` for per-eye jobs. Model the job explicitly. Confirm whether a sales order must precede it. Use separate reviewed variants where business rules differ. Verify actual QC, materials and dispatch records before downstream actions.
3. **Switches.** [Business planning](../config/ai_business_knowledge.php#L8) defaults off. The local environment file enables knowledge and the [read planner](../config/erp_ai.php#L43) but does not explicitly enable `AI_BUSINESS_WORKFLOW_PLANNER_ENABLED`. Check effective runtime configuration separately. Leave switches unchanged during planning.
4. **Permissions.** Today even lab review passes the direct-invoice gate first. Preserve that restriction during migration. Review route-specific access with the owner before any change. Never let a new workflow bypass a disabled action. A user without approval rights may request review only through an explicitly authorized, scoped handoff. Otherwise leave the action pending.

## State, APIs and recovery

### One source of truth for each fact

| Owner | Proposed contract |
|---|---|
| Media task and extraction | Own original media, row index, raw text, source location, confidence and extraction revision. Assign stable row IDs including unnumbered rows. Store references in the workflow. A changed extraction requires explicit reconciliation with previous rows and receipts. |
| Business workflow | One parent per scoped goal and source revision. Store requested outcome, plan version, knowledge hash and status. Add a unique scoped intake key covering actor, company, branch, financial year, thread, source revision and client request. Detect the same source submitted under another request and offer resume before creating another run. |
| Business workflow steps | Expand only reviewed templates. Use stable step keys per row and one step per confirmed shared entity. Store dependencies in existing `depends_on_json`. Reject cycles, unknown keys and unbounded expansion. Preserve existing unique workflow and step key. |
| [Workflow tasks](../database/migrations/2026_11_11_000002_create_ai_workflow_tasks_tables.php) | Use one typed task per concrete action with slots, provenance, issues, revision and proposal link. Add nullable indexed step-to-task and row references where needed. Resolve stock versus lab before assigning an action key. Keep unrelated drafts out of the active batch. |
| Clarifications | Persist question ID, reason, entity or field, source, affected row IDs, revisions, allowed choices, answer and reviewer. Reuse structured task issues where possible. Keep shared answers on their owning step. Add a scoped question table only if current storage cannot enforce unique answers and revision checks. |
| Proposals and executions | Each proposal belongs to exactly one step. One shared master step can serve many rows through its verified resource ID. Never link one proposal to several steps. Persist version, source hash, effect key and receipt reference. Keep audit events redacted and correlated. |
| Checkpoints | A short worker lease covers bounded work. Release it while waiting for a person. A lease timeout cannot authorize an action or erase the business task. Recheck task expiry, company, branch, financial year, actor, grants and knowledge version on resume. |

Use additive migrations after confirming indexes and retention in the target schema. Existing workflows keep their current behavior. Leave historical media snapshots untouched. An explicit resume can adopt a compatible old snapshot only after checking its source, ownership and existing proposals. Never auto-run old uploads.

### Example dependency graph

```mermaid
flowchart LR
    Sheet["Sheet and confirmed goal"] --> Shared["Rows 2 and 7 confirmed as one customer"]
    Shared --> Master["One customer proposal if missing"]
    Master --> Receipt["Verified customer ID"]
    Receipt --> R2["Order 2 checks"]
    Receipt --> R7["Order 7 checks"]
    Sheet --> R4["Order 4 waits for power sign"]
    Sheet --> Other["Other independent rows"]
    R2 --> P2["Proposal 2"]
    R7 --> P7["Proposal 7"]
    Other --> Ready["Eligible proposals"]
```

After the master commits, bind its ID only where the expected dependency and row revision still match. An edit to row 7 while approval is pending must not overwrite the edit or hold up row 2. If the master already exists after a concurrent creation, rerun scoped duplicate resolution before reuse.

### Transition rules

- Receive the goal, plan dependencies, then resolve each eligible row. Each row can wait for a fact, wait for authorization, become ready, execute, or finish independently. Track failures, deferrals and cancellation explicitly. A batch with mixed results remains resumable.
- For a preparation goal, count a current validated proposal as prepared. Derive this view independently of the existing execution timeline. Never mark a reviewed action executed without its receipt. Recalculate totals after withdrawal, expiry, correction or rejection.
- A confirmed correction invalidates affected descendants, previews and approvals. Regenerate only those outputs. Keep committed records intact. Use the existing authorized reversal or correction process for posted records.
- Resume after a validated answer, approval receipt, verified external milestone or worker recovery. Claim each step atomically with an expected revision and stable effect key. Dispatch follow-up work after commit. A reconciler detects missed events. Stop on no progress, stale evidence, budget exhaustion, cancellation or expiry.
- On uncertain outcomes, check execution receipts and adapter recovery before any retry. Never retry an unresolved preparation or financial write blindly. With no conclusive evidence, pause for reconciliation. Cancellation blocks pending work and reports committed or in-flight results after reconciliation.
- Keep one budget across model calls, turn processing and retries. Use PHP and domain services for matching, calculations and policy. Meter extraction and genuinely ambiguous language through the approved gateway. Avoid model calls per row. Preserve safe deterministic work during provider outages and disclose what remains blocked.

### API and interface changes

Extend [business workflow routes](../routes/api.php#L278) and [existing task and media routes](../routes/web.php#L269). Keep current clients working. New fields are optional for legacy clients.

- Return a scoped workflow reference from the media result. The existing show endpoint projects goal, revision, counts, per-row state, source links, pending questions, proposal versions and verified receipts. REST and SSE must expose the same facts. Reconnect loads the current snapshot.
- Route chat, confirmed voice and desk edits through the same typed correction or clarification command. Include workflow, row or question ID, expected revision and client turn ID. Reject stale changes with HTTP 409 and reload. If multiple workflows fit, ask which one. Standalone reads leave tasks unchanged.
- Require server-side validation of typed answers and domain evidence. A client-supplied validator name, hash, message or uploaded instruction cannot establish stock, QC or delivery. Recompute evidence before advancing and before executing.
- While a batch owns a row, the legacy row endpoint must use that same task or return its current state. Prevent a second proposal through an old tab. Keep the existing review confirmation requirement. A conversation may supply equivalent explicit confirmation. Never have a worker synthesize `confirmed=true`.
- Show progress, **Review orders**, **View original**, grouped choices, changed fields, approval scope and actual document links in existing ERP components. Keep the composer accessible with keyboard and small screens. Support manual review and reconnect recovery without inventing progress.

## Delivery sequence

Each phase ends with a small reviewable change, targeted tests, updated diagrams, evidence, unresolved blockers and a rollback check. The IDs below follow the Level 4 spec, independent of the older agent rollout numbering.

| Phase | Work in dependency order | Exit gate |
|---|---|---|
| 0 · Baseline | Preserve the current work on a reviewed feature branch. Capture the working snapshot, permission matrix, definitions, effective switches and sanitized ten-row transcription. Measure current clicks, questions, model calls and DB effects on empty and populated fixtures. | Reproducible baseline, documented policy decisions and reviewed test definitions. This document supplies source evidence only. |
| 1 · Durable batch | Add the scoped intake key, repeated step bindings and row projection. Connect media completion to the existing planner behind a default-off company flag. Start with read-only shadow evaluation on fixtures. | One upload produces ten distinct rows, including repeated customers and unnumbered rows. Refresh, duplicate delivery and restart produce the same IDs and zero ERP effects. |
| 2 · Resolution and masters | Batch exact IDs, normalized names, approved aliases, candidates and duplicates. Use existing master fields and company defaults. Offer select, create or correct. Persist reviewer and revocation for learned aliases. Bind one receipt to all valid dependants. | Empty company can create permitted masters through existing explicit approvals in isolated tests. Repeated names never silently merge. Missing mandatory data stays blocked. |
| 3 · Conversation | Group decisions by entity, field and affected rows. Support partial replies, typed choices, voice confirmation, corrections, defer, skip and authorized escalation. Invalidate stale descendants. | No repeated confirmed question. Changing one order preserves other rows and unrelated drafts. Rejected or stale approvals cannot advance. |
| 4 · Industry rules | Share one contract for required facts, candidate searches, validators, milestones and eligible action keys. Move stock and lab checks into the common server path. Align reviewed process definitions with actual adapters. | Stock, custom Rx and missing family are distinct. Verify prescription, quantity, price, availability, tax and lab milestones against ERP evidence. |
| 5 · Conversation UI | Bind the existing desk and chat to the same snapshot. Add compact progress, source comparison, exception filters, bulk edits and per-action review. | Complete routine fixture without opening the desk. Verify desktop, mobile, supported POS, keyboard, reconnect and manual fallback. |
| 6 · Governed execution | Connect approved decisions to existing executor, receipt reconciliation and post-commit continuation. Recheck proposal version, expiry, permissions, period, duplicate risk, price, stock and credit. | No unauthorized or duplicate effects. Exact stock, sale, journal and audit deltas. Draft request causes zero invoice, stock or ledger writes. |
| 7 · Pilot and expansion | Prove a no-PO supplier bill using the same planner, with duplicate, supplier, UOM, tax, warehouse and policy checks. Run staging, recovery and rollback rehearsals before a single-company pilot. | All applicable cases pass with evidence. Owner accepts supported scope and thresholds before expansion. |

**First implementation change** — add a failing register-to-workflow contract test beside [MediaProviderBudgetTest](../tests/Feature/Ai/Multimodal/MediaProviderBudgetTest.php#L187). With the feature off, retain the existing review response. With a reviewed test template and the feature on, create a single parent and ten stable rows, replay the request, block one row and reload the remaining nine. Assert zero new masters, proposals, jobs, sales, stock movements and ledger entries. This proves the handoff before allowing writes.

## Business rules for the first pilot

- Preserve source signs, decimals, eye, SPH, CYL, AXIS, ADD, diameter, blank values, quantities and unnumbered entries. Blank never means zero. Require confirmation for unclear or significant readings. Do not derive prices from margin notes.
- Carry forward the recorded local conventions for 1P, 2P, half singles, explicit lens choice and per-line POS minimums only where configured. Confirm pair-to-piece conversion per product. Keep KBF, UC, HMC, thin and supra as candidates until company mappings are approved.
- **Stock** requires a confirmed eligible identity, unit, warehouse, dated rate, applicable plan, tax, credit and available quantity. Check combined demand across rows against the same warehouse and product. Recheck under the existing domain locks at execution. Never substitute, oversell or stack price plans silently.
- **Lab** requires explicit route, per-eye specification, finish, pieces, manufacturing configuration and material checks. Keep QC, dispatch and invoice milestones separate. Missing stock alone does not establish lab intent.
- **Missing product family** permits a governed master proposal only after duplicate checks and required attributes. Do not create a SKU per prescription unless configured. Missing address, GSTIN, credit terms, warehouse, group or price remain unresolved where mandatory.
- **Authority** stays with the ERP. Read and check automatically within grants. Prepare only under confirmed intent and required review. Master creation and each transaction require separate signed approval. No inferred approvals, bulk posting, credit override or inventory adjustment.

## Acceptance cases

All cases below are **not run in this planning pass**. Use sanitized documents, human-verified transcription, fake providers and disposable MySQL first. Test live provider metering separately. Never use production records for destructive tests.

| Spec cases | Proof required |
|---|---|
| E01, E02, E03, E04 | Empty and populated companies, one shared identity with separate orders, ambiguous names clarified once. Compare task bindings, row counts and master IDs. |
| E05, E06, E07 | Verify family versus custom job, signs and blanks, missing prices and shortages. Only affected rows wait. No fabricated data or accidental SKUs. |
| E08, E11, E12, E14 | Denial, permission revocation, material correction, cross-company, branch, year and document instructions. No stale execution or disclosure through API, SSE, desk or MCP. |
| E09, E10, E13, E19 | Restart, timeout after commit, duplicate workers, concurrent creation, partial failure and cancellation. Count receipts and reconcile each ERP effect exactly once. |
| E15, E16 | No-PO bill allowed and denied by policy. Distinguish prepare from post. Verify tax, inventory, journal totals and zero unintended postings. |
| E17, E18 | Existing screens, API contracts, AI off and on, desktop, mobile and supported POS. Capture actual interactions and screenshots on the same fixture. |
| E20 | Fail provider and exhaust budget mid-task. Assert saved state, bounded recovery, no duplicate debits and continued authorized deterministic checks. |

Extend [workflow state tests](../tests/Feature/Ai/BusinessWorkflowStateMachineTest.php), [planner hardening](../tests/Feature/Ai/Knowledge/KnowledgePlannerHardeningTest.php), [master continuation](../tests/Feature/Ai/Clarification/OpticalDependentMasterContinuationTest.php), [checkpoint recovery](../tests/Feature/Ai/Planning/PlanCheckpointRecoveryTest.php) and [turn parity](../tests/Feature/Ai/Orchestration/ChatTurnOrchestratorParityTest.php). Retain redacted traces, database assertions, financial comparisons and actual provider attempts alongside results.

**Release targets** — zero mandatory module changes or manual stock and price checks for supported routine cases, zero repeated confirmed questions, zero guessed prescriptions, zero duplicate writes, unauthorized postings or scope leaks. Require 100% resumption for successful tested dependencies and 100% audited effects. Target at least 80% fewer manual interactions on identical tasks, counting required approvals in both runs. Record latency, credits, provider calls, exception rate and completion rate before setting performance thresholds.

**Rollout** — default off, then synthetic read-only shadow, isolated preparation, staging with approved writes, one company and one branch, then expansion. Verify framework, tenancy, financial, operations and pilot gates in [repository guidance](../AGENTS.md#L237). Extend to purchasing, sales, manufacturing, transfers and settlements through reviewed templates and existing permissions.

**Rollback** — stop new admission and queued continuation, block pending batch execution at the executor, release leases, reconcile in-flight receipts and retain the audit trail. Restore the current review flow for new uploads. Show existing batches read-only until reconciled. Keep committed records and additive data. Use authorized reversal when necessary. Re-enable only after a replay rehearsal proves no duplicate effects.
