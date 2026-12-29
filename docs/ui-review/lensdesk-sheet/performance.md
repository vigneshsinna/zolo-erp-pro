# LensDesk bill sheet performance review

## What the browser did

Local Edge compared the released sheet scripts and CSS from af16f073 with the working copy on the same local Laravel layout. Both runs used three saved bills, a simulated license warning and a 1366 × 800 window. Playwright intercepted requests to restrict traffic to localhost, so the normal HTTP cache was disabled. One run per version is a diagnostic sample. The timing covers opening the sheet until all three editors initialize. GST previews can still finish later.

| Observation | Released sheet | Working copy |
| --- | ---: | ---: |
| Sheet open to three initialized editors | 5.52 s | 4.93 s |
| Draft-list reads after opening | 3 | 1 |
| HTML elements per editor | 4,124 | 4,124 |
| Editor height with test warning | 225 px | 181 px |

[Before](before.png) · [After](after.png) · [Scrolled register](mid1366.png) · [Pagination](reg1366.png)

Each visible editor runs a complete Sales document, including the navigation shell, hidden forms, plugins, event handlers and draft restoration. The working copy shares the initial draft read across a group of rows, displays one license notice, reduces placeholder height and moves register padding away from the sticky edges. Subsequent edits, saves and posts stay independent.

## Recommended replacement

1. Keep the LensDesk profile gate and existing Sales view switch. Mount one grid in the current page. Render saved customer and item text from the authorized workspace snapshot immediately. Use a stable local key per row independent of draft ID and display order.
2. Share one customer picker, one product picker and one item detail dialog. Instantiate optional wearer fields on first expansion. Keep entered values in each row when collapsed. All visible rows must remain editable without switching tabs.
3. Keep shared new-bill defaults separate from existing bill values. Track each row's draft version, unsaved changes, request sequence, warnings, submission key and posting status. Cancel stale lookup requests and reject out-of-order preview responses. Keep data in memory within the current company, branch, financial year and user.
4. Reuse the ERP draft, preview and posting services. Debounce autosave per bill. Require a fresh server preview and successful draft flush before posting. Preserve duplicate-submit protection, blocking errors, stock checks and GST handling. Never silently overwrite a draft conflict or post another row.
5. Release behind the LensDesk switch after comparing saved payloads, GST totals, single-eye and pair quantities, linked orders, printed invoices and posting outcomes with the existing editor in a disposable company.

## What to measure next

Record first visible rows, first usable input, latest server preview and first saved edit as separate timings. Compare cold and warm runs with 1, 4 and 10 bills. Measure repeated navigation separately for Sales, Purchases and Products. Capture server response time, database query duration, response bytes, script execution and browser long tasks. Do not log customer data or prescription values. No authenticated production timing was collected here.
