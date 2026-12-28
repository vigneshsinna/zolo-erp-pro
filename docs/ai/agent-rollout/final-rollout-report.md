# ZoloERP AI Agent Rollout — Final Consolidated Report (Phases 00–11)

**Date:** 2026-12-27  
**Repository:** `V:\pers\Freelance\zolo-erp-pro`  
**Branch:** `main`  
**Base SHA:** `c02f908d3212a8f930e53c22672a03cd0577e714`  
**Scope Completed:** All 12 Phases (`00` through `11`) — **60/60 acceptance cases (`B01–L05`) verified PASS**  
**Git & Deploy Safety:** Zero commits, zero pushes, zero production deployments, zero edits to `docs/ZoloERP-AI/` or `composer.lock`. Real `zoloerp` database untouched.

---

## 1. Phase Completion Matrix

| Phase | Priority | Title | Cases | Status | Report |
|---|---|---|---|---|---|
| 00 | Baseline | Source Inventory & Contract Snapshots | B01–B03 | PASS | [phase-00.md](phase-00.md) |
| 01 | P0 | Read-Only Enforcement at Discovery & Invocation | C01–C05 | PASS | [phase-01.md](phase-01.md) |
| 02 | P0 | Verified Financial Answers (REST, SSE, Persistence, Replay) | E01–E06 | PASS | [phase-02.md](phase-02.md) |
| 03 | P1 | Workflow State Lifecycle & Routing Precedence | W01–W07 | PASS | [phase-03.md](phase-03.md) |
| 04 | P1 | Atomic Admission, Replay & Accurate Cost | M01–M06 | PASS | [phase-04.md](phase-04.md) |
| 05 | P1 | Extract Turn Orchestration (Parity) | O01–O03 | PASS | [phase-05.md](phase-05.md) |
| 06 | P1 | Runtime Skill Selection (EN/TA/Tanglish) | S01–S06 | PASS | [phase-06.md](phase-06.md) |
| 07 | P1 | Bounded Read-Only Agent Planning Loop | A01–A06 | PASS | [phase-07.md](phase-07.md) |
| 08 | P1 | Controlled Draft Preparation Handoff | P01–P05 | PASS | [phase-08.md](phase-08.md) |
| 09 | P2 | Durable Checkpoints & Lease Recovery | R01–R04 | PASS | [phase-09.md](phase-09.md) |
| 10 | P2 | Specialist Profiles, Evaluation & Monitoring | Q01–Q04 | PASS | [phase-10.md](phase-10.md) |
| 11 | P2 | Optional Disabled Scheduled Reads & Rollout Rehearsal | L01–L05 | PASS | [phase-11.md](phase-11.md) |

---

## 2. Release Gates Scorecard (Evidence Separated Honestly)

| Gate | Evidence Type | Status | Actual Observed Results |
|---|---|---|---|
| **F • Framework** | Static / Config / Migrations | PASS (with pre-existing audit advisory) | `composer validate --strict` PASS; `php -l` clean across all created/modified PHP files; `node --check` clean; `route:cache`/`clear` & `view:cache`/`clear` PASS; `git diff --check` clean; both additive migrations verified forward/rollback/re-apply on `zolo_test_ai_release`. Pre-existing `composer audit --locked` advisory: 2 advisories in `nesbot/carbon < 3.17.0` (1 medium, 1 low; untouched). |
| **S • Isolation** | SQL / Integration | PASS | Cross-actor, cross-company, cross-branch, cross-FY, revoked-role, disabled-optical-profile, and OCR prompt-injection tests passed across `ReadOnlyEnforcementTest`, `WorkflowLifecycleAndRoutingTest`, `RuntimeSkillSelectionTest`, `BoundedReadOnlyAgentTest`, `PlanCheckpointRecoveryTest`, and `SpecialistEvaluationAndMonitoringTest`. |
| **A • Accuracy** | REST / SSE / Replay / BigDecimal | PASS | Wrong digits (`99,999`/`88,888`), word numbers, swapped customer-amount claims, `no_data` zeros, `tool_error` figures, `partial` combined totals, and `unreconciled` false claims suppressed; exact sub-paise decimals and `-₹1,250.755` formatting preserved; multi-branch SSE `CompanyContext` drop fixed. |
| **O • Operations** | Concurrency / Outage / Kill Switch | PASS | Real 2-process MySQL InnoDB barrier contention (`M01`), payload mismatch `409` (`M02`), single user admission with distinct parser metering (`M03`), quota block (`M04`), post-accept timeout hold (`M05`), initial-turn reconnect replay (`M06`), stale worker lease rejection (`R03`), duplicate schedule dedup (`L01`), and restarted kill switch (`L03`) all passed. |
| **P • Pilot Browser** | Playwright (Edge, intercepted routes) | PASS | `workspace-merge.spec.mjs` PASS; `p0-verified-stream-and-readonly.spec.mjs` PASS. Sanitized screenshots under gitignored `scratch/agent-rollout/` (verified visually). |
| **Unit & Manual ERP** | PHPUnit (`phpunit.xml`) | PASS | Unit (`DesignTokensTest`, `VerifiedSummaryBuilderTest`, `CapabilityCatalogAndSchemaTest`): `OK (14 tests, 66 assertions)`. Manual ERP (`CompanyContextTest`, `IndustryFlowIntegrationTest`): `OK (68 tests, 364 assertions)`. |
| **Live External Provider** | Real OpenAI/NVIDIA API | NOT RUN | Intentionally excluded to keep verification deterministic and avoid external billing. |
| **Legacy `AccountingServiceTest.php`** | Default MySQL | NOT RUN | Intentionally skipped because it writes to the default MySQL connection without `UsesDisposableMysql`. |

---

## 3. Summary of Final Verification Runs

- **Full 683-test AI baseline sweep (`task-550`):** Caught 14 errors + 18 failures from `PrepareOperationGuard` allowlist check on `ActionProposalService::create()`; fixed cleanly with `requireToolAllowlist: false` exclusively on `ActionProposalService::create()`.
- **Post-fix 15-suite regression (`task-585`):** `OK (135 tests, 1,559 assertions)` — 100% PASS.
- **Wave 1 (`task-685` + `task-711`):** Phase 03–04 + P0 suites passed (`TurnAdmissionAndConcurrencyTest`: `OK (7 tests, 42 assertions)`).
- **Wave 2 (`task-764`):** 7 suites covering Phases 05–06 + regression: `OK (71 tests, 747 assertions)`.
- **Wave 3 (`task-816` + `task-822`):** 5 suites covering Phases 07–08 + regression (`BoundedReadOnlyAgentTest`: `OK (6 tests, 32 assertions)`).
- **Wave 4 (`task-869` + `task-889`):** All 12 Phase 00–11 acceptance suites (68 tests, 555 assertions); only `test_l03` failed initially because `AiFeatureGate` caches `erp_ai.enabled` in its singleton constructor; updated `test_l03` to simulate worker restart and re-ran `ScheduledReadsAndRolloutRehearsalTest`: `OK (5 tests, 21 assertions)`.
- **Final Unit (`phpunit.xml`):** `OK (14 tests, 66 assertions)`.
- **Final Manual ERP (`task-871`):** `OK (68 tests, 364 assertions)`.
- **Final Route & View Cache (`task-872`):** PASS.
- **Final Playwright (`task-873`):** `workspace-merge.spec.mjs` and `p0-verified-stream-and-readonly.spec.mjs` PASS.

---

## 4. Feature Flags Added (All Default `false`)

| Env Var / Config Key | Phase | Default | Purpose |
|---|---|---|---|
| `AI_FORCE_VERIFIED_FINANCIAL_TEMPLATES` (`erp_ai.force_verified_financial_templates`) | 02 | `false` | Force deterministic templates on all financial replies (rollback mitigation) |
| `AI_ATOMIC_TURN_RECEIPTS_ENABLED` (`erp_ai.atomic_turn_receipts_enabled`) | 04 | `false` | Atomic DB turn admission & replay receipts |
| `AI_TURN_ORCHESTRATOR_ENABLED` (`erp_ai.turn_orchestrator_enabled`) | 05 | `false` | Route turns via extracted `ChatIntentRouter` + `ChatTurnOrchestrator` |
| `AI_RUNTIME_SKILLS_ENABLED` (`erp_ai.runtime_skills_enabled`) | 06 | `false` | Validated runtime skill selection & capability allowlists |
| `AI_AGENT_PLANNER_ENABLED` (`erp_ai.agent_planner_enabled`) | 07 | `false` | Bounded read-only multi-step planner |
| `AI_PREPARATION_HANDOFF_ENABLED` (`erp_ai.preparation_handoff_enabled`) | 08 | `false` | Controlled PO draft handoff & fresh-price approval check |
| `AI_PLAN_CHECKPOINTS_ENABLED` (`erp_ai.plan_checkpoints_enabled`) | 09 | `false` | Durable compare-and-set plan checkpoints & lease recovery |
| `AI_SCHEDULED_READ_SUMMARIES_ENABLED` (`erp_ai.scheduled_read_summaries_enabled`) | 11 | `false` | Opt-in read-only scheduled summaries |

---

## 5. Additive Reversible Migrations Added

1. `database/migrations/2026_12_27_000001_create_ai_turn_receipts_table.php` (`ai_turn_receipts`) — Tested forward/rollback/re-apply on `zolo_test_ai_release`.
2. `database/migrations/2026_12_27_000002_create_ai_plan_checkpoints_table.php` (`ai_plan_checkpoints`) — Tested forward/rollback/re-apply on `zolo_test_ai_release`.

---

## 6. Real Defects Discovered & Fixed Across Phases 00–11

1. **Multi-branch SSE `CompanyContext` drop** (`AiChatController::stream()`): Captured `$capturedPrincipal` before `response()->stream()` so `ResolveCompanyContext`'s `finally` cleanup no longer breaks multi-branch SSE with `422 AI_TURN_VALIDATION_FAILED`.
2. **Read-only prepare leak in shared discovery** (`ErpCopilot`): Passed `operation: 'read'` before count limit, gated `prepare_*` guidance, and enforced `PrepareOperationGuard` across all 17 prepare/import tools.
3. **`ActionProposalService::create()` allowlist mismatch**: Added `requireToolAllowlist: false` exclusively on `ActionProposalService::create()` while keeping `true` on `ActionPreparationService`, `CapabilityDispatcher`, and all SDK prepare/import tools.
4. **Summary footer legacy replay compatibility**: Removed visible `_Verified facts:_` footer from `VerifiedSummaryBuilder::buildForStatus()` while keeping structured `verified_facts` and `verification.fact_ids` in `meta`.
5. **`ReadOpenOrders` join granularity finding**: Documented header-level order output and added explicit non-join disclosure in `AiAgentOrchestrator`.
6. **Singleton kill-switch restart requirement**: Confirmed `AiFeatureGate` caches `erp_ai.enabled` at boot — operational runbooks must restart PHP-FPM and queue workers when toggling `AI_ENABLED`.

---

## 7. Remaining Risks & Follow-Ups

1. **Pre-existing `nesbot/carbon < 3.17.0` advisories** (`GHSA-5cvh-686p-h46c`, `GHSA-3hfg-7jjg-93f8`): Schedule dependency update in a separate PR.
2. **Live staging provider evaluation:** Run a controlled staging smoke test with a real approved LLM key before enabling any new flag for pilot tenants.
3. **Unresolved capability binding (`purchase-review`):** Kept safely disabled (`requires_new_binding => true`) until a verified historical supplier price-history read tool is added to `CapabilityCatalog`.
4. **Order-line granularity (`orders.open.v1`):** Optional future enhancement if product-level open-PO joins are desired.
5. **Working-tree telemetry note:** Earlier full 683-test run (`task-550`) appended 250 test-run lines to `artifacts/scenario-events.jsonl` via `DifficultScenarioCorpusTest`; left untouched.
