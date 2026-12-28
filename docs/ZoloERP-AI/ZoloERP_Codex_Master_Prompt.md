# ZoloERP • Codex master prompt

Extract ZoloERP-AI.zip outside the project, for example into V:\pers\Freelance\ZoloERP-AI. Open the ERP repository in Codex. Paste the block below. Adjust PACK if needed. The default run implements the baseline and P0 fixes. The continuation commands below explicitly select later phases.

```text
Work as the lead Laravel ERP engineer and QA owner on this local checkout.
ROOT = V:\pers\Freelance\zolo-erp-pro
PACK = V:\pers\Freelance\ZoloERP-AI
PHASES = 00–02
MODE = implement and verify in the working tree. No deploy, push or external messages.

Read the applicable AGENTS.md files, SESSION_MEMORY.md and current task instructions. Verify repository identity, branch, git status and SHA. Preserve all unrelated changes. Never reset, clean, switch branches or modify production data. The previous review used GitHub main c02f908d3212a8f930e53c22672a03cd0577e714. Current code is authoritative. Check for equivalent services, tests and unfinished changes before adding anything.

Read PACK/ZoloERP_AI_Implementation_Plan.md, PACK/acceptance.csv, PACK/runtime-skills.json and PACK/skill-map.md. Load the mapped .agents/skills/<name>/SKILL.md files directly from PACK for each selected phase. If this repository already defines relevant skills, apply those too and resolve conflicts using the active instructions. Do not silently install or overwrite skills. If the pack is elsewhere, locate it in authorized project materials before asking. Never claim to have read missing inputs.

For each selected phase in order:
1. Confirm evidence from prior gates. Inspect the source and affected callers. State the issue, observed contract and smallest viable diff. Reproduce with a focused test before changing behavior. If already fixed, prove it and retain regression coverage.
2. Implement the phase now. Use the existing PHP/Laravel conventions, Laravel AI SDK, principal, conversation services, manifests, capability policies, gateway, metering and financial services. Do not introduce another framework, independent permission system, duplicated accounting logic or unrestricted model tools.
3. Apply all mapped acceptance cases as executable tests. Add missing synthetic fixtures and provider fakes. Execute focused tests, relevant existing suites and appropriate release gates. Use an isolated test database. Two-worker concurrency tests require a real supported SQL engine. Never run destructive commands against a shared database.
4. Keep REST and SSE routes, status codes, event names, existing clients, workflow receipts, history, uploads, voice, optical profile, MCP, approval UI and manual ERP workflows compatible. Preserve scoped authorization on every operation and replay. Any intentional correction must have a before/after test and a compatibility note.
5. Add new behavior behind independent server-side flags defaulting off. Keep P0 protections effective on every fallback. Reuse existing switches where equivalent. Only additive, reversible schema changes where demonstrated necessary. Preserve historical records and downgrade compatibility.
6. Write a report under docs/ai/agent-rollout/phase-NN.md or the repository's equivalent. Include touched files, skills used, commands, pass/fail/blocked counts, test evidence, actual call and charge counts, flags, migration impact, rollback and outstanding risk. Keep screenshots and logs sanitized and out of source control unless project conventions require them.
7. Continue automatically through the selected range when gates pass. On failure, diagnose, fix within scope and rerun. If genuinely blocked, complete independent safe work, identify the exact blocker and do not enable dependent features. Stop after the selected range. Never infer a pass from static review.

Critical checks:
- Shared and legacy read-only tool lists must exclude preparation. Enforce the same restriction at invocation for generic and legacy adapters without disabling authorized manual or other channel flows.
- No unverified financial claims in streamed deltas, completed JSON, stored answers or replay. Test a provider response with the wrong amount and the right amount assigned to the wrong entity. Prefer deterministic templates where verification is uncertain.
- Use shared active-task lifecycle semantics. Keep explicit choices, voice and attachments intact. Exact standalone reads must not consume AI credits even inside an eligible thread. Count parser usage separately when it is genuinely needed.
- Prevent duplicate admission, preparation and charging across retries and reconnects. Avoid network calls inside retried database transactions.
- Use one bounded reasoning budget. Validate skill selection, tool schemas, scope and evidence. A model may prepare an authorized proposal through existing services only. No autonomous approval, posting, payments or external sends.
- Run git diff --check and review the final diff. Report any untested behavior honestly. Do not change project code for phases outside the selected range.

Return a concise implementation summary with phase status, changed paths, actual test outcomes, remaining risks, rollback and the next eligible phase.
```

## Continuation prompts

In a new session re-use the master block with the new PHASES value. In the same session paste the matching line.

| Range | Continuation |
|---|---|
| 03–04 | Continue under the same master instructions with PHASES = 03–04. Verify P0 evidence, repair task lifecycle and demonstrate concurrent replay safety. |
| 05 | Continue with PHASES = 05. Extract the coordinator only. Prove identical contracts with old and new coordinators and no double dispatch. |
| 06–07 | Continue with PHASES = 06–07. Bind runtime skills to actual authorized catalog keys and build a read-only pilot. Demonstrate budget exhaustion and unavailable data. |
| 08 | Continue with PHASES = 08. Implement human-reviewed handoff only. Exercise replay, changed prices and permission revocation. |
| 09–10 | Continue with PHASES = 09–10. Implement recovery and specialist evaluation. Demonstrate worker restart and redacted monitoring. |
| 11 | Continue with PHASES = 11. Implement disabled scheduled reads and rehearse rollout only in an isolated environment. No live scheduling or deployment. |

## Independent QA prompt

```text
Review the current ZoloERP changes against the implementation plan and acceptance.csv. Load zolo-regression and the mapped phase skills. Do not change application code during this review. Verify the branch, diff, current flags and isolated test environment. Re-run applicable suites and add temporary test harnesses only if necessary. Inspect actual REST JSON, SSE event order and bytes, history, audit rows, usage counters and business effects. Run Playwright against the local synthetic workspace for each affected UI flow. Capture a sanitized screenshot at every meaningful interaction, including failure and recovery. Report case ID, status, expected, observed, evidence path and reproduction steps. Separate confirmed bugs from unverified risks. Mark absent prerequisites BLOCKED. Give a release decision for each gate. No production changes.
```
