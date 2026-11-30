# R24 — Synchronize processing progress, parent review and execution

## 1. Existing implementation and issue

The six-stage async progress card is visible in the latest screenshot. `MediaProcessingTaskService::reconstructTerminalResult` (824–870) reads a current workflow task, but returns saved `result_ref_json` clarification/status and may fall back to a saved proposal. `ai-media-progress.js` (395–428) stops polling when a human-actionable state is reached, then renders review using task revision dedupe key. `ai-media-input.js::refreshView` emits `ai:workflow:card-state`; this is not proof that persisted processing snapshots or reopening the conversation stay current. Do not restart extraction or queue merely because a human edits a business field.

## 2. Ownership and state contract

| Record | Authoritative for |
|---|---|
| `AiMediaAsset` and extraction checkpoint | Actual immutable attachment, verified preprocessing/extraction result and source provenance |
| `AiMediaProcessingTask` | Admission, worker stages, attempts, lease, retry, extraction completion, actual processing failures |
| `ai_workflow_tasks` parent | Current business slots, resolved master references, revision, required inputs, pending checks, task state |
| Existing proposal | Exact current version, payload/hash, approval and execution status |
| Existing receipt/domain record | Actual completed ERP write and verified document identity |

Do not make a processing task's saved `needs_input` result authoritative after parent exists. Preserve historic worker events for audit; derive present review and effective UI state from latest authorized parent/proposal/receipt. Recommended separate `processing_state` and `review_state` fields; old `state` retained as compatibility projection. Parent and processing versions independent, never compare them as if same counter. Read endpoint must not create proposal, mutate parent, perform model work or create fake worker event. Use canonical workflow presenter from R19 and source references. If parent missing/inaccessible, return safe unavailable/reload status; never fall back to stale sensitive proposal or clarification. Revalidate actor/company/branch/FY and thread scope on every read, including asset preview and status restoration.

### Target state behavior

```mermaid
stateDiagram-v2
    [*] --> Queued
    Queued --> Preprocess
    Preprocess --> Extract
    Extract --> Resolve
    Extract --> RetryWait: Retryable provider failure
    RetryWait --> Extract: Scheduled retry
    Extract --> Failed: Bounded attempts exhausted
    Resolve --> NeedsConfirmation: Direction conflict
    Resolve --> NeedsInput: Missing fields
    NeedsConfirmation --> NeedsInput: Verified decision
    NeedsInput --> NeedsInput: Save or create master; still blockers
    NeedsInput --> ReadyToPrepare: Requirements satisfied
    Resolve --> ReadyToPrepare: All required fields resolved
    ReadyToPrepare --> ReviewReady: Validated proposal exists
    ReviewReady --> NeedsInput: Material edit invalidates preview
    ReviewReady --> Executing: Separate approval
    Executing --> Completed: Verified receipt
    Executing --> Reconciliation: Uncertain result
    Reconciliation --> Completed: Receipt verified
    Failed --> Queued: Authorized retry same media
```

This is a conceptual combined UI state graph, not a replacement persisted worker state machine. Human edits use parent endpoints, never re-enter Extract automatically. Status transitions after real source conflict/unsupported action can pause or block. Cancellation before posting stops appropriate work; after posting only existing reversal/correction path. Do not label cancelled as financially reversed.

## 3. Backend implementation

1. Refactor `reconstructTerminalResult` to present current parent envelope for all linked human-stage results. Keep original extraction checkpoint and decision reference; do not use previous `ref['clarification']` if parent has advanced. Use current owned proposal linked to parent and exact version; verify actual status, not a stale snapshot. If a source link is inconsistent, require reconciliation rather than silently selecting another proposal. Never expose raw saved `proposal` on permission failure.
2. Include both current `task_revision` and processing status version, proposal ID/version/state, receipt state and review snapshot. ETag must change when relevant parent/proposal state changes even if processing version unchanged; include authorization-specific representation and scope, use private/no-store or controlled conditional caching as appropriate. Do not expose foreign state through 304. Read consistency: same revision for task and evaluation, retry boundedly if changed concurrently.
3. Use existing task state service for updates after correction/master/prepare/approval. If durable link or derived state requires extra field/event, add additive migration with safe backfill; historical results become source-only. Do not duplicate parent slots in media tasks as a competing source of truth. No unbounded polling queries or provider calls on status read.
4. Reuse existing async task queue, leases, retry budget, per-page checkpoint, idempotency and credit recovery. Reprocessing only for explicit approved new extraction/retry of failed extraction, not for missing business facts. Idempotency operation keys scoped by actor/company/branch/FY/task/action; no duplicate extraction or financial proposal on page refresh or double-click. If worker commits result and response lost, resume from checkpoint/current parent.

## 4. Browser state manager

Maintain map keyed by processing ID + parent task ID + conversation/thread and scope epoch. Each review card has canonical latest revision and current local dirty state. On poll/admission/restore/correction/master/approval response, verify scope and revision before updating. Discard older response; prevent duplicate cards and listeners. `ai:workflow:card-state` can notify progress after canonical response, but server remains authoritative. When user enters human state stop rapid worker polling; refresh current parent on each action, focus/reopen or explicit Reload, and use bounded low-frequency status refresh where necessary. On executing/reconciliation, poll authoritative status, not repeat approve. On browser refresh load current linked task and receipt via authorized status/GET. Do not reset current input to stale extraction. Keep nonconflicting unsaved values locally only for active authorized context; avoid persistent PII storage. Resolve stale dirty edits explicitly.

### Progress display mapping

| Actual status | Progress card / review |
|---|---|
| Upload/preprocess/extract | Real worker stages, actual model name only if invoked |
| Resolve complete, blockers exist | `Input Required`; validation stage needs input, review shows real fields |
| Customer master approved | Confirmation inside same review; updated blocker count; no re-extraction |
| Fields saved but more checks | Current remaining fields/pending checks, never fake completion |
| Ready to prepare | `Details complete — generate preview`; no approval yet |
| Validated proposal | `Review ready`; actual version and stock/tax preview |
| Edit after preview | `Input required` or `Needs new preview`; previous approval disabled |
| Executing | Actual request/receipt state, prevent duplicate action |
| Completed | Verified invoice receipt/link, progress history collapsed |
| Retryable/failed extraction | Existing saved attachment + retry/manual entry, accurate credit status |

Do not conflate resolved candidates with fully confirmed fields. If extraction finished but user input pending, say `Extraction complete. Complete remaining details` rather than `Processing finished` implying invoice ready. Stage checkmarks reflect actual worker events and derived review state, no simulated progress. Keep past extraction timestamps; do not rewrite history on edit. UI must handle network loss, stale ETag, worker failure, cancellation and access revocation without claiming completed.

## 5. Acceptance

S01 create customer and refresh page: current revision and remaining fields. S02 reopen conversation after warehouse/rate saved: no old clarification. S03 ETag changes when only parent changes. S04 out-of-order poll cannot overwrite newer correction. S05 two tabs conflicting patches: stale conflict and refresh. S06 switch company/thread while response pending: discard old result, no foreign data. S07 prepare then edit: previous proposal inaccessible for approval, stage resets. S08 approval response lost: existing receipt restored, no repeat posting. S09 saved proposal read permission revoked: no fallback leak. S10 retry extraction after provider failure reuses media/checkpoints and accurate credits. S11 human corrections: zero new extraction attempts or credits. S12 duplicate poll/reconnect: one card and no duplicate handlers. S13 malformed/absent parent: safe recovery rather than zero-fields or fake ready. S14 cancellation and uncertain commit: separate truthful status. S15 voice/text/legacy and async share current parent presenter where supported. Verify actual DB state, event history, provider attempts and browser DOM.
