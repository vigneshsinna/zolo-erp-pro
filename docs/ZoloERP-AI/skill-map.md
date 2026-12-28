# Coding skills by phase

Use zolo-regression as the final check in every phase. The table lists additional required focus. In the ERP repository, use the installed files under [repository skills](../../.agents/skills) and the task rules in [AGENTS.md](../../AGENTS.md). The copies in this pack are for standalone use.

| Phase | Read these SKILL.md files under .agents/skills |
|---|---|
| 00 | zolo-baseline |
| 01 | zolo-capabilities, zolo-regression |
| 02 | zolo-evidence, zolo-regression |
| 03 | zolo-routing, zolo-regression |
| 04 | zolo-routing, zolo-metering |
| 05 | zolo-routing, zolo-regression |
| 06 | zolo-capabilities, zolo-skills |
| 07 | zolo-evidence, zolo-metering, zolo-planning |
| 08 | zolo-capabilities, zolo-evidence, zolo-routing |
| 09 | zolo-metering, zolo-planning |
| 10 | zolo-skills, zolo-regression |
| 11 | zolo-planning, zolo-regression |

## Runtime rollout

1. Enable `AI_RUNTIME_SKILLS_ENABLED` for deterministic selection. Verify exact reads, workflow ownership and report permissions.
2. Enable `AI_SKILL_CLASSIFIER_ENABLED` for unmatched analytical questions. One tool-free classification step can precede the Copilot response. Both use the approved provider and the same request budget. Inspect `skill.reason_code` for `CLASSIFIED_READ` and invocation purpose `intent.parse`. Unsupported responses fall back to clarification. Disable this switch to remove the extra provider step.
3. Enable `AI_PREPARATION_HANDOFF_ENABLED` only with conversation routing and the existing proposal controls. An explicit purchase-order request can enter guided preparation. Human approval remains separate. Disabling this flag stops new handoffs and leaves existing proposals intact.

All three switches default to off. Test the target environment before enabling them. The classifier can select only eligible sales, inventory, receivables and GST reads. The PHP registry determines the tool list.
