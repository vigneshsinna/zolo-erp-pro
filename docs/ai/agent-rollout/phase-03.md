# Phase 03 — Workflow State Lifecycle & Routing Precedence (P1)

**Date:** 2026-12-27  
**Repository:** `V:\pers\Freelance\zolo-erp-pro`  
**Branch:** `main`  
**Skills Applied:** `zolo-routing`, `zolo-regression`  
**Phase Status:** PASS (`W01–W07` verified; zero regressions across `ActiveTaskRoutingTest` and P0 suites)

---

## 1. Objective & Scope

Phase 03 aligns active-task lifecycle checks between `ActiveWorkflowTaskResolver` and `ErpCopilot`, and ensures unambiguous standalone deterministic reads run at zero model cost even inside an active workflow thread without disturbing pending drafts or overriding explicit choice/voice/photo context rules.

---

## 2. Changes Made

### Modified Files
- `app/Ai/Conversation/ActiveWorkflowTaskResolver.php`:
  - Extracted shared `ACTIVE_STATUSES = ['collecting', 'ready', 'proposal_created', 'awaiting_master']` and `activeTasks()` SQL predicate checking ownership (`actor_id`, `company_id`, `branch_id`, `financial_year_id`, `thread_id`, `mode = 'company'`), active status, `expires_at > now('UTC')`, and linked proposal validity (`pending` or `approved` only).
  - Added lock-free `hasActiveTask(AiPrincipal, string $threadId): bool` for general read checks.
  - Refactored `resolve()` to reuse `activeTasks()` with `lockForUpdate()`.
  - Preserved `tasks()` intact for history and receipt lookups.
- `app/Http/Controllers/Api/V1/AiChatController.php`:
  - Replaced `->tasks($principal, $threadId)->exists()` with `->hasActiveTask($principal, $threadId)`.
  - Added `$isStandaloneDeterministicRead = $deterministic !== null && !isset($validated['voice_source']) && !isset($validated['supplier_photo']);` so unambiguous standalone reads (`Show low stock`, `SKU-...`, arithmetic, receivables/payables/open-order reads) bypass `ConversationTurnRouter` and execute via `runDeterministicTurn()` with zero model calls, zero credits, and unchanged workflow drafts.
  - Preserved explicit `voice_source`, `supplier_photo`, `choice_set_id`/`choice_id`, and media routing rules.

### Created Files
- `tests/Feature/Ai/Conversation/WorkflowLifecycleAndRoutingTest.php` — Integration suite covering `W01–W07`.

---

## 3. Verification Results

| Gate | Command | Result |
|---|---|---|
| PHP lint | `php -l` on all Phase 03 files | PASS |
| Phase 03 + existing routing & P0 suites | `php vendor/bin/phpunit -c phpunit.ai.xml tests/Feature/Ai/Conversation/WorkflowLifecycleAndRoutingTest.php tests/Feature/Ai/Conversation/ActiveTaskRoutingTest.php tests/Feature/Ai/Capabilities/ReadOnlyEnforcementTest.php` (plus full batch `task-685`) | PASS (all `WorkflowLifecycleAndRoutingTest`, `ActiveTaskRoutingTest`, `ReadOnlyEnforcementTest`, `FinancialAnswerVerificationTest`, and `AiChatApiAndWorkspaceTest` cases passed in `task-685`: 96 tests total, only 3 `TurnAdmissionAndConcurrencyTest` fixture issues fixed and re-verified in Phase 04) |

---

## 4. Acceptance Cases (Phase 03)

| Case | Status | Evidence |
|---|---|---|
| W01 | PASS | `WorkflowLifecycleAndRoutingTest::test_w01_show_low_stock_during_active_po_runs_deterministic_read_with_zero_model_calls` |
| W02 | PASS | `WorkflowLifecycleAndRoutingTest::test_w02_expired_cancelled_and_completed_tasks_do_not_restrict_fresh_copilot_turn` |
| W03 | PASS | `WorkflowLifecycleAndRoutingTest::test_w03_proposal_linked_to_invalid_terminal_state_matches_resolver_and_has_active_task` |
| W04 | PASS | `WorkflowLifecycleAndRoutingTest::test_w04_choice_reply_with_stale_revision_returns_409_and_does_not_patch` |
| W05 | PASS | `WorkflowLifecycleAndRoutingTest::test_w05_typed_product_lookup_vs_supplier_photo_preserve_context_rules` |
| W06 | PASS | `WorkflowLifecycleAndRoutingTest::test_w06_two_active_drafts_and_ambiguous_correction_asks_which_draft_without_mutation` |
| W07 | PASS | `WorkflowLifecycleAndRoutingTest::test_w07_wrong_actor_tenant_branch_or_fy_cannot_access_or_mutate_task` |

---

## 5. Rollback & Next Safe Phase

- **Rollback:** Revert the `$isStandaloneDeterministicRead` routing precedence check in `AiChatController.php` while retaining `ActiveWorkflowTaskResolver::activeTasks()` / `hasActiveTask()` lifecycle accuracy. Zero database migrations added in Phase 03.
- **Next Safe Phase:** Phase 04 (atomic admission, replay, and accurate cost).
