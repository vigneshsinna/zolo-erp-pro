---
name: zolo-skills
description: "Select and restrict ZoloERP runtime skills based on user intent, context, profile and allowed capabilities."
---

# zolo-skills

Use for phases 06 10 and matching follow-up work. Read the selected phase and its cases first. Restrict edits to the active request.

## Procedure

1. Read runtime-skills.json as design input. Resolve capabilities against actual registry and permissions. Use deterministic matching for exact requests. Keep one primary skill per step.
2. Test unsupported tools, ambiguous goals, Tamil and Tanglish, disabled profiles, compound asks and malicious document instructions. Never add unrelated tools to improve recall.
3. Produce the request-to-skill confusion matrix, capability allowlists, unresolved bindings and fallback results.

## Completion

Check both the expected behavior and an adverse case. Cite paths and executed commands. Mark unavailable evidence as blocked. Preserve user changes, scoped permissions, billing records and human approval. Keep test data synthetic.
