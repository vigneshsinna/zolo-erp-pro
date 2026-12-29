# zoloERP design system

Use [the review gallery](ui-review/index.html) locally. It includes the shared controls and before/after captures. The screen system preserves Blade, Bootstrap 4, jQuery and existing picker and grid integrations.

## Theme ownership

| File | Responsibility |
| --- | --- |
| public/css/zolo-tokens.css | Brand scales, semantic roles, density and dark values |
| public/css/app-shell.css | Application frame and navigation |
| public/css/zolo-components.css | Reusable component styles |
| public/css/zolo-display.css | Shared screen rules, responsive adaptations, dialogs and entry-grid adjustments |
| resources/views/backend/partials/display-system.blade.php | Versioned screen styles for shared and standalone views |
| public/js/zolo-display.js | Browser preferences, keyboard controls, layout and summary dialogs |
| public/css/pages/ | Module-specific rules only |

To change the theme, edit the scales and matching semantic roles in zolo-tokens.css. Update RGB, contrast text, soft, border, hover and active roles together. Check body.dark-mode separately. Use the existing roles in components. Keep print layouts independent. Test focus, disabled and validation states in both themes. Run the checks in [migration status](ui-migration-status.md).

Royal Plum (#7d287e, --z-primary) marks primary actions. Deep Teal (#0f766e, --z-secondary) emphasizes totals. Use --z-primary-text on surfaces, --z-primary-contrast on primary buttons, --z-table-head-bg for neutral table headers and --z-text, --z-text-2 and --z-text-muted for type. Reserve semantic status roles for labelled feedback.

## Layout and type

Use local Inter with system fallback and tabular numerals. Standard body text is 14px. Use --z-page-title, --z-section-title, --z-label-size and --z-data-size. Use the 4px spacing scale from --z-space-1 through --z-space-10. Standard controls and rows target 36 and 40px. Compact targets 30 and 32px, with smaller optical grid cells. The desktop navigation uses 224px expanded and 64px collapsed. The standard header targets 56px. Prefer existing responsive shell rules and local horizontal scrolling for wide grids. Keep the order number visible and pin the customer from 768px where space permits.

Density, sheet widths and bill detail visibility use browser-local zolo.display.* keys shared by users of that browser profile. They contain presentation settings only. Storage restrictions limit persistence. Focus is separate and follows the desk's existing opt-in settings.

Read [component guidelines](component-guidelines.md) and the [project skill](../.agents/skills/zoloerp-design-system/SKILL.md) before extending the system.
