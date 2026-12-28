---
name: zolo-baseline
description: "Establish the ZoloERP checkout and test baseline before changes to AI chat or ERP integration."
---

# zolo-baseline

Use for phases 00 and matching follow-up work. Read the selected phase and its cases first. Restrict edits to the active request.

## Procedure

1. Read project instructions and inspect branch, dirty paths and version locks. Trace route to service, transaction, effect and returned contract. Locate active flags and record defaults separately from test overrides.
2. Build sanitized REST, SSE and manual-flow fixtures. Freeze time and external providers. Require a disposable database before writes.
3. Produce a baseline manifest with commit, exact commands, failures, snapshots and known differences.

## Completion

Check both the expected behavior and an adverse case. Cite paths and executed commands. Mark unavailable evidence as blocked. Preserve user changes, scoped permissions, billing records and human approval. Keep test data synthetic.
