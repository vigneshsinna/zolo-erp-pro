# Shared component guidelines

Extend backend.layout.main. Its head already loads the display layer. Standalone screens can include backend.partials.display-system. Pass withTokens=false only where the token sheet already loads. Keep templates for printed output separate.

Use the existing command-center-nav or inventory command bar and one primary command. Put secondary actions in neutral buttons. Give destructive actions explicit names and retain existing confirmations. Follow Stock Report and General Ledger for filters, kpi-summary-strip, desk-card-wrapper, badges and DataTables. Use the existing form handler and preserve names, IDs, permissions and shortcuts.

```blade
<div class="desk-filter-card d-print-none">
    <label for="reference">{{ __('Reference') }}</label>
    <input class="form-control" name="reference" id="reference">
    <button type="submit" class="btn btn-primary">{{ __('Apply') }}</button>
</div>
<div class="desk-card-wrapper">
    <div class="table-responsive">
        <table class="table table-sm">
            <thead><tr><th scope="col">{{ __('Reference') }}</th>
                <th scope="col" class="text-right">{{ __('Amount') }}</th></tr></thead>
            <tbody>@foreach ($rows as $row)
                <tr><th scope="row">{{ $row->reference }}</th>
                    <td class="text-right">{{ $row->formattedAmount }}</td></tr>
            @endforeach</tbody>
        </table>
    </div>
</div>
```

- Place the filter inside the existing form. Link errors with aria-describedby and aria-invalid. Use visible labels, text alongside status colours, focus-visible, natural tab order, reduced motion and accessible names for icons. Keep targets at least 24px where possible. Check normal text at 4.5:1 and control boundaries at 3:1. Test zoom, keyboard, Escape and focus return.
- Use a labelled native dialog with a close button for display preferences or read-only summaries. Keep live form fields in place, including when collapsed. Use data-z-density on a button with type="button" for compact mode.
- Right-align monetary amounts. Preserve currency, supplied precision, sign and server rounding. The sales summary consumes the existing bill preview event for GST components. Never infer a tax split from a rate or replace a server total with a UI estimate.
- Keep RE and LE together under one order number and stripe the entire order. Preserve signed powers, axis limits, single/pair units, shorthand, Enter navigation, Ctrl+D copy, draft recovery and the Costs & GST toggle. Test the smallest viewport with long customer names and open pickers.
- Compare with the [gallery](ui-review/index.html) and add regression coverage for each new variant. Keep shared behaviour in existing components and feature-only styling scoped to the module.
