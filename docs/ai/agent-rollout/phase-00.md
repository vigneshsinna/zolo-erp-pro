# Phase 00 — Baseline Inventory & Contract Snapshots

**Date:** 2026-12-26  
**Repository:** `V:\pers\Freelance\zolo-erp-pro`  
**Branch:** `main`  
**Base SHA:** `c02f908d3212a8f930e53c22672a03cd0577e714`  
**Working Tree Before Phase 00:** Clean except untracked `docs/ZoloERP-AI/`  
**Skills Applied:** `zolo-baseline`  
**Phase Status:** PASS (baseline established; real P0 defects confirmed and queued for Phases 01–02)

---

## 1. Runtime & Isolated Test Environment

| Component | Observed Value |
|---|---|
| PHP | `8.5.13` (CLI, NTS) |
| Laravel | `13.40.0` |
| PHPUnit | `12.5.43` |
| Node.js | `v24.22.1` |
| Playwright | Local `node_modules/playwright-core/index.mjs` with `BROWSER_CHANNEL=msedge` |
| Disposable Test DB | MySQL `8.4.4` on `127.0.0.1:3307`, schema `zolo_test_ai_release` (explicitly granted to `zolo_erp@127.0.0.1`; production/dev schema `zoloerp` untouched) |
| Schema Migrations | All migrations applied cleanly on `zolo_test_ai_release` (`php artisan migrate --force`). Zero new migrations required for Phases 00–02. |
| Sandbox Note | On Windows, PHPUnit/MySQL/Playwright run outside the sandbox because sandbox blocks `vendor/autoload.php` and loopback MySQL. `composer validate --strict`, `php -l`, `node --check`, `git status`, and `git diff --check` run sandboxed. |

---

## 2. Feature Flags: Config Defaults vs Local `.env` Overrides

| Flag / Config Key | Code Default | Local `.env` (Sanitized) | `phpunit.ai.xml` |
|---|---|---|---|
| `erp_ai.enabled` (`AI_ENABLED`) | `false` | `true` | `false` (forced; enabled per test) |
| `erp_ai.conversation_enabled` (`AI_CONVERSATION_ENABLED`) | `false` | `true` | inherits / overridden per test |
| `erp_ai.streaming_enabled` (`AI_CHAT_STREAMING_ENABLED`) | `false` | `false` | inherits |
| `erp_ai.read_only` | `true` (hardcoded) | `AI_READ_ONLY=false` (env unused in `config/erp_ai.php`) | `true` |
| `erp_ai.provider` / `erp_ai.model` | `openai` / `gpt-4o-mini` | `nvidia` / `nvidia/nemotron-3.5-lightning-30b-a3b` | overridden per test |
| `ai_actions.foundation_enabled` (`AI_ACTION_FOUNDATION_ENABLED`) | `false` | `true` | overridden per test |
| `ai_actions.execution_enabled` (`AI_ACTION_EXECUTION_ENABLED`) | `false` | `true` | overridden per test |
| `ai_capabilities.shared_discovery_enabled` (`AI_SHARED_CAPABILITY_DISCOVERY_ENABLED`) | `false` | unset (`false`) | overridden per test |
| `ai_infrastructure.mcp.enabled` (`AI_MCP_ENABLED`) | `false` | unset (`false`) | overridden per test |
| `ai_infrastructure.mcp.governed_proposals_enabled` | `false` | unset (`false`) | overridden per test |
| `ai_infrastructure.scheduling.enabled` | `false` | `true` | overridden per test |
| `ai_multimodal.enabled` | `false` | `true` | overridden per test |
| `ai_business_knowledge.opticals_enabled` | `false` | unset (`false`) | overridden per test |

No credentials, API keys, or database passwords are recorded in this report.

---

## 3. Route & Caller Architecture Map

- **Web session-authenticated AI routes (`routes/web.php`, middleware `auth`, `company.context`)**: `ai.workspace`, `ai.settings`, `ai.monitoring`, `ai.threads.index`, `ai.threads.store`, `ai.threads.show`, `ai.chat`, `ai.chat.stream`, `ai.proposals.index`, `ai.proposals.store`, `ai.proposals.change-request`, `ai.proposals.approve`, `ai.proposals.reject`, `ai.documents.pdf`, `ai.proposals.pdf`.
- **Sanctum API routes (`routes/api.php`)**: `api.v1.ai.settings`, `api.v1.ai.capabilities.index`, `api.v1.ai.monitoring`, `api.v1.ai.threads.*`, `api.v1.ai.chat`, `api.v1.ai.chat.stream`, `api.v1.ai.proposals.*`, `api.v1.ai.business-workflows.*`, `api.v1.ai.workflow-tasks.*`, `api.v1.ai.media.*`.
- **MCP & Async Infrastructure (`routes/ai-infrastructure.php`)**: `ai.mcp` (`mcp/erp`), `ai.actions.execute-async`, `api.v1.ai.actions.execute-async`, `ai.actions.execution`.
- **Read Tool Execution**: `AiToolManifest` -> `GenericSdkTool` -> `ErpToolExecutor` -> `ErpToolHandlerInterface` -> authoritative facades (`ReadCustomerOutstanding`, `ReadCustomerInvoices`, `ReadInvoiceAllocations`, `ReadInventoryStockSummary`, `ReadSalesAnalytics`, `ReadPayablesSummary`, `ReadFinancialStatements`, `ReadGstSummary`, `ReadOpenOrders`).
- **Shared Discovery & Dispatch**: `CapabilityCatalog` (derives read/prepare/status descriptors) -> `CapabilityExposurePolicy` -> `CapabilityDispatcher` (`read` -> `ErpToolExecutor`, `prepare` -> `ActionPreparationService`, `status` -> `ProposalStatusReader`).
- **Proposal / Approval / Execution Boundary**: `ActionPreparationService` / `ActionProposalService` (draft only) -> `ActionApprovalService` (signed human approval) -> `ApprovedActionExecutor` (approved-only domain execution).
- **Audit Table Note**: `ai_tool_invocations` (migration `2026_11_10_000001_create_ai_operating_tables.php`) has an index on `run_id` and no foreign key constraint, allowing redacted denial audits even on standalone tool calls.

---

## 4. Confirmed Baseline Defects Found During Inspection & Testing

1. **Phase 01 Defect (Confirmed P0 — Read-Only Leak in Shared Discovery & Unscoped Prepare Entry Points):**
   - `app/Ai/Agents/ErpCopilot.php::toolsFromSharedCatalog()` calls `$policy->discover($this->principal, 'sdk', limit: $limit)` without `operation: $this->readToolsOnly ? 'read' : null` and appends `prepare` tools even when `$this->readToolsOnly === true`.
   - `ErpCopilot::instructions()` emits `prepare_*` guidance even when `$this->readToolsOnly === true`.
   - `AiPrincipal` lacks an immutable server-owned turn operation scope, and `AiPrincipalAuthorizer::refresh()` drops `tenantBoundaryId` and `threadId`.
   - Legacy `Prepare*` tools, `PrepareAction`, `GenericPrepareSdkTool`, and import tools do not enforce a turn scope or uniform live revocation guard before creating workflow tasks or proposals.
2. **Phase 02 Defect (Confirmed P0 — Unverified Financial Output & Pre-Verification Streaming):**
   - `app/Http/Controllers/Api/V1/AiChatController.php::runChat()` streams raw `TextDelta` bytes before `evidence()` executes, prefers nonempty raw model text over `VerifiedSummaryBuilder`, and performs no numeric, word-number, negative decimal, ratio, or entity-to-amount verification.
   - `app/Ai/Services/VerifiedSummaryBuilder.php` casts monetary decimal strings to `(float)` and uses `number_format((float) ..., 2)`, losing sub-paise precision and formatting negative values as `₹-1,250.76`.
3. **Additional Real Defect Discovered in Baseline B01 (Queued for Phase 02 Fix in `AiChatController::stream()`):**
   - `app/Http/Middleware/ResolveCompanyContext.php` removes `CompanyContext::class` from `$request->attributes` inside its `finally` block when `$next($request)` returns a `StreamedResponse`. When the stream closure later runs `runChat($request)`, `$this->principal($request)` sees `null` for `CompanyContext::class` and falls back to `resolve($userId, null, null, null)`. For any multi-branch actor (2+ active branches), this throws `ValidationException: Select an authorized branch.`, returning `AI_TURN_VALIDATION_FAILED` (`422`) over SSE. Single-branch actors happen to pass fallback resolution. Fix planned in Phase 02 by capturing the authorized principal/context before returning `response()->stream(...)`.

---

## 5. Baseline Commands & Actual Test Results

| Command | Result | Details |
|---|---|---|
| `git status --short --branch` / `git rev-parse HEAD` | PASS | Branch `main`, SHA `c02f908d3212a8f930e53c22672a03cd0577e714`, only `docs/ZoloERP-AI/` untracked |
| `composer validate --strict` | PASS | `./composer.json is valid` |
| `composer audit --locked` | FINDINGS (2) | `nesbot/carbon < 3.17.0`: 1 medium (`PKSA-b3p7-s4gx-q5h5` / `GHSA-5cvh-686p-h46c`), 1 low (`PKSA-nd2j-dhbc-377c` / `GHSA-3hfg-7jjg-93f8`). No `composer.lock` edits made per scope. |
| `php artisan migrate --force` (on `zolo_test_ai_release`) | PASS | All migrations succeeded cleanly |
| `php vendor/bin/phpunit tests/Unit/DesignTokensTest.php tests/Unit/Ai/VerifiedSummaryBuilderTest.php tests/Unit/Ai/Capabilities/CapabilityCatalogAndSchemaTest.php` | PASS | `OK (14 tests, 66 assertions)` |
| `php vendor/bin/phpunit tests/Feature/CompanyContextTest.php tests/Feature/IndustryFlowIntegrationTest.php` | PASS | `OK (68 tests, 364 assertions)` (isolated SQLite memory) |
| `php vendor/bin/phpunit -c phpunit.ai.xml tests/Feature/Ai/AiChatApiAndWorkspaceTest.php tests/Feature/Ai/Conversation/ActiveTaskRoutingTest.php tests/Feature/Ai/Capabilities/SharedCapabilityDiscoveryTest.php` | PASS | 72/72 existing AI tests passed (run also included initial `BaselineContractSnapshotTest`, total 75 tests / 754 assertions / 2 fixture errors fixed below) |
| `php vendor/bin/phpunit -c phpunit.ai.xml tests/Feature/Ai/BaselineContractSnapshotTest.php` | PASS | `OK (4 tests, 47 assertions)` (after fixing `stock_movements` table name, `customer_groups`, `ChartOfAccount` + `SemanticAccountResolver::seedCompany`, and documenting multi-branch SSE fallback bug) |
| `BROWSER_CHANNEL=msedge node tests/Browser/Ai/workspace-merge.spec.mjs` | PASS | `PASS workspace merge: desktop/mobile, chat, same-thread supplier setup, media, approval, receipt/PDF, and clarification` |

**Note on unexecuted core suites:** `tests/Feature/AccountingServiceTest.php` was inspected and found to query the default MySQL connection directly without `UsesDisposableMysql`; it was intentionally NOT executed to protect `zoloerp`.

---

## 6. Acceptance Cases (Phase 00)

| Case | Status | Evidence |
|---|---|---|
| B01 | PASS | `BaselineContractSnapshotTest::test_b01_rest_and_sse_contracts_and_side_effect_counts` + `test_b01_sse_stream_event_order_contract` (`start` -> `delta` -> `complete`, exact REST keys, 0 model/credit/proposal/task/journal/stock deltas). Multi-branch SSE context bug documented for Phase 02 fix. |
| B02 | PASS | `BaselineContractSnapshotTest::test_b02_feature_flags_route_map_and_capability_catalog_baseline` + Section 2–3 flag/route/caller matrix. |
| B03 | PASS | `BaselineContractSnapshotTest::test_b03_manual_erp_operations_work_identically_with_ai_disabled` (customer opening balance via `PartyOpeningBalanceService`, `FinancialReportService::ageing()` = `15250.5000`, manual product/purchase created, AI endpoint fail-closed `503 AI_DISABLED`). |

**Browser Evidence:** `scratch/agent-rollout/phase-00/baseline-workspace.png` (sanitized, gitignored via `scratch/`).

---

## 7. Rollback & Remaining Risks

- **Rollback:** Phase 00 makes zero production code or schema changes. To discard Phase 00 artifacts, remove `tests/Feature/Ai/BaselineContractSnapshotTest.php`, `docs/ai/agent-rollout/`, and `scratch/agent-rollout/phase-00/`. Drop `zolo_test_ai_release` if no longer needed for testing.
- **Remaining Risks:** Two `nesbot/carbon` advisories (outside P0 scope; schedule dependency upgrade separately), multi-branch SSE `CompanyContext` drop (to be fixed in Phase 02), and P0 defects for Phases 01 and 02.
- **Next Safe Phase:** Phase 01 (read-only enforcement at discovery and invocation).
