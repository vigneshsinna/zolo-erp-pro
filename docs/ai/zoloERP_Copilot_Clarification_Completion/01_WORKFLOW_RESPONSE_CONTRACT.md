# R19 — One workflow response contract

## Problem and code anchors

`public/js/ai-media-input.js::renderClarificationView` reads `currentRes.clarification || {}` then `clarifyObj.required_inputs || []`. `app/Ai/Services/DependentMasterOrchestrator.php` returns evaluation and revision but no nested clarification when a master is created. `app/Http/Controllers/Api/V1/AiWorkflowTaskController.php::approveAndExecuteDependentMaster` conditionally returns a nested `workflow` object. The result is an empty form on a collecting task. Other endpoints (`show`, `updateInputs`, `prepareProposal`) return different combinations of task, evaluation, clarification and proposal. `MediaProcessingTaskService::reconstructTerminalResult` mixes live task with snapshot clarification. Do not fix only one caller with another fallback array.

## 1. Shared server presenter

Extend existing response/DTO infrastructure or add a small `WorkflowReviewPresenter` (proposed) that projects an authorized current parent task, fresh `EvaluationResult`, safe normalized slots, proposal status/version and permitted action controls. Reuse `ClarificationResponseBuilder`, `ActionRequirementsRegistry`, `TaskCorrectionService`, `ActionPreparationService`, task state service and proposal reader. Presentation does not write ERP records or invoke AI. Scoped evaluation must be consistent with the revision returned; GET must not silently mutate slots or revision. If deterministic defaults are shown as candidates, distinguish them from persisted confirmed values and revalidate on prepare.

All endpoints return a versioned canonical envelope; retain legacy keys as projections of the same data during migration. Do not maintain two independent evaluation implementations. Review exact existing DTO names and `EvaluationResult::toArray()` before choosing final shape. For external MCP clients preserve their reviewed narrow contract; internal full review payload is not automatically exposed.

| Endpoint / producer | Required integration |
|---|---|
| POST `/workflow-tasks` | Return new task/revision and complete current evaluation |
| GET `/workflow-tasks/{id}` | Authoritative current parent snapshot, recomputed scoped requirements |
| PATCH `/workflow-tasks/{id}/inputs` | Updated snapshot or typed revision conflict with safe reload path |
| POST `/workflow-tasks/{id}/prepare-proposal` | Needs-input or actual proposal; no guessed ready state |
| Dependent master spawn/preview | Separate child-specific form/proposal; parent ID and expected revision |
| Dependent master approve-and-execute | Verified child receipt + canonical parent snapshot or explicit parent resumption failure |
| Legacy media handoff and async media result | Same current review envelope, media references/checkpoint provenance |
| Conversation text/voice tool responses | Same envelope under existing UI result contract |
| Approval / execution / cancellation | Current proposal status and actual receipt or recovery state |

## 2. Proposed v2 canonical JSON (illustrative)

```json
{
  "contract_version": 2,
  "status": "needs_input",
  "action_key": "sales_invoice.create.v1",
  "task_id": "parent-uuid",
  "task_revision": 4,
  "task": {"id":"parent-uuid","revision":4,"status":"collecting"},
  "evaluation": {
    "is_ready":false,
    "confirmed_fields":[{"field":"customer_id","value":123,"display":"Example Dealer","source":"approved_master_receipt"}],
    "required_inputs":[
      {"field":"warehouse_id","label":"Dispatch warehouse","data_type":"entity_reference","control":"entity_select","entity_type":"warehouse","reason":"Select an eligible location","blocking":true,"current_value":null,"candidates":[],"resolution_options":[]},
      {"field":"items[line-1].net_unit_price","label":"Unit selling price","data_type":"decimal_string","control":"number","reason":"No verified selling price","blocking":true,"current_value":null,"candidates":[]}
    ],
    "pending_checks":[{"key":"stock","state":"pending","depends_on":["warehouse_id"]}]
  },
  "clarification": {
    "required_inputs":[{"field":"warehouse_id","label":"Dispatch warehouse","control":"entity_select"},{"field":"items[line-1].net_unit_price","label":"Unit selling price","control":"number"}],
    "confirmed_fields":[{"field":"customer_id","display":"Example Dealer"}],
    "message":"Select the dispatch warehouse and verify the selling price."
  },
  "draft":{
    "route":"direct_sale",
    "header":{"customer_id":123,"warehouse_id":null},
    "items":[{"client_line_id":"line-1","product_id":456,"product_name":"Example Lens","qty":"1.000","sale_unit_id":null,"net_unit_price":null,"optical_spec":{"sph":"-2.00","cyl":"0.00","axis":null},"field_sources":{"qty":"extraction_confirmed"}}],
    "totals":null,
    "validation_state":"pending"
  },
  "proposal":null,
  "receipt":null,
  "media":{"id":"media-uuid","extraction_id":"extraction-uuid","processing_task_id":"processing-uuid"},
  "can_prepare_proposal":false,
  "allowed_operations":["correct_fields","select_existing","create_dependent_master"],
  "next_action":"submit_corrections"
}
```

All values are examples. `evaluation.required_inputs` is the canonical list; `clarification.required_inputs` must be an equivalent full projection, not the abbreviated example above. Prefer a single serialized list in the final contract if compatibility allows; otherwise test deep equality. Define schema, generated types/fixtures, serialization and consumer contract tests. Use actual existing action keys, accepted slot names and permission model; `optical_spec` can be a view projection over existing native fields rather than a new write schema. Do not expose raw database JSON, storage keys, secrets or unrelated master rows. Include source labels, resolution state, conditional dependencies, control type, allowed options, and actionable safe error code. Stable line IDs distinguish identical products in two eyes. Use exact decimal strings, null and explicit clear semantics. Never fill an unknown value with zero just for display.

### Invariants

- `task.id`, `task_id`, revision and action key refer to the same authorized record. `required_inputs` contains blocking missing/ambiguous/invalid values for that revision. Optional inputs and warnings separate. `is_ready=false` must have a blocker or a typed non-field pending reason with a recovery action. Empty list cannot silently mean ready or a dead end.
- `status=needs_input` → current controls and no approvable proposal. `ready_to_prepare` → validated input completeness, not approved or posted. `proposal_created` → actual pending proposal and exact version. `completed` → verified receipt and current execution status. `needs_confirmation` → actual action/source decision, no unintended proposal. `conflict`, `parent_resume_required`, `needs_reconciliation`, `cancelled`, `unavailable`, `error` have distinct UI and allowed operations. Map to actual stored task statuses; do not invent DB states without a migration.
- `can_prepare_proposal` is server-derived, not merely array length. Server recomputes requirements and permission before preview. Approval requires existing signed/versioned mechanism and revalidation. No auto-posting when readiness becomes true.
- Existing authorized actor/company/branch/FY and thread association are checked for every request. Foreign IDs return non-enumerating denial. Permission and flag changes invalidate cached controls. Sanitize server error detail.

## 3. Frontend adapter

Use one `normalizeWorkflowReview` adapter (proposed) for all media, master, text and task endpoints. Prefer canonical v2. During transition, unwrap known `workflow` envelopes only after verifying parent ID and revision; never infer proposal from a child proposal. If a legacy response lacks complete clarification and current task, fetch authoritative GET; do not fabricate requirements from screenshot or merge stale evaluation. Invalid or unsupported shape: display `Unable to load the latest details`, provide Reload Details, keep approval disabled and preserve task/media reference. Use same renderer for all paths. Do not interpret `[]` from a missing property as server-confirmed no blockers. Discard stale async callbacks, guard scope epoch and task revision, and avoid endless reload on malformed payload.

## 4. Tests for R19

| ID | Case | Expected |
|---|---|---|
| W01 | Initial sales media needs input | Canonical current task, action, required inputs, no proposal |
| W02 | Master response without clarification (legacy) | GET latest task, fields render; never zero-field dead end |
| W03 | Nested `workflow` response | Normalize current parent, not child |
| W04 | PATCH input update | New revision, changed blockers, preserved confirmed values |
| W05 | Empty blockers but not ready | Typed pending/error with recovery; no approval |
| W06 | Ready and prepare result | Exactly one current proposal and version, no posting |
| W07 | Stale revision/conflict | 409 or existing conflict contract, safe re-fetch |
| W08 | Foreign task, revoked permission or unknown action | Denied and no leaked data |
| W09 | Async result reconstructed after master created | Current clarification matches same revision |
| W10 | Legacy text, media, conversation on/off | Equivalent canonical semantics |

Use fixture snapshots plus integration tests of real endpoints. Assert response values and database revisions, not just keys. No model calls for presenting or recomputing deterministic requirements. Required review before merging R19: API compatibility, authorization, no duplicate transaction/approval path.
