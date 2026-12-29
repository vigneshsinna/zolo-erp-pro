# LensDesk

LensDesk adds a single-customer order form to optical branches. The existing Fast Optical Order Sheet remains the default. Orders use the existing optical sheet controller and commercial lifecycle. The module never posts an invoice on order creation.

## Order entry and billing

The compact order sheet pairs customer with brand, product with type, and rate with discount. Choose Wide columns for the original layout. Focus frees space on small screens.

On screens up to 1440 pixels wide or 820 pixels high, LensDesk opens in Focus for Sales, Delivery Challans, Dues, Lens Stock and both order forms. Use Exit focus or Escape to restore navigation. Bill list opens the register alongside the bill. Wide item tables scroll within the form on phones.

Sales Bill remembers a cashier's explicit GST or Non-GST choice per company and customer in this browser. New customers default to GST. Registration details alone never switch tax off. Check the selected mode before saving. Shipping and delivery extras use the existing Shipping Income account together and the bill note records the split. Use service lines for unrelated charges.

GST delivery needs a company service with code LD-DELIVERY. On first review an operator with product creation permission can enter the accountant-approved SAC, category, group and unit. The ERP calculates tax on one service line. LensDesk allocates its net amount to Shipping Income before posting the voucher. Non-GST bills use the standard shipping field.

The optical sales register and its background request share a connection-local optimizer setting restored after each request. Sales dues batch returns for the visible bills, scoped by company, and group customers by ID. Payment submission stays on the ERP controller. Verify sales dues parity after upstream changes to DueManagementController.

## Enable

1. Deploy the module directory and the LensDesk entry in `modules_statuses.json`. On installations maintaining their own module registry, run `php artisan module:enable LensDesk`.
2. Run `php artisan migrate --path=Modules/LensDesk/migrations` once per ERP database. Refresh any deployment route and Blade caches. JavaScript stays in the module and is included by its views.
3. Sign in as the intended company's administrator or owner. Choose its optical branch, then visit **[LensDesk settings](/lens-desk/settings)** and select **Enable LensDesk**. The company must already use shared commercial orders. No other company is enabled.
4. Open **Selling → Fast Order Sheet → Switch to Simple**. Use **Switch to Default** to return. The preference follows the user within that company. Direct Simple URL is `/lens-desk/orders/create`. Direct Default URL is `/commercial/optical/order-sheet?desk=default`.

The switch requires JavaScript. An offline Default draft takes priority over automatic redirection. Simple keeps a separate session draft for this user, company, branch and year. Return in the same tab to recover it after a reload. Saving or clearing removes the backup. Browser storage can be unavailable. Check history before retrying an interrupted submission.

## History and billing

Both layouts have **Order history**. Search by reference, party order number or customer in the active branch and financial year. **View / edit** shows the saved eye values and change log. A user with sales edit permission can correct powers and notes for an open, unfulfilled order. A reason and amendment date are required. Use **Open in Sales Bill** to review the linked lines. Posting the invoice remains a separate action.

**Focus** expands the work area. Escape exits it. On small laptop displays use **Show details** for the date, warehouse and imported preview, and **All columns** for brand, type, discount and notes.

**GST setup** opens inside Sales. Review the company, customer or product before saving. Setup changes affect the corresponding master. Only an authorized administrator may create a category or first registration. Review the bill again after saving.

When a payment has no matching receivable or a different outstanding balance, the payment dialog lists affected references for accounting review. Keep the payment drawer open. Reconcile the original records before retrying. This check never creates historical journal entries.

The sales and dues registers use a request-scoped MySQL optimizer setting for enabled optical companies. The previous session setting is restored even after an exception.

## Order entry

Select customer, date and warehouse. Search by product name or code, select the lens, then choose Pair, Right only or Left only. Use PL for plano. Enter CYL and AXIS together for a nonzero cylinder. Use **Add lens** for each prescription. Review the list, then **Create Order**. After a network failure check Orders before changing or reloading the form. Retrying the unchanged submission uses the same token.

Catalog prices are per pair. An effective customer rate replaces the catalog rate. A single eye uses half the pair rate. The discount display shows the difference from list. An operator with products-edit may change the rate with a reason. Repricing clears manual overrides after confirmation. The original sheet retains its own existing pricing behaviour.

Photo and WhatsApp intake open the original sheet on installations that already include the optical intake queue. No AI provider is installed by this module. The blank paper form is printable from Simple. The mobile layout is for signed-in staff.

## Stock and prices

Open **Stock & prices**. Use the downloaded XLSX templates. Enter literal values on Data, leaving Example untouched. Preview, review and explicitly confirm. The preview expires after one hour. It is encrypted until confirmation or cleanup on a later preview. Up to 2,000 data rows and 3 MB per upload. Dates use YYYY-MM-DD text.

- **Blank SKU master** maps each combination to a distinct existing ERP product code. Use the approved supplier abbreviations consistently. Base is 0–20. Addition is empty when inapplicable or 0.75–4 in 0.25 increments. Eye is R or L. Mapping alone never creates stock.
- **Customer prices** requires an existing customer ID, existing sale SKU, pair rate and inclusive date range. Overlaps are rejected. Use ERP products for common prices.
- **In-house** records an optional blank per eye. Opening stock, material issues, production conversion, dispatch and sales stay in their existing ERP workflows. The module never automatically deducts a blank.
- **Third-party** records supplier and saved eye references. The queue shows open LensDesk lines without LensDesk receipt links. Check ERP for receipts entered elsewhere. The queue is advisory. Finished uploads use the sales order reference and saved commercial order item ID shown in the queue.
- **Receiving** is off by default. After verifying the site's UOM, order, sales and reversal workflows in staging, an operator with server access can enable it with `php artisan lens-desk:configure COMPANY_ID on --receiving`. The company setting alone does not enable posting. Use a posted supplier bill with quantities still in transit. Require whole pieces, one matching bill line per eye or blank and the selected supplier and warehouse. Each finished eye must convert from half a pair to one base piece. Lot, variant, rebranding and ambiguous matches require manual ERP processing. Confirmed receipt portions use the ERP receipt service within one transaction. Do not split GST bills.
- **Receipt enforcement** applies to outsourced LensDesk eyes when both company switches are on. The module registers GuardedOrders through the Laravel container. An invoice against the order, direct invoice or delivery challan requires the supplier receipt and a posted movement for the exact line, warehouse and date. Other stock of the same SKU cannot substitute. Keep the module and receiving on while orders remain open. Reversed receipts need manual review.
- **Direct invoices** can link automatically to one matching open order for the customer, branch, warehouse, SKU and prescription. For an ambiguous match, missing prescription or mixed order, select the correct order explicitly or separate the lines. Default orders without an outsourced LensDesk line retain their usual rules. Switching layouts preserves the checks on previously saved outsourced orders.

## Fixing a warning

Use **Apply correction** to copy an edited field back to the form, then review and submit again. Some messages need a manual review of the order or supplier bill. For a shortage, **Keep on order** saves the line for later fulfilment without moving stock. **Receive stock** opens the warehouse, supplier, product, quantity, bill and date fields. Choose a pending eye for a prescription. Generic replenishment requires a non-prescription bill line. **Review receipt** validates the delivery. Only **Confirm receipt** posts stock. The original form remains open and posting a receipt never submits a sale.

Sales-index controls read access. Sales-add controls order creation. Purchases-index controls supplier selection. Purchases-edit is also required to receive. Products-edit controls master imports and rate overrides. Warehouse-stock-report controls blank lookup and stock summaries.

## Disable

Reconcile outstanding receipts first. Disable in LensDesk settings or run `php artisan lens-desk:configure COMPANY_ID off`. This preserves ERP documents, preferences and add-on history. Do not roll back tables to disable the feature.

## Verification

Run the dedicated pre/post check on the disposable connection described below. It uses separate bills for unrelated stock and the exact prescription. Each probe rolls back before the next path. Expect HTTP 422 and zero units issued on all three paths before receipt, then HTTP 201 and one piece issued on each after receipt. Missing prescriptions and backdated sales must remain blocked.

```powershell
$env:LENS_DESK_RECEIPT_GATE = '1'
php vendor/bin/phpunit Modules/LensDesk/tests/ReceiptTest.php --filter test_desk_finished
Remove-Item Env:LENS_DESK_RECEIPT_GATE
```

The authenticated Edge test in `tests/authenticated.cjs` creates two real orders. Use a separate disposable full-schema server on 127.0.0.1 port 18092, with the test guard and matching test database in both processes. Use the optical browser fixture from `tests/Browser/Ai/seed-sales-invoice-browser-fixture.php`. Supply its generated test login in ADMIN_USER and ADMIN_PASSWORD. Add an active Lens Gate Customer, give LB-364 a brand and the fixture's pair sale unit, enable LensDesk for this fixture only and leave receiving off. Run `node Modules/LensDesk/tests/authenticated.cjs`. The script verifies the Simple single-eye and Default pair totals and checks the pending queue. It allows only local browser traffic.

For the receiving variant, enable receiving on the disposable fixture only. Set LENS_DESK_TEST_BILL to a new posted supplier bill with one unreceived LB-364 right piece at SPH -2.00, CYL -0.50 and AXIS 90. The same browser test checks correction of a bad bill, confirmation and removal from the pending queue.

Set `ERP_TEST_MYSQL=1`, `ERP_TEST_MYSQL_DATABASE` and `DB_DATABASE` to an isolated disposable `zolo_test_*` schema with the test connection variables. These tests clear the disposable schema. Run from the repository root.

```powershell
php vendor/bin/phpunit Modules/LensDesk/tests --filter test_desk
$fixture = php Modules/LensDesk/tests/render.php
node Modules/LensDesk/tests/browser.cjs $fixture
```

The browser test renders module Blade views in a minimal shell with the real Default sheet script and mocked HTTP responses. Use a pilot company to verify the full authenticated ERP shell, operator permissions, local product mappings and print settings.


## Optical bill cards

In Sales, choose **Bill cards** to switch from the standard draft tabs. Choose **Draft tabs** to switch back. The preference uses the company and user in this browser. The teal panel lists separate ERP drafts and becomes a horizontal strip on narrower screens. Only the selected bill is editable. **Details** reveals the extra fields enabled in Bill Fields, including wearer information. Small screens start with the extra fields collapsed.

**New bill** or F2 carries the current bill date, entry date, series, warehouse and biller into the next blank draft. Check these defaults before saving. Opening an existing draft restores its own values. Customers, delivery, GST and item details remain per bill. Review and save each bill individually. Order-linked bills keep their original lines and references in either view.

For taxable delivery, configure the approved delivery service and map **Delivery income** (freight) to an active revenue leaf in the same company. A missing mapping stops review and offers a link to the mapping screen. No accounts are automatically assigned.

For disposable browser coverage, create a second customer called Second Optical and set LENS_DESK_TEST_CARDS=1. Set LENS_DESK_TEST_DELIVERY=1 only after configuring the test company's delivery service and shipping income mapping. The latter creates a real test sale, opens the invoice and checks dues. Use a fresh test company with enough free draft slots.
