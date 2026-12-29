# Global UI v2 review

Branch `redesign/global-ui-v2` is local for client review. The baseline includes the deployed Fast Order Sheet cost controls and small-screen Focus changes from PRs 63 and 64. Open [the comparison gallery](ui-review/index.html) from a local checkout. It uses fixture data and links to full-size screenshots. Visual guidance came from the supplied screenshots and text brief.

## Coverage

The [route inventory](ui-route-inventory.csv) classifies 1,415 routes, including 604 GET screen or data candidates, 225 API entries, 570 actions and 16 possible outputs. The [view inventory](ui-view-inventory.csv) records 413 baseline Blade files, layout use, controls and potential style debt. These static counts include fragments and data endpoints. They do not establish that every route renders correctly.

| Scope | Work |
| --- | --- |
| Shared ERP | 238 baseline views directly extend backend.layout.main. Shared changes cover the navigation rail, header, skip link, compact mode, command bars, typography, buttons, inputs, neutral table headers, focus, totals and dark-mode adjustments. |
| Sales Billing | Less/More detail, summary of source amounts and reviewed GST components, keyboard dismissal and preservation of hidden field values. |
| Fast Order Sheet | Layout dialog with customer, product and note widths, density, reset, pinned identifiers and grouped order stripes. Existing draft and cost logic retained. |
| Dashboard and products | Dashboard styling, revenue label in place of a fixed growth figure, fallback labels and product command controls. |
| Additional entry points | Screen styles connected to authentication, company selection and setup, developer shell, errors, warranty verification, charts, forms and Manufacturing layout. |
| Unchanged outputs | Invoice and receipt templates, PDFs and business services. Installer, vendor translation, public QR menu and standalone output views require separate review. |

## Verification

- `npm run production` compiled CSS and staged syntax-checked JS and fonts under storage/app/ui-build. The legacy Mix minifier could not parse modern JS, so the three staged scripts are copied intact and were verified against source. Blade serves versioned public files. No separate TypeScript or lint task was used.
- `php artisan view:cache` succeeded in isolated storage. `php vendor/bin/phpunit tests/Unit/DesignTokensTest.php` passed four tests. `git diff --check` passed with a line-ending warning for session memory.
- `node tests/Browser/global-ui.cjs` passed in Edge. All 13 pages returned 200 and passed width checks at 390, 768, 1024, 1280, 1366, 1440, 1600 and 1920px. Pages included Sales, Fast Order Sheet, Products, Purchases, Dues, Lens stock, Dashboard, General Ledger, Stock Report, General Settings, AI, Expenses and Quotations. Extra permissions for Stock Report, Expenses and Quotations were granted only to the fixture. Checks include bill field preservation, Escape, density and width persistence, Ctrl+D, ₹450 at 12% yielding ₹504, menu search and collapsed rail width.
- LensDesk browser checks covered mode switching, draft protection, editing, payload and mobile width. The authenticated LensDesk flow exercised linked billing, pending orders and history. A delivery fixture initially returned HTTP 422. The classified delivery and mapping checks below supersede that failure.
- Gallery smoke check decoded 18 screenshots and exercised the example dialog and dark switch at 390px. Screenshots are representative desktop states. Width testing allows internal grid scrolling.

## Reproduction and release checks

Use a disposable LensDesk-enabled fixture with ERP_TEST_MYSQL=1, a zolo_test_ database and local server at 127.0.0.1:18092 using the same database. Set ADMIN_USER and ADMIN_PASSWORD to the temporary br_opt_ fixture account with access to the listed screens. Use isolated session and view storage. Run the read-only global UI check before the authenticated LensDesk workflow. Never run fixture writes against development or production data.

Before merging, review the gallery with the client. For other profiles, review representative posted totals and print variants on disposable data. Complete role-specific screens, dark and RTL variants, screen-reader and zoom checks, and any remaining legacy local colours. The width matrix measures overflow and does not verify every interaction. No full ERP suite or production financial transactions were run for this branch.


## LensDesk release verification

[PR 65](https://github.com/vigneshsinna/zolo-erp-pro/pull/65) is a separate LensDesk-only change based on production. It excludes the wider redesign. [Desktop](ui-review/lens-bills-1366.png), [small laptop](ui-review/lens-bills-1113.png) and [phone with dark RTL layout](ui-review/lens-bills-390.png) show synthetic data in the production shell.

- Edge opened the original and card layouts. Two drafts retained separate parties, wearer names, fitting charge and delivery amounts. The disabled LensDesk fixture exposed no add-on. A linked order retained both eye rows. At 1113 × 625 the grid height increased from 117px to 237px. The toolbar scrolls horizontally where necessary.
- Axe-core 4.10.3 reported zero violations in the view switch, Details, draft panel and defaults label at 390, 1113, 1366 and 1920px. This scoped test does not certify the entire ERP or replace a human screen-reader review.
- The original fixture lacked a classified delivery service and the shipping income account. Adding the service using the existing setup endpoint and mapping an active test revenue leaf allowed four linked test invoices to post. The last used bill cards on the release branch. Each had ₹450 net lenses, one ₹14.75 delivery credit, ₹55.77 GST, ₹0.48 rounding and ₹521 receivable. Each journal balanced at ₹969 including cost and stock. The tax invoice showed delivery and printed to a PDF. Both dues views opened.
- A missing mapping returned 422 during preview with setup guidance. Existing invoice and accounting services remain authoritative. No live tax rates, mappings, invoices or company settings were edited.
