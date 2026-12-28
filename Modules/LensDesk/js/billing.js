(() => {
    "use strict";
    const config = document.currentScript.dataset;
    const scope = config.billScope;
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
        const flag = document.createElement("input");
        flag.type = "hidden";
        flag.name = "lensdesk_delivery";
        flag.value = "1";
        form.append(flag);
        const api = window.lensDeskRecovery;
        if (api) api.delivery = async () => {
            const rev = api.show("Set up GST delivery",
                "Use the approved SAC and GST category for shipping and delivery extras. This creates one company service. Your bill stays open.");
            const error = document.getElementById("ld-recovery-error");
            try {
                const data = await api.json(config.options, {});
                if (!api.current(rev)) return;
                const sac = api.field("Delivery SAC", "text", "");
                sac.pattern = "99[0-9]{4}";
                sac.maxLength = 6;
                sac.placeholder = "Six digits starting with 99";
                const category = api.field("GST category", "select", "", [["","Choose…"], ...Object.entries(data.rates)]);
                api.addRate(data, category);
                const unit = api.field("Service unit", "select", "", [["","Choose…"], ...Object.entries(data.units)]);
                const group = api.field("Product group", "select", "", [["","Choose…"], ...Object.entries(data.groups)]);
                api.button("Create delivery service", async () => {
                    if (![sac, category, unit, group].every(el => el.reportValidity())) return;
                    api.lock(true);
                    try {
                        await api.json(config.delivery, {hsn_code:sac.value, tax_category_id:category.value, unit_id:unit.value, category_id:group.value});
                        api.lock(false);
                        api.show("Delivery configured", "Review the bill total including GST, then save.");
                        api.button("Review bill", () => {
                            document.getElementById("ld-recovery").close();
                            document.getElementById("btn-form-review").click();
                        });
                    } catch (e) {
                        error.textContent = e.message;
                    } finally { api.lock(false); }
                });
            } catch (e) { if (api.current(rev)) error.textContent = e.message; }
        };
        if (setup?.textContent.trim() === "GST setup") bar.append(setup);
        const tax = bar.querySelector("select"), status = bar.querySelector("small");
        const [freight, extras] = bar.querySelectorAll("input");
        const key = () => "lensdesk:bill-mode:" + scope + ":" + customer.value;
        const mode = () => $("#hidden-is-non-gst").val() === "1" ? "non_gst" : "gst";
        // The background GST estimate builds a separate JSON payload.
        $.ajaxPrefilter((options, original, xhr) => {
            const url = new URL(options.url, location.href);
            if (url.origin !== location.origin) return;
            if (options.type === "POST" && url.pathname === new URL(form.action, location.href).pathname) {
                xhr.done(result => {
                    if (result?.success && result.data?.id) window.zoloDocumentWorkspace?.markClean?.();
                });
            }
            if (!options.contentType?.startsWith?.("application/json") ||
                !url.pathname.endsWith("/commercial/sale/preview")) return;
            const data = JSON.parse(options.data);
            data.lensdesk_delivery = 1;
            data.is_non_gst = mode() === "non_gst" ? 1 : 0;
            options.data = JSON.stringify(data);
            // The GST widget only totals components for rows visible in the grid.
            // The extra service is displayed separately in the billing strip.
            if (data.shipping_cost && !data.is_non_gst) xhr.done(result => {
                if (Number(data.shipping_cost) !== Number(shipping.value) || mode() !== "gst") return;
                const fee = result.data?.items?.[data.items.length];
                if (fee?.tax !== undefined)
                    bar.querySelector("output").textContent = "Delivery ₹" + shipping.value + " + GST ₹" + Number(fee.tax).toFixed(2);
            });
        });
        let timer;
        function refreshTax() {
            clearTimeout(timer);
            timer = setTimeout(() => window.ZoloGstEntry?.refresh?.(), 400);
        }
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
            refreshTax();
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
            shipping.value = a+b ? money(a+b) : "0";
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
        $(freight).add(extras).on("input", () => { sync(); refreshTax(); });
        // Finish the current draft before the ERP captures its ID and posts.
        // Otherwise the 1.5s autosave can race the posted bill on slow links.
        let savingDraft = false, resuming = false;
        form.addEventListener("submit", async event => {
            clearTimeout(timer);
            const workspace = window.zoloDocumentWorkspace;
            if (resuming || !workspace?.canSaveDraft?.() || form.dataset.ordersMode === "1") return;
            if (!savingDraft && !workspace.isDirty()) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            if (savingDraft) return;
            savingDraft = true;
            const submitter = event.submitter;
            try {
                sync();
                if (!await workspace.flush()) {
                    status.textContent = "Check the draft warning before saving.";
                    return;
                }
                workspace.markClean();
                resuming = true;
                form.requestSubmit(submitter || undefined);
            } finally {
                savingDraft = resuming = false;
            }
        }, true);
        $("#btn-save-drawer-details").on("click.lensdesk", sync);
        $(document).on("command-center-reset", () => {
            shipping.value = "0";
            note.value = note.value.replace(split, "");
            restore();
            apply("gst", "Default");
        }).on("command-center-loaded", (_, doc) => {
            // The ERP reopens a GST service as a normal grid row. Rehydrate only
            // a matching LensDesk split so it cannot be billed twice.
            const parts = note.value.match(split);
            const rows = [...form.querySelectorAll("tr.order-item-row")];
            const last = rows.at(-1);
            if (parts && !units(shipping) && rows.length > 1 &&
                last.querySelector(".row-product-code")?.value === "LD-DELIVERY" &&
                Number(last.querySelector(".row-qty")?.value) === 1 &&
                units(last.querySelector(".row-rate")) === Math.round((Number(parts[1])+Number(parts[2]))*10000)) {
                shipping.value = money(units(last.querySelector(".row-rate")));
                last.remove();
                window.commandCenterGrid?.recalcTableSummary();
            }
            restore();
            apply(Number(doc.is_non_gst ?? doc.attributes_json?.is_non_gst) === 1 ||
                doc.attributes_json?.bill_type === "non_gst" ? "non_gst" : "gst", "Saved bill");
        });
        restore();
        if ($("#edit-sale-id").val()) apply(mode(), "Saved bill");
        else selectParty();
    });
})();
