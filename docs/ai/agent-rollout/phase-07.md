# Phase 07 — Bounded Read-Only Agent Planning Loop (P1)

**Date:** 2026-12-27  
**Repository:** `V:\pers\Freelance\zolo-erp-pro`  
**Branch:** `main`  
**Skills Applied:** `zolo-planning`, `zolo-evidence`, `zolo-metering`  
**Phase Status:** PASS (`A01–A06` verified; zero write/proposal capability; unjoinable order granularity disclosed explicitly)

---

## 1. Objective & Scope

Phase 07 introduces a bounded, read-only `Goal -> Plan -> Act -> Observe -> Decide` orchestrator behind the default-off flag `AI_AGENT_PLANNER_ENABLED`. Plans are validated before any dispatch for step limits, acyclic dependencies, known read-only tools, skill allowlist, prohibited SQL/PHP/scope inputs, and principal authorization, running under one global shared `AgentBudget` (never multiplying nested retry loops).

---

## 2. Granularity Audit Finding (`ReadOpenOrders` vs `ReadInventoryStockSummary`)

Inspection of `app/Ai/Services/ReadOpenOrders.php` confirmed that `orders.open.v1` returns **order-header summaries** (`order_id`, `reference_no`, `items_count`, `grand_total`, `open_balance`, `status`) rather than per-product line IDs and remaining item quantities. Accordingly, `AiAgentOrchestrator` inspects returned rows before joining and, when compatible per-product `product_id` and `remaining_qty` fields are absent, emits two separate verified summaries with an explicit limitation notice rather than fabricating a join.

---

## 3. Changes Made

### Created Files
- `app/Ai/Planning/AgentPlanStep.php`
- `app/Ai/Planning/AgentPlan.php`
- `app/Ai/Planning/AgentBudget.php`
- `app/Ai/Planning/AgentPlanValidator.php`
- `app/Ai/Planning/AgentPlanResult.php`
- `app/Ai/Planning/AiAgentOrchestrator.php`
- `tests/Feature/Ai/Planning/BoundedReadOnlyAgentTest.php`

### Modified Files
- `config/erp_ai.php` — Added `agent_planner_enabled` (default `false`), `agent_max_plan_steps`, `agent_max_tool_calls`, and `agent_wall_time_seconds`.

---

## 4. Verification Results

| Gate | Command | Result |
|---|---|---|
| PHP lint | `php -l` on all 11 Phase 07–08 PHP files | PASS (0 syntax errors) |
| `BoundedReadOnlyAgentTest` (`A01–A06`) | `php vendor/bin/phpunit -c phpunit.ai.xml tests/Feature/Ai/Planning/BoundedReadOnlyAgentTest.php` (`task-822`) | PASS (`OK (6 tests, 32 assertions)`) |
| Combined Wave 3 + regression suite | `task-816` (43 tests) + `task-822` re-run | PASS (43/43 across Phases 07–08, `PurchaseOrderActionTest`, `ReadOnlyEnforcementTest`, `FinancialAnswerVerificationTest`) |

---

## 5. Acceptance Cases (Phase 07)

| Case | Status | Evidence |
|---|---|---|
| A01 | PASS | `BoundedReadOnlyAgentTest::test_a01_low_stock_plus_open_orders_runs_bounded_reads_and_discloses_unjoinable_granularity` |
| A02 | PASS | `BoundedReadOnlyAgentTest::test_a02_cyclic_plan_and_unknown_tool_are_rejected_before_dispatch` |
| A03 | PASS | `BoundedReadOnlyAgentTest::test_a03_repeated_unchanged_observation_stops_immediately_with_bounded_calls` |
| A04 | PASS | `BoundedReadOnlyAgentTest::test_a04_budget_exhaustion_stops_and_returns_partial_result` |
| A05 | PASS | `BoundedReadOnlyAgentTest::test_a05_permission_revocation_between_steps_stops_and_suppresses_unauthorized_facts` |
| A06 | PASS | `BoundedReadOnlyAgentTest::test_a06_exact_read_inside_compound_analysis_uses_only_planned_tools_and_one_budget` |

---

## 6. Rollback & Next Safe Phase

- **Rollback:** Set `AI_AGENT_PLANNER_ENABLED=false` (default). Corrected one-turn `ErpCopilot` and P0 protections remain active. Zero database migrations added.
- **Next Safe Phase:** Phase 08 (controlled draft preparation handoff).
