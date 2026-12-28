# Phase 01 — Read-Only Enforcement at Discovery and Invocation (P0)

**Date:** 2026-12-27  
**Repository:** `V:\pers\Freelance\zolo-erp-pro`  
**Branch:** `main`  
**Base SHA:** `c02f908d3212a8f930e53c22672a03cd0577e714`  
**Skills Applied:** `zolo-capabilities`, `zolo-regression`  
**Phase Status:** PASS (C01–C05 verified; zero autonomous postings; zero regressions across affected AI suites)

---

## 1. Objective & Scope

Phase 01 closes the P0 read-only enforcement gap across shared capability discovery, legacy tool registration, `ErpCopilot` instructions, and every direct prepare/import invocation entry point. Specifically:

- Ensure restricted/read-only turns expose only `read` descriptors **before** the SDK tool count limit is applied, across both `shared_discovery_enabled = true` and `false`.
- Ensure server-owned turn operation scope cannot be widened by prompts, cached descriptors, or tool arguments, and survives `AiPrincipalAuthorizer::refresh()`.
- Deny cached direct `GenericPrepareSdkTool`, `PrepareAction`, legacy `Prepare*`, and import tool invocations during restricted turns or after permission revocation, recording redacted denials in `ai_tool_invocations`.
- Preserve authorized unrestricted PO proposal preparation ending in a single draft proposal with zero final ERP postings.

No database migrations, API contract breaks, or Phase 03–11 changes were introduced.

---

## 2. RED Proof (Before Fix)

Running `tests/Feature/Ai/Capabilities/ReadOnlyEnforcementTest.php` against the Phase 00 baseline failed immediately on `C01`:

- `Prepare tool [prepare_delivery_challan_create] leaked in read-only turn.`
- `ErpCopilot::toolsFromSharedCatalog()` called `CapabilityExposurePolicy::discover($this->principal, 'sdk', limit: $limit)` without `operation: 'read'`, and `ErpCopilot::instructions()` emitted `prepare_*` guidance even when `$readToolsOnly === true`.
- `AiPrincipal` lacked an immutable server-owned turn operation scope, and `AiPrincipalAuthorizer::refresh()` dropped `tenantBoundaryId` and `threadId`.

---

## 3. Implementation Summary

### New Files
- `app/Ai/DTOs/AiTurnScope.php` — Immutable server-owned turn scope (`channel`, `allowedOperations`, `readOnly`, `taskState`, `skillId`) with `readOnly()`, `sdkDefault()`, `allowsOperation()`, and monotonic `intersect()`. Permanently forbids `approve`, `execute`, `post`, `send`, `reverse`, and `delete`.
- `app/Ai/Services/PrepareOperationGuard.php` — Shared invocation guard for prepare/import entry points. Enforces optional `requireTurnScope`, `allowsOperation('prepare')`, channel match, live `AiPrincipalAuthorizerInterface::refresh()`, `isActive`, optional `requireToolAllowlist` (default `true`; `false` only on direct `ActionProposalService::create()`), `ActionSecurity::definition()`, and writes redacted denial audit entries to `ai_tool_invocations`.
- `tests/Feature/Ai/Capabilities/ReadOnlyEnforcementTest.php` — Automated integration tests covering acceptance cases `C01–C05`.

### Modified Files
- `app/Ai/DTOs/AiPrincipal.php` — Added optional trailing `?AiTurnScope $turnScope = null`, `withTurnScope()`, `allowsOperation()`, and `isReadOnlyTurn()`.
- `app/Ai/Services/AiPrincipalAuthorizer.php` — Preserved `tenantBoundaryId`, `threadId`, and `turnScope` during `refresh()`.
- `app/Ai/Capabilities/CapabilityExposurePolicy.php` — Preserved `turnScope` and enforced `allowsOperation()` plus channel match in `discover()` and `authorize()`.
- `app/Ai/Capabilities/CapabilityDispatcher.php` — Added `bool $requireTurnScope = false`, enforced turn scope/operation/channel before policy check, and preserved redacted auditing.
- `app/Ai/Services/ActionPreparationService.php` — Guarded `prepare()` through `PrepareOperationGuard::assertAllowed()` (with default `requireToolAllowlist: true`).
- `app/Ai/Services/ActionProposalService.php` — Guarded `create()` through `PrepareOperationGuard::assertAllowed(..., requireToolAllowlist: false)` so read-only turns, channel mismatches, inactive principals, and live permission revocations fail closed while preserving direct authenticated callers/tests that rely on `ActionSecurity::definition()` rather than pre-populated `permittedToolNames`.
- `app/Ai/Agents/ErpCopilot.php` — Added `effectiveReadOnly()` and `scopedPrincipal()`, gated all `prepare_*` guidance in `instructions()`, passed `operation: $effectiveReadOnly ? 'read' : null` to `$policy->discover()` **before** the count limit, preserved the explicit loop guard, and propagated `$scopedPrincipal`.
- `app/Http/Controllers/Api/V1/AiChatController.php` — Attached server-constructed `AiTurnScope` when instantiating `ErpCopilot`.
- All 17 prepare/import SDK tools guarded on entry returning structured `status: 'denied'` JSON on `AuthorizationException` (and `PrepareAction::keys()` returns `[]` in read-only turns):
  - `app/Ai/Tools/GenericPrepareSdkTool.php`
  - `app/Ai/Tools/PrepareAction.php`
  - `app/Ai/Tools/PreparePurchaseOrder.php`
  - `app/Ai/Tools/PrepareSalesOrder.php`
  - `app/Ai/Tools/PrepareGoodsReceipt.php`
  - `app/Ai/Tools/PreparePurchaseBill.php`
  - `app/Ai/Tools/PrepareQuotation.php`
  - `app/Ai/Tools/PrepareSalesInvoice.php`
  - `app/Ai/Tools/PreparePaymentReceipt.php`
  - `app/Ai/Tools/PreparePaymentReminder.php`
  - `app/Ai/Tools/PrepareStockTransfer.php`
  - `app/Ai/Tools/PrepareStockAdjustment.php`
  - `app/Ai/Tools/PrepareJournalEntry.php`
  - `app/Ai/Tools/PrepareProductionOrder.php`
  - `app/Ai/Tools/SimulateProductImport.php`
  - `app/Ai/Tools/PrepareProductImport.php`
  - `app/Ai/Tools/PrepareOpeningImport.php`

---

## 4. Operation & Channel Enforcement Matrix

| Entry Point | Channel | Turn Scope Enforced | Read-Only Turn Result | Tool Allowlist Enforced | Live Refresh & Audit |
|---|---|---|---|---|---|
| `ErpCopilot::tools()` (shared discovery ON/OFF) | `sdk` | Yes | Read descriptors only (before count limit) | Yes | Yes |
| `CapabilityExposurePolicy::discover()` / `authorize()` | `sdk` / caller | Yes | Excludes `prepare` | Yes | Yes |
| `CapabilityDispatcher` | `sdk` / `mcp` / caller | Yes (optional strict flag) | Denied + redacted audit | Yes | Yes |
| All 17 `Prepare*` / `SimulateProductImport` / `PrepareOpeningImport` tools | `sdk` | Yes | Structured `status: denied` | Yes | Yes |
| `ActionPreparationService::prepare()` | `turnScope` / `sourceChannel` | Yes | `AuthorizationException` | Yes (`true`) | Yes |
| `ActionProposalService::create()` | `turnScope` / `sourceChannel` | Yes | `AuthorizationException` | Delegated to `ActionSecurity::definition()` (`requireToolAllowlist: false`) | Yes |

---

## 5. Regression Discovery During Full AI Suite & Resolution

During the full 683-test `phpunit.ai.xml` regression run (`task-550`), 14 errors and 18 failures surfaced at `PrepareOperationGuard.php:65` inside `ActionProposalService::create()`. Root cause: unlike `ActionPreparationService::prepare()` (which already required `$principal->hasTool($key)`), `ActionProposalService::create()` previously authorized via `ActionSecurity::definition($key, $principal)` so direct controllers and tests passing `new AiPrincipal(...)` without pre-populated `permittedToolNames` (or registering actions after principal creation, such as `ExtendedActionCatalog`) worked cleanly.

Passing `requireToolAllowlist: false` **only** from `ActionProposalService::create()` while keeping `requireToolAllowlist: true` on `ActionPreparationService::prepare()`, `CapabilityDispatcher`, and all 17 SDK prepare/import tools resolved all 32 regressions without relaxing read-only scope blocking, channel matching, live principal refresh, `ActionSecurity::definition()`, or redacted denial auditing.

---

## 6. Verification Results

| Gate | Command / Evidence | Result |
|---|---|---|
| PHP syntax lint | `php -l` on all modified and new Phase 01 PHP files | PASS (0 syntax errors) |
| Phase 01 + Discovery + Infra suite (pre-ActionProposal tweak) | `php vendor/bin/phpunit -c phpunit.ai.xml tests/Feature/Ai/Capabilities/ReadOnlyEnforcementTest.php tests/Feature/Ai/Capabilities/SharedCapabilityDiscoveryTest.php tests/Feature/Ai/Conversation/ActiveTaskRoutingTest.php tests/Feature/Ai/Infrastructure/McpAndAsyncInfrastructureTest.php tests/Feature/Ai/Infrastructure/McpAndRagHardeningTest.php` | PASS (`OK (60 tests, 564 assertions)`) |
| Post-fix 15-suite verification (includes `ReadOnlyEnforcementTest` + all 11 previously failing files) | `php vendor/bin/phpunit -c phpunit.ai.xml` on 15 targeted files (`task-585`) | PASS (`OK (135 tests, 1559 assertions)`) |
| Unit tests | `DesignTokensTest`, `VerifiedSummaryBuilderTest`, `CapabilityCatalogAndSchemaTest` | PASS (`OK (14 tests, 66 assertions)`) |
| Playwright human-gate check | `BROWSER_CHANNEL=msedge node tests/Browser/Ai/p0-verified-stream-and-readonly.spec.mjs` | PASS (authorized PO card shows `Approve & Create`; zero `/approve` requests fired automatically) |
| Sanitized screenshot | `scratch/agent-rollout/phase-01/proposal-human-gate.png` (gitignored) | Captured & visually inspected |

---

## 7. Acceptance Cases (Phase 01)

| Case | Status | Evidence |
|---|---|---|
| C01 | PASS | `ReadOnlyEnforcementTest::test_c01_shared_discovery_on_read_only_turn_excludes_prepare_before_limit_and_omits_prepare_instructions` |
| C02 | PASS | `ReadOnlyEnforcementTest::test_c02_shared_discovery_off_read_only_turn_returns_legacy_read_list_only` |
| C03 | PASS | `ReadOnlyEnforcementTest::test_c03_cached_direct_generic_and_legacy_prepare_calls_are_denied_in_restricted_turn` |
| C04 | PASS | `ReadOnlyEnforcementTest::test_c04_permission_revoked_after_discovery_denies_invocation_and_writes_redacted_audit` |
| C05 | PASS | `ReadOnlyEnforcementTest::test_c05_unrestricted_authorized_po_draft_creates_single_proposal_without_posting` + `scratch/agent-rollout/phase-01/proposal-human-gate.png` |

---

## 8. Rollback Instructions & Next Safe Phase

- **Rollback:** Revert the Phase 01 edits listed in Section 3 (or reset feature branch commits if committed later) and remove `app/Ai/DTOs/AiTurnScope.php`, `app/Ai/Services/PrepareOperationGuard.php`, and `tests/Feature/Ai/Capabilities/ReadOnlyEnforcementTest.php`. No schema rollback is needed because zero migrations were added.
- **Note on `requireToolAllowlist`:** Do not set `requireToolAllowlist: false` on SDK, MCP, or `ActionPreparationService` callers.
- **Next Safe Phase:** Phase 02 (verified financial answers across REST, SSE, persistence, and replay).
