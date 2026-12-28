# Phase 02 — Verified Financial Answers Across REST, SSE, Persistence & Replay (P0)

**Date:** 2026-12-27  
**Repository:** `V:\pers\Freelance\zolo-erp-pro`  
**Branch:** `main`  
**Base SHA:** `c02f908d3212a8f930e53c22672a03cd0577e714`  
**Skills Applied:** `zolo-evidence`, `zolo-regression`  
**Phase Status:** PASS (E01–E06 verified across REST, SSE, persistence, replay, and Playwright; multi-branch SSE `CompanyContext` defect fixed)

---

## 1. Objective & Scope

Phase 02 guarantees that unverified, hallucinated, mismatched, or incomplete financial claims cannot reach REST responses, SSE streams, persisted conversation history, or replayed threads. It also resolves the real multi-branch SSE `CompanyContext` defect uncovered during Phase 00 baseline testing.

- Extract immutable `VerifiedFact` objects from authoritative ERP tool results using exact `Brick\Math\BigDecimal` arithmetic.
- Detect wrong digit amounts, wrong written-word numbers, unverified dates, mismatched entity-to-amount assignments, false reconciliation claims, invented zeros on `no_data`, unsupported claims on `tool_error` / zero-tool responses, and unsafe combined totals on `partial` runs.
- Buffer SSE streaming for sensitive, unknown-risk, and tool-assisted turns so zero unverified bytes leave the server before verification completes.
- Preserve exact sub-paise decimals and proper negative sign formatting (`-₹1,250.755`, never `₹-1,250.76`).
- Provide a rollback config flag (`AI_FORCE_VERIFIED_FINANCIAL_TEMPLATES=true`) that forces deterministic templates even on qualitative narratives.
- Recheck source-tool permissions on thread replay so revoked actors cannot view previously cached financial facts or text.

---

## 2. RED Proof (Before Fix)

Running `tests/Feature/Ai/Evidence/FinancialAnswerVerificationTest.php` prior to implementation reproduced the core P0 defects:

- **E01:** Model output `₹99,999.00` leaked directly through REST/SSE instead of authoritative `₹45,000.2512`.
- **E02:** Swapped customer claim (`Beta Fabrics Pvt Ltd owes ₹15,000.00`) passed through unchallenged.
- **E03:** `VerifiedFactExtractor` did not exist; `VerifiedSummaryBuilder` truncated monetary values via `(float)` casts.
- **E05:** `no_data` response leaked invented `₹0.00` narrative.
- **Phase 00 B01 Defect:** `ResolveCompanyContext` removed `CompanyContext::class` from `$request->attributes` inside its `finally` block when returning a `StreamedResponse`, causing multi-branch actors (2+ active branches) to fail SSE with `422 AI_TURN_VALIDATION_FAILED: Select an authorized branch.`

---

## 3. Implementation Summary

### New Files
- `app/Ai/Evidence/VerifiedFact.php` — Immutable fact DTO storing `factId`, `sourceTool`, `entityType`, `entityId`, `entityName`, `metric`, `exactValue`, `currency`, `asOf`, `reconciled`, and `scopeHash`.
- `app/Ai/Evidence/VerifiedFactExtractor.php` — Extracts typed `VerifiedFact` instances from authoritative ERP tool payloads and exposes `BigDecimal`-based `comparePeriods()`, returning `reason: 'missing_period'` (never inferring `null` as zero) and `percent_change: null, reason: 'zero_denominator'` when baseline is zero.
- `app/Ai/Evidence/ResponseRiskClassifier.php` — Classifies turn risk before streaming; defaults unknown risk to `'sensitive'` so streams fail closed into buffered verification.
- `app/Ai/Evidence/FinancialResponseVerifier.php` — Deterministic verifier handling `no_data`, `tool_error`, `partial`, `unsupported` (with financial claims), `unreconciled` (requiring variance acknowledgement and blocking `"fully reconciled"`/`"zero variance"`), and `verified` (routing any numeric, currency, written-number, or date claim to deterministic templates). Also honors `config('erp_ai.force_verified_financial_templates')`.
- `tests/Feature/Ai/Evidence/FinancialAnswerVerificationTest.php` — 8 integration tests covering `E01–E06`, multi-branch buffered SSE with real OpenAI-compatible `tool_calls` + chunked content frames, and the rollback flag.

### Modified Files
- `config/erp_ai.php` — Added `'force_verified_financial_templates' => (bool) env('AI_FORCE_VERIFIED_FINANCIAL_TEMPLATES', false)`.
- `app/Ai/Services/VerifiedSummaryBuilder.php` — Added `BigDecimal`-based `formatAmount()` preserving sub-paise decimals and clean negative sign placement (`-₹1,250.755`), added `buildForStatus()` (matching `build()` output cleanly without injecting a visible `_Verified facts:_` footer that broke legacy replay equality in `AiChatApiAndWorkspaceTest`), added multi-customer party breakdown, converted monetary summaries to `formatAmount()`, and preserved the `₹19500.00` proposal preview format required by `VerifiedSummaryBuilderTest`.
- `app/Http/Controllers/Api/V1/AiChatController.php`:
  - Captured `$capturedPrincipal = $this->principal($request)` before `response()->stream()` and passed it into `runChat($request, $onDelta, $capturedPrincipal)` — fixing the multi-branch SSE `CompanyContext` drop.
  - Buffered sensitive, unknown-risk, and tool-assisted SSE streams until after `evidence()` + `VerifiedFactExtractor` + `FinancialResponseVerifier`; emitted verified chunks via `$onDelta` followed by exactly one terminal `complete` event (or safe `error` event with zero raw leaked bytes).
  - Persisted canonical verified `$answer` plus structured `verified_facts` and `verification` metadata in `agent_conversation_messages.meta`.
  - Rechecked `verified_facts[*].source_tool` permissions inside `canReplay()` so revoked actors cannot replay protected financial facts.

---

## 4. Compatibility Fix During Verification

During targeted regression runs (`task-470`), `AiChatApiAndWorkspaceTest::test_empty_model_text_triggers_deterministic_verified_summary` caught a mismatch: `VerifiedSummaryBuilder::buildForStatus()` appended `\n\n_Verified facts: F1, F2._`, whereas legacy thread replay deduplication in `AiChatController::showThread()` compares against `$summary->build($uniqueFacts, $warnings)`. Because `verified_facts` and `verification.fact_ids` are already persisted structurally in `agent_conversation_messages.meta`, removing the visible footer from `buildForStatus()` kept `buildForStatus()` identical to `build()` on `verified` runs and restored full backward compatibility.

---

## 5. Verification Results

| Gate | Command / Evidence | Result |
|---|---|---|
| PHP syntax lint | `php -l` on all 7 Phase 02 PHP files | PASS (0 syntax errors) |
| `FinancialAnswerVerificationTest` | `php vendor/bin/phpunit -c phpunit.ai.xml tests/Feature/Ai/Evidence/FinancialAnswerVerificationTest.php` | PASS (`OK (8 tests, 73 assertions)`) |
| Post-fix 15-suite verification (includes `AiChatApiAndWorkspaceTest` + `FinancialAnswerVerificationTest`) | `php vendor/bin/phpunit -c phpunit.ai.xml` on 15 targeted files (`task-585`) | PASS (`OK (135 tests, 1559 assertions)`) |
| Unit tests | `DesignTokensTest`, `VerifiedSummaryBuilderTest`, `CapabilityCatalogAndSchemaTest` | PASS (`OK (14 tests, 66 assertions)`) |
| Manual ERP regression | `CompanyContextTest`, `IndustryFlowIntegrationTest` | PASS (`OK (68 tests, 364 assertions)`) |
| Route & view cache | `php artisan route:cache`, `route:clear`, `view:cache`, `view:clear` | PASS |
| Playwright workspace merge | `BROWSER_CHANNEL=msedge node tests/Browser/Ai/workspace-merge.spec.mjs` | PASS |
| Playwright P0 SSE & recovery | `BROWSER_CHANNEL=msedge node tests/Browser/Ai/p0-verified-stream-and-readonly.spec.mjs` | PASS (verified `₹45,000.2512`, `Alpha Mills Ltd`, zero `88,888`, interrupted SSE error banner with zero `999,999`, composer re-enabled, clean reload) |
| Sanitized screenshots | `scratch/agent-rollout/phase-02/sse-verified-financial.png`, `scratch/agent-rollout/phase-02/sse-interrupted-recovery.png` (gitignored) | Captured & visually inspected |

---

## 6. Acceptance Cases (Phase 02)

| Case | Status | Evidence |
|---|---|---|
| E01 | PASS | `FinancialAnswerVerificationTest::test_e01_wrong_digits_and_wrong_words_never_leak_across_rest_sse_or_replay` + `test_e01_sse_buffered_stream_suppresses_wrong_amount_and_preserves_multibranch_context` + `sse-verified-financial.png` |
| E02 | PASS | `FinancialAnswerVerificationTest::test_e02_correct_amount_attached_to_wrong_customer_is_suppressed` |
| E03 | PASS | `FinancialAnswerVerificationTest::test_e03_negative_decimal_rounding_zero_denominator_and_missing_period` |
| E04 | PASS | `FinancialAnswerVerificationTest::test_e04_unreconciled_and_partial_data_flag_limitations_and_omit_unsupported_totals` |
| E05 | PASS | `FinancialAnswerVerificationTest::test_e05_no_data_tool_error_and_unsupported_suppress_invented_figures` |
| E06 | PASS | `FinancialAnswerVerificationTest::test_e06_interrupted_sensitive_stream_leaks_zero_bytes_and_revocation_hides_replay` + `sse-interrupted-recovery.png` |

**Rollback Flag Verification:** `FinancialAnswerVerificationTest::test_p02_rollback_flag_forces_verified_financial_templates` confirmed that `erp_ai.force_verified_financial_templates = true` replaces even qualitative non-numeric model narratives with deterministic `VerifiedSummaryBuilder` output.

---

## 7. Rollback Instructions & Next Safe Phase

- **Immediate Runtime Fallback (Zero Code Change):** Set `AI_FORCE_VERIFIED_FINANCIAL_TEMPLATES=true` in environment config to force deterministic templates on all turns carrying verified facts.
- **Full Code Rollback:** Revert Phase 02 edits in `config/erp_ai.php`, `app/Ai/Services/VerifiedSummaryBuilder.php`, and `app/Http/Controllers/Api/V1/AiChatController.php`, and remove `app/Ai/Evidence/*`, `tests/Feature/Ai/Evidence/FinancialAnswerVerificationTest.php`, and `tests/Browser/Ai/p0-verified-stream-and-readonly.spec.mjs`. Do **not** revert the `$capturedPrincipal` fix in `AiChatController::stream()` unless multi-branch SSE is fixed elsewhere.
- **Next Safe Phase:** Phase 03 (active task routing and conversation workflow consistency — **not started**, per P0 stop boundary).
