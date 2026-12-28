# AI component review and regression, 28 December 2026

[Notion review](https://app.notion.com/p/443663464b77816bb01cd67e6110e623) · [Component index](ai-components.csv) · [Test outcomes](regression-2026-12-28.csv)

## Review of ten integration candidates

This follow-up supersedes the disconnected-component list on page 14. The static inventory now covers 522 files. Eight components have application callers. Two have intentionally separate roles. No duplicate byte-for-byte implementation files were found. The group schemas had identical validation behavior despite different names.

| Component | Decision and runtime boundary |
| --- | --- |
| SpecialistProfileCatalog | The fallback classifier uses the inventory, sales, finance and GST profiles. Only available read tools reach classification. Selection still rechecks permissions. |
| JobWorkDirectionClassifier | With business knowledge enabled, an unmatched job-work request can ask who owns the material or confirm the processing stage. No stock movement or proposal. |
| SalesDocumentClassifier | Unmatched explicit requests can ask for the original invoice, receipt evidence or sales document details. An action candidate grants no authority. |
| VerifiedMediaAsset | Synchronous ingest and queued preprocessing use the same descriptor for canonical media, private storage key, derivatives, pages and duration. Tenant and actor come from the existing scoped pipeline. |
| CreateCompanyGroupInputSchema | The existing CreateGroupInputSchema delegates validation to one ruleset. The bootstrap action and its approval checks keep their existing names. |
| AutonomyExecutionPreflight | Policy evaluation derives its decision from preflight. An auto preference still requires signed human approval. No automatic posting enabled. |
| SetupReadinessService | Available to an authorized installation administrator through <code>php artisan ai:setup-readiness COMPANY BRANCH YEAR ACTOR</code>. The command validates the actor and scope and reports the score and missing checks. No ERP writes. |
| OpticalDeterministicTriggers | The optical matrix handler uses only low-stock detection on already authorized matrix rows. Local branch, reconciled quantities and the original query filters apply. Company totals are excluded. Broader triggers are not scheduled. Optical profile and feature gates remain required and local optics remain off. |
| ReadDocumentKnowledge | Redundant SDK wrapper left unregistered. The shared SDK adapter already exposes the approved document handler once when both document retrieval and Qdrant are enabled. Both switches remain off. |
| ScenarioEvidenceRecorder | Used by the invoice, Copilot and difficult-scenario corpus tests. Keep these dataset checks outside customer chat and separate from live business evidence. |

## Integration paths

```mermaid
flowchart TD
  Chat[Runtime skill selector] -->|Eligible read| Profiles[Specialist profiles and live grants]
  Profiles --> Read[Read classifier and authorization recheck]
  Chat -->|Unmatched request| Hint[Sales and job-work classifiers]
  Hint --> Ask[Clarification only]
  Process[Media ingest and async preprocessing] --> Asset[Verified media descriptor]
  Asset --> Private[Scoped private media record]
  Bootstrap[Group bootstrap] --> Schema[Shared company group validation]
  Console[Administrator command] --> Scope[Actor, branch and year checks]
  Scope --> Ready[Setup readiness report]
  Policy[Autonomy policy evaluation] --> Check[Execution preflight]
  Check --> Approval[Signed approval still required]
  Optics[Optical profile and feature gate] -.-> Matrix[Authorized stock matrix]
  Matrix --> Alerts[Local reconciled stock alerts]
  Documents[Document and Qdrant gates] -.-> SDK[Shared document adapter]
  Corpus[Dataset tests] --> Evidence[Scenario evidence JSONL]
```

## Scheduler verification

Ran a temporary Laravel schedule:work process against loopback disposable MySQL with no pending checkpoints, media tasks or rules. Observed four consecutive one-minute ticks from 18:27 through 18:30 UTC on 27 December 2026. Plan recovery and media reconciliation completed four times each. The five-minute dispatcher launched once at 18:30. All three overlap locks cleared. A direct dispatch check exited successfully with zero due rules. The temporary process was stopped. This proves the scheduler can run locally. A permanent host scheduler and production heartbeat were outside the test.

## Regression evidence

**28 December 2026. All 772 distinct tests have a passing result across two runs.** The full phpunit.ai.xml run recorded 768 passes, four failures, zero errors and zero skips across 8,027 assertions. After corrections, all 42 tests in the affected routing, supplier and release files passed with 399 assertions. JUnit records were matched by class and test name. The follow-up overlaps the full suite. A second full run after corrections was not performed.

- Three tests reused the same turn ID after changing a task or photo revision. They now verify HTTP 409 for a mismatched payload, then submit corrected input with a new ID. Identical retries still replay.
- The release check now tests shipped configuration defaults in an isolated PHP process. Local overrides remain intact. A disabled planner still rejects execution.
- After correcting the photo revision test, it exposed an unnecessary provider request for a confirmation label. The HTTP test guard blocked it. Confirmed supplier photos now use the validated extraction directly. The regression verifies zero HTTP requests and zero model invocations, preserves the recorded email and leaves supplier creation pending review.
- Supplier setup covers guided and unguided workflows. Guided mode explicitly skips optional details without inferring registration status.
- The scenario recorder wrote 250 passing dataset checks. These checks validate fixtures. No new live-provider calls were needed for this regression.

The local review did not deploy code, enable unattended posting, approve knowledge definitions or start a permanent scheduler. See `docs/ai/agent-rollout/regression-2026-12-28.csv` for individual results and `docs/ai/agent-rollout/ai-components.csv` for source connections.

## Reproduction

The disposable MySQL database must have the test schema and seed data. The PHP process used a separate opcode cache and no shared file cache. Set AI_SCENARIO_EVENTS_PATH to a fresh log path for each run. Keep the original full run and follow-up reports separate.

```powershell
$env:BCRYPT_ROUNDS = '4'
$env:AI_EVALUATION_RUN_ID = [guid]::NewGuid().ToString()
$env:AI_SCENARIO_EVENTS_PATH = Join-Path (Get-Location) "storage/logs/$env:AI_EVALUATION_RUN_ID.jsonl"
php -d opcache.enable_cli=0 vendor/bin/phpunit -c phpunit.ai.xml --log-junit "storage/logs/$env:AI_EVALUATION_RUN_ID.xml"
php -d opcache.enable_cli=0 vendor/bin/phpunit -c phpunit.ai.xml --log-junit "storage/logs/$env:AI_EVALUATION_RUN_ID-followup.xml" tests/Feature/Ai/Conversation/ActiveTaskRoutingTest.php tests/Feature/Ai/Conversation/BusinessKnowledgeSupplierWorkflowTest.php tests/Feature/Ai/Release/ProductionReadinessSignoffTest.php
```

Local working tree based on c02f908. The first attempt used stale cached PHP files and was stopped. Its partial results are excluded. The full run used activation-20261228-000738.xml and the final follow-up used activation-final-28.xml under storage/logs. The scheduler log was ai-ticks-20261227235647.out. These local logs are ignored by Git.
