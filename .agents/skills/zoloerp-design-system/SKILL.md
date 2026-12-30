---
name: zoloerp-design-system
description: Use before changing zoloERP Blade pages, CSS, JavaScript controls, tables, forms, navigation, dashboards or module screens. Maintain Royal Plum and Deep Teal across existing and future pages.
---

# zoloERP interface

1. Read AGENTS.md, SESSION_MEMORY.md and docs/design-system.md. Check branch and preserve local edits. Keep redesign work separate until client review.
2. Compare the actual Sales Bill, Fast Order Sheet, Stock Report and General Ledger templates with docs/component-guidelines.md. Check permissions, dark theme, display density and Focus. Reuse the backend.layout.main shell, Blade command bars, desk cards, status badges and Bootstrap controls. Use UI UX Pro Max for design decisions and Web Design Guidelines for final review.
3. Define semantic values in public/css/zolo-tokens.css. Use --z-primary for main actions, --z-secondary for totals and --z-table-head-bg for neutral headers. Use the existing --z-* and --neo-* roles in components. Avoid inline styles, hardcoded accents, additional UI frameworks and new global overrides for a single screen.
4. Preserve server contracts, form names, IDs, shortcuts, offline drafts, precision, printing and permissions. Show source amounts without deriving taxes in presentation code. Scope new screen rules to screen media. Give controls labels and visible focus. Keep wide grids locally scrollable.
5. Test the affected route in Playwright using ERP_TEST_MYSQL=1 and a disposable zolo_test_ schema only. Exercise keyboard entry, dialogs, errors, persistence and both themes at 390, 1024, 1366 and 1920 pixels. Compare screenshots and financial results. Run DesignTokensTest, update docs/ui-migration-status.md and record limitations in SESSION_MEMORY.md.
