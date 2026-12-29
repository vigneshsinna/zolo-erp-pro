# zoloERP | Universal capability composition

Proposed design for [feature/ai-level4-conversational-workflows](https://github.com/vigneshsinna/zolo-erp-pro/tree/feature/ai-level4-conversational-workflows). This pack describes a target and a migration path. It makes no claim that the full design is deployed.

**The user gives the goal. The ERP carries the work forward.** If ten optical orders have missing customers and lenses, keep the batch open, collect missing details in chat, prepare records for approval and continue each eligible order. Offer the Order Desk for bulk review. Opening Parties should be optional for supported edits.

## Who does what?

| Layer | Responsibility | Example |
|---|---|---|
| 1 · Channels | Chat, uploads and optional review screens | Show which rows need a decision |
| 2 · Access and routing | Establish authenticated company, branch, financial year and actor. Route replies to the right task | Attach “same customer” to the pending question |
| 3 · Understanding and dialogue | Interpret text, images and audio. Ask focused questions in the user's language | Extract a lens description and flag an unclear power |
| 4 · Shared task state | Persist facts, sources, revisions, pending questions, dependencies and receipt references in MySQL | Remember rows 2 and 7 after a refresh |
| 5 · Universal agentic orchestration | Discover skills, plan the work and schedule ready steps | Share one confirmed customer across two orders |
| 6 · Governed actions | Check permissions, validate the current draft, enforce approval and record outcomes | Accept a valid customer creation approval |
| 7 · ERP services | Own live records, business rules and transactions | Return the saved customer ID and current stock |

In the proposed numbering, the former skills and knowledge layer moves into 5B. Governed actions and ERP services become 6 and 7. These are responsibilities within the application. They can share the existing Laravel process.

## Layer 5, in three questions

| Plane | Question | Output |
|---|---|---|
| 5A · Agentic Control Plane | What needs to happen for this goal? | A plan for this request, revised when facts change |
| 5B · Capability & Knowledge Repository | What can this company do, and what does each action require? | Applicable skills, requirements and allowed ways to satisfy them |
| 5C · Deterministic Execution Plane | Which steps are ready now? | Scheduled work, saved progress and resumptions |

**5B owns both the catalogue and the lookup.** Store reviewed industry instructions, shared skills, input and output definitions, and workflow templates there. Let PHP query them. Layer 6 checks the requested action when it runs. Layer 7 remains authoritative for live facts. A skill can describe how to find a customer. Its text cannot prove the customer exists.

For an optical sales invoice, 5A asks 5B for ways to prepare that document. The server supplies the company's industry, subtype, branch role, enabled modules and user permissions. 5B selects shared sales requirements and the applicable optical additions. If a customer ID is missing, 5B identifies allowed ways to obtain it. 5A chooses a lookup first and adds a creation proposal only if necessary and permitted. 5C schedules those steps. A request for orders alone ends at orders.

## What is a DAG?

A directed acyclic graph is a map of which steps must finish before others can start. Each arrow means “must be ready before”. Following arrows must never bring you back to where you started.

```mermaid
flowchart TD
  C[Confirmed customer ID] --> R2[Prepare order 2]
  C --> R7[Prepare order 7]
  L2[Verified lens for row 2] --> R2
  L7[Verified lens for row 7] --> R7
```

If only the first lens is ready, order 2 can proceed. Order 7 keeps waiting. The customer is resolved once. “Dynamic” means 5A can revise the map when new facts arrive. Each revision must still be free of loops. Layer 3 interprets a correction. Layer 5 decides which steps it affects.

Read [the skills catalogue](02_Required_Skills.md), [the implementation and tests](03_Workflows_and_Tests.md), then use [the coding prompt](04_Coding_Agent_Prompt.md). [The chat prompt](05_ERP_Assistant_Prompt.md) is for the ERP assistant.
