# R20 — Dependent master creation and automatic continuation

## Goal

After a user selects or creates a customer, supplier, product, warehouse or unit, the same invoice/order must automatically resume at its latest revision and show the remaining fields. No re-upload, second extraction, new parent task, duplicate master, hidden invoice approval or lost optical data.

## 1. Source anchors and observed defect

`app/Ai/Services/DependentMasterOrchestrator.php` 270–317 injects a created ID into slots, re-evaluates, increments revision and returns `status=resumed`, `parent_task_id`, `revision`, `newly_created`, `evaluation`, `can_prepare_proposal`. The payload does not directly include `task` or `clarification`. `AiWorkflowTaskController::approveAndExecuteDependentMaster` 329–380 may nest the follow-up inside `workflow` when conversation is enabled. `public/js/ai-master-create.js` 302–348 can automatically call prepare-proposal, and the separate inline master flow in `ai-media-input.js` 1790–1910 also calls prepare or renders raw execution response. This fragmentation causes missing controls and creates multiple potential preparation callers. Name-only customer inline fallback is not a complete master creation UI. Source review confirmed these contracts; local runtime response needs capture.

## 2. Implementation sequence

```mermaid
sequenceDiagram
    actor U as User
    participant C as Shared review UI
    participant W as Workflow API
    participant D as Existing master orchestrator
    participant E as Existing ERP executor
    U->>C: Create missing customer
    C->>W: Spawn child requirements (parent revision)
    W-->>C: Authorized form and candidate defaults
    U->>C: Enter data and request preview
    C->>W: Preview child proposal
    W-->>C: Sealed child proposal ID/version
    U->>C: Explicitly approve customer creation
    C->>D: Approve exact child version
    D->>E: Existing governed master creation
    E-->>D: Verified child receipt
    D->>W: Bind exact child ID and re-evaluate parent
    W-->>C: Canonical current parent + receipt
    C-->>U: Customer created; remaining fields visible
    U->>C: Complete remaining details
    C->>W: PATCH current parent revision
    W-->>C: Current blockers or ready to prepare
    U->>C: Generate preview
    C->>W: Prepare parent proposal once
    W-->>C: Financial proposal for separate approval
```

### Backend changes

1. Keep existing master spawn/preview/approval/executor. Add shared presenter from R19 to return canonical parent envelope, plus `master_result` containing actual created resource type, ID, safe display, receipt ID, exact binding field and child proposal version. Preserve legacy response fields from same source until callers migrate.
2. Validate parent task belongs to actor/company/branch/FY/thread and is in an editable state. Validate child proposal action and exact field binding to parent, existing pending dependency ID, expected child version and current authorized actor. Include expected parent revision for spawn, preview and resume where supported; if revision changed, require safe re-evaluation/review. Never overwrite another selection silently or bind a master of wrong type. For item fields use stable `client_line_id`, not a positional index.
3. Child execution and parent linkage must be retry-safe. If master creation succeeded but parent linkage failed, return explicit `parent_resume_required` with verified child receipt, safe recovery operation, current revision and message. Do not run master creation again. Retry verifies receipt and child/parent ownership and performs only missing binding; if the parent field was changed in another tab, ask which record to keep, do not overwrite.
4. Parent update transaction: lock scoped task or use existing CAS, re-read slots and dependency, validate receipt, update only intended field, preserve extraction provenance/optical fields, re-resolve current facts, re-evaluate complete requirements, increment revision exactly once for real change. Do not hold DB lock while calling external model. Use existing durable approval/execution idempotency. Replay returns the existing receipt and latest parent, without new master or revision increment. Revoke previous parent proposal if material inputs changed, following current proposal lifecycle.
5. Consolidate the conditional `workflow` behavior with canonical response for both `AI_CONVERSATION_ENABLED` states. Avoid preparing twice: choose one explicit owner of parent preparation. Recommended first release: child completion returns current parent only; user chooses Generate Preview when ready. Optional auto-prepare may be implemented later as a single server-owned idempotent operation, never auto-approve financial action. No duplicate JS POST from multiple callbacks.
6. Reuse existing `ActionRequirementsRegistry` for master forms; dynamic reviewed defaults and duplicate checks. Customer/supplier forms must expose actual required fields (name, registration/tax details, addresses/contact, terms etc. where applicable), product must expose stock/service type, SKU, UOM, price and optical specification when required. Warehouse must require eligible branch/location details. Unit must require actual code/conversion policy. No invented GSTIN, address '-', default zero price or dummy product. Do not require optional fields unnecessarily. Show existing-match option and permission-restricted creation. Selecting an existing candidate must PATCH parent, not pretend a new master receipt exists.

### Frontend changes

- Replace both old inline and shared master handlers in `public/js/ai-media-input.js` and `public/js/ai-master-create.js` with one completion callback, using shared `AiEntityPicker` and master panel where possible. Inventory text/conversation UI callers and migrate too. No duplicate listeners or nested competing request flows.
- On successful child receipt, update the same parent review mount, mark master confirmed, consume canonical parent or GET `/workflow-tasks/{parentId}` if legacy response incomplete. Preserve media/source references from immutable context, not old missing inputs. If ready, show Generate Preview; if blockers exist, render all actionable inputs. Scroll/focus to next blocker only on explicit action, never force user out of conversation. Show remaining count from server, not local array default.
- If master creation succeeded but resume failed, say `Customer created. Invoice details could not be refreshed.` Show Retry linking / Reload details. Do not present Create Customer again or suggest re-upload. Display verified master result and retain any unrelated local unsaved changes separately; reconcile by revision before saving.
- While request pending disable duplicate actions and announce progress accessibly. Handle 409 conflict by loading latest snapshot, showing changed fields, preserving nonconflicting unsaved values for user confirmation; no blind automatic overwrite. Handle 403, expired session, offline and 5xx distinctly. Stop callbacks on company/thread switch. Keep independent master and invoice success messages; no booked invoice before actual receipt.

## 3. Cases to support

| ID | Scenario | Expected |
|---|---|---|
| M01 | Sales image missing dealer, warehouse, rate | Customer create approval leaves other fields visible |
| M02 | Select existing dealer | Same parent patched; no duplicate customer |
| M03 | Missing supplier in direct purchase | Same behavior, supplier not customer |
| M04 | Missing lens product on second of two rows | Exact stable row linked; first row and Rx unchanged |
| M05 | Warehouse/unit creation permitted | Correct scoped reference and unit conversion; no other edits lost |
| M06 | Child approval rejected or cancelled | Parent remains collecting, no master created |
| M07 | Replay child approval or double-click | One master, one binding, one receipt |
| M08 | Master committed, parent binding interrupted | Retry links existing receipt; no duplicate |
| M09 | Parent changed in second tab | Conflict and controlled refresh; no overwrite |
| M10 | Child belongs to other actor/task or wrong field | Denied, no link or execution |
| M11 | Existing master found during creation | Offer verified candidate; no silent merge or duplicate |
| M12 | All remaining requirements now satisfied | Ready for preview, no financial posting |
| M13 | Conversation enabled and disabled | Identical correct parent review semantics |
| M14 | Refresh/reopen after master created | Latest linked ID and current requirements restored |

Assert actual master count, dependency state, parent slots and revision, proposal count and no invoice/stock/journal entries until separate financial approval. Track model invocation and credit ledger before/after: deterministic creation/continuation must not call extraction or model. Use real MySQL and browser tests in file 06.
