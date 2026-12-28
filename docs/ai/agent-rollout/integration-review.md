# ZoloERP AI integration review

Reviewed local main working tree on 2026-12-27 against docs/ZoloERP-AI/ZoloERP_AI_Implementation_Plan.md. The original 60-case ledger records fixture results. It does not establish production readiness.

## Verified paths and fixes

- REST and SSE share chat admission. Receipt replay now checks active thread ownership and current evidence access before returning any bytes. Superseded workers cannot overwrite newer claims. An incomplete receipt with a recorded run or model invocation returns HTTP 409 AI_TURN_RECONCILIATION_REQUIRED. Reconcile the original run and provider usage before retrying.
- Chat buffers all model text through verification, including greetings. First text can arrive later. Financial claim detection still uses patterns and templates. This review does not establish multilingual claim coverage.
- Skill clarification now persists the thread, run and messages. Optical detection uses IndustryContextResolver.
- With AI_RUNTIME_SKILLS_ENABLED and AI_AGENT_PLANNER_ENABLED, “Show low stock and open purchase orders” uses two authorized ERP reads without a provider call. This narrow English pilot excludes active workflows. It reports stock and purchase orders separately because order headers lack remaining quantities by product. The planner preserves unreconciled status.
- Purchase handoff checks preparation rights before reuse, serializes retries by actor, and limits reuse to matching handoff proposals in the same thread. Standard approval rechecks source freshness for handoff proposals. Concurrent handoff creation was not load-tested.
- Checkpoint rollback prevents creation and leasing. Completed checkpoints remain terminal. Expired plans cannot finalize. Scheduled summaries reject unknown and preparation rules.
- Evaluation blocks empty and failed routing suites. Simulated calls are independent of the expected budget. Duplicate effects remain unmeasured by selector tests. Dashboard counts duplicate groups within actor, branch, period, thread and action.

## Connected entry points and rollout

All new production switches remain opt-in. Configure a release tag and enable one pilot at a time. Use an isolated test company and verify a normal manual ERP transaction before extending access.

1. With AI_RUNTIME_SKILLS_ENABLED, report questions are restricted to the selected capability. An owned thread may continue sales, finance or GST analysis with a period reply. Optical review requires both the optical company profile and the optical switch. Unsupported requests still ask for clarification. Maintain language-specific acceptance samples for each rollout.
2. With AI_CONVERSATION_ENABLED, runtime skills and AI_PREPARATION_HANDOFF_ENABLED, explicit PO preparation enters the existing guided workflow. The company must permit preparation and action proposals must be enabled. Apply confirmed corrections through the workflow inputs endpoint. Prepare from the locked, owned task. The server validates the current revision and action before creating a pending proposal. Human approval remains separate. Cancelling the task also revokes its linked pending or approved proposal. Stop new handoffs by switching off AI_PREPARATION_HANDOFF_ENABLED. Review existing proposals separately.
3. With the inventory planner and AI_PLAN_CHECKPOINTS_ENABLED, a deadline after the first successful read can queue the remaining open-PO read. The Laravel scheduler calls `php artisan ai:resume-plans` each minute. `--company=ID` restricts a manual run. The worker checks the original run, live access, scope, thread, version, lease and remaining work before appending an answer. Hard budget exhaustion does not resume automatically. Turning off checkpoints stops new work and preserves existing rows.
4. Enable AI_SCHEDULING_ENABLED and AI_SCHEDULED_READ_SUMMARIES_ENABLED for scheduled `inventory_summary` or `receivables_summary` rules through the existing schedules API. Receivables additionally requires AI_RECEIVABLES_AUTOMATION_ENABLED, a channel-level grant. Leave it off unless authorized. Existing item-specific low_stock rules retain their behavior. The existing ai:run-schedules command and queue share window claims, revisions, timezone and daily limits. New summaries store aggregates without external delivery or proposal creation. Disabling summaries prevents queued summary execution.
5. Set AI_RELEASE_TAG before deployment. Run `php artisan ai:review-turns ID --release=TAG --channel=rest` and repeat for sse. Only observed_turns is filtered. It samples the latest 500 completed instrumented turns, grouped by skill version, with call attempts, billed amounts, unpriced usage, denials, errors and latency. The remaining totals including duplicate proposal groups are company-wide. A duplicate group requires investigation and does not by itself prove duplicate posting.

## Validation

The final uninterrupted phpunit.ai.xml run passed 753 tests and 7,324 assertions on disposable MySQL zolo_test_ai_release. JUnit recorded zero errors, failures or skips. It covers guided PO creation, replay, cancellation, approval, read-only enforcement, corrections, media, recovery, metering, skill selection, scheduled summaries and existing AI paths. PHP lint passed on 85 changed or new files.

Separately, 72 company context, industry flow and design token tests passed with 368 assertions. The opt-in synthetic NVIDIA smoke test also passed, including provider usage and replay without repeat dispatch. Routine tests use simulated providers. This is not a full manual ERP regression, production load test, live queue daemon rehearsal or deployment. No production switches were changed.
