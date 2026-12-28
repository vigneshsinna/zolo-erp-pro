# Phase 04 — Atomic Admission, Replay & Accurate Cost (P1)

**Date:** 2026-12-27  
**Repository:** `V:\pers\Freelance\zolo-erp-pro`  
**Branch:** `main`  
**Skills Applied:** `zolo-metering`, `zolo-routing`  
**Phase Status:** PASS (`M01–M06` + rollback flag verified with real two-worker MySQL concurrency on `zolo_test_ai_release`)

---

## 1. Objective & Scope

Phase 04 introduces atomic, tenant-scoped turn admission and replay receipts behind a default-off feature flag (`AI_ATOMIC_TURN_RECEIPTS_ENABLED`), ensures one logical user admission per turn when semantic parsing falls through to `ErpCopilot`, and labels parser model invocations distinctly (`intent.parse`, `slot.parse`) from reasoning steps (`reasoning.step`).

---

## 2. Changes Made

### Created Files
- `database/migrations/2026_12_27_000001_create_ai_turn_receipts_table.php` — Additive, reversible migration creating `ai_turn_receipts` with unique scope index `uniq_ai_turn_receipt_scope_key` on `(actor_id, company_id, branch_id, financial_year_id, thread_namespace, client_turn_id)`.
- `app/Ai/Services/AiTurnReceiptService.php` — Short-transaction atomic claim, payload SHA-256 digest validation, replay return, stale-claim recovery, `complete()`, and `fail()` helpers. Never holds a database transaction during external provider calls.
- `tests/Feature/Ai/Metering/TurnAdmissionAndConcurrencyTest.php` — 7 integration and concurrency tests covering `M01–M06` plus rollback flag verification.

### Modified Files
- `config/erp_ai.php` — Added default-off flag `'atomic_turn_receipts_enabled' => (bool) env('AI_ATOMIC_TURN_RECEIPTS_ENABLED', false)`.
- `app/Ai/Gateway/ApprovedModelGateway.php` — Tracked `$admittedRequestIds` so one logical `requestId` increments `request_count` once even across parser-then-fallthrough; added trailing `$purpose = 'reasoning.step'` on `budgetStep()` propagated to credit reservation and `ai_model_invocations.model_purpose`.
- `app/Ai/Conversation/BusinessIntentParseAgent.php` — Passed `'intent.parse'` purpose to `budgetStep()`.
- `app/Ai/Conversation/ConversationParseAgent.php` — Passed `'slot.parse'` purpose to `budgetStep()`.
- `app/Http/Controllers/Api/V1/AiChatController.php` — Claimed turn receipt atomically before `executeChatTurn()` (before `interpretTurn()` or any provider dispatch) when `atomic_turn_receipts_enabled` is true and `client_turn_id` is present; handled `409 AI_TURN_PAYLOAD_CONFLICT`, `409 AI_TURN_IN_PROGRESS`, exact replay (including SSE deltas), and completion/failure finalization.

---

## 3. Migration Reversibility Evidence (Isolated `zolo_test_ai_release` Only)

Executed with explicit `DB_DATABASE=zolo_test_ai_release` on `127.0.0.1:3307`:
- Forward `migrate --path=...2026_12_27_000001_create_ai_turn_receipts_table.php --force`: `360.25ms DONE`
- Rollback `migrate:rollback --path=...`: `38.26ms DONE`
- Re-apply `migrate --path=...`: `37.93ms DONE`

Production/dev schema `zoloerp` was untouched.

---

## 4. Verification Results

| Gate | Command | Result |
|---|---|---|
| PHP lint | `php -l` on all 9 Phase 03–04 files | PASS (0 syntax errors) |
| Two-worker MySQL concurrency (`M01`) | `Symfony\Component\Process\Process` barrier launching 2 independent PHP processes against `zolo_test_ai_release` | PASS (outcomes exactly `['claimed', 'in_progress']`; fresh-connection PDO verified `COUNT(*) = 1`) |
| `TurnAdmissionAndConcurrencyTest` | `php vendor/bin/phpunit -c phpunit.ai.xml tests/Feature/Ai/Metering/TurnAdmissionAndConcurrencyTest.php` (`task-711`) | PASS (`OK (7 tests, 42 assertions)`) |
| Combined Phase 03 + P0 batch | `task-685` (96 tests total) | 93/96 initially (all Phase 03 and P0 tests passed); remaining 3 fixture errors in `TurnAdmissionAndConcurrencyTest` fixed and verified 7/7 in `task-711` |

---

## 5. Acceptance Cases (Phase 04)

| Case | Status | Evidence |
|---|---|---|
| M01 | PASS | `TurnAdmissionAndConcurrencyTest::test_m01_two_real_mysql_workers_with_barrier_claim_same_client_turn_id_once` |
| M02 | PASS | `TurnAdmissionAndConcurrencyTest::test_m02_same_client_turn_id_with_changed_message_returns_409_and_no_second_effect` |
| M03 | PASS | `TurnAdmissionAndConcurrencyTest::test_m03_parser_then_fallthrough_meters_separately_with_single_user_admission` |
| M04 | PASS | `TurnAdmissionAndConcurrencyTest::test_m04_quota_exhausted_before_provider_blocks_dispatch_with_consistent_counters` |
| M05 | PASS | `TurnAdmissionAndConcurrencyTest::test_m05_timeout_after_provider_acceptance_holds_unknown_usage_without_duplicate_billing` |
| M06 | PASS | `TurnAdmissionAndConcurrencyTest::test_m06_reconnect_initial_turn_without_thread_id_reuses_original_receipt_and_thread` |

**Clients omitting `client_turn_id`:** Backward-compatible existing behavior preserved; documented weaker retry guarantee when the optional UUID is absent.

---

## 6. Rollback & Next Safe Phase

- **Rollback:** Set `AI_ATOMIC_TURN_RECEIPTS_ENABLED=false` (default). Existing `ai_turn_receipts` rows and P0 protections remain intact. Migration can be rolled back cleanly via `php artisan migrate:rollback --path=database/migrations/2026_12_27_000001_create_ai_turn_receipts_table.php` only after draining in-flight claims and reconciling unknown usage.
- **Next Safe Phase:** Phase 05 (extract turn orchestration behind default-off switch with golden contract parity).
