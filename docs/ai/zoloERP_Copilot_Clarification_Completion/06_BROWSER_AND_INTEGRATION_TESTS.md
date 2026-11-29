# R26 / R27 — Real browser and enabled-feature integration tests

## 1. Why the existing tests are insufficient

At `6525b2b9`, commit message reports 79 multimodal tests (558 assertions), 72 optical/knowledge/billing tests (430 assertions), all with `AI_CONVERSATION_ENABLED=false`. The existing `tests/Browser/Ai/copilot-media-progress.spec.mjs` was syntax-checked only because playwright-core was unavailable. `tests/Feature/Ai/Multimodal/CopilotMediaProgressUiContractTest.php` checks assets and old spinner text; it does not establish that customer creation resumes the actual sales invoice. No Actions runs were returned for that SHA. Do not claim browser or full integration success from those results.

## 2. Required test infrastructure

Use existing repository PHPUnit configurations, Laravel 13/PHP 8.5 and isolated MySQL 8.0/8.4 if supported, existing queue connection, migrations and seeded authorization fixtures. Inspect repository package.json/lock and browser test runner before adding dependencies. Install/pin a compatible Playwright runner/browser in CI; use locked versions, do not just syntax-check. Prefer real browser against actual served `/ai`, real Laravel APIs and isolated MySQL, not a standalone HTML mock. Use deterministic fake approved perception provider with realistic schema payload for repeatable CI; separate live NVIDIA validation (file 07). Mock only external provider/approved external dependencies, not task correction, master approval, stock, tax or ERP posting. Run dedicated worker for async tests; use real separate worker/session process for race/recovery. Ensure tests cannot target production, actual payments or external customer communications.

Example setup (adapt to current scripts and dependency policy, not claimed commands run):

```bash
npm ci
# If repository uses @playwright/test and has installed it:
npx playwright install chromium
# Execute actual configured browser suite, or repository's Node spec runner
# e.g. node tests/Browser/Ai/copilot-media-progress.spec.mjs
```

Add browser dependency and CI job explicitly if absent. Fail CI if mandatory browser tests cannot run. Capture test count, exit code, browser version, viewport, server/worker commit, effective flags, trace and screenshots; redact credentials, wearer data and sensitive invoices. Do not store tokens or secrets in reports.

### Fixture design

- Tenant A optical wholesale, two authorized warehouses and one unauthorized branch; Tenant B different company with matching names/codes; Tenant C non-optical. Current and closed FY; sales user, inventory user, approver, read-only/revoked actors. User must have explicit permissions for child creation and invoice posting only in authorized scope.
- Optical source fixture mimics screenshot: two distinct line IDs with same family/code LB-364 and different verified optical attributes. Include one zero SPH, one negative CYL; only applicable axes, UOM and optional attributes. Missing dealer, multiple eligible warehouses, absent verified selling rate on one row, confirmed rate on other, product/unit variants. No actual invoice/patient data. Alternate incoming invoice as resale reference to test different party and rate semantics.
- Product price and UOM defaults with effective verified values; alternate no-default and conflicting values. Exact power variants, insufficient stock, stale rate, tax registration facts, partial source dispatch and receipt. Include service item, direct purchase, SO/DC and PO/GRN linked routes. Finance approves expected ledger/tax fixture results, not generated guesses.
- Simulate master execution success with linkage failure, provider 429/timeout, worker restart, lost response after invoice commit, stale browser tabs. Use safe fault injection and real domain idempotency/receipt assertions.

## 3. Flag/configuration matrix

| Mode | Required validation |
|---|---|
| AI conversation disabled, async enabled | Existing supported legacy media handoff compatibility |
| AI conversation enabled, async enabled | Primary production path; customer/master continuation, optical review, corrections, approvals |
| Async disabled, supported legacy mode | Same canonical review semantics if still advertised; no new regression. If retired, explicit unavailable state |
| Optical enabled / non-optical | Scoped optical controls/fields and zero cross-profile leakage |
| Direct sales media allowed / disallowed | Correct prepare or explicit unavailable; no purchase fallback |
| Action execution disabled | Prepare may be allowed per policy; approval/posting blocked |
| MCP read/prepare toggles | Existing allowlists and no external approval/execute |
| Worker offline / invalid queue / revoked license or permission | Safe actionable failure and no unauthorized processing/posting |

Read actual configuration keys and runtime values from `config/ai_multimodal.php`, `config/erp_ai.php`, `config/ai_actions.php`, queue and capability policy. Never use production keys. Avoid invalid cross-product of flags; document unsupported combinations and test safe rejection. Report web and worker effective values, not only `.env` content. Clear/rebuild cache and restart worker when testing flag changes. Do not disable conversation to make tests pass.

## 4. Mandatory actual browser journey — screenshot regression

1. Log in as authorized test operator, select optical company and correct branch/FY, open actual `/ai` page. Verify new JS assets served from tested SHA (hash or version), not local static mock.
2. Send `create a sales bill` with synthetic optical invoice. Observe admission and actual six-stage progress. Assert correct sales action and source ownership decision where required. Capture actual status request and task IDs. No invoice posted.
3. Show missing customer and other actual requirements. Create customer via actual form and separate child preview/approval. Verify master created once. **Without refreshing page manually, assert the same parent card now shows Sales Invoice Review, confirmed customer, dispatch warehouse selector and unresolved selling price control.** Count matches authoritative evaluation. No new upload/extraction/provider call. Two original rows and optical signs remain.
4. Select warehouse, save partial details, enter missing selling rate and applicable UOM/tax facts. Assert only intended changes persisted; approved defaults shown with source. After each response compare required inputs and task revision to current GET. No duplicate card. Do not fill nonapplicable optical fields.
5. Refresh midway, reopen conversation, confirm same task and current state. Edit another field, verify all earlier fields and source evidence persist. Open second browser context and provoke stale revision, confirm conflict/reload behavior.
6. Generate preview through actual endpoint; compare stock, GST, rates and totals to authoritative manual-path fixture. Ensure exact proposal ID/version. Change material field, verify old approval invalid; regenerate preview.
7. Approve current version with authorized user. Assert one invoice, correct stock movement count and financial ledger, actual receipt; double-click/replay and lost-response recovery must not create duplicates. No unexpected provider calls or model credits during deterministic clarification.
8. Repeat at mobile viewport (360–390 px) and desktop 1280/1440 px, keyboard-only path, expanded/collapsed sidebar, source drawer, no page horizontal overflow, no console errors, no fake spinner-only regression.

## 5. Browser acceptance matrix

| ID | Case | Browser assertion plus server effect |
|---|---|---|
| B01 | Initial upload | Real progress stages and current task ID |
| B02 | Create customer with other missing fields | Remaining controls appear immediately; zero-field dead end impossible |
| B03 | Existing customer selection | Same parent revision advances; no child created |
| B04 | Supplier creation for direct purchase | Correct party/receiving fields |
| B05 | Create missing lens in second row | First row and both optical snapshots retained |
| B06 | Missing warehouse / multiple stores | Eligible picker, no unauthorized option |
| B07 | Edit rate on second row | Only one intended field changed |
| B08 | Missing vs explicit zero and signed optical values | No automatic 1/0, exact sign/zero retained |
| B09 | Unit change | Per-line UOM and verified conversion visible |
| B10 | GST facts correction | Recomputed authoritative preview only |
| B11 | Resale reference | Original supplier distinct from new customer, no copied cost |
| B12 | Direct sales/purchase | No mandatory order/quotation |
| B13 | Linked invoice | Correct source references and remaining qty |
| B14 | Master committed / parent resume failed | Recovery link, no duplicate creation |
| B15 | Browser refresh in needs_input | Latest revision and blockers |
| B16 | Reopen after preview and after posting | Current proposal/receipt, no stale approval |
| B17 | Two tabs / delayed poll | Older response ignored; conflict recoverable |
| B18 | Scope switch while request pending | Old response discarded |
| B19 | Malformed/empty clarification | Typed error/reload, no fake zero count |
| B20 | Edit after approval preview | Old version disabled and rejected server-side |
| B21 | Approve / double-click / lost result | One verified invoice, reconciliation on uncertainty |
| B22 | Provider retry | Saved media, no unintended duplicate processing |
| B23 | Mobile + keyboard + source viewer | No page overflow; labels and focus usable |
| B24 | Non-optical invoice and text/voice tasks | Appropriate controls and existing behavior |
| B25 | Actual served JS, not mock | Capture network, asset version, no old single-line loader |
| B26 | Permission/license/flag disabled | No forbidden UI action or API bypass |

## 6. Backend integration and regression

Execute W01–W10, M01–M14, C01–C18, S01–S15 from files 01/02/04/05. Map each scenario to real test functions and evidence. Add focused cases for `DependentMasterResolutionTest`, `WorkflowTaskCorrectionMismatchRegressionTest`, `SalesInvoiceMediaWorkflowTest`, `OpticalMediaPerceptionTest`, `MediaProcessingTaskStateTest`, `CopilotMediaProgressUiContractTest`, `MediaCreditReconciliationTest`, `MediaWorkerRecoveryMysqlTest` and existing approval/financial/concurrency suites. Test class names are verified from previous audit where listed; re-open current test source before edits. Suggested new classes: `CanonicalWorkflowReviewContractTest`, `OpticalDependentMasterContinuationTest`, `OpticalLinePatchIntegrityTest`, `MediaParentRevisionRestoreTest`, `CopilotSalesInvoiceBrowserTest`. Use existing naming/config conventions rather than invent parallel infrastructure.

For every tested mutation assert authorized scope and revision, exact action key, confirmed optical values, current proposal hash/version, receipt and ERP side effects. Finance checks debit=credit, tax, AP/AR, stock identity and quantity, and direct versus linked inventory effects. For denied/stale/prepare-only paths assert zero unauthorized writes. Credit assertions count actual provider attempts and meter records, not just UI balance. Cover cross-tenant access, nested authority injection, stale approval, prompt injection in source, and wrong source links.

## 7. Proof required in each PR and final R27

- Actual test command, current SHA, locked dependencies, MySQL version, effective flags, fixtures and data isolation, worker startup, results including skipped/failed. Test filters must execute actual intended cases.
- Browser trace, sanitized network response from child approval and parent reload, exact task/revision before/after, screenshots of all states and served asset hashes. Use before/after comparison of original failure; confirm old dead end absent.
- Full existing CI suites and migrations at final integrated SHA; fix or independently triage three reported design token failures. Do not weaken tests or mark pre-existing failure as pass. Mandatory browser job cannot be skipped.
- No merge/deploy automatically as part of this specification. R27 passes only when supported flag combinations, real browser journeys and domain reconciliation pass; R06/R10–R12/R18 release work remains separately required.
