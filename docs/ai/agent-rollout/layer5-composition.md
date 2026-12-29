# Layer 5 — Universal Agentic Orchestration

Three scenarios use a common requirement contract, dependency planner and scheduler. They cover optical sales orders, a direct supplier bill without a PO, and a conditional purchase order for the unmet demand of a sales register. The layer numbers describe responsibilities within Laravel.

```mermaid
flowchart TB
  T["4 · Scoped thread, task, evidence and revision"]
  subgraph Orchestration["5 · Universal Agentic Orchestration"]
    direction TB
    A["5A · Agentic Control Plane<br/>Goal, bounded DAG, clarification, revision and completion"]
    subgraph Knowledge["5B · Universal Capability & Knowledge Plane"]
      direction TB
      R["Capability & Knowledge Repository<br/>Shared skills, ERP requirements and contracts<br/>Reviewed industry modules, knowledge and workflow templates"]
      D["Capability Discovery & Composition<br/>Trusted industry context, applicable checks, eligible providers<br/>Prerequisites, compatibility and policy filtering"]
      R --> D
    end
    C["5C · Deterministic Execution Plane<br/>Validation, scheduling, batch dependencies<br/>Checkpoints, receipt recovery and resumption"]
    A <-->|"goal and requirements"| D
    A -->|"revised plan"| C
    C -->|"refresh eligible providers"| D
    C -->|"verified progress or missing facts"| A
  end
  T <--> A
  C <-->|"proposal and receipt"| G["6 · Governed actions<br/>Permission, freshness, approval, idempotency and audit"]
  G <-->|"command and authoritative result"| E["7 · ERP services<br/>Commercial rules, inventory, tax, accounting and persistence"]
```

## What each boundary owns

- **5A** keeps the requested result and unresolved questions in the same task. `BusinessWorkflowPlanner::compose` builds stable per-row steps, shares only confirmed inputs, and offers an eligible master proposal only while that input is missing. An ordinary sales order goal stops at the order. An explicit instruction to procure a shortage can add a second goal. The read-only agent and its plan validator stay read-only.
- **5B repository** consists of the reviewed runtime registry, skills, knowledge definitions, requirement providers, templates in `config/ai_runtime_skills.php` and existing action catalogue references. Developer skills never enter ERP prompts.
- **5B discovery and composition** uses `RuntimeSkillSelector`, `IndustryContextResolver`, `RuntimeSkillRegistry::composition` and `CapabilityComposition`. PHP resolves scope and applies catalogue and exposure policy. An extension may add a typed prerequisite. It has no action dispatcher, approval token or ability to replace a shared output. A returned provider is a possible source of evidence. Only current, scoped ERP observations can satisfy the document checks.
- **5C** validates keys, references, types, cycles, row membership and limits. `DependencySchedule` orders ready steps sequentially. `BatchDependencies` and task locks bind proposal and revision. Checkpoints use the existing switch. Receipt callbacks and subsequent turns resume eligible rows. This implementation uses sequential execution. It adds no parallel worker pool.
- **6 and 7** retain the proposal, approval and command services and their commercial adapters. Recheck access, company policy, current inputs and source state at the action boundary. An uncertain operation stays on hold for reconciliation. A posted mistake goes through the existing ERP correction or reversal process.

## Adding an industry

Register the reviewed profile, optional subtype, branch role and feature flag under `industry_modules`. For each applicable action, declare its additional typed checks and input dependencies and bind each check to a read-only `IndustryRequirement`. Use scoped observations from a trusted intake adapter. Return null if the evidence is insufficient. Version the reviewed skill when the check changes. Changing the profile or definition invalidates stale approval evidence. Do not register arbitrary class names from requests, documents or prompts.

The optical provider checks signed powers from the reviewed eyes. Inventory is checked independently. The synthetic textile test adds a lot requirement to the same sales template. It verifies that an injected lot verdict cannot satisfy the requirement, then supplies the expected observation. This demonstrates the extension interface only. A new business operation still requires an authorised catalogue entry, governed adapter and ERP support.

## How 5B discovers fulfilment routes

> Create sales orders for these customers. Resolve any stock shortages.

The neutral request selects `requirements-fulfilment` without tool grants. It can accompany an upload or refer to one open sales register. With sufficient stock there is no recovery step. When a row lacks stock, PHP calculates uncovered demand and looks for a route. A company preference can mark one option as preferred. The user chooses a route even if only one remains. The original order stays open.

1. `CapabilityComposition` resolves authenticated scope, merges the industry module with shared providers and filters each operation through catalogue and exposure policy. A matching grant is mandatory on MCP. Register-only capabilities require the active industry adapter, its condition and the prepare guard. They never become MCP tools.
2. `RecoveryGraph` joins the output type of one provider to the input type of the next. A complete route must reach a permitted target. A purchase commitment alone cannot satisfy a stock movement. Duplicate provider IDs, reachable cycles and excessive traversal fail closed. Limits are 64 providers, eight steps per path and at most 256 visits within the configured budget.
3. `RuntimeSkillRegistry::recoveryOptions` inspects scoped facts and reads typed fields from requirements providers. Existing action validation still determines which inputs are mandatory for a particular draft. The route revision covers scope, skill version, reviewed contracts, requirements, conditions and demand. Uploaded text cannot add a provider or authorise an operation.
4. `FulfilmentDialogue` keeps the question and route revision on the register. A stale choice requires a refreshed question. A changed receipt route invalidates pending PO approval. Only waiting stock rows can switch to a custom job. The register asks for individual lens counts again. Opening an Rx job does not receive goods or complete a sales order.

| Trusted evidence | Discoverable path | Execution boundary |
|---|---|---|
| Purchasing and receipt preparation both permitted | Order from supplier → receive against PO | Existing purchase and receipt proposal services with separate approvals |
| Another active local stockroom covers all lines after reservations | Transfer available stock | Show eligible sources and inputs for an ERP transfer |
| Production enabled for this profile with an effective published BOM for each product | Production order → verify output | ERP production review and validation |
| Textile manufacturing with job work enabled and all three actions permitted | Job order → dispatch materials → receive output | Governed ERP job-work review |
| Optical branch with lab access and register capability | Internal Rx job, a custom fulfilment target declared in the optical module | Existing lab proposal, approval and open sales row |

The profile alone never forces purchasing or internal production. Transfer checks examine the first 25 qualifying local warehouses in ID order. No split sourcing or reservation is implied. Production eligibility indicates BOM compatibility. ERP still validates actual materials, costs and operational prerequisites. Transfer, production and job work are discovery and review handoffs. Automatic posting and verified completion remain unproven for those routes.

Register a new industry's trusted profile in ERP and contribute scoped `recovery_providers` in its 5B module. Each entry names a reviewed action, runtime skill, input type, output type and display label. A condition can only narrow eligibility. A module can add a terminal type to an existing goal with `recovery_targets`. A new automated operation still needs a governed integration and a receipt check.

## Conditional procurement

> Create sales orders for these customers. If stock is insufficient, prepare a purchase order for the shortage.

Use this instruction with an upload or send it in a thread with one active sales order register. The deterministic recognizer accepts this wording and limited variants. A supplier name on the uploaded sheet cannot turn purchasing on. A normal sales request still requires its own stock check.

```mermaid
flowchart TD
    Request[Sales register] --> Customer[Resolve customers]
    Request --> Product[Resolve products and convert to base units]
    Product --> Stock[Check availability and ledger by product and warehouse]
    Stock --> Ready{Stock sufficient for this row?}
    Ready -->|Yes| Review[Sales order review]
    Customer --> Review
    Ready -->|No| Missing[Compute uncovered demand across eligible rows]
    Missing --> Eligible{Requested and eligible purchasing route?}
    Eligible -->|No| Wait[Keep affected rows open]
    Eligible -->|Yes| Terms[Resolve supplier, costs and terms]
    Terms --> Draft[Prepare one shortage PO for review]
    Draft --> Approval[Separate purchase approval and ERP receipt]
    Approval --> Delivery[Wait for posted goods receipt allocations]
    Delivery --> Check[Recheck current stock, identity and pricing]
    Check -->|Ready| Review
    Check -->|Still short| Wait
    Review --> Save[Approve each sales order and verify ERP records]
```

**5B** honours this explicit purchase instruction only when an eligible purchase and receipt path exists. The purchasing adapter accepts only the operation pair it can verify. It reports an unavailable route if access or a required operation is missing. The industry adapter supplies matched product demand after its own validation. `StockShortage` aggregates in ten-thousandths of a base unit, subtracts available inventory once and never orders more than this register needs. Existing sales claims in this register continue to count against supply. Costs come from the user's purchase terms. The sales price is never a purchase cost.

**5A** uses `BusinessWorkflowPlanner::composeFallback` to attach the purchase child plan to unresolved parent steps. It checks the reviewed action, row membership, revisions and combined step budget. A purchase draft stores the waiting sales step references. It cannot supply the missing stock evidence.

**5C** uses the same `DependencySchedule::prepare`, task lock, checkpoints, governed proposal and executor as ordinary preparation. Approval checks the original task, row revisions, access and current shortage. The purchase command checks again under the ERP locks. `ProcurementReceipt` reconciles the execution, domain key and scoped ordered purchase. A separate physical receipt must be posted through ERP. The verifier checks active delivery allocations against this PO, net of returns, and the applied stock movement. The next register turn rechecks live availability. An uncertain execution requires reconciliation. A stale proposal requires rejection and a new review.

The supported route uses one supplier, one destination warehouse, explicit net costs per product base unit, the register date and one PO per register. It does not predict supplier choice, split vendors, infer physical delivery, or automatically place another order after further shortfalls. The GRN test uses the existing governed action with explicit approval. No new conversational goods-receipt command was added. The register is still the optical document entry point. Other industries need their own reviewed input mapping. The shared planner and scheduler contain no lens logic.

## Rollout and rollback

No database migration. Deploy the skill definitions, discovery classes, conversation adapters and client assets together. Refresh Laravel configuration and restart persistent workers. Reconcile or reject pending PO links that lack the reviewed route revision before preparing another. The register uses media task `result_ref_json.intake`, supplier bills use workflow task `resolution_json`, and both use existing proposal, execution and checkpoint storage. Existing invoice and lab flows keep their own gates.

Enable conversation and guided workflows only for selected test companies with `AI_CONVERSATION_ENABLED`, `AI_GUIDED_WORKFLOWS` and `AI_GUIDED_COMPANIES`. Verify the applicable optical profile, upload and action gates before using the register. Enable `AI_COMPOSED_PURCHASE_BILLS` separately after reviewing company policy. `AI_PURCHASE_ORDER_REQUIRED_COMPANIES` is an additional comma-separated list of companies that require a PO. Its empty default preserves existing direct billing rules. The separate media permission `AI_MULTIMODAL_ALLOW_DIRECT_PURCHASE_BILL` still applies. The default composition limit is 1,000 steps and at most 100 rows. `AI_PLAN_CHECKPOINTS_ENABLED` controls checkpoint use.

For rollback, pause new guided intake for affected companies and disable composed bills. Keep the PO policy in force. Preserve pending proposals and task JSON. Check executing or uncertain operations against ERP keys before retry or rollback. Reconcile or reject incompatible pending work before reverting code. Restore a compatible version and refresh configuration and workers before resuming. Never replay a batch to recover an uncertain write.

## Primary document requirements

| Output | Sales order from optical register | Direct goods purchase bill |
|---|---|---|
| Party | Scoped customer ID, shared only by confirmed rows | Scoped supplier ID |
| Lines | Verified lens matches after a signed prescription check | Resolved purchase products and quantities |
| Document-specific proof | Branch warehouse and aggregate stock demand | PO policy and supplier invoice clearance |
| ERP gate | Fresh order preview and source state | Current purchase preview, tax and duplicate checks |
| Prepared result | Pending `sales_order.create.v1` | Pending `purchase_bill.create.v1` |
| Completion | Scoped sales order and receipt | Posted purchase and receipt |

The receipt refers back to the proposal version and ERP effect key. A task's stored plan is the planning and preparation snapshot. Consult the current proposal, execution and ERP record for subsequent approval and posting status. The optical register refreshes its projection when reopened. A lab job remains a separate fulfilment dependency.

A typical register reply is “Row 2 phone 9800000002; Row 1 phone 9800000001”. When the intended row has passed the checks, “Prepare row 2 for review” sends the same server-derived input and preview hash used by the Order Desk. Human approval stays in the existing controls.

## Verification record

Started on `feature/ai-level4-conversational-workflows` at `a7645f69db114cf5e1c2aa168cc830e6002f4d4d`. The worktree already contained observability, workspace, evaluation, session-memory and Layer5 companion changes. Those files were left in place. Session memory received an additional entry. No commit, deployment, production access, customer documents or live model calls were required.

### Baseline and request trace

The existing media orchestrator creates a review task for optical rows. The selector isolates untrusted intake. The live registry and policy restrict preparation. Previously the register handed stock rows to invoice preparation even when the user asked for orders. Workflow definitions, requirement lookup and checkpoint recovery existed independently. The new lookup composes provider contracts and the planner consumes them before the existing order review or bill preparation service can stage a proposal. The approval service and approved executor own the command. The ERP key and execution receipt are used to resolve retry outcomes. Reopening the scoped conversation reprojects remaining work.

The initial isolated run had 73 tests and 697 assertions, with one error and six failures. Four runtime-selection failures involved a stale skill-version property. The guided media fixtures needed active groups, required phone data and an explicit quick-create choice. A separate optional-step reproduction reported `optional_quote` as missing despite a reviewed skip. The fix requires explicit inapplicability and preserves the mandatory-step block.

The first expanded run had 84 tests and 893 assertions, with two errors and three failures. Two more fixtures omitted required phone data. The other failures involved delegated authorization, first review from the Order Desk and the validation error returned by legacy purchase approval. The focused rerun includes those five cases.

### Synthetic register with missing facts

The test starts with ten unmatched rows. It confirms the shared customer for 2 and 7, leaves 4 for later and records nine active rows for eight customers. A reload restores the same question and revision. A combined phone reply stages two master proposals. Only Nila is approved. Its verified ID satisfies both rows. Six other customer dependencies are explicitly deferred in the fixture.

| Rows | Exclusive outcome | Evidence |
|---|---|---|
| 1 | Blocked | Customer proposal awaiting approval |
| 2 | Persisted | One sales order and one execution, including retry |
| 3, 4, 5, 6, 8, 9, 10 | Deferred | Row 4 held explicitly and six customer dependencies deferred |
| 7 | Blocked | Same customer as 2, missing signed right-eye sphere |

One persisted + two blocked + seven deferred accounts for all ten rows. No sales invoice or journal was written. The fixture adds a registered, stocked lens separately. It does not prove creation of a new lens variant or receipt of inventory through chat. The missing-family and combined-demand tests cover those separate gates.

A **proposed** dependency is a possible step. A **prepared** document has a pending proposal. An **approved** proposal has a signed decision. Only a verified ERP effect counts as **persisted**. The purchase test retains a bill that requires a PO and prepares it after policy permits direct billing. Changing policy blocks approval. With policy restored, approval and execution post a single bill. Duplicate supplier invoice validation and replay prevent a second purchase.

### Fully stocked ten-order register

A second fixture began with ten existing customers, one registered lens, ten available units, and the date, route and exact lens selections set in the synthetic register. The test used the real register review, proposal, approval and ERP paths. It verified ten ready rows, then ten distinct pending proposals and zero saved orders before approval. Each proposal received an individual decision. A replay of the last preparation returned its original proposal. Reload showed ten persisted sales orders. Ten distinct execution receipts mapped to the expected customers. There were no PO proposals or sales invoices. The test used prepared inputs and does not establish fully conversational lens registration or automatic data entry for every row.

### Conditional procurement evidence

The initial isolated scenario failed because the conversation did not yet expose procurement state. After integration the PO was created, but the GRN failed because the test company lacked configured inventory and goods-received-not-invoiced accounts. The fixture now supplies both mappings. No posting validation was relaxed. The first complete run passed 36 assertions with one receipt. Another run exercised chat, changed a two-unit request to one and rejected the stale approval with HTTP 409 before execution. Rejecting the stale proposal reopened the current one-unit shortage. Removing the reviewed receipt operation caused the register to report that procurement was unavailable. No standalone purchase request was started.

The expanded conditional test used two customers who each needed one base unit, with one available. The first row was ready and the second waited. One pending PO for 1.0000 unit was prepared. Repeating the answer was rejected and a reload returned the same proposal. Approval and a retry produced exactly one persisted ordered purchase. Availability remained 1. A separately approved 0.5-unit GRN brought availability to 1.5 and kept the second row waiting. In the final test, a separate 0.5-unit GRN unrelated to this PO raised availability to 2. The waiting row still had no preparation token. The last 0.5-unit delivery linked to this PO raised availability to 2.5. Only then did the resumed sales row pass the checks and reach a pending sales order proposal. The test stops before approving that sales proposal. Fractional receipts exercise base-unit arithmetic in the synthetic dataset.

The UI smoke uses synthetic HTTP responses. The first mobile run found two identically labelled approval notices. The purchase notice now identifies the purchase approver. Both widths passed after the change. At 1280 pixels the purchase approval button sent the displayed proposal version and transitioned to waiting for receipt. At 390 pixels the actor without approval access saw a pending purchase approver notice. The smoke script saves the two synthetic review cards under the operating system temp directory as `zolo-shortage-1280.png` and `zolo-shortage-390.png`. The frontend smoke proves rendering, request construction and control visibility. The Laravel feature tests supply the database evidence.

### Cases and evidence sources

| Case | Verification |
|---|---|
| Shortage, partial and full linked receipts, disabled provider, corrected demand and retry | Level4AutonomousWorkflowAcceptanceTest and DependencyScheduleTest |
| Master identity, phone policy, corrections and waiting rows | Level4AutonomousWorkflowAcceptanceTest and MediaProviderBudgetTest |
| Permission revocation during delegation | E08 denies self-approval and denies approval after the preparer loses branch access. Restored access permits admin approval and owner resumption |
| Duplicate stock demand, unclear powers, injection and stale versions | E06/E07, E11, E12 and E14 |
| Classification, company PO policy, duplicate invoice and uncertain execution | PurchaseBillActionTest and PurchaseDocumentClassifierTest |
| Malformed graph, forged operation, cycles and conflicting row membership | DependencyScheduleTest |
| Optional skip, required steps and knowledge changes | KnowledgePlannerHardeningTest |
| Recovery before dispatch, after an effect and on expired leases | PlanCheckpointRecoveryTest |
| Discovery, MCP grants, approval, revocation and replay | SharedCapabilityDiscoveryTest, McpGovernedProposalsTest and SecurityAndConcurrencyHardeningTest |
| Browser review, inline answers, approval controls, fulfilment wording and phone layout | Playwright guided-workflow smoke using synthetic intercepted HTTP at 1280 and 390 pixels |

### Release status and remaining evidence

| Status | Scope |
|---|---|
| PASS | Targeted isolated MySQL and unit runs, existing purchase and goods receipt actions, scoped repository regression, JavaScript and synthetic browser smoke |
| BLOCKED | Production readiness. The inspection ran without a signed release evidence package. It requires CI provenance, validated datasets and workflow traces, verified security controls, measured load at 5, 10 and 20 users, live staging evidence, and security and accounting sign-off. The independent autonomous posting switch remains off. |
| NOT RUN | Full AI release suite, new SSE coverage, live provider calls, manual live ERP sessions with AI off and on, deployment, live load and rollback rehearsal |
| UNPROVEN | Conversational lens variant creation, recording a physical receipt solely through chat, automatic execution of transfer, production and job work from the register, generalisation to arbitrary industries or document types |

The new branch adds no model calls. Optical extraction in the tests uses synthetic provider responses. Chat, PHP validation, SQL effects and browser fixtures provide separate kinds of evidence. No test result authorises production posting.

### Dynamic 5B verification

The previous version mapped missing stock to one purchase action. The two explicit procurement tests passed before the change with 76 assertions and passed again after that mapping was removed. The first discovery test exposed a missing reservation key for a stockroom with no holds. The transfer check now treats the omitted key as zero while still requiring a reconciled balance. The two profile tests then passed with 27 assertions.

The synthetic industry test registers an extra mill supply provider for a new profile through configuration alone. Its preference affects the label only. Other profiles cannot see it. A graph test joins three unordered providers without a predefined workflow and removes the route when its middle step is missing. Profile tests use synthetic company settings and stock in isolated MySQL. The built-in register intake remains optical. No upload parser for manufacturing, textile or the synthetic mill is implied.

The combined 19-test run passed 18 cases, including the ten-order fixture, retry, direct bill, access revocation, optical lab and linked PO receipts. One test changed the receipt provider. The stale PO approval was correctly rejected with HTTP 409, but its subsequent correction used the previous register revision and also received 409. The test now reloads the current revision before submitting that correction. No conflict check was weakened. The final focused rerun passed all nine tests with 170 assertions, including the previously failing case. The 19 cases have passing evidence across the two runs. The full combined command was not repeated after correcting the fixture. The nine tests took 4 minutes 24 seconds on the isolated host. This is functional evidence only. Performance and production load remain unverified.

The neutral optical test started with a synthetic upload, a known lens identity and zero available stock. It rejected an invented action and an expired lab option. The same thread accepted “Use internal Rx lab” and requested the lens quantity. The reviewed proposal created zero jobs before approval. Approval created one Rx job. Reload kept the row waiting with zero sales orders, purchases and stock movements. The separate browser fixture checked route buttons and the question ID sent by a desktop selection. It also checked restricted mobile approval controls. The browser used synthetic HTTP responses.

The SHA-256 file hashes below match the start of the dynamic discovery change. Earlier work in the same working tree had already introduced the shared planner and scheduler.

| File | SHA-256 before and after this change |
|---|---|
| `app/Ai/Knowledge/BusinessWorkflowPlanner.php` | `0D3C6F66821F4B1222C835090B986AF774003C8E6BDA4C76348EC9AAF02642C3` |
| `app/Ai/Planning/DependencySchedule.php` | `5EBA05A3E15B5178FB272C2EDFE2FDD8DD3FBB65E211FA1711E7B3A3F24860AA` |
| `app/Ai/Planning/BatchDependencies.php` | `B68704245E243893CC42B9F061AAC0425D0DC3C11BC7E7000D6A13425403483F` |

### Commands

Run from the repository root in PowerShell. Each test command ran in a fresh shell. The MySQL harness forces `zolo_test_ai_release` and guards the name. The company regression uses in-memory SQLite. Counts from overlapping runs must not be added together. The full AI release suite was not run. The release inspection uses no production evidence.

```powershell
git branch --show-current
git rev-parse HEAD
git status --short

# Baseline before edits
php vendor/bin/phpunit -c phpunit.ai.xml --colors=never tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php tests/Feature/Ai/BusinessWorkflowStateMachineTest.php tests/Feature/Ai/Commercial/PurchaseBillActionTest.php tests/Feature/Ai/Planning/PlanCheckpointRecoveryTest.php tests/Feature/Ai/Skills/RuntimeSkillSelectionTest.php tests/Feature/Ai/Multimodal/MediaProviderBudgetTest.php tests/Unit/Ai/GuidedQuestionTest.php

# Optional-step reproduction
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter reviewed_pack_supports_optional tests/Feature/Ai/Knowledge/KnowledgePlannerHardeningTest.php

# Expanded run before fixes
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php tests/Feature/Ai/BusinessWorkflowStateMachineTest.php tests/Feature/Ai/Commercial/PurchaseBillActionTest.php tests/Feature/Ai/Planning/PlanCheckpointRecoveryTest.php tests/Feature/Ai/Skills/RuntimeSkillSelectionTest.php tests/Feature/Ai/Multimodal/MediaProviderBudgetTest.php tests/Unit/Ai/GuidedQuestionTest.php tests/Unit/Ai/DependencyScheduleTest.php tests/Feature/Ai/Knowledge/KnowledgePlannerHardeningTest.php --log-junit "$env:TEMP\zolo-layer5-focus.xml"

# Focused rerun with one delegated approval failure
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter "DependencyScheduleTest|composed_sales|composed_direct|industry_extension|no_po_chat|test_E08_unauthorized|alias_governance_revocation|tampered_source_state|shared_customer_resumes|shared_supplier_resumes|reviewed_pack_supports_optional" tests/Unit/Ai/DependencyScheduleTest.php tests/Feature/Ai/Commercial/PurchaseBillActionTest.php tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php tests/Feature/Ai/Knowledge/KnowledgePlannerHardeningTest.php --log-junit "$env:TEMP\zolo-layer5-final.xml"

# Delegation after the membership fix, 1 test and 15 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter "test_E08_unauthorized" tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php

# Capability, MCP, security and skill checks, 13 tests and 165 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter "SharedCapabilityDiscoveryTest|McpGovernedProposalsTest|test_optimistic_concurrency_locks|test_expired_proposals|test_client_turn_uuid|test_period_reply_keeps|test_optical_register_directs|test_skill_registry_rejects|test_s06_missing_price" tests/Feature/Ai/Capabilities/SharedCapabilityDiscoveryTest.php tests/Feature/Ai/Infrastructure/McpGovernedProposalsTest.php tests/Feature/Ai/Security/SecurityAndConcurrencyHardeningTest.php tests/Feature/Ai/Skills/RuntimeSkillSelectionTest.php

# Expanded checks after fixes, 24 tests and 319 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter "DependencyScheduleTest|composed_sales|composed_direct|industry_extension|no_po_chat|test_E05_missing|test_E06_E07|test_E11_correction|test_E12_cross|test_E14_prompt|test_E15_E16|test_guided_conversation_asks_once|test_guided_lab_checks_resume|test_r0|test_E08_unauthorized|alias_governance_revocation|tampered_source_state|shared_customer_resumes|shared_supplier_resumes|reviewed_pack_supports_optional" tests/Unit/Ai/DependencyScheduleTest.php tests/Feature/Ai/Commercial/PurchaseBillActionTest.php tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php tests/Feature/Ai/Knowledge/KnowledgePlannerHardeningTest.php tests/Feature/Ai/Multimodal/MediaProviderBudgetTest.php tests/Feature/Ai/Planning/PlanCheckpointRecoveryTest.php --log-junit "$env:TEMP\zolo-layer5-final2.xml"

# Final module binding and access checks, 25 tests and 348 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter "DependencyScheduleTest|composed_sales|composed_direct|industry_extension|no_po_chat|SharedCapabilityDiscoveryTest|McpGovernedProposalsTest|test_E05_missing|PurchaseDocumentClassifierTest|test_optical_register_directs|test_skill_registry_rejects|test_period_reply_keeps|test_E08_unauthorized|alias_governance_revocation|tampered_source_state|shared_customer_resumes|shared_supplier_resumes|reviewed_pack_supports_optional" tests/Unit/Ai/DependencyScheduleTest.php tests/Feature/Ai/Commercial/PurchaseBillActionTest.php tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php tests/Feature/Ai/Knowledge/KnowledgePlannerHardeningTest.php tests/Feature/Ai/Skills/RuntimeSkillSelectionTest.php tests/Feature/Ai/Capabilities/SharedCapabilityDiscoveryTest.php tests/Feature/Ai/Infrastructure/McpGovernedProposalsTest.php tests/Unit/Ai/PurchaseDocumentClassifierTest.php --log-junit "$env:TEMP\zolo-layer5-proof.xml"

# Fully stocked register, 1 test and 58 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter ten_stocked_sales_orders tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php

# Conditional composition and cross-workflow regression, 12 tests and 221 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter "shortage_procurement|DependencyScheduleTest|test_execution_creates_status_4|test_grn_execution_against_purchase_order|test_execution_fails_closed_when_underlying|test_E06_E07|composed_direct|industry_extension|composed_sales" tests/Unit/Ai/DependencyScheduleTest.php tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php tests/Feature/Ai/Commercial/PurchaseOrderActionTest.php tests/Feature/Ai/Commercial/GoodsReceivedNoteActionTest.php tests/Feature/Ai/Commercial/PurchaseBillActionTest.php tests/Feature/Ai/Knowledge/KnowledgePlannerHardeningTest.php --log-junit "$env:TEMP\zolo-layer5-conditional.xml"

# Conditional receipt and chat tests before the unrelated receipt extension, 2 tests and 69 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter shortage_procurement tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php

# Final linked, partial and unrelated receipt test, 1 test and 49 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter shortage_procurement_composes_only tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php

# Existing purchase order and goods receipt checks, 24 tests and 226 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never tests/Feature/Ai/Commercial/PurchaseOrderActionTest.php tests/Feature/Ai/Commercial/GoodsReceivedNoteActionTest.php

# Company, industry and design token regression, 72 tests and 368 assertions passed
$env:ERP_TEST_MYSQL='0'; $env:DB_CONNECTION='sqlite'; $env:DB_DATABASE=':memory:'; php vendor/bin/phpunit -c phpunit.company.xml --do-not-cache-result --colors=never tests/Feature/CompanyContextTest.php tests/Feature/IndustryFlowIntegrationTest.php tests/Unit/DesignTokensTest.php

# Browser smoke and JavaScript syntax, passed at 1280 and 390 pixels
node --check public/js/ai-media-input.js; node tests-e2e/guided-workflow-smoke.cjs

# Dynamic discovery baseline and first compatibility rerun, each 2 tests and 76 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter shortage_procurement tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php

# Initial discovery run, 2 tests and 38 assertions with one missing reservation key error
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter dynamic_fulfilment tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php

# Corrected profile checks, 2 tests and 27 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter "dynamic_fulfilment_discovers|dynamic_fulfilment_manufacturer" tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php

# Combined run, 19 tests and 369 assertions, one failure when the test reused a stale revision
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter "dynamic_fulfilment|shortage_procurement|DependencyScheduleTest|industry_extension|composed_direct|test_guided_lab_checks_resume|SharedCapabilityDiscoveryTest|test_optical_register_directs|test_skill_registry_rejects|ten_stocked_sales_orders|composed_sales_orders" tests/Unit/Ai/DependencyScheduleTest.php tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php tests/Feature/Ai/Commercial/PurchaseBillActionTest.php tests/Feature/Ai/Skills/RuntimeSkillSelectionTest.php tests/Feature/Ai/Capabilities/SharedCapabilityDiscoveryTest.php tests/Feature/Ai/Multimodal/MediaProviderBudgetTest.php --log-junit "$env:TEMP\zolo-layer5-dynamic.xml"

# Final dynamic discovery, graph validation, route revision and linked procurement, 9 tests and 170 assertions passed
$env:BCRYPT_ROUNDS='4'; & (php -r "echo PHP_BINARY;") -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d realpath_cache_size=32M vendor/bin/phpunit -c phpunit.ai.xml --colors=never --filter "dynamic_fulfilment|shortage_procurement|DependencyScheduleTest" tests/Unit/Ai/DependencyScheduleTest.php tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php --log-junit "$env:TEMP\zolo-layer5-verify.xml"

# Unchanged orchestration files relative to the start of the discovery change
Get-FileHash app/Ai/Knowledge/BusinessWorkflowPlanner.php,app/Ai/Planning/DependencySchedule.php,app/Ai/Planning/BatchDependencies.php | Format-List Hash,Path

# Scoped diff and syntax checks, 63 PHP files passed
$paths = @(git -c core.safecrlf=false diff --name-only -- app/Ai app/Services/Commercial/CommercialPermission.php app/Http/Controllers/Api/V1/AiChatController.php config/ai_runtime_skills.php config/erp_ai.php public/js/ai-media-input.js tests-e2e/guided-workflow-smoke.cjs tests/Unit/Ai/PurchaseDocumentClassifierTest.php tests/Feature/Ai/Commercial/PurchaseBillActionTest.php tests/Feature/Ai/Knowledge/KnowledgePlannerHardeningTest.php tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php tests/Feature/Ai/Multimodal/MediaProviderBudgetTest.php) + @(git ls-files --others --exclude-standard -- app/Ai tests/Unit/Ai/DependencyScheduleTest.php docs/ai/agent-rollout/layer5-composition.md); git -c core.safecrlf=false diff --check -- $paths; if ($LASTEXITCODE) {throw 'diff check failed'}; $exe = php -r "echo PHP_BINARY;"; $list = $paths | Where-Object { $_ -like '*.php' }; foreach ($p in $list) { $result = & $exe -l $p; if ($LASTEXITCODE) { throw "$p $result" } }; Write-Output "$($list.Count) PHP files passed"; $paths

# Final receipt and acceptance test syntax plus session memory whitespace check, passed
php -l app/Ai/Planning/ProcurementReceipt.php
php -l tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php
git -c core.safecrlf=false diff --check -- SESSION_MEMORY.md

# Inspection only, production gate BLOCKED
php scripts/verify_ai_autonomy_release.php
```

### Files in the dynamic discovery follow-up

- Reviewed definitions and lookup in `config/ai_runtime_skills.php` and `app/Ai/Skills/{CapabilityComposition,RuntimeSkillRegistry,RuntimeSkillSelector,RecoveryGraph,RecoveryCondition,RegisterRecoveryCondition,PublishedBom,TransferSource,RxLabRoute,OpticalIntakeSkill}.php`
- Conversation integration in `app/Ai/Conversation/{BatchConversation,FulfilmentDialogue,DialogueDraftDispatcher,WorkflowDialogue}.php` and the existing PO adapter `app/Ai/Planning/ShortageProcurement.php`
- Review controls and checks in `public/js/ai-media-input.js`, `tests-e2e/guided-workflow-smoke.cjs`, `tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php` and `tests/Unit/Ai/DependencyScheduleTest.php`
- This report and `SESSION_MEMORY.md`

### Changed paths across the Layer 5 work

```text
SESSION_MEMORY.md
app/Ai/Adapters/PurchaseBillCommandAdapter.php
app/Ai/Adapters/PurchaseBillPreviewAdapter.php
app/Ai/Adapters/PurchaseOrderCommandAdapter.php
app/Ai/Adapters/SalesOrderCommandAdapter.php
app/Ai/Capabilities/CapabilityDispatcher.php
app/Ai/Capabilities/CapabilityExposurePolicy.php
app/Ai/Contracts/BatchIndustrySkillInterface.php
app/Ai/Conversation/ActiveThreadContextResolver.php
app/Ai/Conversation/BatchConversation.php
app/Ai/Conversation/ConversationTurnRouter.php
app/Ai/Conversation/DialogueDraftDispatcher.php
app/Ai/Conversation/FulfilmentDialogue.php
app/Ai/Conversation/TransactionIntentResolver.php
app/Ai/Conversation/WorkflowDialogue.php
app/Ai/Conversation/WorkflowDialogueAgent.php
app/Ai/Knowledge/BusinessWorkflowPlanner.php
app/Ai/Knowledge/BusinessWorkflowProgress.php
app/Ai/Knowledge/IndustryContextResolver.php
app/Ai/Knowledge/PurchaseDocumentClassifier.php
app/Ai/Multimodal/Services/MediaProcessingOrchestrator.php
app/Ai/Multimodal/Services/MediaProcessingTaskService.php
app/Ai/Multimodal/Services/NormalizedInputBuilder.php
app/Ai/Multimodal/Services/NormalizedInputWorkflowBridge.php
app/Ai/Multimodal/Services/OpticalRegisterSales.php
app/Ai/Planning/BatchDependencies.php
app/Ai/Planning/BatchIntake.php
app/Ai/Planning/DependencySchedule.php
app/Ai/Planning/ProcurementReceipt.php
app/Ai/Planning/PurchaseBillIntake.php
app/Ai/Planning/ShortageProcurement.php
app/Ai/Requirements/PurchaseBillRequirementsProvider.php
app/Ai/Services/ActionApprovalService.php
app/Ai/Services/ActionPreparationService.php
app/Ai/Services/ActionSecurity.php
app/Ai/Services/ApprovedActionExecutor.php
app/Ai/Services/TaskCorrectionService.php
app/Ai/Skills/BatchSourceCheck.php
app/Ai/Skills/CapabilityComposition.php
app/Ai/Skills/IndustryRequirement.php
app/Ai/Skills/OpticalIntakeSkill.php
app/Ai/Skills/OpticalOrderIntake.php
app/Ai/Skills/OpticalPrescription.php
app/Ai/Skills/PublishedBom.php
app/Ai/Skills/RecoveryCondition.php
app/Ai/Skills/RecoveryGraph.php
app/Ai/Skills/RegisterRecoveryCondition.php
app/Ai/Skills/RequirementSkills.php
app/Ai/Skills/RuntimeSkillRegistry.php
app/Ai/Skills/RuntimeSkillSelector.php
app/Ai/Skills/RxLabRoute.php
app/Ai/Skills/StockShortage.php
app/Ai/Skills/TransferSource.php
app/Ai/Tools/PreparePurchaseBill.php
app/Http/Controllers/Api/V1/AiChatController.php
app/Services/Commercial/CommercialPermission.php
config/ai_runtime_skills.php
config/erp_ai.php
docs/ai/agent-rollout/layer5-composition.md
public/js/ai-media-input.js
tests-e2e/guided-workflow-smoke.cjs
tests/Feature/Ai/Commercial/PurchaseBillActionTest.php
tests/Feature/Ai/Knowledge/KnowledgePlannerHardeningTest.php
tests/Feature/Ai/Level4AutonomousWorkflowAcceptanceTest.php
tests/Feature/Ai/Multimodal/MediaProviderBudgetTest.php
tests/Unit/Ai/DependencyScheduleTest.php
tests/Unit/Ai/PurchaseDocumentClassifierTest.php
```
