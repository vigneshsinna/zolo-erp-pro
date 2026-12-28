# ZoloERP • Agent implementation and release plan

**Decision** — Keep Laravel, the existing AI SDK and one ERP authority for each operation. Fix the two P0 paths before changing routing. Ship a read-only planner first. Add draft preparation only after a separate approval gate passes. No autonomous financial posting.

**Baseline** — [GitHub main observed during review](https://github.com/vigneshsinna/zolo-erp-pro/tree/c02f908d3212a8f930e53c22672a03cd0577e714). The local checkout at V:\pers\Freelance\zolo-erp-pro may differ. This document specifies proposed work. No tests have been run against that checkout. P0 means release blocker for the affected path, P1 means required before expanding agent access, P2 means independently deployable improvement. Reproduce first. Record an already fixed finding with a regression test and omit redundant edits.

## How the system should behave

| User message | Owner | Result |
|---|---|---|
| Show low stock | PHP read router | Existing stock tool with below_reorder_only. No provider call. |
| Change the quantity to 10 | Workflow router | Resolve the active draft and line, verify revision, ask if ambiguous. |
| Why are sales down? | Bounded analytical agent | Fetch comparable periods, compute changes in ERP, distinguish evidence from hypotheses. |
| Compare prices and prepare a PO | Agent then workflow | Verify quantities, currency, units, availability and comparable terms. Hand a typed proposal to the existing workflow only if authorized. |
| Approve it | Existing approval UI/service | Open the correct review surface. Never interpret chat text as authority to post. |
| Product name alone during a draft | Context router | Use the existing slot/choice semantics. Ask when uncertain. Never silently change another draft. |

### Who owns each decision

1. HTTP controller validates the request, resolves server identity and scope, checks access, normalizes attachments and adapts REST/SSE. Keep the existing route names, response shapes and auth middleware.
2. ChatTurnOrchestrator coordinates one user turn. ChatIntentRouter returns a typed decision with a reason code. Its classification must be side-effect free. The first extraction must reproduce existing behavior.
3. DeterministicReadRouter handles answer, tool, clarify and null. A supported, standalone read may interrupt a workflow without altering it. Explicit choices, task corrections and voice-specific context retain priority. Clarify ambiguity before any mutation.
4. ConversationTurnRouter owns active tasks, slot updates, receipts and revisions. Model interpretation may return typed candidates only. Existing ERP services resolve IDs and compute authoritative values.
5. AiAgentOrchestrator owns the business goal, validated plan and progress. ErpCopilot and Laravel AI own the bounded model/tool cycle. Use one shared budget. Do not nest independent retry or model loops.
6. CapabilityExposurePolicy, CapabilityDispatcher, ErpToolExecutor and domain services control operations. Reauthorize each call, including legacy adapters. Every model-facing path excludes approve, execute, post, send and unrestricted database access.
7. Evidence verification and response rendering run before any financial output reaches a browser, history, export or follow-up prompt. Store the verified version. Recheck permissions on replay.

## Phase gates and dependencies

| Phase | Priority | Deliverable | Required evidence |
|---|---|---|---|
| 00 | Baseline | Source inventory and contract fixtures | Baseline tests, flags, route and schema map |
| 01 | P0 | Consistent read-only enforcement | Both catalogs and direct dispatch tested |
| 02 | P0 | Verified financial responses | REST, SSE and history agree |
| 03 | P1 | Correct workflow lifecycle and deterministic interruptions | Revision, scope, voice and choice tests |
| 04 | P1 | Atomic admission, replay and usage | Two-worker and outage tests |
| 05 | P1 | Extract turn coordination | Golden contract parity, no extra calls |
| 06 | P1 | Runtime skills and request selection | Routing matrix and scoped tool lists |
| 07 | P1 | Read-only agent loop | Invalid plans rejected and spending bounded |
| 08 | P1 | Controlled draft preparation | One proposal, human-controlled execution |
| 09 | P2 | Checkpoints and recovery | Restart, expiry and revocation tests |
| 10 | P2 | Specialist profiles, evaluation and monitoring | Quality, cost and latency comparison |
| 11 | P2 | Optional scheduled reads and staged rollout | Kill switch, downgrade and rollback rehearsal |

Run phases in order. Phases 01 and 02 can ship independently after 00. Never require completion of P2 to deploy a tested correction. Separate defect fixes from extraction and behavior changes. For each phase use a focused diff, red/green tests where feasible, and a report with actual commands, outcomes and rollback.

## 00 • Establish contracts before editing

**Codex skill** — zolo-baseline. **Cases** — B01–B03.

- Read root and nested AGENTS.md, current SESSION_MEMORY.md, dependency locks, routes, existing CI and relevant tests. Confirm local branch, SHA, dirty paths, PHP and database versions. Preserve local changes. Identify equivalent services before creating classes. Do not revive unrelated historical tasks.
- Trace REST, SSE, uploads, voice, choices, workflow actions, capability discovery and dispatch through legacy and shared paths. Map proposal, approval and posting boundaries. Record existing feature defaults and effective test settings separately. Never export credentials.
- Use isolated synthetic companies A and B, two branches, two fiscal years, two actors, a revoked role, and optical and ordinary profiles. Freeze dates and fake providers. Snapshot stable JSON keys, errors, HTTP codes, SSE order and terminal events. Normalize only volatile IDs and timestamps. Capture counts for model calls, charges, tasks, proposals, ledger and stock changes.
- Include tests/Feature/Ai/AiChatApiAndWorkspaceTest.php, tests/Feature/Ai/Conversation/ActiveTaskRoutingTest.php and tests/Feature/Ai/Capabilities/SharedCapabilityDiscoveryTest.php. Locate and include all existing core ERP suites. Build an isolated SQL integration harness for concurrency. Never run destructive migrations on a real ERP database.

**Exit** — Reproducible baseline with failures classified. Missing integration infrastructure is a blocked gate, never a pass. **Rollback** — Discard only generated fixtures in the isolated environment.

## 01 • Enforce read-only at discovery and invocation

**Skills** — zolo-capabilities, zolo-regression. **Cases** — C01–C05.

**Evidence** — app/Ai/Agents/ErpCopilot.php around 209–226 and 295–325. The shared path can add prepare descriptors when readToolsOnly is true. Exposure depends on settings and eligibility. This does not prove an unauthorized financial posting.

1. Write failing tests with a principal permitted to prepare a PO and a real eligible prepare descriptor. Exercise shared discovery both on and off. Test the existing read-only constructor with no workflow as well as the HTTP active-draft path.
2. In toolsFromSharedCatalog pass operation: $this->readToolsOnly ? 'read' : null to discover before the tool count limit. Retain an explicit check when building tools. Test legacy classes, generic prepare wrappers, aliases and imports.
3. Propagate a trusted, immutable turn operation scope through SDK tools to dispatch and preparation entry points. Intersect principal grant, channel, operation, task state and current skill. A model cannot request wider access. Refuse a missing scope where a restricted agent context is required. Preserve independent REST, MCP and automation policies.
4. Test that a direct call to a restricted adapter is denied even with cached discovery. Recheck revocation. Log a redacted reason code. Confirm allowed preparation still works outside restricted turns.

**Exit** — Zero prepare tools and zero proposals in restricted contexts. **Rollback** — Disable affected agent preparation or shared discovery after verifying the legacy restriction. Keep the enforcement fix.

## 02 • Verify answers before REST, streaming and persistence

**Skills** — zolo-evidence, zolo-regression. **Cases** — E01–E06.

**Evidence** — AiChatController.php around 1127–1165 forwards model deltas before evidence processing and prefers nonempty text. evidence() around 1579 describes tool results, not the accuracy of every generated claim.

1. Add synthetic ERP fixtures for INR, negative amounts, dates, rounding, percentages and missing periods. Inject inconsistent provider prose including wrong values in words and valid numbers assigned to the wrong customer.
2. Build typed facts containing metric, entity, currency/unit, period, source tool, scope, reconciliation state and exact decimal value. Reuse VerifiedSummaryBuilder and authoritative financial services. Derive comparisons server-side. Never infer missing data as zero.
3. For financial answers render values and factual assertions from validated templates referencing fact IDs. Permit only approved operations and supported claims. An unrestricted narrative or a second model cannot certify a financial claim. Fall back to the verified summary or an explicit incomplete answer when validation fails.
4. Withhold raw sensitive deltas. Preserve existing SSE event names, framing, error semantics and completion payload. Emit safe progress only when supported by the client, then verified text chunks and one terminal event. Keep normal streaming for demonstrably non-sensitive responses. Unknown risk uses buffered rendering.
5. Verify partial, unreconciled, tool_error, no_data and unsupported cases. Prevent unsupported conclusions, false totals and false completion. Persist canonical content for history and replay. Revalidate access before restoring prior facts.

**Exit** — Wrong amounts never appear in any emitted byte, stored answer or replay. Match FinancialReportService::ageing() exactly for authorized fixtures. **Rollback** — Force deterministic templates for affected answers and keep sensitive streams buffered.

## 03 • Repair workflow state and routing precedence

**Skills** — zolo-routing, zolo-regression. **Cases** — W01–W07.

- AiChatController currently uses tasks(...)->exists() for readToolsOnly. ActiveWorkflowTaskResolver::tasks scopes ownership but resolve also filters status, expiry and linked proposals. Extract a shared active predicate and hasActiveTask. Preserve tasks() for history and receipts. Use the same clock and proposal rules. Do not add row locks to general read checks.
- Revalidate ownership, expected revision and task status under a short lock before committing a patch. Keep semantic interpretation outside that lock. Reject stale interpretation, never silently apply it to a newer task.
- Characterize the product_lookup exception, existing-thread requirement, voice_source, supplier_photo, image/media and choice IDs. Explicit choices and corrections stay with the task. Route standalone exact reads without semantic parsing when unambiguous. Multiple draft matches require selection only when a draft is actually needed.
- Preserve no-workflow behavior and existing first-turn creation semantics. Never silently convert an unsupported read or ambiguous instruction into a write.

**Exit** — Completed, cancelled, expired or invalidly linked tasks cannot restrict a fresh request. An active eligible task still does. **Rollback** — Revert new routing precedence independently and retain lifecycle correction.

## 04 • Atomic admission, replay and accurate cost

**Skills** — zolo-metering, zolo-routing. **Cases** — M01–M06.

- Compare ApprovedModelGateway::admitRequest and budgetStep with ConversationTurnRouter::interpretTurn, BusinessIntentInterpreter and both parser middlewares. Semantic parsing is already metered. Measure the complete turn before changing charge semantics. Distinguish user admission, model invocation, provider retry and credit debit.
- Reuse current receipt and run tables when compatible. If needed add an additive unique turn receipt scoped to actor, tenant, branch, fiscal year, thread or initial-thread namespace and client_turn_id. Include a canonical payload digest. Reject key reuse with changed payload. Preserve clients omitting the optional ID, document their weaker retry guarantee and add stable IDs to supported clients.
- Claim the turn atomically before a billable interpretation. Check scope and counters in a short transaction with consistent lock order. Commit before external calls. Recheck revision and ownership before finalizing. A concurrent duplicate returns existing state or the established conflict response. Never replay another user's data.
- Use one logical user admission for a turn where consistent with current quota contracts. Meter every actual model step and provider attempt separately. Distinguish parser costs from deterministic execution. Reconcile uncertain usage, reconnects and timeouts without automatic debit reversal or duplicate billing. Respect existing reservation and provider limits.
- Use two real SQL connections and a synchronization barrier. Verify one successful claim, no duplicate drafts or charges and correct usage after failures. Avoid external requests inside a retryable transaction.

**Exit** — Ledger of invocations reconciles with counters and receipts. **Rollback** — Disable the new admission path only after draining claims and reconciling outstanding reservations. Preserve receipts and schema.

## 05 • Extract orchestration without changing behavior

**Skills** — zolo-routing, zolo-regression. **Cases** — O01–O03.

1. Extract a typed turn context from validated input and server principal. Preserve every existing request field and transport difference. Move response formatting behind a shared builder. Keep HTTP and SSE concerns in the controller.
2. Extract the deterministic executor, workflow adapter and Copilot adapter one at a time. Delegate from runChat at each step. Keep transaction boundaries, exception mapping, feature checks, history filtering, entity scoping and audit IDs intact.
3. Introduce a pure ChatIntentRouter returning route, reason, risk, allowed operations and context requirements. Let ChatTurnOrchestrator call exactly one terminal handler. Explicitly record intermediate parser usage. The workflow may return an unhandled decision. Do not silently retry denied or invalid requests through another lane.
4. Compare old and new pure decisions against fixtures. Never shadow live provider calls, ERP effects or charges. Use an off-by-default switch for the coordination change. Both paths retain P0 protections.

**Exit** — Contract snapshots match except explicitly approved corrections. No additional provider calls or duplicate writes. **Rollback** — Select the corrected original coordinator.

## 06 • Implement runtime skill selection

**Skills** — zolo-skills, zolo-capabilities. **Cases** — S01–S06.

The archive contains runtime-skills.json, a design specification. Validate and translate into existing PHP configuration or a typed registry. Never load arbitrary user Markdown into the model. Codex SKILL.md files are developer guidance only.

- Inventory catalog keys, aliases, enabled channels, tool schemas, profile requirements and limits. Bind only implemented capabilities. Resolve required permissions through existing policy. Reject invalid versions, unknown mandatory tools, forbidden operations or duplicate IDs at build or activation time. Optional capabilities may degrade to an explicit unavailable result.
- Use deterministic routing for clear reads, task continuations and evidence checks. For ambiguous analytical requests allow one schema-constrained classification among eligible skills only, charged to the same budget. No model classification for exact reads. Never let a model select a principal, skill file path or privileges.
- Select one primary skill per step. For compound requests compose a validated sequence with explicit evidence dependencies. Do not union all tool sets across steps. A read skill cannot prepare. A preparation request re-enters the workflow gate with fresh authorization.
- Supply only relevant server-owned instructions and authorized tool schemas. Treat messages, OCR, attachments and tool outputs as untrusted data. Record skill ID, version, selection reason and capability keys. Do not log raw prompts or private reasoning.
- Test English, Tamil and Tanglish variants supported by the product, ambiguous names, disabled profiles and unknown requests. Prefer clarification over an unsafe guess. A skill does not establish intent by itself.

**Exit** — Every test request has an expected route or explicit clarification and a bounded capability set. **Rollback** — Disable runtime selection, retain existing policy-filtered routes.

## 07 • Introduce a bounded read-only agent

**Skills** — zolo-planning, zolo-evidence, zolo-metering. **Cases** — A01–A06.

- Keep ErpCopilot and inspect the installed laravel/ai SDK for actual maxSteps and streaming behavior. The reviewed method clamps config to 2–5. Prove effective runtime limits with fake providers. Never multiply a five-step SDK loop by a second five-step outer loop.
- Represent a business plan as goal, version, skill, steps, dependencies, allowed operation, typed input references, expected evidence and stop condition. Validate maximum sizes, acyclic dependencies, schemas, required capabilities and scope before dispatch. Resolve references only against current authorized facts. No generated PHP or SQL.
- Use the existing SDK tool cycle for simple reasoning. For an explicit business sequence use deterministic orchestration of validated steps, accounting for all internal SDK calls under one shared budget. Start with one approved use case such as low stock plus open purchase orders. Verify the available order tool exposes compatible item IDs and remaining quantities before joining. Otherwise return two independent summaries with limitations.
- Goal → plan → act → observe → decide. After each step evaluate evidence sufficiency, duplicated calls with unchanged inputs, deadlines, cancellation, remaining budgets and revocation. Return complete, partial, needs_input, denied or failed internally and map to current external contracts. Retry only transient idempotent reads within remaining limits. Cap total wall time, tool calls, provider attempts, tokens and credits using existing settings where possible.
- Do not expose private reasoning. UI progress may say “Checking open purchase orders” once that operation starts. Never claim success before evidence exists.

**Exit** — Fake loops stop predictably, unavailable inputs are identified and no proposal or posting can occur. **Rollback** — Disable agent planning, retaining corrected one-turn Copilot.

## 08 • Hand off preparation to existing workflows

**Skills** — zolo-capabilities, zolo-routing, zolo-evidence. **Cases** — P01–P05.

- Enable preparation independently after read-only pilot evidence. Require an explicit request to prepare. A recommendation alone creates nothing. If another workflow owns the thread, resolve or ask before switching.
- For replenishment, separate reorder threshold, target stock, available stock, pending receipts, minimum order quantity, pack multiples and lead time. Use authoritative ERP calculations. Compare suppliers only on comparable currencies, tax basis, freight, expiry, availability and eligibility. Label historical prices as historical. No guessed current quote or default supplier.
- Re-resolve all entities within server scope. Validate typed fields, source revisions and uniqueness. Reuse existing action definitions, preparation services and approval UI. One durable preparation key per authorized business effect. An uncertain outcome requires lookup before retry.
- Show exact proposed lines, totals and supporting evidence. At confirmation recheck permissions, proposal state and changed prices. Use current human approval and domain execution services. No agent tool for approval, posting, payment or sending.

**Exit** — One proposal on replay, no posting before authorized approval, normal manual flows still work. **Rollback** — Disable new handoff. Keep pending drafts reviewable through existing screens.

## 09 • Add durable recovery only where needed

**Skills** — zolo-metering, zolo-planning. **Cases** — R01–R04.

- Persist minimal checkpoints for long-running or paused plans only. Reuse existing runs, workflow tasks and receipts. If gaps remain, add nullable versioned records with scoped IDs, plan version, status, completed step keys, evidence references, lease expiry, attempt count and resume cursor. Never store private reasoning or secrets.
- Use compare-and-set transitions. A worker claims a lease, commits, performs a bounded call and finalizes against the same revision. Prevent an expired worker from overwriting a successor. On restart recheck tenant, permission, flags, skill version, source freshness and budgets. Resolve previous effects before retry.
- Handle cancellation, expiry and disconnected streams separately. Periodically reconcile stale leases and unknown charges. Use existing retention rules. Incompatible plan versions pause for review.

**Exit** — Crash before/after dispatch, revocation and double resume cannot duplicate business effects. **Rollback** — Stop new leases, drain or pause work and preserve outstanding receipts.

## 10 • Specialist profiles, evaluation and monitoring

**Skills** — zolo-skills, zolo-regression. **Cases** — Q01–Q04.

- Add sales, inventory, purchase, finance and document profiles incrementally using scoped instructions and approved tools. Share the same gateways. Separate agents require measured benefit. Optical capabilities require the correct business profile.
- Build a versioned evaluation set from the supplied acceptance cases and anonymized synthetic examples. Record correct route, tool selection, argument validity, evidence accuracy, clarification quality, repeat count, latency and cost. Run deterministic fakes in CI and separately label approved staging provider evaluations.
- Dashboard by release, channel and skill version. Include request count, deterministic share, zero-call violations, model calls/turn, retries, p50/p95 latency, verified-fact mismatch, duplicate proposals, stale runs and unreconciled credits. Use redacted correlation IDs. Limit metric cardinality.
- Block release on any observed unauthorized access, unsupported financial claim, duplicate effect or paid exact read. Compare latency and cost against phase 00 on the same fixtures. Set numeric pilot limits from the measured baseline before enabling the pilot.

**Exit** — Publish reproducible comparison and rollback thresholds. **Rollback** — Pin prior skill versions and disable affected profiles.

## 11 • Optional scheduled reads and staged release

**Skills** — zolo-planning, zolo-regression. **Cases** — L01–L05.

- Add scheduled read-only summaries only behind an independent disabled flag. Reuse existing automation channels and grants. Validate owner, tenant, branch, period, schedule timezone, capability and notification policy on every run. Deduplicate each schedule window. No silent user impersonation, external sends or autonomous approvals.
- Deploy additive schema first, compatible workers next and dark code last. Test cached config and long-lived workers. Enable only for isolated test tenants, then designated pilot tenants. Roll out read-only before preparation. Keep automation off unless separately selected.
- Rehearse global AI disable and per-feature fallback. Verify disabled endpoints respect current behavior and standard ERP screens remain operational. Pause jobs, drain in-flight calls, reconcile receipts, revert flags in reverse order and verify data. Do not drop audit or receipt data during rollback.

**Exit** — All release gates pass in the target environment. A staging pass alone does not authorize production deployment.

## Release checklist

| Gate | Required evidence |
|---|---|
| F • framework | composer validate --strict, composer audit --locked, dependency lock review, isolated forward/reverse migrations, full ERP suites. Document baseline findings separately. |
| S • isolation | Actor, company, branch, year, profile and channel tests. No expansion through aliases, model instructions or attachments. |
| A • accuracy | Exact ERP agreement, reconciliation states, no unsupported values in SSE, history or exports. |
| O • operations | Rate limit, duplicate turn, outage, interrupted stream, worker restart and global disable tests. |
| P • pilot | Synthetic staged conversation walkthrough, sanitized screenshots, audit correlation and rollback rehearsal. |

### Suggested commands to adapt to the checkout

Run only after verifying an isolated testing database, test queues and fake provider configuration. Use the repo's configured runner when commands differ.

```sh
git status --short --branch
git rev-parse HEAD
composer validate --strict
composer audit --locked
php artisan test --filter=AiChatApiAndWorkspaceTest
php artisan test --filter=ActiveTaskRoutingTest
php artisan test --filter=SharedCapabilityDiscoveryTest
php artisan test tests/Feature/Ai
php artisan test
```

For browser checks inspect existing Playwright config, base URL and scripts before running the local binary. Use synthetic data, cover REST and SSE, snapshot each meaningful step and redact session information. Verify manual customer, supplier, PO, invoice, stock, tax, ageing, approval and accounting flows with AI both off and on.

### Phase report contract

Record phase, base SHA, resulting diff, skills applied, flags, cases, test commands, expected versus observed, model/tool counts, proposal and ledger effects, screenshot paths, unresolved risks and exact rollback. Use PASS, FAIL, BLOCKED or NOT RUN per case. Include the next safe phase and any real dependency. Never hide baseline failures or treat a fake-provider run as live validation.
