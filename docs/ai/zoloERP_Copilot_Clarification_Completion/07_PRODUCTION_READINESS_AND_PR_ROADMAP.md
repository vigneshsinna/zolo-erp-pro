# Remaining PRs, production acceptance and rollout

**Baseline:** `feat/developer-licensing` at `6525b2b9743ae2b325f887eca3b38c3651684df0`. No new tests executed for this specification. R13–R16 and initial R17 progress UI source present; screenshot proves progress card visible for one document. R17 end-to-end continuation remains incomplete. Do not rebuild existing async/credit/governance systems. Proposed PR IDs are planning labels, not actual PR numbers.

## 1. Dependency order

| Order | PR | Work | Gate |
|---:|---|---|---|
| 1 | R19 | Shared canonical workflow response and presenter | W01–W10; all endpoints consistent |
| 2 | R20 | Dependent master continuation, single prepare owner | M01–M14; actual customer-create journey no dead end |
| 3 | R23 | Stable line-level corrections and payload preservation | C01–C08/C15/C17; sealed payload integrity |
| 4 | R25 | Action-aware requirements, defaults, UOM/rate/tax validation | Remaining C cases; no invented values |
| 5 | R21 | Optical grid, full draft projection and source viewer | Exact row/field preservation and actual browser UI |
| 6 | R22 | Direction-specific review/preview/receipt and responsive UI | Sales/purchase titles, party, rates and source correct |
| 7 | R24 | Parent/progress/restore synchronization | S01–S15; stale results cannot overwrite |
| 8 | R26 | Executable Playwright tests, actual served workspace | B01–B26, trace/screenshots; start with R20 vertical slice |
| 9 | R27 | Full integrated enabled-feature regression | All W/M/C/S/B, previous acceptance suites, MySQL, CI |
| 10 | R06 | Actual knowledge review and approved profile activation | Signed review, supported paths only |
| 11 | R10/R18 | Live model extraction, latency, retry and credit evaluation | Measured held-out corpus, no unsafe outcomes |
| 12 | R11/R18 | Staging concurrency, security, finance, failure recovery | Real 5/10/20-user tests, no duplicate/unauthorized writes |
| 13 | R12 | Pilot UAT, deployment/configuration and rollback | Named signoffs, exact integrated SHA, go/no-go |

R21/R22 can begin with canonical contracts and R24 can run in parallel, but merge only after dependencies. R26 is a continuous workstream; run a real browser reproduction in first vertical slice. Carry forward earlier R01–R09, R13–R17 regression coverage, including intent routing, optical extraction, Rx evidence, MCP restrictions, queue validation, preprocessing, leases, provider deadline, retry and credit reconciliation. If prior feature already implemented, verify rather than repeat. R08 unsupported accounting routes and R09 additional MCP exposure remain disabled unless separately reviewed/tested. No requirement to enable unneeded lab/clinic or extra industry features for wholesale-only pilot.

## 2. Business Knowledge review (R06)

The latest audit confirmed 43 original definitions and 4 core + 4 optical process definitions remain draft. Prior main review counted 95 total definitions; re-inventory at final SHA. Do not promote all definitions automatically. For each supported process/action, validate schema, effective profile, action capability and permissions, source references and version/hash, evidence adapters, actual business policy, tested direct and linked paths. Have named optical operations, Finance/GST and security/product owners sign applicable definitions. Reviewed knowledge cannot grant authorization or create domain capabilities. Test direct purchase, direct sale, PO/GRN and SO/DC, returns, multi-store and optional Rx workflows. Expense-only AP, invoice-before-receipt, cross-GST registration transfers and other routes require authoritative reviewed support or explicit unavailable status. No dummy documents, product or fabricated physical event. Preserve versioned historical knowledge and pause stale plans for review.

## 3. Live NVIDIA evaluation and performance (R10/R18)

Use approved provider gateway and model, representative de-identified or synthetic test sources, authorized evaluation environment, held-out ground truth. Do not send actual prescription/end-user data without appropriate approvals. Previous reported synthetic/CI tests and single screenshot are not a live benchmark.

| Corpus | Minimum | Scope |
|---|---:|---|
| Optical purchase/sales source images and PDFs | 100 | Signed power/eye, same-code different rows, HSN/GST, handwriting, multipage, large PNG (5.6 MB reproduction), low quality, resale references |
| Copilot requests | 100 | Text/voice/media, direct/linked purchase/sale, missing master, corrections, stock transfer, optional lab, Tamil/English representative inputs |
| Difficult/negative | 50 | Ambiguous intent, invalid optical values, missing UOM/rate, conflicting source, unauthorized requests, injection, retry/429/timeouts |

Record exact model ID/config, catalog/prompt version, actual provider request IDs and attempts, latency by stage, source image sizes/readability, normalized fields, clarification/abstention, final ERP preview and expected/actual outcome. Proposed targets to ratify before run: >=95% intent accuracy, >=98% exact key-field extraction for labeled readable fields (report precision, recall and coverage separately), zero wrong-power substitution, zero unsafe final posting/financial errors, 100% deterministic corrections no model dispatch/credit. Measure sign/eye independently; do not average away failures. A safe clarification is not exact extraction success. User approval does not compensate for a flawed tax/stock engine.

Keep existing async queue, provider attempt/lease/checkpoint and credit recovery design. Verify bounded cumulative deadline, provider retry-after and backoff, per-job timeout below queue retry-after, queue connection not sync, worker heartbeat, lease recovery, failed/uncertain provider settlement and actual model credit reconciliation. Avoid nested unbounded retries. Verify no new extraction on master/field edit or restore. Actual configured provider RPM/limits verified from environment/approved contract; prior 35 RPM planning is not guaranteed. Do not raise PHP max_execution_time as primary fix. Test local Windows and staging separately: process timeout support differs; verify worker supervision and recovery in production OS. Compare time-to-admission, extraction, clarification, preview and execution, not just provider latency. Set SLOs from measured staging hardware and accepted workload; proposed small deterministic draft p95 <=2s and status p95 <=500ms, ratify with engineering. Do not promise exact times from a single 19-second screenshot.

## 4. Security, concurrency and financial validation (R11/R18)

Run 5, 10 and 20 independent staged sessions, plus targeted contention with same last stock, same supplier invoice, same child master, same parent revision, duplicate approve and worker crash. Use production-like isolated MySQL, actual queues, test tenants and controlled provider quota. Measure read/write throughput, HTTP/server failures, p50/p95/p99, lock waits/deadlocks, worker queue, provider retries, attempts and credits. Verify exact final state with independent DB sessions. No test against real customer balances or live payment execution. Distinguish expected authorization/validation denials from errors.

| Gate | Required result |
|---|---|
| Isolation | Zero cross-company/branch/FY/actor disclosure or mutation, including stale status and media previews |
| Approval | Exact current proposal version; edits invalidate old approval; no direct tool/model/MCP posting |
| Master linking | One child receipt, correct parent field and revision, no duplicate after retry |
| Optical inventory | Exact signed identity and unit, no substituted lens; authorized warehouses and source links |
| Finance | Manual/AI parity for direct and linked bills, returns, tax/charge/rounding, AP/AR, stock and balanced journals |
| Replay | At most one valid invoice, inventory and ledger effect, no duplicate master or extraction |
| Recovery | Provider timeout, lost response, worker restart and uncertain commit safely reconciled; no blind replay |
| Privacy | No source patient/contact data or credentials in logs, telemetry, unauthorized external output |
| Credits | Actual invocation attempts/retries reconciled, uncertain billability handled per approved policy; deterministic tasks zero |

Recheck previous Rx lab line allocation/reversal evidence hardening if lab profile enabled. Test unrelated document, wrong customer/power/quantity, double allocated dispatch, invalid reversal and partial delivery. Verify actual receipts; no completion on user assertion alone. Finance independently approves fixture expected amounts; no invented GST rates or dummy stock. Cross-registration stock transfer requires approved route; otherwise block.

## 5. Local and deployment verification (R12)

Use actual branch SHA and served assets, verify local and production environment separately. From project root (example PowerShell, adapt queue/worker names to actual configuration):

```powershell
git rev-parse HEAD
php artisan config:clear
php artisan view:clear
php artisan route:list --path=workflow-tasks
php artisan route:list --path=processing-tasks
# Inspect effective config using tinker, not secret values
php artisan tinker
# Restart supervised queue workers using repository runbook
php artisan queue:restart
Get-Content .\storage\logs\laravel.log -Tail 150
```

Verify actual async flag, conversation flag, model gateway/credit, direct sales media, action foundation/execution, queue connection/name/timeout/retry_after/lease, knowledge flags and company/license permissions. Do not publish environment secrets. Verify migrations of processing/tasks/attempts and optical schema on safe test DB first; no destructive `migrate:fresh` on live DB. Confirm workers use same deployed SHA/config and private storage access. Verify browser Network served JS/CSS hash and HTML script URLs, hard refresh only as diagnostic; use proper asset versioning. Check old source spinner and old clarification handler removed from actual route. Record actual logs and browser traces on error. No unverified fallback environment overrides.

### Pilot sequence

1. Final integrated CI green, required browser tests executed, safe migration and rollback rehearsed. Fix or independently triage design-token failures; record actual evidence. Review existing earlier release docs and latest code, not old branch assumptions.
2. Keep flags scoped to test company/approved branch and roles; run UAT on direct supplier bill from image, direct dealer sale from image, text PO/SO, master continuation, multi-store exact stock/transfer, returns and optional Rx lab. Operators use actual system, confirm source fields, no repeated AI extraction for corrections. Finance and operations reconcile actual record IDs and effects.
3. Internal pilot with restricted role and reviewed capabilities; extra MCP proposals remain off unless separately signed off. Monitor exceptions, wrong lens identity, stock/financial reconciliation, latency, credits, queue, stale state and UI errors. Agree observation period with owners; no claim broad rollout based on one screenshot.
4. Wider rollout only after actual named signoffs and gates. If any unauthorized access, wrong lens/financial result, repeated posting, lost edits or uncontrolled credit usage: disable affected flags/grants and revoke tokens where needed, stop new work, reconcile in-flight tasks/receipts, preserve history. Re-enable after fix and evidence. Do not delete posted documents or destructive DB rollback; use existing authorized reversal procedures.

## 6. Required evidence after every PR

```markdown
# Rxx — Implementation and verification report
- Repository, base/head SHA, PR URL:
- Source files reused and changed, migrations:
- Contract/UI changes and supported feature flag matrix:
- Reproduced failure before fix (sanitized evidence):
- Actual test commands, environment, passed/failed/skipped/assertions:
- Browser run, screenshots/traces and actual served asset hashes:
- Parent/child revisions, proposal/receipt and domain effect evidence:
- Provider invocation/credit delta for deterministic corrections:
- Known blockers, decisions, unsupported scope:
- Rollback procedure and audit preservation:
- Reviewer / merge readiness / release readiness (separate):
```

## 7. Final release signoff

| Gate | Initial status | Owner / required evidence |
|---|---|---|
| Current customer continuation | Defect identified | Engineering/QA; actual browser B02 pass |
| Canonical review / optical editing | Incomplete | Engineering/Optical ops; W/M/C and browser suite |
| Async restore / revision | Incomplete | Engineering/Security; S matrix |
| Full CI / migrations / browser | Not independently verified | QA; exact integrated SHA and runs |
| Reviewed knowledge | Draft processes | Business owners; reviewed manifest/version |
| Live model and credit | Pending | AI QA/Product; 250 labeled cases and reconciliation |
| Concurrent writes/security/finance | Pending | SRE/Security/Finance; actual 5/10/20 load and ledgers |
| Deployment and pilot UAT | Pending | Release/Product/Operations; signed scoped go/no-go |

Final decision `GO`, `LIMITED PILOT` (exact scope and expiry) or `NO-GO`; no mandatory safety gate waived. No unrestricted production release until confirmed UI defect and all applicable gates pass. Existing screenshot indicates async extraction improvement but not invoice completion. This document does not assert any of the proposed work was performed.
