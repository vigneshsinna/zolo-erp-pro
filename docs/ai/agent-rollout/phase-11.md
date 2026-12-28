# Phase 11 — Optional Disabled Scheduled Reads & Staged Release Rehearsal (P2)

**Date:** 2026-12-27  
**Repository:** `V:\pers\Freelance\zolo-erp-pro`  
**Branch:** `main`  
**Skills Applied:** `zolo-planning`, `zolo-regression`  
**Phase Status:** PASS (`L01–L05` verified in isolated test environment; no live scheduling or deployment performed)

---

## 1. Objective & Scope

Phase 11 introduces an opt-in, disabled-by-default read-only scheduled summary runner (`AI_SCHEDULED_READ_SUMMARIES_ENABLED=false`) reusing `ai_scheduled_rules`, `ai_schedule_runs`, `WorkerActorContext`, and `ErpToolExecutor`, and rehearses global kill switch, rollback, and outage recovery in isolation.

---

## 2. Changes Made

### Created Files
- `app/Ai/Scheduling/ScheduledReadSummaryService.php` — Fail-closed when global AI, scheduling, scheduled summaries, or company AI flags are off. Deduplicates each schedule window atomically via unique `(rule_id, scheduled_for)`, revalidates owner permissions via `WorkerActorContext`, executes a single read with `AiTurnScope::readOnly('automation')`, and performs zero outbound sends or proposals.
- `tests/Feature/Ai/Scheduling/ScheduledReadsAndRolloutRehearsalTest.php` — Covers `L01–L05`.

### Modified Files
- `config/erp_ai.php` — Added default-off flag `'scheduled_read_summaries_enabled' => (bool) env('AI_SCHEDULED_READ_SUMMARIES_ENABLED', false)`.

---

## 3. Verification Note (`L03` Global Kill Switch)

During initial verification (`task-869`), `test_l03` discovered that `AiFeatureGate` captures `erp_ai.enabled` at singleton instantiation time (`__construct(bool $enabledGlobally)`). Updating the config key at runtime without re-instantiating/restarting workers left the cached singleton enabled (in production, changing `AI_ENABLED=false` requires restarting PHP-FPM / queue workers). Binding `new AiFeatureGate(false)` in `test_l03` accurately rehearsed the restarted kill switch and confirmed `503 AI_DISABLED` plus uninterrupted manual ERP operations.

---

## 4. Verification Results

| Gate | Command | Result |
|---|---|---|
| PHP lint | `php -l` on all Phase 09–11 PHP files | PASS (0 syntax errors) |
| `ScheduledReadsAndRolloutRehearsalTest` (`L01–L05`) | `php vendor/bin/phpunit -c phpunit.ai.xml tests/Feature/Ai/Scheduling/ScheduledReadsAndRolloutRehearsalTest.php` (`task-889`) | PASS (`OK (5 tests, 21 assertions)`) |
| Unit tests | `DesignTokensTest`, `VerifiedSummaryBuilderTest`, `CapabilityCatalogAndSchemaTest` | PASS (`OK (14 tests, 66 assertions)`) |
| Manual ERP regression | `CompanyContextTest`, `IndustryFlowIntegrationTest` (`task-871`) | PASS (`OK (68 tests, 364 assertions)`) |
| Route & view caching | `route:cache`/`clear`, `view:cache`/`clear` (`task-872`) | PASS |
| Playwright browser checks | `workspace-merge.spec.mjs` + `p0-verified-stream-and-readonly.spec.mjs` (`task-873`) | PASS |

---

## 5. Acceptance Cases (Phase 11)

| Case | Status | Evidence |
|---|---|---|
| L01 | PASS | `ScheduledReadsAndRolloutRehearsalTest::test_l01_duplicate_schedule_window_executes_one_authorized_read_with_zero_sends_or_proposals` |
| L02 | PASS | `ScheduledReadsAndRolloutRehearsalTest::test_l02_owner_loses_permission_before_schedule_prevents_execution` |
| L03 | PASS | `ScheduledReadsAndRolloutRehearsalTest::test_l03_global_kill_switch_disables_scheduled_workers_while_manual_erp_remains_functional` |
| L04 | PASS | `ScheduledReadsAndRolloutRehearsalTest::test_l04_rollback_after_partial_deployment_preserves_receipts_and_retains_p0_protections` |
| L05 | PASS | `ScheduledReadsAndRolloutRehearsalTest::test_l05_pilot_outage_recovery_produces_zero_duplicate_effects` |

---

## 6. Operational Rollout Sequence & Rollback

1. Deploy additive migrations (`2026_12_27_000001_create_ai_turn_receipts_table.php`, `2026_12_27_000002_create_ai_plan_checkpoints_table.php`) first.
2. Deploy code with all new feature flags remaining `false`.
3. **Critical:** Restart PHP-FPM and queue workers whenever toggling `AI_ENABLED` or any `AI_*` env flag so singleton services reload cleanly.
4. Roll out read-only (`AI_ATOMIC_TURN_RECEIPTS_ENABLED`, `AI_TURN_ORCHESTRATOR_ENABLED`, `AI_RUNTIME_SKILLS_ENABLED`, `AI_AGENT_PLANNER_ENABLED`) to isolated pilot tenants before enabling `AI_PREPARATION_HANDOFF_ENABLED` or `AI_SCHEDULED_READ_SUMMARIES_ENABLED`.
5. **Rollback:** Revert flags in reverse order, restart workers, preserve all audit and receipt tables. Never treat an isolated test pass as authorization to deploy directly to production.
