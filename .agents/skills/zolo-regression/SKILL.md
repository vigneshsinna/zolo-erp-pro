---
name: zolo-regression
description: "Run ZoloERP release gates and regression checks for implementation phases or independent QA."
---

# zolo-regression

Use for phases 01 02 03 05 10 11 and matching follow-up work. Read the selected phase and its cases first. Restrict edits to the active request.

## Procedure

1. Read acceptance.csv for the selected phase. Extend existing PHPUnit tests and use the local Playwright configuration for affected screens. Check manual ERP flows with AI off and on.
2. Capture sanitized step images, REST and SSE assertions, database effects and audit counts. Exercise rollback with corrected safeguards active.
3. Report PASS, FAIL, BLOCKED and NOT RUN by case. Separate fake, SQL, browser and live-provider evidence. No unsupported sign-off.

## Completion

Check both the expected behavior and an adverse case. Cite paths and executed commands. Mark unavailable evidence as blocked. Preserve user changes, scoped permissions, billing records and human approval. Keep test data synthetic.
