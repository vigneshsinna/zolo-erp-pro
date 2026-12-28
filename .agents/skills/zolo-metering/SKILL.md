---
name: zolo-metering
description: "Implement admission, billing, replay and recovery when changing parser, model or worker execution."
---

# zolo-metering

Use for phases 04 07 09 and matching follow-up work. Read the selected phase and its cases first. Restrict edits to the active request.

## Procedure

1. Trace request, step, provider attempt, retry, credit reservation and final debit. Claim scoped idempotency keys atomically. Never hold a retryable database transaction during provider work.
2. Use concurrent workers and a barrier. Test reconnect, crash after dispatch, exhausted quota, unknown usage and payload mismatch. Reconcile before repeating effects.
3. Provide a redacted per-turn reconciliation and proof of one effect. Document weaker behavior for clients lacking stable turn IDs.

## Completion

Check both the expected behavior and an adverse case. Cite paths and executed commands. Mark unavailable evidence as blocked. Preserve user changes, scoped permissions, billing records and human approval. Keep test data synthetic.
