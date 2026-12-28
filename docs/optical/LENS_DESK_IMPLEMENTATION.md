# Lens Desk implementation plan

**Proposed optical add-on · 26 December 2026 · Reference baseline `main` at `c02f908d`**

Give lens staff a SalePro-style **Create Order** page with one customer, searchable products, a short item list and a running total. Keep **Default** as the existing Fast Order Sheet. Let each operator switch in either direction. All orders remain ordinary ERP sales orders.

**Scope of this document** — design and acceptance criteria only. No feature is enabled. The client call establishes the stock, pricing and intake needs. The layout, preference scope and release sequence below are proposed decisions.

## 1. Operator experience

### Two views, one order history

| Situation | Expected behaviour |
|---|---|
| Module absent, company disabled or non-optical profile | Existing pages and menus stay unchanged. No add-on assets or controls. Deny direct add-on requests. |
| Enabled operator, first visit | Open Default. Show **Order view** with **Default** and **Simple** on the optical sheet. |
| Select Simple | Save the preference for this company and user. Open the compact page. Next ordinary visit to Fast Order Sheet opens Simple. |
| Select Default | Save Default and reopen the original sheet. Keep its batch entry, keyboard controls, print and intake tools. |
| Open an explicit sheet link with intake context | Honour the target without overwriting the saved preference. Never redirect a POST, JSON request, print link or intake action. |
| Unsaved input in either view | Offer **Stay** or **Discard and switch**. Stay preserves input and preference. Allow the operator to finish saving first. Never submit on switch. |
| Preference unavailable | Keep Default accessible through a direct bypass. Show a retry message if saving the preference fails. |

No company-wide forced layout. Switching does not rewrite existing orders, copy drafts between incompatible forms or change another user's choice.

### Simple page sketch

```text
Create Order                                Order view   Default | Simple
Customer [Search by name / phone]    Order date [   ]    Warehouse [   ]
Party order no. [               ]    Remarks [                         ]

Find lens [Code / name / barcode]    Brand [   ]   Type [   ]   Lens [   ]
Source [In-house / Third-party]      Supplier [shown for third-party only]
Quantity [Pair / Right only / Left only]                [More lens details]
Eye       SPH        CYL        AXIS        ADD         Base (blank only)
R         [  ]       [  ]       [   ]       [  ]        [   ]
L         [  ]       [  ]       [   ]       [  ]        [   ]
Pair rate [     ]    Discount [     ]    Line total           [Add lens]

Lens / Rx summary       Source        Qty      Rate      Discount     Net
...                                                       [Edit] [Remove]
                                     Subtotal     Discount     Order total
                              [Clear] [Create Order] [Create & Print Lab]
```

- One customer per order. Add multiple prescriptions without repeating customer details. Keep the customer and warehouse after adding a line. Return focus to search. Confirm clear and removal of populated rows.
- Search within the active company. Reuse Brand → Type → Lens filtering. Clear incompatible selections when parents change. Barcode search requires a unique catalog match. Show coating, diameter and optional lab details on demand.
- Pair shows both eyes. Single shows only the selected eye. Confirm before discarding entered eye values. Use `OpticalSpecNormalizer`, preserve signed values and plano, require AXIS for nonzero CYL. Keep blank base separate from prescription SPH. Highlight errors beside the affected eye.
- Show the price source and stock status beside the selected lens. Show supplier and pending receipt status only for outsourced lines. No payment, posting, accounting or job-work configuration on Create Order.
- Use Enter for field navigation, explicit Add lens and explicit final submission. Keep input on validation failure. Disable repeat submission while saving. Print only after successful creation. Print retries reuse the saved order.
- Use the existing Blade shell, `.comm-bar`, `.desk-filter-card`, `.desk-card-wrapper`, responsive `.table.table-sm`, standard badges and theme tokens. On phones stack header fields and eye inputs. Keep totals readable without horizontal page scrolling. Follow the stock report, general ledger, stock-report.css and zolo-components.css references.

## 2. Add-on boundary

Build under `Modules/LensDesk/` using the existing nwidart module loader and `Modules\\` autoload mapping. Package its provider, routes, middleware, Blade views, JS, CSS, translations, migrations, tests and install instructions together. Publish only module assets under `public/modules/lensdesk/`. Enable through the existing module activator, then opt in individual optical companies. Default off.

**No core edits.** Leave shared routes, providers, sidebar, layout, optical sheet, controllers, scripts, ERP services, existing tables and historical migrations untouched. No copied controller, overridden core view, global CSS, database triggers or replacement accounting logic.

| Add-on component | Integration contract |
|---|---|
| LensDeskServiceProvider | Register module routes and a route-specific Blade composer. On `commercial.optical.order_sheet.index` only, push the module switcher script through the existing `backend.layout.main` scripts stack. Mount beside the existing sheet controls. Never replace the form. |
| View preference | Module-owned GET `/lens-desk/orders/create` and CSRF-protected PUT `/lens-desk/preferences/order-view` accepting only `default` or `simple`. Use named URLs. On an ordinary blank sheet visit, the scoped script may use location.replace after checking preference and restored drafts. Provide a one-visit Default bypass to prevent loops. |
| Simple order adapter | POST `/lens-desk/orders`. Validate company-scoped IDs, prices, Rx and source. Map lines to the existing `OrderLifecycleService::createSale()` contract. Link persisted order items to module metadata in the same transaction. Reuse the existing lab numbering and receipt print paths. |
| Receiving and stock | Module pages for imports, pending receipts and SKU breakdown. Use existing authorized purchase, receipt, production and sales workflows. Show source document links. Derive balances from ERP inventory. |
| Pricing | Module customer price list with customer search and product-specific rates. No edits to the shared customer master screen. |

**First technical check** — prove both switch directions with cached routes/views, browser Back, restored/offline sheet data and disabled JavaScript. Default must remain usable without the script. If safe mounting or draft detection fails, use a module-owned launcher with both links and explicit discard confirmation. Do not silently redirect a populated sheet. Record any missing two-way control as a release blocker.

Use the same web, auth, active, common, company context and shared commercial middleware as `routes/orders.php`. Additionally check module entitlement, `IndustryProfileService::isOptical()`, branch, warehouse, financial year and action permissions on every request. Resolve context server-side. Require sales-index for reading, sales-add for creation and the appropriate purchase, stock, pricing or printing permission for each separate action.

## 3. Lens stock and fulfilment

The client buys blanks for local processing and finished prescription lenses from outside suppliers. Both need stock traceability. Frames are out of scope. Use Job Work DC and GRN only when company-owned material actually leaves for processing.

### A. In-house blanks

1. Import the approved stock master first. Map supplier abbreviations to canonical brands and products. Assign a stable unique SKU per company, brand, product, base, addition and eye. Map each combination to a distinct ERP stock identity. Never merge R and L or infer base from SPH.
2. Reconcile opening quantities and costs by warehouse against a dated physical count. Use the authorized opening stock process once. Do not import the same opening balances again as purchases.
3. For later shipments choose supplier, warehouse, receiving date, invoice/reference and unit. Upload the blank template, review discrepancies and confirm receipt. Show posted movement references and updated stock report totals.
4. At order entry select or confirm the exact blank for each eye. Show required quantity and available balance. Use existing reservation support where verified. Otherwise show outstanding demand separately. Order entry alone must never fabricate an issue.
5. For processed blanks use the existing material issue and finished output workflow. Sell the finished item. Where the same SKU is sold directly, issue once through normal fulfilment. Never deduct a blank at both order entry and sale.

### B. Third-party finished lenses

1. Choose **Third-party** on the order line, select supplier and enter Rx once. Retain supplier brand separately from the resale brand. Allow mixed sourcing across lines. Split an asymmetric pair into two single-eye lines when suppliers differ.
2. Save the order and show **Awaiting receipt** by supplier, order and eye. No stock or payable is created by this status. Open **Receive** to prefill the ordered lens, Rx, outstanding quantity and supplier.
3. Confirm actual quantity, supplier GST bill/reference, purchase cost, receipt date and warehouse. Match the correct purchase line. Use the existing purchase flow for immediate receipt or the existing GRN path when appropriate. `PurchaseReceiptService::receive()` requires a posted active bill in transit. Never receive an already stocked bill again.
4. Only a successful ERP receipt for the matching product, variant/lot, eye and order quantity makes that quantity eligible. A checkbox alone cannot release it. Keep partial balances pending. Quarantine mismatches for review. Link any rebranding to a supported ERP conversion before sale.
5. Allow an authorized user to proceed to normal sale after receipt, including same-day sale. Never auto-invoice. Recheck remaining quantity and reversals under lock. Show receipt and sale references. Use formal returns or reversals for corrections.

**Enforcement limit** — module checks cover module actions. Test direct ERP invoicing, dispatch and other entry routes with unrelated stock available. If existing ERP rules cannot enforce the required receipt link everywhere, block rollout of guaranteed receipt-before-sale. Document the gap and keep the add-on read-only for that step. Never claim global enforcement from a disabled button.

### Upload contracts

Provide downloadable XLSX templates with an example sheet and a separate data sheet. Use one shipment header per upload. Accept a manually selected supplier and receiving date for the entire file.

| Template | Data columns in order | Example row |
|---|---|---|
| Blank lenses | Brand, Product, Base, Addition, Eye, Quantity | LB, Progressive, 2, 1.25, R, 60 |
| Finished Rx lenses | Order ref, Line ref, Brand, Product, Eye, SPH, CYL, AXIS, ADD, Quantity | SO-101, 2, LB, Bifocal, L, -2.00, -0.50, 90, 1.50, 1 |

- Prefer prefilled Receive for individual orders. Finished Rx upload supports bulk reconciliation. Require explicit cost mapping from the approved purchase lines or reviewed cost file. Never use selling price as cost.
- Validate blank base 0–20 against the supplied catalog. Addition 0.75–4.00 in 0.25 steps where applicable. Confirm permitted empty values for single vision. Normalize L/R, decimals and aliases. Reject unknown SKUs, invalid quantities, duplicate rows and ambiguous matches with downloadable row errors.
- Treat imported quantities as pieces only after confirming supplier units. Existing optical sale quantities use 0.5 pair per eye. Verify exact ERP UOM conversion before posting. One right and one left must consume one piece each.
- Preview row count, pieces, matched SKUs, cost and errors. No writes to ERP during preview. Reject formulas and unsupported files. Recheck source records on confirmation. Detect repeat uploads by company, supplier, document reference and normalized content. Lock the import and persist per-document retry keys.
- Test 1,200 pieces and separately 1,200 distinct rows. The inspected later-receipt service caps requests at 500 lines. Use supported partial receipts only after verifying the source document supports them. Display each posted portion and resume only unposted lines. Otherwise stop before posting and request valid source documents. Never split a GST bill automatically.
- Filter stock by warehouse, brand, product, base, addition and eye. Show opening, receipts, issues, closing, available and authorized cost with drill-down. Keep pending orders separate. Reconcile against the standard stock report per warehouse and SKU.

## 4. Customer prices and intake

**Customer prices.** Import the client's common price list and customer exceptions with a reviewed preview. Resolve customer + product rate first, then common rate. A ₹450 pair sold for ₹420 shows ₹30 savings once. A single eye at half the pair rate is ₹210 if approved. Never apply both ₹420 and another ₹30 deduction. Reprice on customer change with confirmation. Restrict manual overrides, record actor and reason, and revalidate server-side before saving. Use ERP decimal, tax and rounding rules.

**Paper and mobile.** Provide a printable blank order form with shop/customer, date, party reference, brand, product, R/L, SPH, CYL, AXIS, ADD, quantity and notes. Reuse the existing optical upload and WhatsApp review queue on main. Populate a draft only. Staff verify customer, eye signs, product, source and price before creation. Mark converted after successful save. A later authenticated mobile customer form can feed the same review process with customer-scoped access. Keep supplier cost and internal sourcing private.

## 5. Module-owned persistence and recovery

All new tables use additive module migrations. Include company_id, timestamps and actor attribution. Scope operational rows by branch and validate warehouse membership. Use stable ERP identifiers, never array position alone.

| Proposed table | Key and purpose |
|---|---|
| lens_desk_settings | Unique company. Enablement and independently gated receiving/import features. |
| lens_desk_preferences | Unique company + user. Order view only. |
| lens_desk_skus | Unique company + normalized optical dimensions and unique company + SKU. ERP product/variant and UOM mapping. |
| lens_desk_order_lines | Company + sales order item + eye. Source, supplier, blank/finished identity and price provenance. |
| lens_desk_receipt_links | Unique allocation per company, receipt line and order eye. Append reversal references. Never store a parallel stock balance. |
| lens_desk_imports / lens_desk_import_rows | Source fingerprint, review state, row errors, retry keys and posted document references. |
| lens_desk_customer_prices | Company, customer, product, effective dates, pair rate and change audit. Reject overlapping active rules. |

Lock affected rows inside transactions. Replaying an identical request returns the original result. Reject changed payloads under the same key. Verify stable per-eye mapping even when products repeat. If mapping fails, roll back the order and links together. Reconcile amendments, cancellations, receipt reversals and partial fulfilment from authoritative documents before each action. Keep private uploads access-controlled and exclude Rx data from logs.

## 6. Delivery and acceptance

| Stage | Ship when these checks pass |
|---|---|
| 0 · Compatibility | Verify module loading, view stack, scoped permissions, order item identity, UOM, stock conversion and receipt enforcement on main. Record unsupported paths. |
| 1 · Optional order page | Default → Simple → Default works after reload. Two users and two companies stay independent. Discard cancellation preserves input. Duplicate clicks create one order. Compare matching single, pair and multi-line orders against Default including Rx, totals, numbering and lab print. |
| 2 · Pricing and blank stock | Validate ₹450/₹420 example, unauthorized overrides, opening reconciliation, bulk preview, duplicate imports, wrong warehouse, insufficient stock and exact L/R consumption. |
| 3 · Outsourced receipts | Test partial, wrong-eye, duplicate, concurrent, reversed and same-day receipts. No sale before confirmed receipt. No duplicate stock, payable or issue. Verify direct ERP paths. |
| 4 · Intake and pilot | Review a handwritten photo and mobile draft. Verify no automatic posting. Pilot one opted-in optical company. Reconcile stock, sales and supplier totals before wider enablement. |

Run module tests plus `OpticalOrderSheetTest`, `OpticalOrderIntakeAutomationTest`, `OpticalProfileIsolationAndProductBoxesTest`, `LabReceiptAndShippingLabelsTest` and `DesignTokensTest` on main. Use Playwright for switching, keyboard and mobile tests. Database tests require `ERP_TEST_MYSQL=1` and disposable `zolo_test_*` schemas only. Verify a disabled installation leaves existing pages and routes working. Reject implementation diffs that modify core files.

**Rollback** — pause new module actions, reconcile open imports and outsourced lines, retain document references and audit history, then disable the company flag. Default remains available. Do not delete orders, reverse stock automatically or drop module data.

**Client inputs before live stock use** — approved brand abbreviations and product list, sample shipment files, dated stock count with cost, supplier bill example, unit conversions, blank-to-finished mapping, common prices and customer exceptions. Confirm single-eye pricing and whether a receipt must block the entire pair. The layout prototype can proceed independently.
