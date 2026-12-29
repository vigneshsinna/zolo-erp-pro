# Required skills for Layer 5B

A skill describes how to handle a business request. A capability is a specific operation the server can offer. A requirement is a fact or approval needed to proceed. A single skill can use multiple capabilities. No separate AI agent is needed for each row below.

## Runtime coverage

These are functional requirements. Names in backticks are branch references. Verify the operations allowed by each entry before reuse. A review skill alone confers no write permission.

| Skill needed | Input and expected result | When blocked | Starting point |
|---|---|---|---|
| Document intake | Upload → numbered rows with source references and uncertainty | Ask about unreadable cells only | `document-intake`, MediaProcessingOrchestrator |
| Intent and follow-up | Message and active question → scoped goal or correction | Clarify the target if several are possible | RuntimeSkillSelector, `guided-clarification` |
| Industry selection | Authenticated context → applicable profile, subtype, branch role and revision | Withhold unavailable specialist operations | IndustryContextResolver |
| Requirement lookup | Goal and verified facts → missing fields, conditions and allowed providers | Explain unsupported requirements | `requirements-*`, RequirementSkills |
| Exact lookup | Scoped identifiers → verified records or candidates | Ask before resolving ambiguity | `exact-read` |
| Customer and supplier resolution | Party data → verified ID or reviewed creation proposal | Collect required fields inline. Quick creation needs policy and explicit choice | `customer-master-setup`, DependentMasterOrchestrator |
| Product resolution | Description and attributes → product ID or proposed master | Confirm ambiguous variants and missing fields | BatchDependencies, product master actions |
| Optical intake | Lens description and eye-specific values → validated variant and fulfilment route | Clarify unclear sign, power or eye. Never infer a prescription | OpticalIntakeSkill, `optical-review`, `optical-register-sales` |
| Stock and fulfilment | Branch, warehouse, variant and total demand → availability and permitted routes | Ask about shortage or wait for fulfilment | `inventory-review`, ERP inventory services |
| Sales preparation | Resolved parties, lines and applicable business requirements → requested order or invoice draft | List unmet conditions for that document | `workflow`, sales requirements and readiness checks |
| Purchase preparation | Supplier, lines, document reference and policy → purchase bill draft or PO prerequisite | Ask for a PO only where required | `purchase-review`, purchase requirements. Reserve `po-prepare` for a PO |
| Tax and duplicate checks | Current draft and scoped records → validated totals and duplicate status | Surface conflicts for resolution | `gst-review`, deterministic ERP checks |
| Batch correction and recovery | Row IDs, revision and receipts → updated dependencies and row outcomes | Reconcile uncertain writes before retry | BatchIntake, BatchConversation, PlanCheckpointService |

The last row describes behaviour scheduled by 5C. Approval, execution and receipt verification stay server-side. Do not expose them as free-form model tools.

## How 5B finds the right skills

1. Resolve trusted context from the server. A word such as “lens” in a spreadsheet cannot enable the optical module.
2. Select the requested result and operation, such as prepare sales invoice. Filter registered capabilities by company settings, industry, branch role, channel, feature flags and actor permissions.
3. Combine shared requirements with applicable industry conditions. Preserve mandatory ERP checks. Reject conflicting definitions for review.
4. Match each missing input to an approved output type. Prefer an existing verified fact, then an exact lookup, then clarification or an authorised draft. Return only relevant choices to 5A.
5. Stop expansion on a repeated dependency, missing provider or planning limit. Ask for a business decision only when the user can resolve it.

### Example of a proposed requirement record

Illustrative data for a PHP adapter. Map it to the existing registry schema before use. The labels below are descriptive, not callable operation IDs.

```json
{
  "goal": "prepare_sales_invoice",
  "version": 1,
  "scope": {"industry": "optical", "line_type": "stock_lens"},
  "requires": ["verified_customer_id", "verified_lens_variant_id", "quantity"],
  "provides": ["invoice_draft"],
  "missing_input": {
    "verified_customer_id": ["lookup_customer", "propose_customer_if_permitted"],
    "verified_lens_variant_id": ["lookup_variant", "propose_variant_if_permitted"]
  },
  "checks": ["current_scope", "fulfilment_eligibility", "pricing", "tax", "readiness"]
}
```

Record the owner, version, source, applicable conditions, input types, output evidence, permission references and test cases for every definition. Bind provider labels to reviewed catalogue entries. Keep customer data and live stock outside the definitions.

**Extension test** — A new industry should be able to reuse party resolution, stock checks and document preparation by registering its own conditional requirements and approved providers. The scheduler should contain no optical-specific branching.
