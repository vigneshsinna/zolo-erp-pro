# zoloERP Pro — Copilot clarification and review completion

**Baseline:** `vigneshsinna/zolo-erp-pro`, `feat/developer-licensing`, [`6525b2b9743ae2b325f887eca3b38c3651684df0`](https://github.com/vigneshsinna/zolo-erp-pro/commit/6525b2b9743ae2b325f887eca3b38c3651684df0). Reviewed 28 November 2026. **Status:** implementation specification, not an implemented fix. Recheck branch head before coding; do not regress newer changes.

## Goal

Finish the real user journey from invoice attachment to verified ERP document. Fix the dead end after dependent customer creation, where the interface shows Details Required and zero required fields while the warehouse and selling rates are unresolved. Make the actual `/ai` workspace usable across purchase/sales documents, with optical-aware editing, authoritative validation, and safe refresh/resume. Keep the new asynchronous pipeline, one shared capability catalog, and one governed action engine.

## Read and implement in this order

| File | Work | Deliverable |
|---|---|---|
| [01_WORKFLOW_RESPONSE_CONTRACT.md](01_WORKFLOW_RESPONSE_CONTRACT.md) | R19 | One authoritative workflow presenter and client contract |
| [02_DEPENDENT_MASTER_AND_CONTINUATION.md](02_DEPENDENT_MASTER_AND_CONTINUATION.md) | R20 | Resume same parent task after customer/supplier/product/unit/warehouse selection or creation |
| [03_ACTUAL_COPILOT_REVIEW_UI.md](03_ACTUAL_COPILOT_REVIEW_UI.md) | R21, R22 | Actual transaction-specific review UI, editable optical grid, source comparison |
| [04_LOSSLESS_CORRECTIONS_AND_SMART_REQUIREMENTS.md](04_LOSSLESS_CORRECTIONS_AND_SMART_REQUIREMENTS.md) | R23, R25 | Stable line patches, pricing, UOM, GST, requirements, authoritative previews |
| [05_ASYNC_WORKFLOW_STATE_SYNCHRONIZATION.md](05_ASYNC_WORKFLOW_STATE_SYNCHRONIZATION.md) | R24 | Current parent state on refresh, cross-tab safety, synchronized progress and review |
| [06_BROWSER_AND_INTEGRATION_TESTS.md](06_BROWSER_AND_INTEGRATION_TESTS.md) | R26, R27 | Real browser and MySQL regression suite; actual UI and network proof |
| [07_PRODUCTION_READINESS_AND_PR_ROADMAP.md](07_PRODUCTION_READINESS_AND_PR_ROADMAP.md) | R06, R10–R12, R18–R27 | Remaining release gates, implementation order, evidence and rollback |

R19 → R20 plus minimal working UI continuation is the first vertical slice. R23/R25 contracts must be integrated before completing R21/R22. R24 can be developed alongside them. R26 browser tests must start with the first fix, not at the end. R27 and release gates require the final integrated SHA. No PR numbers in this document represent actual GitHub PRs.

## 1. Observed failure

The screenshot shows a six-stage progress card with extraction completed, then validation awaiting input. The review card is titled `Commercial Action Review`, shows `0 required` while asking for missing details, and displays an unresolved warehouse and absent rates. The customer display is VASUNDRA OPTICALS. Two extracted rows display the same family/product code `LB-364`. The user reports creating the requested customer and receiving no next inputs. The source invoice itself and local API response are not available; displayed text does not prove the customer ID, exact optical power, tax, product identity, or financial outcome.

## 2. Baseline audit and scope

| Finding | Source/evidence | Remediation |
|---|---|---|
| F01/F02 response mismatch | `DependentMasterOrchestrator.php` 270–317 returns `parent_task_id`, revision, `evaluation`, `can_prepare_proposal`, not nested clarification; `AiWorkflowTaskController.php` 329–380 may add `workflow` depending on conversation flag; `ai-media-input.js` 1199–1216 reads only `clarification.required_inputs` | R19–20 |
| F03 stale restore | `MediaProcessingTaskService.php` 824–870 loads live workflow but returns saved `result_ref_json` clarification/status | R24 |
| F04 omitted optical fields | `ClarificationResponseBuilder.php` projects product, qty, rate and totals but not optical attributes or units | R21/R23 |
| F05 lossy editing | `ai-media-input.js` 1986–2034 reconstructs entire `items` array with narrow fields, both purchase cost and sale price | R23 |
| F06 hidden defaults | Same JS uses `parseFloat(...) || 1` and `|| 0`, conflating invalid, missing and zero; customer master fallback form is name-only | R20/R25 |
| F07 wrong review presentation | `ai-media-input.js` 1199–1216, 1275–1340 uses generic sales title, supplier-derived display and four-column table; purchase-centric line labels | R21/R22 |
| F08 async continuation drift | `ai-media-progress.js` 395–428 stops polling at human-required result; existing card-state event does not by itself establish persisted synchronization | R24 |
| F09 test coverage | Commit reports browser spec syntax checked only, not executed; PHP UI contract test checks served assets/strings, not full journey | R26/R27 |
| F10 draft knowledge | Inspected legacy 43 definitions and 4 core + 4 optical process definitions remain draft; prior audit counted 95 total definitions | R06 |

The last audit retrieved no GitHub Actions runs for this exact SHA. Commit message reports 79 multimodal tests/558 assertions plus 72 optical, knowledge and billing tests/430 assertions, with `AI_CONVERSATION_ENABLED=false`; three design token failures attributed in the commit message to another file. These are reported, not independently reproduced. Browser execution, live NVIDIA evaluation, k6, and business-owner signoff remain outstanding. No claim of production readiness. The screenshot is consistent with the response mismatch; actual local network trace is still required to confirm that exact runtime path.

## 3. Architecture to preserve

```mermaid
flowchart TD
    U[Copilot attachment or text] --> M[Existing async media task / conversation]
    M --> X[Extraction checkpoint / intent / scoped resolution]
    X --> T[Existing parent workflow task]
    T --> E[Requirements evaluator]
    E --> P[Shared workflow presenter]
    P --> UI[One live review renderer]
    UI -->|Field-level correction| T
    UI -->|Missing master| D[Existing dependent master proposal]
    D --> A[Explicit master approval and execution]
    A --> T
    E -->|Ready| Q[Existing preparation and proposal service]
    Q --> P
    UI -->|Separate invoice approval| G[Existing ApprovedActionExecutor]
    G --> ERP[Authoritative ERP domain services]
    ERP --> DB[(MySQL)]
    ERP --> R[Verified receipt]
    R --> P
    T -. current state/version .-> M
```

A media task represents extraction and processing; a workflow task represents business clarification; a proposal represents a versioned, sealable review; a receipt proves execution. They are not interchangeable. One owner-scoped workflow task per active transaction, no second task on customer creation or page refresh. An extraction checkpoint is immutable evidence, not financial truth. Only deterministic validation can establish stock, tax and money; never charge model credits for standard field corrections. No new transaction engine, alternative approval path, direct SQL from model, unapproved model fallback, or force-post route.

## 4. Developer instructions and definition of done

- Reproduce the exact screenshot journey before coding, recording sanitized request/response shapes and task IDs. Do not use real customer or prescription data in CI.
- Use existing Laravel services and JS workspace. Proposed class names/contracts here are design suggestions, not claimed existing code. Read actual schemas, route guards, task services and tests. If implementation already exists, verify or repair instead of duplicating.
- Support both conversation flag states and async/legacy modes if still advertised. Do not disable the conversational feature to make the regression pass. Unknown actions/response shapes fail closed with useful recovery, not zero fields or fabricated approval readiness.
- Separate master approval from financial approval, protect company/branch/FY/actor, source-state revision, idempotency, permissions, and real document receipts. Keep MCP prepare-only and external allowlists unchanged unless separately reviewed.
- No screenshots from mock-only component as proof. Run actual served `/ai` in browser with real workflow APIs and real test DB, deterministic provider fixture for reproducible CI plus separate live provider test. Verify after refresh, after creation, after correction and after approval; capture before/after network and served asset hashes.
- Every PR delivers changed files, tests with actual results and enabled config, safe migration and rollback, and unresolved issues. Do not claim done on generated files, syntax checks, or tests skipped due to missing prerequisites.
