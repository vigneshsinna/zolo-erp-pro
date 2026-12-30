// Presentation preferences only. Keep bill inputs, picker instances and posting services intact.
(() => {
    'use strict';
    const byId = id => document.getElementById(id);
    const root = document.documentElement;
    const temporary = new Map();
    const read = key => {
        if (temporary.has(key)) return temporary.get(key);
        try { return localStorage.getItem('zolo.display.' + key); } catch { return null; }
    };
    const write = (key, value) => {
        temporary.set(key, value);
        try { localStorage.setItem('zolo.display.' + key, value); } catch { /* Tab only. */ }
    };
    const densityButtons = document.querySelectorAll('[data-z-density]');
    function density(compact) {
        root.dataset.density = compact ? 'compact' : 'comfortable';
        densityButtons.forEach(button => {
            button.setAttribute('aria-pressed', String(compact));
            button.title = compact ? 'Use comfortable spacing' : 'Use compact spacing';
        });
    }
    density(read('density') === 'compact');
    densityButtons.forEach(button => button.addEventListener('click', () => {
        density(root.dataset.density !== 'compact');
        write('density', root.dataset.density);
        window.dispatchEvent(new Event('resize'));
    }));
    document.querySelectorAll('header a[role=button][tabindex]').forEach(link => link.addEventListener('keydown', event => {
        if (['Enter', ' '].includes(event.key)) {
            event.preventDefault();
            event.currentTarget.click();
        }
    }));
    document.querySelectorAll('#side-main-menu > li > a').forEach(link => {
        if (!link.title) link.title = link.textContent.trim();
    });

    const table = byId('oos-table');
    const layout = byId('z-sheet-layout');
    if (table && layout) {
        byId('z-sheet-settings').onclick = () => layout.showModal();
        const widths = Array.from(layout.querySelectorAll('[data-z-width]'));
        const apply = () => {
            let minimum = 600;
            let custom = false;
            widths.forEach(input => {
                const column = input.dataset.zWidth;
                const saved = Number(read('width.' + column));
                const prop = '--z-sheet-' + column;
                if (saved >= Number(input.min) && saved <= Number(input.max)) {
                    table.style.setProperty(prop, saved + 'px');
                    minimum += saved;
                    custom = true;
                    input.value = saved;
                } else {
                    table.style.removeProperty(prop);
                    minimum += Number(input.min);
                    input.value = table.querySelector('th.oos-col-' + column).offsetWidth;
                }
            });
            table.classList.toggle('z-widths', custom);
            table.style.setProperty('--z-sheet-width', minimum + 'px');
        };
        widths.forEach(input => input.oninput = () => {
            write('width.' + input.dataset.zWidth, input.value);
            apply();
        });
        byId('z-reset-widths').onclick = () => {
            widths.forEach(input => write('width.' + input.dataset.zWidth, ''));
            apply();
        };
        apply();
    }

    const details = byId('z-bill-details');
    const fields = byId('z-bill-fields');
    if (!details || !fields) return;
    const expand = open => {
        fields.classList.toggle('z-essential', !open);
        details.textContent = open ? 'Less detail' : 'More detail';
        details.setAttribute('aria-expanded', String(open));
    };
    expand(read('sale.details') !== 'closed');
    details.onclick = () => {
        const open = fields.classList.contains('z-essential');
        expand(open);
        write('sale.details', open ? 'open' : 'closed');
    };
    fields.addEventListener('invalid', () => expand(true), true);
    ['btn-toggle-bill-fields', 'btn-navbar-bill-fields'].forEach(id =>
        byId(id)?.addEventListener('click', () => expand(true)));

    const summary = byId('z-invoice');
    const bill = byId('sale-entry-form');
    let reviewed;
    const invalidate = () => { reviewed = null; };
    bill.addEventListener('input', invalidate);
    bill.addEventListener('change', invalidate);
    bill.addEventListener('reset', invalidate);
    bill.addEventListener('zolo:bill-preview', event => { reviewed = event.detail; });
    byId('z-bill-summary').onclick = () => {
        const list = summary.querySelector('dl');
        list.replaceChildren();
        const money = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 4 });
        const add = (label, value) => {
            const term = document.createElement('dt');
            const amount = document.createElement('dd');
            term.textContent = label;
            amount.textContent = value;
            list.append(term, amount);
        };
        const amount = (label, id) => {
            const el = byId(id);
            if (el) add(label, money.format(Number(el.value || 0)));
        };
        add('Net', byId('display-net-amount').textContent);
        // Use the ERP's own four-decimal values. These are display-only totals.
        const units = value => {
            const parts = String(value || 0).match(/^(-?)([0-9]+)(?:[.]([0-9]{1,4}))?$/);
            if (!parts) return null;
            return BigInt(parts[1] + parts[2] + (parts[3] || '').padEnd(4, '0'));
        };
        const sum = values => values.map(units).reduce((total, n) =>
            total === null || n === null ? null : total + n, 0n);
        const format = value => value === null ? '—' : money.format(Number(value) / 10000);
        const lines = Array.from(bill.querySelectorAll('.row-discount-val'));
        add('Line discounts', format(sum(lines.map(line => line.value))));
        amount('Order discount', 'hidden-order-discount');
        amount('Fitting', 'inline-fitting-charge');
        amount('Tinting', 'inline-tinting-cost');
        if (byId('ld-shipping')) {
            amount('Shipping', 'ld-shipping');
            amount('Delivery extras', 'ld-extras');
        } else amount('Shipping', 'hidden-shipping-cost');
        add('GST / tax', byId('display-tax-amount').textContent);
        const current = byId('hidden-grand-total').value;
        const paid = byId('hidden-paid-amount').value;
        if (Array.isArray(reviewed?.items) && units(current) !== null && units(current) === units(reviewed.grand_total)) {
            for (const tax of ['cgst', 'sgst', 'igst', 'cess']) {
                const value = sum(reviewed.items.map(item =>
                    item._tax_snapshot?.reverse_charge ? 0 : item._tax_snapshot?.[tax]));
                if (value) add(tax.toUpperCase(), format(value));
            }
            if (reviewed.round_off != null) add('Round-off', money.format(reviewed.round_off));
        }
        amount('Amount received', 'hidden-paid-amount');
        if (units(current) !== null && units(paid) !== null) add('Balance', format(units(current) - units(paid)));
        add('Grand total', byId('display-grand-total').textContent);
        summary.showModal();
    };
})();
