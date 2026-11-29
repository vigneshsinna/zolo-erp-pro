# R23 / R25 — Lossless corrections and intelligent business requirements

## 1. Confirmed defects and boundaries

`ai-media-input.js` rebuilds `items` with only client_line_id, product ID/name/query, qty, net_unit_cost and net_unit_price. It uses `parseFloat(...) || 1` and `|| 0`. `ClarificationResponseBuilder` projects a narrow line and computes illustrative totals with float arithmetic and zero tax. This can misrepresent incomplete drafts and risk loss of optical attributes, source links, UOM, discounts and provenance when replacing rows. `SalesOrderRequirementsProvider` declares selling rate and sale unit optional because master defaults may exist; a missing verified default still needs a blocker before posting. `CommercialActionRequirementsProvider` reuses sales order fields for multiple commercial documents; ensure requirements and final action-specific validation agree. Do not assert missing tax/UOM/rate from screenshot alone: derive actual requirements from authorized ERP.

## 2. Stable field-level correction API

Reuse `PATCH /workflow-tasks/{id}/inputs`, `TaskCorrectionService`, existing task locking/revision and canonical payload machinery. Standardize correction paths using existing stable line-ID format and whitelist. Proposed request, adapt to actual schema:

```json
{
  "expected_revision": 4,
  "client_request_id": "unique-operation-id",
  "corrections": [
    {"field":"warehouse_id","value":21,"confirmation":"user_selected"},
    {"field":"items[line-1].net_unit_price","value":"250.00","confirmation":"user_selected"},
    {"field":"items[line-2].sale_unit_id","value":3,"confirmation":"user_selected"}
  ]
}
```

Values illustrative. Corrections are intent, not authorization. Never let client set actor/company/FY, task status, approvals, verified provenance, source identity or immutable receipts. Server assigns actual source and provenance. Accept only action/profile-appropriate typed fields, bounded lengths and arrays, valid stable IDs, validated decimal strings and explicitly allowed null/clear semantics. Reject duplicate paths/conflicting changes, unknown item, unsupported nested fields and malformed values. No positional array indices that can target wrong row after deletion. A blank field remains missing; explicit zero only valid under domain policy. Preserve zeros and negative power signs. No JS floating-point arithmetic for final money/tax/quantity. Browser may display clearly labeled approximate arithmetic only where useful; authoritative totals always come from ERP.

### Add/remove rows and concurrency

Add explicit typed `add_line`, `remove_line` and `replace_product` operations (proposed; may reuse existing command format) with unique server-validated stable ID, expected revision and action-specific schema. Never delete an extracted row silently; show excluded source evidence and reason. Do not edit an already posted line via draft patch. Server locks scoped task or uses CAS and merges only specified fields; preserves all unchanged data including optical_spec/native fields, purchase/sale unit, variant/batch, source PO/GRN/SO/DC and line IDs, provenance, taxes and discounts. Atomic batch: structural invalidity rejects without partial application; valid incomplete fields may persist as draft with explicit blockers. Replay operation key with same payload returns current result, changed payload conflict. Reject stale expected revision; no blind retry. Compare before/after and only increment for actual change; any material change invalidates prior approval and dependent previews. Update source state hash and proposal version through existing service. Recompute only relevant deterministic checks; never mutate sealed payload directly.

### Dependency invalidation

| Correction | Required re-evaluation |
|---|---|
| Customer/supplier | Tax registration, rate list/terms, credit, source ownership, linked document eligibility |
| Warehouse | Branch permissions, exact stock, tax registration and fulfillment route |
| Product or optical spec | Exact SKU/variant, family applicability, sale/purchase UOM, price source, tax category, source line |
| Quantity / unit | Conversion, availability, source remaining, rate basis, tiers, totals |
| Rate / discount / freight / service charge | Approved pricing, margin/override policy, tax and total |
| Tax facts / date | Fiscal period, applicable effective tax and registration rules |
| Source link / transaction route | Source direction, physical receipt/dispatch evidence, remaining and duplication gates |

Changing product may invalidate prior product-specific defaults, not erase confirmed unrelated user inputs. Mark incompatible old values as needing review instead of silently applying them to another SKU. Material identity changes require re-resolution. Distinguish lens stock identity from prescription attributes. Optical clinical suitability must be confirmed by qualified personnel, not inferred by AI.

## 3. Consolidated requirements evaluation

Extend `ActionRequirementsRegistry`, action-specific providers and evaluator, not a separate UI list. Evaluate in stages: identify route → resolve entities and applicable item specifications → resolve authoritative defaults → evaluate conditional fields → run deterministic pending checks → preview. Return all current actionable blockers plus dependency-based pending checks. Do not ask for downstream facts until meaningful (e.g., stock depends on chosen warehouse), but show clear reason. Requirements must be consistent with final `CreatePurchaseOrderInputSchema`, `CreatePurchaseBillInputSchema`, `CreateSalesOrderInputSchema`, `CommercialDocumentInputSchema`, `OpticalSchemaFragment` and domain rules. A final validation error maps back to a stable editable field or a typed domain exception with recovery, not a dead end.

| Area | Default allowed only when | Otherwise |
|---|---|---|
| Warehouse | Exactly one eligible warehouse and approved policy/branch context | Show eligible picker; no unauthorized default |
| Customer/supplier | Exact verified selection/receipt | Ask selection or governed master creation |
| Product | Exact verified SKU/variant/optical signature | Show specific candidates or create separately; no irrelevant fallback |
| Quantity | Confirmed source/user value or reviewed explicit default for that operation | Ask; no fallback 1 |
| UOM | Valid product-specific transaction unit and conversion | Ask per-line; no assumed piece/pair/box factor |
| Selling price | Valid current authorized rate list/master or confirmed agreed price | Ask; never copy supplier invoice cost as selling price |
| Purchase cost | Valid supplier/agreed rate or supported domain zero policy | Ask; no default zero |
| Tax | Current verified registration, place of supply, item tax classification and engine policy | Ask missing facts; do not ask user to invent tax rate |
| Payment | Actual terms or reviewed default; actual receipt independently verified | Distinguish invoice from payment; no automatic paid status |
| Date/reference | Appropriate confirmed transaction date/reference, source metadata separate | Ask when unclear; no reuse of supplier invoice number as new sales number |

Show provenance (`source_extracted`, `user_confirmed`, `verified_master`, `policy_default`, `unresolved`) with actual authority and timestamp. A source extraction can be uncertain; low confidence fields require user confirmation or manual entry. Deterministic validations and field corrections never call the LLM or debit model credits. Free-form ambiguity can use approved model gateway, bounded and metered; returned fields still candidates and require validation.

## 4. Direct and linked commercial routes

- Purchase bill: direct receipt + bill when actual receipt verified and domain supports; PO/GRN linked only if provided/required by approved policy; invoice-before-receipt uses supported non-receipt route or hold draft. No fake PO/GRN.
- Sales invoice: direct stock/service sale or SO/DC-linked; do not require SO or quotation for direct route. Verify physical stock effects and avoid duplicate issue when settling dispatch. Original purchase image as resale reference requires explicit direction decision and distinct customer/rate/tax verification.
- GST/non-GST: derive treatment from authoritative tax engine and legally relevant facts; registered/unregistered is not synonymous with taxable/non-taxable. Do not implement tax rates in prompt or UI. Expose approved override permissions/reason only where supported. Use current fiscal policy; unsupported route remains blocked.
- Service purchase/sale: no physical stock; expense-only AP and cross-registration transfers remain unavailable unless authoritative reviewed implementation exists. No dummy lens or hidden stock adjustment.

## 5. Draft vs authoritative preview

`ClarificationResponseBuilder` should return safe full draft view including applicable optical values and source evidence, but avoid representing `qty*rate`, zero tax and subtotal as validated totals. Use `totals:null` or typed `unvalidated` when inputs unresolved. Keep extracted source totals separate, labeled unverified. For resale reference, source purchase amounts are not expected to match new selling amounts. Only actual domain preview after readiness supplies authoritative stock, GST, pricing, discount, freight, charges, rounding and accounting effects. If preview rejects, convert failures into field/domain blockers and show next action. Do not show approval until proposal version valid. Recheck source state, tax, stock, identity and permission at approved execution.

## 6. Acceptance cases

| ID | Scenario | Expected |
|---|---|---|
| C01 | Edit only rate on second of two same-code lens rows | First row and both optical specs unchanged |
| C02 | Zero SPH, negative CYL, missing axis | Zero/sign preserved; missing remains null |
| C03 | Blank/invalid/zero qty or rate | Invalid remains blocked; explicit zero per policy only |
| C04 | Change sale unit PCS to PRS | Verified conversion and pricing basis; no assumed factor |
| C05 | Change product or power | Identity re-resolved; incompatible defaults flagged |
| C06 | Add/remove row and then edit existing row | Stable ID targets correct row; evidence retained |
| C07 | Stale revision and replay correction | No overwrite; same operation not applied twice |
| C08 | Inject authority, unknown optical field or other task's line | Rejected without mutation |
| C09 | Missing rate with valid master default / no default | Verified source or actionable price field |
| C10 | Resale reference purchase cost present | Selling price independently resolved; no accidental copy |
| C11 | Multiple eligible warehouses / only one | Ask or approved verified default |
| C12 | Change GST facts, date or registration | Authoritative recompute; no guessed tax |
| C13 | Source doc is optional / mismatched linked doc | Direct route works; wrong explicit link fails closed |
| C14 | Source/ERP totals differ | Correct labels and reason; no unvalidated total as final |
| C15 | Edit after financial preview | Old approval invalidated, new exact version required |
| C16 | Non-optical transaction | No Rx fields exposed, legacy behavior preserved |
| C17 | Deterministic field correction and validation | Zero new provider invocations or credit charge |
| C18 | Concurrent last-stock sales | Existing authoritative transaction guard prevents invalid posting |

Compare original extraction, persisted slots, proposal hash, posted document and stock/ledger. Use exact domain fixture expectations independently reviewed by Finance/Operations. No mock-only assertions of final effects.
