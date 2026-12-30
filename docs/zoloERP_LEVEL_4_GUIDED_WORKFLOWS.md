# Guided workflows and dependency resumption

This is a default-off pilot on the [existing Level 4 plan](zoloERP_LEVEL_4_IMPLEMENTATION_PLAN.md). No migration or new action executor is required. The implementation uses two existing kinds of parent task.

## Operator experience

1. Attach a register with a processing instruction. The media worker separates orders and preserves the original extraction, including unnumbered rows.
2. Resolve duplicate names and unclear entries first. If two orders belong to one customer, confirm the shared name. The orders stay separate. Check unclear readings against the original or defer the order.
3. Select existing customers from the current matches. Only unmatched customers need a group and a new record. Review one customer at a time, then submit and approve or defer. A chat reply never authorizes a write.
4. Each completed customer receipt fills the eligible rows in its confirmed group. Refresh to pick up a delayed receipt. If a draft now matches an existing record by name, company name or GSTIN, select that record only if it represents the same customer. Otherwise choose **Correct saved details** or **Defer**.
5. After customer review, use **Product matching** to pick a compatible stock or lab SKU, or enter a code or family. An exact, compatible code selects the SKU in one submission. Partial codes and similar names produce suggestions for review. One selection covers the listed orders for the same customer, eye, prescription and finish. A stock choice sets the order route. A lab base still needs a lab route. Use **Choose fulfilment manually** to set a default for orders without a route. Existing route choices are retained. Confirm the date, quantities and any outstanding commercial details before review.
6. Review eligible orders before preparing proposals. Posting a sale and creating a lab job each require their own approval. Cancelling withdraws pending proposals and preserves completed effects.

## Architecture

```mermaid
flowchart TD
    A[Media task and immutable extraction] --> B[Row revisions and confirmed groups]
    C[Reviewed business process] --> D[Explicitly grouped workflow drafts]
    B --> E[Existing master proposal]
    D --> E
    E --> F[Review and authorize]
    F --> G[ApprovedActionExecutor and completed receipt]
    G --> H[BatchDependencies]
    G --> I[DependentMasterOrchestrator]
    H --> J[Bind current rows and recheck order eligibility]
    I --> K[BusinessWorkflowProgress and TaskCorrectionService]
    J --> L[One missing fact or eligible proposal]
    K --> L
    L --> M[Separate transaction review and approval]
```

- **Media intake** stores per-row identity, revision, answers, master proposal links and waiting IDs inside the scoped media task. The order desk and conversational view use the same extraction and existing proposal links. The browser never supplies a created master ID as proof. Reopening the conversation reconciles committed receipts after interruption.
- **Reviewed business plans** store explicit, confirmed membership in `facts_json.shared`. A query hash, company, actor, branch, financial year, thread, allowed action, field and draft revisions bound the group. The parent must carry the completed master binding. Changed children are marked for review. Retries return the recorded outcomes. Resuming or reconciling can recover a missed continuation.
- **Guidance** uses `guided-clarification` and existing requirements. The detailed review retains every issue. The chat focuses on the next actionable field and can include reviewed industry guidance. The skill grants no tools. Existing permission checks, source validation, price and stock checks, approvals and receipts still apply.

## Integration

`POST /ai/media/processing-tasks/{taskId}/conversation` and `POST /api/v1/ai/media/processing-tasks/{taskId}/conversation` accept an empty JSON object to return current progress (including `summary`, `can_approve`, `approval_mode`, and structured question metadata `affected_rows`, `entity`, `reason`, `source_ref`). Submit `answer`, `revision` and `question_id` for a reply (supporting safe deterministic multi-clause replies and `Leave row N for later`), `command=cancel|resume` with `revision`, or `command=correct` with `revision`, `row_key`, `field` and `value` (invalidating only that row's pending/approved proposal). Optional `voice_confirmation` requires owned audio `media_id`, `extraction_id` and `transcript_confirmed=true`. A stale question requires a refresh.

The conversation response includes a `stage` for the current step. When `question.type` is `customer_details`, submit `customer_answers` with one entry for `question.key`, together with `revision` and `question_id`. Each entry contains `key`, `defer` and, unless deferred, `fields`. Older clients may still submit the complete set atomically. During `customer_approval` or `product_approval`, review the pending proposal. No answer is required while approval is pending.

For SKU questions with `sku_entry`, submit a returned option key or prefix a typed code or family with `sku:`. The server checks the current company catalogue under the task revision. Matching a name alone cannot authorize a substitution. The stock matcher checks the prescription and current lens registration. Base products remain subject to their separate eye and dimension constraints. Alias learning still requires explicit consent and approval.

`POST /ai/media/processing-tasks/{taskId}/orders/{index}` and `POST /api/v1/ai/media/processing-tasks/{taskId}/orders/{index}` share parity for order desk review and proposal preparation.

`POST /ai/media/register-aliases/{matchId}/revoke` and `POST /api/v1/ai/media/register-aliases/{matchId}/revoke` revoke learned handwriting aliases within company/branch scope with a required `reason` (requires `ai.action.approve` or `customers-edit`).

For a reviewed process, `POST /api/v1/ai/business-workflows` accepts an optional group. Use the current workflow task ID as the anchor and include it in the list. Supply the owning thread ID for threaded drafts.

```json
{
  "process_id": "<reviewed process ID>",
  "task_id": "<first draft UUID>",
  "thread_id": "<thread UUID>",
  "shared_dependency": {
    "confirmed": true,
    "field": "supplier_id",
    "tasks": [
      {"id": "<first draft UUID>", "revision": 1},
      {"id": "<second draft UUID>", "revision": 1}
    ]
  }
}
```

Use the existing dependent-master preview and approval path on the anchor. Sharing covers one confirmed top-level dependency per active plan. It does not infer membership from other conversations, match arbitrary invoice lines or scan the company for drafts with similar names.

## Enablement and rollback

Keep these off outside an approved test company. Configure the existing ERP AI, action, media and permission gates for the intended operation. Add `AI_CONVERSATION_ENABLED=true`, `AI_GUIDED_WORKFLOWS=true` and a comma-separated `AI_GUIDED_COMPANIES` list. Reviewed plans also require `AI_BUSINESS_KNOWLEDGE_ENABLED` and `AI_BUSINESS_WORKFLOW_PLANNER_ENABLED`, plus a supported, reviewed process. Optical intake requires the optical company profile, asynchronous media processing, optical and direct sale preparation switches. Lab routes require lab capability and permission. Refresh the configuration cache and recycle queue workers using the normal release procedure.

Before withdrawing a pilot, finish or cancel outstanding work. Remove the company from the allowlist or disable guided workflows and refresh the same services. Existing guided approvals fail closed when disabled. Preserve receipts and reconcile committed records. New requests follow the legacy path.

## Validation scope

See full evidence in [Level 4 Completion Report](ai/agent-rollout/level4-completion-report.md).

| Plan area | Evidence | Remaining coverage |
| --- | --- | --- |
| 0–2 · Intake and dependencies | `Level4AutonomousWorkflowAcceptanceTest` + `MediaProviderBudgetTest`: 10-order register, unnumbered entries, `resumable_batch_task_id`, alias governance/revocation migration, missing lens family master proposal, repeated identity binding, approver escalation without impersonation | Live concurrent load rehearsal |
| 3–4 · Conversation and rules | Deterministic multi-clause replies, `command=correct` invalidation, voice confirmation guard, `BatchIndustrySkillInterface`, optical stock/lab blank checks, server-side `qc_release`/`stock_availability` validation | Owner sign-off on 11 draft knowledge files in `review-manifest.json` |
| 5 · Interface | Headless Edge `tests-e2e/guided-workflow-smoke.cjs` at `1280` and `390`: summary counts, `waiting_for_fulfilment` banner, `affected_rows`, escalation badge, `Defer row`, online/visibility refresh, `DesignTokensTest` 4/4 | Authenticated live browser walkthrough |
| 6 · Execution | Separate approval, replay, single lab effect, cancellation, `E01`–`E20` fake-provider MySQL suite, `E17` ERP regression (68/68), rollback killswitch | Live-provider staging pilot |
| 7 · Expansion | API v1 route parity, no-PO supplier bill policy checks (`E15`/`E16`), draft vs posting separation | Non-optical multi-order document extractors and production sign-off |

Automatic multi-order document intake currently uses the optical register extractor. Other industries can use the shared question planner and explicit reviewed draft groups. Their documents still require an appropriate extractor and process mapping. Missing stock identities can be corrected or routed to an authorized lab. The system does not create a new SKU from a prescription, assume credit terms, or bill a lab job before its real milestones.
