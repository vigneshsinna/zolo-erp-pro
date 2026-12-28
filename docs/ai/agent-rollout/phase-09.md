# Phase 09 — Durable Checkpoints & Lease Recovery (P2)

**Date:** 2026-12-27  
**Repository:** `V:\pers\Freelance\zolo-erp-pro`  
**Branch:** `main`  
**Skills Applied:** `zolo-metering`, `zolo-planning`  
**Phase Status:** PASS (`R01–R04` + rollback verified; additive migration tested forward/rollback/re-apply on `zolo_test_ai_release`)

---

## 1. Objective & Scope

Phase 09 adds minimal, versioned, compare-and-set checkpoints and lease recovery for long-running or paused AI plans behind the default-off flag `AI_PLAN_CHECKPOINTS_ENABLED`. Checkpoints never store raw prompts, secrets, or hidden reasoning.

---

## 2. Changes Made

### Created Files
- `database/migrations/2026_12_27_000002_create_ai_plan_checkpoints_table.php` — Additive, reversible migration creating `ai_plan_checkpoints` with lease and effect uniqueness indexes.
- `app/Ai/Planning/PlanCheckpointService.php` — `create()`, `claimLease()` (rechecks live principal, expiry, and `plan_version`), `finalizeStep()` (strict compare-and-set rejecting stale/expired workers), `reconcileExistingEffect()`, and `reclaimStaleLeases()`.
- `tests/Feature/Ai/Planning/PlanCheckpointRecoveryTest.php` — Covers `R01–R04` plus rollback.

### Modified Files
- `config/erp_ai.php` — Added default-off flag `'plan_checkpoints_enabled' => (bool) env('AI_PLAN_CHECKPOINTS_ENABLED', false)`.

---

## 3. Migration Reversibility Evidence (Isolated `zolo_test_ai_release` Only)

- Forward `migrate`: `470.89ms DONE`
- Rollback `migrate:rollback`: `27.05ms DONE`
- Re-apply `migrate`: `120.73ms DONE`

---

## 4. Verification Results

| Gate | Command | Result |
|---|---|---|
| PHP lint | `php -l` on all Phase 09–11 PHP files | PASS (0 syntax errors) |
| Combined Phase 00–11 suite (`task-869`) | `php vendor/bin/phpunit -c phpunit.ai.xml` (12 files, 68 tests) | All `PlanCheckpointRecoveryTest` tests (`R01–R04` + rollback) PASS |

---

## 5. Acceptance Cases (Phase 09)

| Case | Status | Evidence |
|---|---|---|
| R01 | PASS | `PlanCheckpointRecoveryTest::test_r01_crash_before_dispatch_allows_safe_lease_recovery` |
| R02 | PASS | `PlanCheckpointRecoveryTest::test_r02_crash_after_effect_before_finalization_reconciles_existing_effect_without_repeat` |
| R03 | PASS | `PlanCheckpointRecoveryTest::test_r03_two_workers_resume_same_plan_one_owner_and_stale_worker_cannot_finalize` |
| R04 | PASS | `PlanCheckpointRecoveryTest::test_r04_revoked_access_expired_and_incompatible_version_pause_or_deny` |

---

## 6. Rollback & Next Safe Phase

- **Rollback:** Set `AI_PLAN_CHECKPOINTS_ENABLED=false` (default), drain active leases, and preserve existing receipts/checkpoints. Migration reverses cleanly via `migrate:rollback --path=database/migrations/2026_12_27_000002_create_ai_plan_checkpoints_table.php` if desired.
- **Next Safe Phase:** Phase 10 (specialist profiles, versioned evaluation, and redacted monitoring).
