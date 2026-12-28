# Phase 08 — Controlled Draft Preparation Handoff (P1)

**Date:** 2026-12-27  
**Repository:** `V:\pers\Freelance\zolo-erp-pro`  
**Branch:** `main`  
**Skills Applied:** `zolo-capabilities`, `zolo-routing`, `zolo-evidence`  
**Phase Status:** PASS (`P01–P05` + rollback verified; zero autonomous approvals or postings)

---

## 1. Objective & Scope

Phase 08 adds a default-off controlled handoff (`AI_PREPARATION_HANDOFF_ENABLED`) into the existing `ActionProposalService` and `ActionApprovalService` without introducing any autonomous approval, posting, payment, or sending capability.

---

## 2. Changes Made

### Created Files
- `app/Ai/Services/PurchasePreparationHandoffService.php` — Explicit preparation intent check, `BigDecimal` replenishment calculator, comparable-terms validator (`MIXED_UNITS`, `EXPIRED_PRICE`, `HISTORICAL_PRICE_CONFIRMATION_REQUIRED`), durable lookup-before-create replay guard, and fresh-source-state approval helper.
- `tests/Feature/Ai/Commercial/ControlledPreparationHandoffTest.php` — Covers `P01–P05` plus rollback.

### Modified Files
- `config/erp_ai.php` — Added default-off flag `'preparation_handoff_enabled' => (bool) env('AI_PREPARATION_HANDOFF_ENABLED', false)`.
- `app/Ai/Services/ActionApprovalService.php` — Added optional trailing `bool $verifyFreshSourceState = false` parameter on `approve()` recomputing preview `sourceStateHash` to reject stale confirmations when prices or masters changed.

---

## 3. Verification Results

| Gate | Command | Result |
|---|---|---|
| PHP lint | `php -l` on all 11 Phase 07–08 PHP files | PASS (0 syntax errors) |
| `ControlledPreparationHandoffTest` + `PurchaseOrderActionTest` + P0 suites | `task-816` | PASS (all 6/6 `ControlledPreparationHandoffTest`, all `PurchaseOrderActionTest`, `ReadOnlyEnforcementTest`, and `FinancialAnswerVerificationTest` passed) |

---

## 4. Acceptance Cases (Phase 08)

| Case | Status | Evidence |
|---|---|---|
| P01 | PASS | `ControlledPreparationHandoffTest::test_p01_recommendation_only_creates_zero_drafts_or_proposals` |
| P02 | PASS | `ControlledPreparationHandoffTest::test_p02_explicit_complete_po_creates_one_reviewable_proposal_and_zero_postings` |
| P03 | PASS | `ControlledPreparationHandoffTest::test_p03_mixed_units_and_expired_prices_request_clarification_before_proposal` |
| P04 | PASS | `ControlledPreparationHandoffTest::test_p04_replay_after_uncertain_preparation_reuses_existing_proposal_without_duplicate` |
| P05 | PASS | `ControlledPreparationHandoffTest::test_p05_changed_product_price_or_revoked_role_blocks_stale_confirmation` |

---

## 5. Rollback & Next Safe Phase

- **Rollback:** Set `AI_PREPARATION_HANDOFF_ENABLED=false` (default). Existing pending proposals remain reviewable and approvable through standard ERP UI/services. Zero database migrations added.
- **Next Safe Phase:** Phase 09 (durable checkpoints and lease recovery).
