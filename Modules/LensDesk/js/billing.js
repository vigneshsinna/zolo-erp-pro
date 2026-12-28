(() => {
    "use strict";
    const scope = document.currentScript.dataset.billScope;
    const $ = window.jQuery;
    if (!$ || !scope) return;
    $(() => {
        const form = document.querySelector("#sale-entry-form");
        const customer = document.querySelector("#customer_id");
        const shipping = form?.querySelector("[name=shipping_cost]");
        const note = document.querySelector("#drawer-note");
        if (!form || !shipping || !customer || !note || document.querySelector("#ld-billing")) return;
        const bar = document.createElement("div");
        bar.id = "ld-billing";
        bar.className = "d-flex flex-wrap align-items-center py-1";
        bar.innerHTML = `<label class="mb-0">Bill
            <select id="ld-tax" class="form-control form-control-sm">
                <option value="gst">GST</option><option value="non_gst">Non-GST</option>
            </select></label>
            <small role="status" class="text-muted"></small>
            <label class="mb-0">Shipping ₹ <input id="ld-shipping" class="form-control form-control-sm" type="number" min="0" max="999999999" step="0.0001" placeholder="0.00"></label>
            <label class="mb-0">Delivery extras ₹ <input id="ld-extras" class="form-control form-control-sm" type="number" min="0" max="999999999" step="0.0001" placeholder="0.00"></label>
            <output class="font-weight-bold"></output>`;
        const setup = form.previousElementSibling;
        form.prepend(bar);
        if (setup?.textContent.trim() === "GST setup") bar.append(setup);
        const tax = bar.querySelector("select"), status = bar.querySelector("small");
        const [freight, extras] = bar.querySelectorAll("input");
        const key = () => "lensdesk:bill-mode:" + scope + ":" + customer.value;
        const mode = () => $("#hidden-is-non-gst").val() === "1" ? "non_gst" : "gst";
        let applying = false;
        function apply(value, message) {
            applying = true;
            try {
                if (value !== mode()) $("#pill-bill-" + (value === "gst" ? "gst" : "non-gst")).trigger("click");
                tax.value = mode();
                status.textContent = message;
            } finally { applying = false; }
        }
        function remember(value) {
            tax.value = value;
            if (!customer.value) {
                status.textContent = "Select customer first";
                return;
            }
            try {
                localStorage.setItem(key(), value);
                status.textContent = "Saved on this device";
            } catch { status.textContent = "This bill only"; }
        }
        function selectParty() {
            if (window._isRestoringWorkspace) {
                restore();
                apply(mode(), "Draft");
                return;
            }
            let saved;
            try { if (customer.value) saved = localStorage.getItem(key()); } catch {}
            apply(saved === "non_gst" ? "non_gst" : "gst",
                saved === "non_gst" || saved === "gst" ? "Customer preference" : "Default");
        }
        $(customer).on("change.lensdesk", selectParty);
        tax.onchange = () => { apply(tax.value, ""); remember(mode()); };
        $(document).on("click.lensdesk", "#seg-bill-mode button", function (event) {
            if (!applying && event.originalEvent) remember(this.dataset.billMode);
        });
        const split = /(?: \| )?Delivery \[Shipping ₹(\d+(?:\.\d{1,4})?), extras ₹(\d+(?:\.\d{1,4})?)\](?=$|\s)/;
        const units = input => Math.round(Number(input.value || 0) * 10000);
        const money = n => (n/10000).toFixed(n % 100 ? 4 : 2);
        function sync() {
            if (form.dataset.ordersMode === "1") return;
            extras.setCustomValidity("");
            const a = units(freight), b = units(extras);
            if (a + b > 10000000000000) extras.setCustomValidity("Reduce total delivery charges.");
            if (!freight.validity.valid || !extras.validity.valid) {
                bar.querySelector("output").textContent = "Check charges";
                return;
            }
            shipping.value = money(a+b);
            const original = note.value.replace(split, "").trimEnd();
            const label = a+b ? "Delivery [Shipping ₹"+money(a)+", extras ₹"+money(b)+"]" : "";
            note.value = [original, label].filter(Boolean).join(" | ");
            $("#hidden-note").val(note.value);
            bar.querySelector("output").textContent = "Delivery ₹" + shipping.value;
            window.commandCenterGrid?.recalcTableSummary();
        }
        function restore() {
            const parts = note.value.match(split);
            const total = units(shipping);
            const valid = parts && Math.round((Number(parts[1])+Number(parts[2]))*10000) === total;
            freight.value = valid ? parts[1] : total ? money(total) : "";
            extras.value = valid ? parts[2] : "";
            extras.setCustomValidity("");
            bar.querySelector("output").textContent = "Delivery ₹" + money(total);
        }
        $(freight).add(extras).on("input", sync);
        $("#btn-save-drawer-details").on("click.lensdesk", sync);
        $(document).on("command-center-reset", () => {
            shipping.value = "0";
            note.value = note.value.replace(split, "");
            restore();
            apply("gst", "Default");
        }).on("command-center-loaded", (_, doc) => {
            restore();
            apply(Number(doc.is_non_gst ?? doc.attributes_json?.is_non_gst) === 1 ||
                doc.attributes_json?.bill_type === "non_gst" ? "non_gst" : "gst", "Saved bill");
        });
        restore();
        if ($("#edit-sale-id").val()) apply(mode(), "Saved bill");
        else selectParty();
    });
})();
