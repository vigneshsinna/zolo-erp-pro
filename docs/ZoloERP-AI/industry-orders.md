# WhatsApp orders for FMCG distributors

This pilot uses a shared order engine and a company-specific skill. It is disabled by default. Only the FMCG distribution and route distribution profiles have a registered skill. The optical intake, register and lab workflows keep their existing entry points.

## Operator walkthrough

1. A known customer sends a new order to a mapped WhatsApp business number. For example, “Please bill 2 cases of 24 Pepsi 500 ml, 6 bars Milk chocolate 40 g and 4 Lime soap 75 g on credit.”
2. Open **Copilot → WhatsApp orders** at `/ai/orders`. Compare the message, original image or voice note with the result of **Read order with AI**. Confirm that this is a new order, check for duplicate requests and verify credit terms. The reader accepts credit or unspecified payment terms. Confirm unspecified terms with the customer. Correct the item names, quantities and units. Dismiss and handle manually if lines are missing or extra.
3. Select **Check stock, credit and GST**. The skill resolves active names, SKUs and visible aliases, checks pack factors, combines repeated products and verifies available base quantities against the warehouse ledger. It checks batch reservations and suggests unexpired stock in earliest-expiry order. The ERP supplies all prices, tax, outstanding amounts and credit terms. A zero credit limit means no limit in the ERP. Review does not reserve or issue stock.
4. **Approve and post** rechecks the review, actor, financial year and ERP data. If anything changed, edit and check again. The existing sales action posts the invoice, inventory issue, journal and open receivable. The mixed test uses synthetic prices and tax fixtures. It issues 48 bottles, 6 chocolate bars across two batches and 4 soaps for ₹1,276 including ₹116 test tax. These figures are test inputs only.
5. Open **View invoice PDF** and confirm the customer, amount and recipient. With customer permission, use **Send PDF** within 24 hours of the incoming order. The server rechecks the linked customer number and posted sale. History distinguishes provider acceptance from delivery or read confirmation.

If posting is interrupted, use **Check posting receipt**. This only looks for a completed ERP sale. Reconcile other outcomes in the action review center before doing anything else. For a failed, unknown or stuck dispatch, check WhatsApp and the posted invoice manually. Never create another invoice to fix delivery. No background resend runs.

## Enable one test branch

- Apply `database/migrations/2026_12_30_130000_create_ai_industry_orders.php` through the normal Laravel migration process. Keep the application encryption key available. The order table encrypts the sender, message, extraction and review. Include this table in access, retention and backup policies. Attachments are fetched on demand.
- Use an active company with profile `fmcg` and subtype `distribution` or `route_distribution`, an active branch, matching warehouse, open fiscal year and WhatsApp capability. Enable batch expiry for batch stock. Configure GST registrations, product HSN and tax categories, customer tax profiles, credit limits, days, inventory, accounting and product unit conversions first.
- Verify existing commercial, compliance, AI, multimodal, action foundation and execution switches and company write access. Review shared settings before changing them as other tenants can depend on them. Set up an approved perception provider, quotas, shared cache and audio transcoder. Each staff-initiated read uses the approved model gateway. The inbox also limits daily read attempts per company, resetting at UTC midnight.
- Restrict staff to authorized branches and warehouses. The inbox requires AI, sales view and create, stock summary, outstanding receivables and sales invoice tool access. Approval requires the reviewing user to have action approval access. Dispatch requires `documents-dispatch`. Each customer needs a unique active `wa_number` in the company, with country code and digits only, optionally prefixed by +.
- Set the following in the deployment secret store. Replace all example IDs, credentials and the Graph version with values for the test app. The outer JSON key is Meta’s **phone number ID**, separate from the customer number. Use a dedicated test number. Keep production and optical callbacks unchanged.

```dotenv
AI_INDUSTRY_ORDERS_ENABLED=true
AI_ORDER_CHANNELS='{"654321":{"company_id":1,"branch_id":2,"warehouse_id":3}}'
AI_ORDER_DAILY_READS=100
AI_ORDER_APP_SECRET=<app-secret>
AI_ORDER_VERIFY_TOKEN=<verification-token>
AI_ORDER_ACCESS_TOKEN=<server-access-token>
AI_ORDER_GRAPH_VERSION=v22.0
```

Refresh Laravel configuration. Configure GET verification and signed POST message events at `/api/v1/orders/whatsapp/webhook`. Unknown channels, unmatched or ambiguous customers, unsupported profiles and stale inbound messages are ignored. A repeated provider message ID on the same channel creates one record. Distinct messages with the same text can still be separate orders. No webhook can initiate model usage, posting or dispatch.

## Scope and rollout

- Each message represents one order of up to 50 lines. Inputs include text, JPEG or PNG, and supported OGG, MP3 or WAV audio. The media cap is 5 MiB. Voice normalization uses a 120 second limit.
- The initial skill uses whole quantities, standard products, tax-exclusive base-unit list prices and credit sales. Use manual billing for cash, partial fulfillment, ambiguous requests, special pricing, promotions, variants, serialized goods or credit overrides. There is no automatic customer clarification or out-of-window template.
- Run `tests/Feature/Ai/Commercial/IndustryOrderTest.php` with the AI PHPUnit configuration on a migrated and seeded disposable MySQL database. The fixture guard requires an explicit matching `zolo_test_*` database and `ERP_TEST_MYSQL=1`. Use a separate company test configuration for optical tests that create their own schema. Provider and WhatsApp HTTP are mocked in the distributor tests.
- Before enabling live orders, test a consented sandbox number, actual model extraction, recipient and delivery callbacks, concurrent stock changes and representative GST invoices with the business. To disable, set `AI_INDUSTRY_ORDERS_ENABLED=false` and refresh configuration. This stops inbox access and webhook handling. Preserve receipts and reconcile pending orders and messages.

## Adding another industry

Implement `App\Ai\Orders\IndustryOrderSkill` and register its class by profile and subtype in `config/industry_orders.php`. The skill supplies extraction instructions and converts reviewed lines to ERP-priced invoice items plus stock evidence. Keep identity, access checks, credit, GST, approval, posting, deduplication and PDF dispatch in the shared engine. Add profile isolation and posting tests before mapping a number. Industries with different order fields or posting actions need additional adapters.
