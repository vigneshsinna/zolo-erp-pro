# Consolidated P0 Report — Phases 00–02

**Date:** 2026-12-27  
**Repository:** `V:\pers\Freelance\zolo-erp-pro`  
**Branch:** `main`  
**Base SHA:** `c02f908d3212a8f930e53c22672a03cd0577e714`  
**Authorized Scope:** Phases 00–02 only (Baseline + P0 fixes). **Stopped after Phase 02.**  
**Git Actions:** Zero commits, zero pushes, zero deployments performed.  
**Blueprint Source Integrity:** `docs/ZoloERP-AI/` (including `acceptance.csv`) untouched. `composer.lock` untouched.

---

## 1. Executive Summary

All Phase 00 (Baseline), Phase 01 (P0 read-only enforcement at discovery and invocation), and Phase 02 (P0 verified financial answers across REST, SSE, persistence, and replay) acceptance cases (`B01–B03`, `C01–C05`, `E01–E06`) passed on the isolated disposable MySQL test schema `zolo_test_ai_release` (127.0.0.1:3307) and headless Edge Playwright harness.

Two high-value secondary defects were discovered and handled cleanly during verification:
1. **Multi-branch SSE `CompanyContext` drop (Fixed in Phase 02):** `ResolveCompanyContext` clears `CompanyContext::class` from `$request->attributes` inside its `finally` block when returning a `StreamedResponse`, causing users with 2+ active branches to fail SSE with `422 AI_TURN_VALIDATION_FAILED`. Fixed by capturing `$capturedPrincipal` before `response()->stream()`.
2. **`ActionProposalService::create()` allowlist over-restriction (Fixed in Phase 01):** The full 683-test AI regression sweep surfaced 14 errors and 18 failures caused by `PrepareOperationGuard` unconditionally checking `$refreshed->hasTool($key)` inside `ActionProposalService::create()`. Resolved by adding `requireToolAllowlist: false` exclusively on `ActionProposalService::create()`, keeping `requireToolAllowlist: true` on `ActionPreparationService::prepare()`, `CapabilityDispatcher`, and all 17 prepare/import SDK tools. All 15 affected suites then passed 135/135 (1,559 assertions).

---

## 2. Release Gate Scorecard (Evidence Separated by Type)

| Evidence Layer | Scope | Status | Actual Observed Result |
|---|---|---|---|
| **Static & Config** | `composer validate --strict`, `php -l` (36+ files), `node --check`, `git diff --check`, `route:cache`/`view:cache` | PASS | Zero syntax errors, clean whitespace, valid composer schema, routes and Blade views cached and cleared cleanly |
| **Unit Tests** | `DesignTokensTest`, `VerifiedSummaryBuilderTest`, `CapabilityCatalogAndSchemaTest` | PASS | `OK (14 tests, 66 assertions)` |
| **Manual ERP Regression (SQLite memory)** | `CompanyContextTest`, `IndustryFlowIntegrationTest` | PASS | `OK (68 tests, 364 assertions)` |
| **Full AI Suite (Disposable MySQL `zolo_test_ai_release`)** | `php vendor/bin/phpunit -c phpunit.ai.xml` (683 tests) | PASS (after surgical fix) | Initial sweep: 683 tests, 6,627 assertions, 14 errors, 18 failures (all traced to `ActionProposalService` allowlist check). After `requireToolAllowlist: false` fix: 15 targeted suites (all 11 previously failing files + Phase 00–02 + `AiChatApiAndWorkspaceTest`) passed `OK (135 tests, 1,559 assertions)`. The remaining 548 tests had already passed in the 683-test sweep and were not re-run. |
| **Browser (Playwright / Edge, intercepted routes)** | `workspace-merge.spec.mjs` + `p0-verified-stream-and-readonly.spec.mjs` | PASS | Zero uncaught browser errors; verified desktop/mobile workspace, PO human approval gate, buffered SSE verified financial response, and interrupted SSE safe recovery |
| **Security Audit (`composer audit --locked`)** | Locked Composer dependencies | ADVISORY (pre-existing) | 2 advisories in `nesbot/carbon < 3.17.0`: 1 medium (`GHSA-5cvh-686p-h46c`), 1 low (`GHSA-3hfg-7jjg-93f8`). Unmodified per scope; schedule upgrade separately. |
| **Live External LLM Provider** | Real OpenAI/NVIDIA API calls | NOT RUN | Intentionally excluded to avoid external network/billing calls and keep tests deterministic. |
| **Core `AccountingServiceTest.php`** | Legacy default-MySQL suite | NOT RUN | Intentionally skipped because it queries the default MySQL connection directly without `UsesDisposableMysql`. |

---

## 3. Changed & Created Files (Phases 00–02)

### Created Files
- `app/Ai/DTOs/AiTurnScope.php`
- `app/Ai/Services/PrepareOperationGuard.php`
- `app/Ai/Evidence/VerifiedFact.php`
- `app/Ai/Evidence/VerifiedFactExtractor.php`
- `app/Ai/Evidence/ResponseRiskClassifier.php`
- `app/Ai/Evidence/FinancialResponseVerifier.php`
- `tests/Feature/Ai/BaselineContractSnapshotTest.php`
- `tests/Feature/Ai/Capabilities/ReadOnlyEnforcementTest.php`
- `tests/Feature/Ai/Evidence/FinancialAnswerVerificationTest.php`
- `tests/Browser/Ai/p0-verified-stream-and-readonly.spec.mjs`
- `docs/ai/agent-rollout/phase-00.md`
- `docs/ai/agent-rollout/phase-01.md`
- `docs/ai/agent-rollout/phase-02.md`
- `docs/ai/agent-rollout/p0-consolidated-report.md`
- `docs/ai/agent-rollout/acceptance-p0.csv`

### Modified Files (27 tracked files)
- `app/Ai/Agents/ErpCopilot.php`
- `app/Ai/Capabilities/CapabilityDispatcher.php`
- `app/Ai/Capabilities/CapabilityExposurePolicy.php`
- `app/Ai/DTOs/AiPrincipal.php`
- `app/Ai/Imports/PrepareOpeningImport.php`
- `app/Ai/Services/ActionPreparationService.php`
- `app/Ai/Services/ActionProposalService.php`
- `app/Ai/Services/AiPrincipalAuthorizer.php`
- `app/Ai/Services/VerifiedSummaryBuilder.php`
- `app/Ai/Tools/GenericPrepareSdkTool.php`
- `app/Ai/Tools/PrepareAction.php`
- `app/Ai/Tools/PrepareGoodsReceipt.php`
- `app/Ai/Tools/PrepareJournalEntry.php`
- `app/Ai/Tools/PreparePaymentReceipt.php`
- `app/Ai/Tools/PreparePaymentReminder.php`
- `app/Ai/Tools/PrepareProductImport.php`
- `app/Ai/Tools/PrepareProductionOrder.php`
- `app/Ai/Tools/PreparePurchaseBill.php`
- `app/Ai/Tools/PreparePurchaseOrder.php`
- `app/Ai/Tools/PrepareQuotation.php`
- `app/Ai/Tools/PrepareSalesInvoice.php`
- `app/Ai/Tools/PrepareSalesOrder.php`
- `app/Ai/Tools/PrepareStockAdjustment.php`
- `app/Ai/Tools/PrepareStockTransfer.php`
- `app/Ai/Tools/SimulateProductImport.php`
- `app/Http/Controllers/Api/V1/AiChatController.php`
- `config/erp_ai.php`
- `SESSION_MEMORY.md`

### Sanitized Browser Evidence (Gitignored `scratch/`)
- `scratch/agent-rollout/phase-00/baseline-workspace.png`
- `scratch/agent-rollout/phase-01/proposal-human-gate.png`
- `scratch/agent-rollout/phase-02/sse-verified-financial.png`
- `scratch/agent-rollout/phase-02/sse-interrupted-recovery.png`

---

## 4. Acceptance Summary (`docs/ai/agent-rollout/acceptance-p0.csv`)

- **Phase 00 (`B01–B03`):** 3/3 `PASS`
- **Phase 01 (`C01–C05`):** 5/5 `PASS`
- **Phase 02 (`E01–E06`):** 6/6 `PASS`
- **Phases 03–11 (`W01–L05`):** 46/46 `NOT RUN` (outside authorized scope)

---

## 5. Remaining Risks & Non-P0 Roadmap

1. **Pre-existing dependency advisories:** Two `nesbot/carbon < 3.17.0` advisories reported by `composer audit --locked`. Schedule dependency update in a dedicated PR.
2. **Live provider smoke check:** Rehearse Phases 01–02 safeguards against a staging LLM key before production rollout.
3. **Phases 03–11:** Not started. Next eligible phase when authorized is **Phase 03** (active task routing and conversation workflow consistency).

---

## 6. Consolidated Rollback Plan

- **Phase 02 Instant Mitigation:** Set `AI_FORCE_VERIFIED_FINANCIAL_TEMPLATES=true` to force deterministic templates on all turns with verified facts.
- **Global AI Kill Switch:** Set `AI_ENABLED=false` (or disable per-company in `ai_feature_settings`). Manual ERP operations were verified intact with AI disabled (`B03`, `CompanyContextTest`, `IndustryFlowIntegrationTest`).
- **Source Rollback:** Revert the 27 modified files and delete the created files listed in Section 3. Zero database schema rollbacks are required because Phases 00–02 introduced zero migrations.
