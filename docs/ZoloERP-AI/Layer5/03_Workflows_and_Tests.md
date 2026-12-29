# Implementation and acceptance tests

## Walkthrough of ten optical orders

This is a synthetic example. Assume the current company has no matching customers or registered lens variants. Rows 2 and 7 both say Nila Optical.

**User** — Prepare these ten sales orders.

**Assistant** — I read all ten rows. I couldn't match the customers or lenses in this company. Rows 2 and 7 both say Nila Optical. Are they the same customer?

**User** — Yes. Leave row 4 for later.

**Assistant** — Row 4 is on hold. That leaves nine orders for eight customers. I can prepare their customer records here. What phone number should I use for Nila Optical?

Ask that question only if the company requires a phone and the sheet lacks it. Accept details for several customers in one response. Show the proposed changes and use the existing approval control. Confirming identity alone does not authorise creation.

**After a verified save** — I linked Nila Optical to rows 2 and 7. Both still need a lens match. The power in row 7 is unclear. Is it +2.00 or −2.00?

Meanwhile, keep processing readable rows. When a permitted user approves the row 2 variant, verify its ID and check actual stock and any other requirements. Registering a product adds no inventory. If row 2 is ready, prepare its draft while row 7 waits. Keep row 4 deferred until explicitly resumed. Summarise all ten rows by mutually exclusive status, with separate details for overlapping blockers.

## How to implement incrementally

Start with existing code under `app/Ai`. The mappings below are design recommendations based on a source review. Check the current branch before editing.

| Stage | Reuse | Change to make or verify |
|---|---|---|
| 1 · Establish baseline | `Skills/RuntimeSkillRegistry.php`, `Skills/RuntimeSkillSelector.php`, `Knowledge/IndustryContextResolver.php`, `config/ai_runtime_skills.php` | Trace one request through the existing selector, catalogue, exposure policy and workflow planner. Record which required inputs and provider outputs are already represented. |
| 2 · Build 5B lookup | RequirementSkills, CapabilityCatalog, CapabilityExposurePolicy, BusinessWorkflowPlanner | Add missing typed input and output mappings to reviewed definitions. Return eligible providers, missing facts, reasons and definition revision. Keep ordinary exact reads deterministic. |
| 3 · Compose in 5A | `Knowledge/BusinessWorkflowPlanner.php`, KnowledgeDefinitionValidator | Start from a reviewed workflow. Add allowed prerequisite steps for unresolved inputs. Reuse confirmed dependencies. Validate before saving any revision. Preserve the read-only boundary of AiAgentOrchestrator. |
| 4 · Run in 5C | BusinessWorkflowProgress, BatchIntake, BatchDependencies, PlanCheckpointService | Use existing workflow steps, dependency JSON and checkpoints where compatible. Schedule only eligible steps. Call the governed action path for every mutation. |
| 5 · Continue in chat | BatchConversation, DependentMasterOrchestrator, WorkflowTaskStateService | Resolve missing fields in the current task. Support corrections, deferral and resumption. Preserve existing optional review links. |
| 6 · Prove reuse | Existing purchase bill flow | Run the same planner for a direct purchase bill. Add no optical condition to the generic scheduler. |

### Dependency rules

- Persist stable step keys, prerequisite keys, affected rows, status, revision, input evidence, definition hash and receipt references using existing scoped storage. Do not duplicate authoritative ERP records.
- Validate unique keys, known providers, compatible inputs, valid references, absence of cycles and configured work limits. Reject invalid plans before dispatch.
- A step can run when all required predecessors have verified results and current checks pass. An optional predecessor can be skipped only when its reviewed applicability condition is false. Compare `RequirementSkills::step` with `BusinessWorkflowProgress` for handling of `skipped_not_applicable`. Add a reproducing test before changing either.
- Run ready work independently. Sequential PHP execution is sufficient. A blocked row must not stop unrelated rows. Surface an explicit reason if no further progress is possible.
- On correction, invalidate affected downstream drafts and stale approvals. Preserve unrelated verified results. For a posted record, follow the existing correction or reversal policy.
- Claim each step once per scoped revision. If execution times out, look up the effect by its stable operation key. Hold an unknown outcome for reconciliation. Never replay a write blindly.
- On a verified approval, bind only matching company, branch, task, revision and identity. Resume within the authorised actor's scope. For delegated approval, preserve the preparer's permissions and resume on their next authorised turn where required.

## Second workflow

“Prepare this supplier bill directly. There is no purchase order.” Check company policy first. If direct billing is allowed, resolve the supplier, lines, warehouse, tax treatment and duplicate invoice checks, then prepare the bill for review. If a PO is mandatory, keep the draft and request the required reference. Never fabricate a PO.

## Acceptance matrix

Extend `tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php` and focused unit tests. These are proposed checks, not execution results.

| Case | Expected result |
|---|---|
| Ten unmatched orders | All rows persist. The assistant asks a specific inline question and offers review. No premature success. |
| Same name on rows 2 and 7 | No merge until confirmed. One verified customer receipt satisfies both. Deferring row 4 leaves nine active orders and eight distinct active customers in this fixture. |
| Missing required phone | Ask once. Allow quick creation only with explicit choice and enabled policy. |
| One unresolved lens | The ready row proceeds. The other stays open. Product registration never implies stock. |
| Two rows each need one unit, one available | Combined demand shows a shortage. No double allocation. |
| Internal lab route | Preserve `waiting_for_fulfilment`. No premature invoice posting. |
| Optional versus mandatory | A legitimately skipped optional step permits progress. A skipped mandatory step blocks it. |
| Cycle, missing provider or invalid reference | Reject before side effects and record the reason. |
| Change row 7 after review | Invalidate affected approvals. Preserve row 2 unless a shared fact changed. |
| Refresh, duplicate callback, expired lease and timeout | Restore the question and row states. At most one ERP effect. Reconcile uncertain outcomes. |
| Different company, revoked access or changed profile | Reject stale access and refresh the plan. No data leakage. |
| Delegated approval | Bind only a valid receipt. Never execute as another user. |
| Direct purchase bill | Test both policy outcomes. No optical skills selected for general trading. |
| English, Tamil and Tanglish | Equivalent replies resolve the same pending field. Deterministic checks incur no model calls. |
| Malicious sheet text or fabricated tool ID | Treat document text as data. Reject unregistered operations. |

Roll out behind existing controls where available. Compare proposed plans with existing behaviour without executing twice. Enable one workflow first. On rollback, stop new composition, preserve pending tasks and reconcile in-flight effects before resuming through a compatible path.
