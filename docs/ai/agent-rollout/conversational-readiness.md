# Guided chat and ERP requirements

## Rollout

Use the existing conversation and guided workflow flags (`AI_CONVERSATION_ENABLED`, `AI_GUIDED_WORKFLOWS`) and the company allowlist `AI_GUIDED_COMPANIES`. Optical register intake also needs the existing multimodal, industry and media access checks. Business plans use the existing planner flag. No new database tables are required.

Keep `AI_QUICK_CUSTOMER_COMPANIES` empty by default. For explicitly listed guided companies the user can say “stage minimal drafts now, complete later” at the register's customer details question. This permits omission of a phone number on up to ten proposed customers at a time. Name, active company group, validation and human review still apply. The model cannot opt in on the user's behalf.

## Optical register walkthrough

1. Upload the register and request processing. Resolve ambiguous matches and confirm repeated identities. Select the group in chat. If no group exists, create or activate one in ERP first.
2. The register lists customers still missing mandatory details. Provide a single phone number for the current customer or corrections such as “Rename row 1 to Lensmax, phone 9876543210, skip Aditya for now”. Complete customers can reach review independently. Deferred rows remain available through “resume deferred”.
3. Use “what is missing?”, “pause”, “continue” or “undo last correction” on a single active draft. Undo covers draft corrections only. Resolve ambiguity before making a change. A changed proposal needs a fresh review.
4. Check evidence and the current proposal. Use Approve or Reject. Chat text cannot authorize execution. The register links completed customer receipts to their orders. Later sales and fulfillment steps retain their own checks.

## Runtime guidance

The guidance entries in `config/ai_runtime_skills.php` grant no operations. They cover customers, suppliers, buying, selling, inventory, job work, accounting, reports, people, manufacturing, setup and workflow dependencies. Ask “requirements for a task” using its name, for example “requirements for purchase order” or “requirements for stock transfer”.

For registered actions, maintain required fields, conditions, defaults and validation in the existing requirements providers. `ActionReadinessService` returns the missing required and optional paths, validation issues, readiness and next action. Guided customer creation needs a name, an active group and a phone. Supplier creation needs a name and phone. Supplied phones must contain 7 to 15 digits. The workflow timeline identifies unfinished prerequisite steps, evidence checks and missing proposal inputs.

Read-only reports use the authorized read schema for supported report questions. People provides an employee setup checklist and directs the user to ERP. A guidance entry cannot enable an unregistered write or establish that an external step happened.

## Execution boundaries

`ActiveThreadContextResolver` reads scoped active drafts, intake, plans, pending proposals and verified receipts. The dialogue agent gets a limited view of that context, including customer names and the current message. Stored phone values are represented as presence flags in register rows. Uploaded content remains untrusted.

One metered dialogue attempt can propose at most 32 operations for one target. A register prompt shows up to 20 rows. PHP checks draft fields, literal values, scope and revisions before applying the change. A provider failure preserves the draft. Exact reads and supported short answers keep their deterministic routes. Chat clients must send a stable `client_turn_id` for safe retries.

## Local checks

Run the following commands from the repository root with the disposable AI test database and local browser test prerequisites.

```sh
php vendor/bin/phpunit -c phpunit.ai.xml tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php tests/Feature/Ai/Conversation/CustomerMasterSkillAndUpdateTest.php tests/Unit/Ai/GuidedQuestionTest.php
php vendor/bin/phpunit -c phpunit.ai.xml --filter 'clarification_step_requires|workflow_transitions_to_completed' tests/Feature/Ai/BusinessWorkflowStateMachineTest.php
node tests-e2e/guided-workflow-smoke.cjs
```

The acceptance tests use synthetic documents and controlled model replies. They verify dispatch and database effects. They do not measure a live model's language accuracy.
