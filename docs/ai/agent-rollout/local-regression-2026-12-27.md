# ERP regression and release checks, 27 December 2026

**Local verification only. Production sign-off remains open.** Used disposable MySQL schemas on loopback port 3307 and isolated SQLite fixtures. No deployment or changes to production flags.

## What changed

- Document View and Copy now preserve their requested modes. View suppresses submission, Copy avoids duplicate handlers, and failed or superseded product searches avoid accidental item creation. Missing purchase edit targets return 404 after access checks.
- Compact document headers and voucher grids keep actions accessible on short desktop screens.
- Concurrent Windows Blade compilation now serializes writes per compiled file and rechecks freshness inside the lock. Earlier requests failed with a rename error.
- Product lookup separates code, name and alias candidates and retains the outer eligibility filters. Posting batches opening ledger balances after product locks, uses one valuation policy per movement and eager-loads journal product names.

## Regression evidence

The suites overlap. Counts below describe separate runs, including focused reruns after fixes.

- Chrome exercised sales, purchases, challans, goods receipts, quotations, transfers, adjustments, vouchers, drafts, party details, shortcuts, stock/payment views, inventory, accounting and chat. The layout run passed 21 checks across 1366×768 and 1280×720. The document entry run passed 59 checks before the posting assertion was strengthened. The revised purchase section separately verified refusal, retained draft, correction, HTTP 201 and draft removal. MySQL confirmed the posted quantity of two. Some browser cases use fixtures or intercepted responses.
- JavaScript passed 27 tests. Commercial passed 161 regular checks with the opt-in benchmark run separately. After optimization, 51 targeted tests passed with 321 assertions, including interleaved products with distinct weighted costs.
- Company, compliance, operations, textile, legacy MySQL and document web cases ran with targeted reruns for fixture and driver differences. The 30 company and three operations cases requiring MySQL passed there. Delivery passed 76 of 78 with the two environment gaps below. The earlier AI suite result is recorded in [integration review](integration-review.md).
- All six multi-process MySQL races passed after optimization (138 assertions), including contention for the last available quantity and duplicate settlement prevention.
- The database queue worker processed four inventory summaries. A second dispatch scan scheduled zero additional jobs. Replaying the four job IDs left four completed runs, four scheduled tool invocations and zero pending or failed jobs. No external delivery was exercised. Test rules were disabled, the temporary login rotated and local HTTP listeners stopped.

## Performance

Thirty samples with 50,000 products and 50,000 parties in CommercialPerformanceTest on MySQL. Seeding was excluded. All original budgets passed in the final run.

| Operation | p95 ms | Limit ms |
|---|---:|---:|
| Product search | 28.09 | 300 |
| Party search | 9.34 | 300 |
| Post 20 sale lines | 884.07 | 1,000 |
| Warm draft list | 56.59 | 1,500 |

Four local PHP listeners served authenticated mixed traffic. Each run produced 70 HTTP 200 responses, two expected duplicate-turn HTTP 409 responses, 29 distinct chat runs and no 5xx. Times below are successful-request p95 in milliseconds. The cold run also had competing activity.

| Run | Requests | Elapsed s | Sales | Purchases | Dashboard | Chat |
|---|---:|---:|---:|---:|---:|---:|
| Cold | 72 | 33.52 | 5,579 | 3,322 | 1,140 | 4,469 |
| Warm, other suites idle | 72 | 21.84 | 870 | 801 | 884 | 4,100 |

## Open release checks

1. Repeat the symlink test on a supporting host and restore a disposable backup with the restricted MySQL restore account. Windows privileges and the missing restricted account prevented these two checks.
2. Run sustained traffic at expected peak volume on the target stack. Include model latency, cold starts and worker backlog. Local PHP timings cannot predict capacity. Review the 4.1 s warm chat p95 and the margin on posting.
3. Verify scheduler cadence, worker restart and retry behavior, alert delivery and rollback on staging. Complete manual user acceptance across configured roles, companies and external integrations. Automated browser coverage is partial.
