# Coding agent prompt

Give the coding agent the five Markdown files together. Copy the prompt below into the repository session.

```text
Work in vigneshsinna/zolo-erp-pro on feature/ai-level4-conversational-workflows.
Implement universal capability composition for the optical sales order batch
and prove reuse with a purchase bill that has no PO. Treat the companion
files 01–03 as design and acceptance criteria. File 05 is suggested runtime
wording. Adapt it to the existing prompt assembly and tool schemas.

Before editing
1. Verify the branch, HEAD and working tree. Preserve unrelated edits.
   Read AGENTS.md, SESSION_MEMORY.md and the relevant repository instructions.
2. Read .agents/skills/<name>/SKILL.md for each matching development skill.
   zolo-baseline covers baseline evidence and the test harness.
   zolo-capabilities covers operation exposure and permissions.
   zolo-skills covers runtime selection and registry validation.
   zolo-routing covers conversation and task state.
   zolo-planning covers bounded plans, checkpoints and recovery.
   zolo-evidence covers verified results and completion claims.
   zolo-metering covers gateway usage, quotas, cost and retries.
   Finish with zolo-regression.
   Never send these developer files to the ERP model.
3. Trace the existing upload, skill selection, requirement lookup, batch,
   approval, receipt and resume paths. Run the relevant existing tests in
   the repository's isolated test environment. Record the baseline.
   Check which gaps still exist, then implement them in this session.

Implementation
4. Keep 5B as one logical home for reviewed shared and industry definitions
   and their lookup. Extend RuntimeSkillRegistry, RuntimeSkillSelector,
   IndustryContextResolver and existing catalogue/policy integrations as
   needed. Resolve trusted scope in PHP. Return only eligible providers
   and typed requirements. Never grant permissions from skill text.
5. In 5A compose a bounded dependency plan from reviewed providers. Use
   BusinessWorkflowPlanner where compatible. Validate every revision.
   Keep AiAgentOrchestrator and AgentPlanValidator read-only. Do not add
   a second independent write engine or a new agent per skill.
6. In 5C reuse workflow progress, batch dependencies and checkpoints.
   Resolve the optional-step consistency case in file 03 if reproduced.
   Keep a blocked row local. Revalidate permissions, approvals, current
   inputs and scope at the governed action boundary. Verify ERP effects.
   Handle stale callbacks, corrections and unknown outcomes safely.
7. Keep the original task open during clarification. Accept inline replies
   and grouped corrections. Ask only for missing facts. Preserve a review
   screen as an option. Use the same governed actions for chat and UI.
   Internal PHP calls and any MCP entry point must share access checks.
8. Use deterministic PHP and SQL for matching, calculations, validation
   and scheduling. Route model-dependent interpretation only through
   ApprovedModelGateway with existing metering and limits.
9. Implement the second workflow using the same resolver and scheduler.
   Preserve direct-billing policy, duplicate checks and all document gates.
   If an operation is unsupported, surface the exact gap and keep the draft.

Verification and delivery
10. Add regression tests for file 03. Run focused tests, existing AI checks,
    repository regression checks and available UI tests using synthetic data.
    Verify a conversation survives reload and cannot double-create on retry.
    Do not touch production data or use live customer documents.
11. Report the starting commit, reused components, changed paths, migration
    and rollback steps, exact commands and results, outstanding risks and
    blocked checks. Include a sample ten-row outcome based on test evidence.
    Distinguish proposed, prepared, approved and persisted records.
    Do not claim completion from a plan, mock response or unverified write.
```
