# R21 / R22 — Complete actual Copilot transaction review UI

## Goal

Keep the six-stage progress card that now works in the user's screenshot. Replace the purchase-oriented generic review beneath it with a transaction-specific, editable, optical-aware review that shows confirmed values and all real blockers. Implement in the served `/ai` workspace, not a demo, an unused JS component or a new chat page.

## 1. Existing files and wiring

| File | Required change |
|---|---|
| `public/js/ai-media-input.js` | Replace `renderClarificationView`, align `renderProposalView`, edit and booked views; use common workflow envelope and line-level patch; fix titles, party labels, metadata, controls and continuation |
| `public/js/ai-master-create.js` | Shared dependent master UX and one parent continuation callback |
| `public/js/ai-media-progress.js` | Synchronize progress state with current parent review, see file 05 |
| `resources/views/backend/ai/workspace.blade.php` | Mount actual renderer, order scripts, version assets, ensure original Send and restored conversation use same renderer |
| `public/css/pages/ai-workspace.css` | Responsive layout, readable table, mobile cards, action footer, semantic statuses, accessibility |
| `app/Ai/Services/ClarificationResponseBuilder.php` | Complete optical/line/header draft projection; exact quantities/rates/UOM, provenance, unknown not zero |
| Existing optical workspace and conversation JS | Reuse verified components if present; inspect actual names and avoid second renderer |

Proposed reusable components: `WorkflowReviewCard`, `OpticalLineGrid`, `RequirementEditor`, `SourceDocumentPanel`, `ReviewTotals`, `WorkflowActionFooter`. Implement using existing JS/Blade/CSS and design tokens; names are illustrative. Do not introduce a new frontend framework just for this work. Existing permissions and CSRF headers preserved.

## 2. Desktop wireframe (actual target, sample values from displayed screenshot only)

```text
┌──────────────────────────────────────────────────────────────────────────────────┐
│ zoloERP Copilot                                     AI engine | Credits | Usage │
├──────────────────────────────────────────────────────────────────────────────────┤
│ Preparing your sales invoice                       Input required  [Hide steps] │
│ ✓ Uploaded  ✓ Optimized  ✓ Extracted  ✓ Resolved candidates                      │
│ ! Confirm transaction details    ○ Validated preview                            │
├──────────────────────────────────────────────────────────────────────────────────┤
│ SALES INVOICE REVIEW                 Direct sale     [View source] [Save draft] │
│ ✓ Customer created and linked: VASUNDRA OPTICALS                       [Change]  │
│ [Confirmed details]                      [Remaining fields • server count]      │
│ Customer: VASUNDRA OPTICALS              Dispatch warehouse [Select…        v]  │
│ Source reference: 101727117              Date [existing verified value     ]    │
│ Sales order: Not required (direct)       Tax context [review relevant facts]     │
│ Source ownership: [actual determination]  Payment terms [if applicable      ]    │
├──────────────────────────────────────────────────────────────────────────────────┤
│ Lens lines                                      [Source document] [Add line]    │
│ Eye  Product / code              SPH CYL AXIS ADD DIA UOM Qty Rate     Stock    │
│ [?]  NO BLU Clear… / LB-364      [?] [?] [?]  [?] [?] [v]  1  [—   ]   Pending   │
│ [?]  NO BLU Clear… / LB-364      [?] [?] [?]  [?] [?] [v]  1  [—   ]   Pending   │
│      [Resolve lens] [Show source evidence] [Expand row] [Remove with confirm]    │
├──────────────────────────────────────────────────────────────────────────────────┤
│ Source totals (extracted, unverified)    ERP totals (not calculated yet)         │
│ Warnings / differences / current pending checks                                  │
│ [Save details]                   [Generate preview — disabled until ready]        │
└──────────────────────────────────────────────────────────────────────────────────┘
```

`[?]` means unknown or not yet verified, not a literal value. Exact source Rx values are unavailable in this review. The actual server decides whether SPH/CYL/AXIS/ADD/DIA/eye and per-line UOM are applicable, optional, already resolved or missing. No dummy fields or fake customer ID. Source reference is not official new invoice number. Direct route only when confirmed. This wireframe is a layout specification, not proof of current UI.

### Review-ready state

```text
Sales Invoice Review  |  Ready for approval  |  Version 5  |  Validated at …
Customer, warehouse, actual transaction route, current document dates and reference
Lens rows: resolved identities + confirmed specifications + quantities / units / rates
Stock outcome, taxable value, GST breakdown, discount, freight, charges, rounding
Source totals vs ERP-calculated totals (different meaning if resale reference)
Financial and inventory impact from authoritative preview, not guessed
[Edit details] [Reject]                         [Approve & create sales invoice]
```

Approval is separate from dependent master approval. After click, disable repeated action and show actual execution state; success shows verified invoice number/resource ID, safe view/print link and receipt. Timeout after commit shows reconciliation state, not create again.

## 3. Transaction-specific labels and fields

| Action | Title | Party / warehouse | Commercial fields |
|---|---|---|---|
| `purchase_order.create.v1` | Purchase Order Review | Supplier / receiving warehouse | Order date, agreed cost, purchase UOM, terms, optional quotation |
| `purchase_bill.create.v1` | Purchase Bill Review | Supplier / receiving warehouse | Supplier invoice number/date, direct or PO/GRN-linked, receipt status, purchase cost |
| `sales_order.create.v1` | Sales Order Review | Customer/dealer / dispatch warehouse | Selling rate, sale UOM, requested delivery, optional quotation/reference |
| `sales_invoice.create.v1` | Sales Invoice Review | Customer/dealer / dispatch warehouse | Selling price, direct or SO/DC-linked, source reference, dispatch facts, payment terms |
| Quotation/GRN/DC and service actions | Actual registered title | Direction-specific | Only applicable fields, required evidence and approved domain route |

Use canonical verified action key for header, form, source ownership, labels, line editor, preview, approval and receipt. Never infer direction from generic `bill` or CSS. No purchase-cost labels for sales. Do not show supplier name as a confirmed customer. A supplier invoice used as resale reference must display original supplier separately from selected dealer and keep purchase cost distinct from selling price. Do not blindly copy original document number or invoice date into new invoice fields; maintain source metadata separately. Unknown or conflicting action: explicit clarification, not generic approval.

## 4. Missing-details interaction

- Top summary shows `n details required` only from canonical current evaluation; separate pending validation/check state from missing input. If no blockers but not ready, show specific reason and recovery action. Do not display `0 required` plus an unusable Submit button.
- Show confirmed fields compactly, editable where authorized. Resolve missing fields grouped as party, warehouse, invoice/source route, lines, pricing, tax, terms. All current blockers in one panel; no need to ask a question per field. Collapse confirmed groups. A master creation event updates same card and focuses next relevant unresolved group without losing draft.
- Header inputs and per-line controls generated by actual requirement descriptors and action/profile policy. Entity picker supports search, eligible choices, select existing, create if permitted, and clear/change. Candidate lists exact optical attributes, UOM, authorized stock and price source; no unrelated cotton or linen suggestions for a lens query. Empty result → clear reason, search correction or separately governed creation.
- Provide `Save details` for partial valid changes. `Generate preview` enabled only when server confirms readiness and no unsaved invalid edits. Users must not need to fill optional fields to proceed. Show validation reasons inline and accessible summary. If UI gets malformed state, provide Reload latest details; never silently empty array or fake ready.
- Preserve original attachment and source viewer through every response. Authorized private preview only, no raw storage URL. Provide side-by-side evidence on desktop, drawer on mobile, page/line highlight only if real evidence coordinates exist. Display extracted versus user-corrected versus ERP-default values distinctly. Source data is never automatically authoritative.

## 5. Optical line editor

- One stable row per source `client_line_id`, even if both eyes share family/product code. Display product family, exact SKU/variant and applicable optical attributes (eye/LR, SPH, CYL, AXIS, ADD, base, DIA, material/index/coating from existing contract), quantity, transaction-specific UOM/rate, discount and applicable charges. Do not invent stock dimension or prescription conversions. Use `OpticalSchemaFragment`, `OpticalSpecNormalizer`, `OpticalCatalogService` and scoped stock reads. Product identity separate from Rx metadata. If values are not applicable hide or label N/A; if missing show unresolved, never zero or assumed eye. No autonomous clinical judgment.
- Each row can expand to field details and source evidence. Exact power and sign preserved as decimal strings. Product selection must validate specification/variant; changing power requires re-resolution if identity depends on it. Keep rate basis and sale/purchase unit separate. Stock availability shows authorized warehouse, current as-of and state; no automatic transfer or allocation while browsing. If no stock, offer governed transfer/backorder/procurement only when supported, never wrong-power substitution.
- Add/remove/replace line explicitly; preserve existing attributes when editing quantity, price or UOM. Use stable IDs and field PATCH contract from file 04. Do not reconstruct a narrow replacement array. Track edits by row and field. Do not render raw model text into HTML; use text APIs/escaping. No PII in browser telemetry.

## 6. Responsive layout and UX details

Use existing zoloERP purple accent/design tokens, neutral surfaces, consistent type sizes, accessible contrast and focus rings. At desktop width use a centered readable chat/progress card and wider transaction card; reduce excessive blank vertical space. At narrow widths stack source/confirmed and missing panel; optical grid scrolls within its own container or becomes expandable per-row cards, never entire-page horizontal overflow. Keep action footer visible without covering input/composer; test sidebar collapse, 100% browser zoom, keyboard navigation and mobile width 360–390px. Use ARIA live status for changing stage, labelled controls, focus after errors, reduced motion support, no simulated percentage or fake completion time. Existing source docs and results remain visible after refresh. Preserve text chat/voice/attachment features.

## 7. Acceptance checklist

- [ ] Actual `/ai` page after customer creation shows next requirements and correct Sales Invoice Review title; no generic purchase-centric fallback.
- [ ] Confirmed customer and both original optical rows remain visible; true source values shown and missing fields not invented.
- [ ] Warehouse selector, line-level selling price, unit and applicable tax controls work through real APIs. Approved defaults need not be re-entered.
- [ ] Edit one field, other optical values persist in server slots and final sealed payload. Source totals not mislabeled as authoritative.
- [ ] Source viewer and review actions accessible; mobile layout and keyboard tests pass.
- [ ] Browser refresh/cross-tab state current; no duplicated cards or extraction.
- [ ] No invoice is posted before explicit separate approval; one verified receipt after approval.
- [ ] Capture actual desktop/mobile screenshots, served asset hash, network requests and browser test report (file 06). Mockup or string assertions alone are not acceptance.
