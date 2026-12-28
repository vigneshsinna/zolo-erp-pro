# zoloERP — Level 4 Governed Autonomous AI

**Status:** Proposed target architecture and implementation specification  
**Reference use case:** Handwritten LENZ-BREEZE optical order sheet, 14 December 2026  
**Scope:** Shared ERP AI operating layer, all supported industries  
**Evidence:** Supplied UI screenshots and prior architectural discussions. Current repository implementation has not been audited; proposed gaps must be verified before development.

## 1. Vision

The user communicates what needs to be done, not how to navigate the ERP to do it. The agent owns the task from intent through dependency resolution, clarification, validation, governed execution and completion reporting.

Move from AI-assisted data entry to conversation-first, governed autonomous operations. Conversation is the primary interaction, not the definition of autonomy. Level 4 is a project-specific maturity target: independent completion of permitted tasks, with human involvement only for unresolved business decisions, missing mandatory facts or required authorization.

## 2. Current problem

The screenshots show extraction of ten optical orders, customer matching status, prescription fields, an Order Desk and manual search/stock/price controls. The user reports that no matching customers or stock lenses exist in the current company. The resulting workflow requires leaving the conversation to create masters, returning to select them, entering quantities and initiating checks. This shifts work back to the operator.

Retain the useful extraction and review capabilities. Remove mandatory navigation and manual orchestration. Do not infer from screenshots alone that backend services are absent.

## 3. Non-negotiable architecture principles

- Reuse the existing two-agent architecture, shared governed action engine, MCP discovery, approved model gateway and business knowledge layer where verified. Do not introduce a third agent or a parallel optical execution engine.
- Deterministic first, LLM second: PHP/SQL and domain services own calculations, matching rules, tax, inventory, pricing, permissions and posting. LLM handles unstructured extraction, intent, ambiguity and explanation.
- No direct LLM database writes, invented master IDs, fabricated values, bypassed approvals or unregistered execution tools.
- All actions scoped to authenticated tenant/company, branch, financial year and permissions; validate again at execution.
- Conversation-first UI with optional contextual review. Use existing global theme tokens and reusable components; no hardcoded UI colours or separate AI design system. Maintain supported web, mobile and POS parity where applicable.
- Preserve existing APIs and manual ERP workflows; introduce changes incrementally behind feature flags.

## 4. Target architecture

```mermaid
flowchart TD
 A[Chat, document, voice] --> B[Existing agent orchestration]
 B --> C[Persistent task planner and dependency graph]
 C --> D[Shared entity resolution and clarification]
 D <--> E[Industry skills and approved knowledge]
 D --> F[Shared MCP tool discovery]
 F --> G[Governed action proposals and execution]
 G --> H[Deterministic ERP domain services]
 H --> I[Persist results and audit events]
 I --> C
 D --> J[Conversational questions and optional review]
 J --> C
 C --> K[Completion and exception summary]
```

Logical responsibilities, not a mandate to create new services for every box. Audit and extend existing components first. Both existing agents must share task state, tool contracts, knowledge access and execution governance according to their verified responsibilities.

## 5. Reference workflow: ten optical orders

1. User uploads the sheet and requests processing or invoice preparation. If intent is unclear, ask whether to prepare stock sales, lab orders or another transaction.
2. Extract all ten apparent entries, including unnumbered rows; retain original image, row provenance, raw text and field confidence. Do not equate extraction with verified prescription accuracy.
3. Batch search customers, aliases, lens families, SKUs, warehouse defaults, units, prices and fulfilment rules within the permitted company.
4. Group repeated customer references (e.g. Nila Optical) as candidate shared identities while preserving separate orders. Confirm ambiguous matches.
5. Propose missing customer masters using approved defaults. Ask once for shared business decisions; request only required missing facts. Never invent GSTIN, contact details, addresses or credit terms.
6. Resolve optical fulfilment: existing stock SKU, configured prescription/lab product, or genuinely missing product family. Do not create one SKU per prescription unless company configuration requires it.
7. Prepare governed master creation proposals and obtain authorization where required. If user lacks permission, route to an authorized approver; keep task pending.
8. After successful creation, bind returned master IDs to every relevant pending order and automatically resume the original task.
9. Validate prescriptions, quantities, unit conversions, warehouse, pricing, tax, availability and fulfilment. For lab orders, validate required manufacturing configuration and material availability.
10. Prepare eligible transaction drafts. Do not post invoices simply because the user asked to prepare them. Apply configured approval and fulfilment rules before posting.
11. Continue independent eligible orders while isolating unresolved exceptions. Report actual results, record references, blockers and next actions.

### Illustrative conversation (not actual execution)

**User:** Process this optical order sheet and prepare sales invoices.

**Agent:** I extracted ten orders. No matching customers or stock lenses were found. I can prepare the missing customer records. Should I use the configured customer group and credit policy? Are these stock sales or prescription lab orders?

**User:** Use the default customer group. These are lab orders.

**Agent:** I will prepare the missing masters and lab orders using approved configuration. I need confirmation for the unclear prescription values and any missing mandatory product attributes. I will continue the other orders where possible.

After approval, the agent creates permitted records, resumes the task, validates downstream dependencies and reports actual drafts or remaining blockers. No repeated selection of newly created customers is required.

## 6. Shared task orchestration

Persist a parent task with child orders and a dependency graph. Suggested logical fields: task ID, tenant/company/branch/FY, actor, intent, source references, plan version, status, dependencies, proposals, approval references, idempotency keys, result IDs, errors and timestamps. Map these to existing schemas before adding tables.

Suggested states: RECEIVED, PLANNING, RESOLVING, WAITING_FOR_CLARIFICATION, WAITING_FOR_APPROVAL, READY, EXECUTING, PARTIALLY_COMPLETED, COMPLETED, FAILED, CANCELLED. Child tasks have independent state; parent status is derived from actual outcomes.

```mermaid
stateDiagram-v2
 [*] --> Resolving
 Resolving --> WaitingForClarification: Missing fact
 WaitingForClarification --> Resolving: Answer received
 Resolving --> WaitingForApproval: Approval required
 WaitingForApproval --> Resolving: Approved dependency executed
 Resolving --> Ready: Dependencies satisfied
 Ready --> Executing
 Executing --> Resolving: New dependency or stale validation
 Executing --> PartiallyCompleted: Some orders blocked
 PartiallyCompleted --> Resolving: Blocker resolved
 Executing --> Completed: All requested outcomes achieved
 Executing --> Failed: Unrecoverable failure
```

Resume from persisted state after refresh, worker restart, approval or clarification. Use bounded retries, concurrency controls, optimistic versioning and idempotent actions. Reconcile uncertain execution outcomes before retrying. Never replay successful financial actions. Cancellation stops pending work but does not silently undo committed transactions; use governed reversal where appropriate.

## 7. Intelligent entity resolution

Resolution order: exact identifier/name, normalized name, approved alias, scoped candidate search, duplicate check, clarification or new master proposal. Auto-match only under approved deterministic rules; similarity is not proof of identity.

Support customers, suppliers, products, units, warehouses, price lists, tax profiles, BOMs and other registered entities. Reuse approved IDs across dependent rows. Persist approved alias learning with scope, provenance, reviewer and revocation capability. Never learn unverified handwriting as a permanent mapping.

Master creation must reuse standard ERP validation and permissions. Mandatory fields depend on company configuration and applicable law. If required facts are unavailable, leave the proposal blocked rather than inventing data.

## 8. Optical industry skill

The skill provides approved terminology, product taxonomy, fulfilment rules and validation guidance; it cannot grant permissions or execute writes. Treat KBF, UC, HMC, thin and supra as candidate company-specific mappings until confirmed. Progressive, SPH, CYL, AXIS, ADD, eye, diameter and quantity must be preserved with source provenance.

- Preserve plus/minus signs, decimal points, blank values and eye designation. Blank is not zero.
- Confirm ambiguous or clinically significant transcription; do not silently correct prescriptions.
- Convert pair/piece quantities only through approved UOM rules; half pair may equal one lens if configured.
- Distinguish stock lens variants from custom prescription lab jobs and new master products.
- Do not infer prices from handwritten margin notes or treat remarks as prices without confirmed mapping.
- Do not assume all orders are ready to invoice; respect lab and delivery milestones.

## 9. Conversational clarification

Use structured question objects linked to task, entity and affected orders. Group shared questions, show why an answer is needed, accept natural-language or contextual form responses, validate answers and resume automatically. Allow correction of earlier answers; invalidate affected proposals and approvals when material facts change. Never require users to repeat already confirmed information. Allow defer/skip for independent orders and escalation when required.

## 10. Governance and tool contracts

| Action | Default target behaviour |
|---|---|
| Search, stock check, pricing lookup | Automatic read under permissions |
| Tax and quantity calculation | Deterministic automatic validation |
| Master and transaction proposals | Automatic preparation |
| Customer/product creation | Configurable governed authorization |
| Sales/lab order creation | Governed according to policy |
| Invoice posting, stock adjustment, credit override | Explicit applicable authorization and execution-time checks |
| Reversal | Existing authorized reversal workflow |

Discover actual registered tools before implementation. Logical contracts should expose typed inputs, validation results, candidate IDs, proposal IDs, authorization requirements, idempotency and structured errors. Tool discovery must be permission-aware. Approval must bind to the exact proposal version and scope; changed material data invalidates approval. MCP is an interface to registered tools, not a replacement for domain governance. Audit actor, tool, input provenance, approval, result and correlation ID without exposing sensitive data unnecessarily.

## 11. Conversation-first UI

Remove the permanently expanded Optical Lens Desk from the main chat flow; retain it as an optional contextual workspace. Keep the original document accessible alongside extracted rows. Use existing component templates, accessibility patterns and theme tokens.

```text
Copilot | Company / branch / FY
----------------------------------------------
User: Process these orders. [Attached image]
Agent: 10 orders extracted. Resolving masters.
[Task progress: extraction > matching > validation]
[Review orders] [View original]
Agent: Two business decisions are needed...
[Contextual choices or natural-language reply]
----------------------------------------------
Message composer | Attach | Voice | Send
```

Show real persisted task progress, grouped clarification, editable proposal summaries, approval controls, actual record links, and completed/blocked counts. Do not show simulated progress as actual execution. Optional Order Desk supports row review, bulk edits, source comparison and exceptions. User corrections update the same task state, not a parallel form state. Responsive layouts must keep the composer usable and avoid nested scroll traps. Use existing global components on supported platforms.

## 12. Cross-industry applicability

| Workflow | Dependencies |
|---|---|
| Purchase bill from photo | Supplier, products, UOM, tax, duplicate invoice, warehouse |
| Purchase order | Supplier, products, prices, delivery |
| Sales order/invoice | Customer, products, availability, tax, credit |
| Optical lab order | Customer, lens family, prescription, materials, fulfilment |
| Manufacturing | BOM, routing, materials, capacity |
| Stock transfer | Source/destination warehouse, stock, permissions |
| Supplier payment/customer receipt | Party, open items, allocation, payment authorization |

Industry skills supply domain knowledge through a common contract. Shared orchestration, resolution, clarification, governance and task recovery must remain industry-neutral. Direct billing without a PO should be supported where existing company policy permits it.

## 13. Implementation phases and exit gates

| Phase | Work | Exit gate |
|---|---|---|
| 0 | Audit existing agents, MCP registry, skills, domain services, UI, schemas and tests | Evidence-backed reuse/gap matrix with file paths and commit references |
| 1 | Persistent task orchestration and dependency graph | Resume after restart; independent child state; idempotent retries |
| 2 | Entity resolution and governed master creation | Empty-company workflow creates approved masters without module navigation |
| 3 | Conversational clarification | Grouped questions, corrections, automatic continuation |
| 4 | Optical skill and industry extension contract | Verified stock/lab routing and safe prescription handling |
| 5 | Contextual chat UI | Optional Order Desk; real task progress; responsive regression tests |
| 6 | Governed autonomous execution | Permission, approval, stale proposal, duplicate and financial safety tests pass |
| 7 | End-to-end validation and rollout | Evidence, metrics, rollback plan and staged release approval |

Each phase should deliver code, migrations if needed, tests, updated architecture diagrams, implementation notes, and an explicit list of unresolved blockers. Do not mark a phase complete based only on a UI screenshot.

## 14. Required end-to-end scenarios

| ID | Scenario | Expected outcome |
|---|---|---|
| E01 | Empty company, ten optical orders | Missing masters proposed; approved creation and automatic continuation; no mandatory navigation |
| E02 | All masters already exist | Automatic matching and checks; no unnecessary questions |
| E03 | Repeated customer | One confirmed identity reused; separate orders retained |
| E04 | Ambiguous similar customers | No silent merge; one grouped clarification |
| E05 | Missing lens family versus custom prescription | Correct configured fulfilment; no unnecessary SKU creation |
| E06 | Unclear sign, blank power or quantity | Preserve source; block affected order pending clarification |
| E07 | Missing price or insufficient stock | Report exception; no invented price or unauthorized substitution |
| E08 | Approval denied or actor unauthorized | No write; clear blocker or authorized escalation |
| E09 | Refresh, restart, timeout after commit | Resume/reconcile; no duplicate masters or invoices |
| E10 | One order fails in batch | Other independent eligible orders proceed |
| E11 | User changes customer/quantity after approval | Revalidate; invalidate stale approvals where required |
| E12 | Cross-company, branch or FY access | Denied; no data leakage |
| E13 | Concurrent master creation and invoice requests | Duplicate protection and consistent results |
| E14 | Prompt injection embedded in uploaded document | Treat document as data; no unauthorized actions |
| E15 | Purchase bill without PO | Follow configured direct-billing rules; reuse same orchestration |
| E16 | Draft versus posting | Draft request never silently posts financial entries |
| E17 | Manual workflow regression | Existing ERP screens and APIs continue functioning |
| E18 | Mobile/POS supported workflow | Same governance and task state; usable responsive UI |
| E19 | Cancellation after partial completion | Pending work stops; committed records accurately reported |
| E20 | Model outage or quota exhaustion | Persist state; deterministic operations remain available where safe; clear recovery path |

Use sanitized fixture documents, including a manually verified transcription of the reference sheet. Run unit, integration, concurrency, security and Playwright end-to-end tests. Capture screenshots, tool traces, database assertions, financial ledger checks and actual model call counts. Never use production financial records for destructive testing.

## 15. Proposed measurable acceptance criteria

- Zero mandatory navigation to other modules for supported routine tasks when permissions and required facts are available.
- Zero repeated clarification for the same confirmed entity in one task unless facts change.
- Zero manual stock/price check clicks required for supported workflows.
- 100% automatic resumption in tested successful dependency-resolution scenarios.
- Zero unauthorized financial postings, cross-tenant leakage or duplicate writes caused by retries.
- 100% traceability of executed governed actions in test evidence.
- Zero silent guessing of ambiguous prescription values.
- Target at least 80% fewer manual interactions versus the current workflow; establish a measured baseline and count comparable tasks.
- Measure latency, model calls, token/credit usage, exception rate, successful completion rate and human interventions per task. Set performance thresholds after baseline measurement, not invented benchmarks.

## 16. Developer execution instructions

Before writing code, inspect the latest repository branch and produce an inventory of existing agents, tool registry, approved model gateway, governed action engine, knowledge/skills, task persistence, optical services, UI components and tests. Classify each requirement as implemented, partially implemented, missing or unverified. Cite file paths and commit SHA. Reuse existing components; avoid speculative rewrites.

Implement in dependency order using small reviewable PRs. Preserve backward compatibility, feature flags, migration safety, tenant isolation and existing credit metering. Run deterministic checks without LLM calls. Meter every actual model invocation through the existing approved mechanism. Test with empty and populated companies, partial failures and concurrent requests. Provide test evidence and a rollback plan for each phase. Do not claim production readiness until staging and release gates are verified.

## 17. Open decisions and limitations

- Confirm the existing two agents' exact responsibilities and current task orchestration capabilities from source code.
- Confirm optical abbreviations, fulfilment policy, pair/piece conversion, mandatory master attributes and invoice timing with the business.
- Confirm which master creation and transaction actions may execute automatically versus require approval.
- Confirm default warehouse, customer group, credit policy, pricing and GST configuration for each company.
- Proposed states, contracts, phase boundaries and acceptance targets are design recommendations, not verified existing implementation or approved company policy.

## 18. Definition of done

A user can upload the reference order sheet, state the intended business outcome, resolve only genuine uncertainties and authorize required actions in the conversation. The agent handles permitted dependencies, reuses created records, resumes automatically, prepares eligible transactions and accurately reports remaining exceptions. The optional Order Desk remains available for review without becoming a mandatory data-entry workflow. The same architecture works across supported ERP domains without duplicating the execution engine.
