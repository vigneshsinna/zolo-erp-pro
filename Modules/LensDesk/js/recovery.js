(() => {
    "use strict";
    const config = document.currentScript.dataset;
    const dialog = document.getElementById("ld-recovery");
    if (!dialog?.showModal || window.lensDeskRecovery) return;
    // Some sales layouts render the script stack inside a hidden modal.
    if (dialog.parentElement !== document.body) document.body.append(dialog);
    const lookup = (id) => document.getElementById("ld-recovery-" + id);
    const body = lookup("body"),
        actions = lookup("actions"),
        error = lookup("error");
    let busy = false,
        revision = 0;
    function close() {
        if (busy) return;
        revision++;
        dialog.close();
    }
    dialog
        .querySelectorAll("[data-dismiss-desk]")
        .forEach((b) => (b.onclick = close));
    dialog.oncancel = (e) => {
        e.preventDefault();
        close();
    };
    function show(title, message) {
        lookup("title").textContent = title;
        lookup("message").textContent = message;
        body.replaceChildren();
        actions.replaceChildren();
        error.textContent = "";
        if (!dialog.open) dialog.showModal();
        return ++revision;
    }
    function button(label, handler) {
        const b = document.createElement("button");
        b.type = "button";
        b.className = "btn btn-primary ml-1";
        b.textContent = label;
        b.onclick = handler;
        actions.append(b);
        return b;
    }
    function field(label, type, value = "", options = []) {
        const wrap = document.createElement("label");
        wrap.className = "d-block mb-2";
        wrap.textContent = label;
        const input = document.createElement(
            type === "select" ? "select" : "input"
        );
        if (type === "select") {
            for (const [key, title] of options)
                input.add(new Option(title, key));
        } else input.type = type;
        input.className = "form-control";
        input.value = value;
        input.required = true;
        wrap.append(input);
        body.append(wrap);
        return input;
    }
    function fix(message, original, done) {
        if (busy || dialog.open || !message) return;
        show("Check order details", message);
        if (
            !original ||
            original.disabled ||
            original.readOnly ||
            original.type === "hidden"
        ) {
            if (done)
                button("Review line", () => {
                    close();
                    done();
                });
            return;
        }
        const label =
            original.getAttribute("aria-label") ||
            original.closest("label")?.firstChild.textContent.trim() ||
            original.name;
        const edit = field(
            label,
            original.tagName === "SELECT" ? "select" : original.type,
            original.value,
            Array.from(original.options || [])
                .filter((o) => !o.disabled)
                .map((o) => [o.value, o.textContent])
        );
        for (const attr of [
            "min",
            "max",
            "step",
            "maxlength",
            "pattern",
            "list",
        ]) {
            if (original.hasAttribute(attr))
                edit.setAttribute(attr, original.getAttribute(attr));
        }
        if (/axis/i.test(label)) {
            edit.type = "number";
            edit.min = 0;
            edit.max = 180;
            edit.step = 1;
        }
        edit.focus();
        const apply = button("Apply correction", () => {
            if (!edit.reportValidity()) return;
            close();
            original.value = edit.value;
            original.dispatchEvent(new Event("input", { bubbles: true }));
            original.dispatchEvent(new Event("change", { bubbles: true }));
            if (
                original.tagName === "SELECT" &&
                window.jQuery?.(original).data("selectpicker")
            ) {
                window.jQuery(original).selectpicker("refresh");
            }
            original.focus();
            done?.();
        });
        edit.onkeydown = (e) => {
            if (e.key === "Enter") {
                e.preventDefault();
                apply.click();
            }
        };
    }
    async function json(url, data) {
        const response = await fetch(url, {
            method: data ? "POST" : "GET",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": document.querySelector("meta[name=csrf-token]")
                    .content,
            },
            body: data ? JSON.stringify(data) : undefined,
        });
        const result = await response.json().catch(() => null);
        if (response.status === 403 && !url.startsWith(config.stock) && !url.startsWith(config.preview) && !url.includes('/lens-desk/confirm/'))
            throw Error("Ask an authorized operator to review this company’s setup. Your form is still open.");
        if (response.status === 403)
            throw Error(
                "Receiving is off or you lack purchase permission. Ask a purchasing operator to check the bill."
            );
        if (!response.ok || !result)
            throw Error(
                response.status === 503 ? "This module is unavailable. Ask your administrator to check GST and commercial settings." : response.status === 422
                    ? Object.values(result?.errors || {})
                          .flat()
                          .join(" ") || result?.message
                    : "Could not verify this action. Check the saved record before retrying."
            );
        return result;
    }
    async function receipt(choices, warehouse, queue = 1) {
        const rev = show(
            "Receive lenses",
            "Loading the current warehouse and supplier options…"
        );
        const query = new URLSearchParams({ queue });
        if (warehouse) query.set("warehouse", warehouse);
        if (choices.order) query.set("order", choices.order);
        try {
            const data = await json(config.stock + "?" + query);
            if (rev !== revision) return;
            if (!data.receiving)
                throw Error(
                    "Receiving is off or unavailable for your role. Contact a purchasing operator."
                );
            if (!data.warehouse)
                throw Error("Choose an active warehouse first.");
            lookup("message").textContent =
                "Only receive lenses physically delivered against a posted supplier bill.";
            const store = field(
                "Warehouse",
                "select",
                data.warehouse,
                Object.entries(data.warehouses)
            );
            store.onchange = () => receipt(choices, store.value);
            const rows = data.pending;
            const options = rows.map((l, i) => [
                String(i),
                l.row.slice(0, 9).join(" · "),
            ]);
            if (!choices.order)
                options.unshift([
                    "stock",
                    "Stock replenishment (no prescription)",
                ]);
            if (!options.length)
                throw Error(
                    "No pending eye here. Check the warehouse, receipt date and supplier bill."
                );
            const kind = field(
                "Order eye or stock",
                "select",
                options[0][0],
                options
            );
            const supplier = field("Supplier", "select", "", [
                ["", "Choose supplier"],
                ...Object.entries(data.suppliers),
            ]);
            const code = field("Product code", "text", choices.code || "");
            const quantity = field("Pieces received", "number", "1");
            quantity.min = 1;
            quantity.step = 1;
            const bill = field("Supplier bill reference", "text");
            const date = field("Date received", "date", config.today);
            const sync = () => {
                const row = rows[kind.value];
                for (const input of [code, quantity]) {
                    input.parentElement.classList.toggle("d-block", !row);
                    input.parentElement.hidden = Boolean(row);
                }
                supplier.value = row?.supplier || "";
                supplier.disabled = Boolean(row);
                bill.value = "";
            };
            sync();
            kind.onchange = sync;
            if (queue > 1)
                button("Previous eyes", () =>
                    receipt(choices, store.value, queue - 1)
                );
            if (data.next)
                button("More eyes", () =>
                    receipt(choices, store.value, data.next)
                );
            button("Review receipt", async () => {
                if (busy) return;
                const row = rows[kind.value];
                const inputs = [
                    store,
                    kind,
                    supplier,
                    bill,
                    date,
                    ...(row ? [] : [code, quantity]),
                ];
                if (!inputs.every((i) => i.reportValidity())) return;
                const payload = {
                    warehouse: store.value,
                    supplier: supplier.value,
                    bill: bill.value,
                    date: date.value,
                    ...(row
                        ? { kind: "finished", eye: row.row }
                        : {
                              kind: "restock",
                              code: code.value,
                              quantity: quantity.value,
                          }),
                };
                const summary = [
                    store.selectedOptions[0].text,
                    supplier.selectedOptions[0]?.text,
                    kind.selectedOptions[0].text,
                ];
                busy = body.inert = actions.inert = true;
                error.textContent = "";
                try {
                    const review = await json(config.preview, payload);
                    const line = review.lines[0];
                    const fields = Array.from(body.children);
                    const controls = Array.from(actions.children);
                    show(
                        "Confirm stock receipt",
                        "This posts inventory. Verify the actual delivery before confirming."
                    );
                    for (const text of [
                        ...summary,
                        "Bill " + review.bill + " · " + review.date,
                        line.label +
                            " · " +
                            line.quantity +
                            " piece(s) · ₹" +
                            line.unit_cost +
                            " each",
                    ]) {
                        const p = document.createElement("p");
                        p.textContent = text;
                        body.append(p);
                    }
                    button("Edit", () => {
                        show(
                            "Receive lenses",
                            "Review the physical delivery and supplier bill."
                        );
                        body.append(...fields);
                        actions.append(...controls);
                    });
                    button("Confirm receipt", async () => {
                        if (busy) return;
                        busy = actions.inert = true;
                        try {
                            const result = await json(review.confirm, {});
                            if (!result.confirmed)
                                throw Error(
                                    "Review the receipt in the stock register."
                                );
                            show(
                                "Receipt posted",
                                "Stock received. Review your original form and submit it when ready."
                            );
                            document.dispatchEvent(
                                new CustomEvent("lensdesk:received")
                            );
                        } catch (err) {
                            error.textContent = err.message;
                        } finally {
                            busy = actions.inert = false;
                        }
                    });
                } catch (err) {
                    error.textContent = err.message;
                } finally {
                    busy = body.inert = actions.inert = false;
                }
            });
        } catch (err) {
            if (rev === revision) {
                lookup("message").textContent = err.message;
                button("Open stock register", () =>
                    window.open(config.stock, "_blank", "noopener")
                );
            }
        }
    }
    function shortage(message, choices = {}, proceed) {
        if (busy || dialog.open) return;
        show(choices.order ? "Receipt needed" : "Check lens stock", message);
        if (proceed)
            button("Keep on order", () => {
                close();
                proceed();
            });
        if(choices.canReceive!==false) button("Receive stock", () => receipt(choices, choices.warehouse));
        else lookup('message').textContent='No available stock. Receiving is unavailable. Keep this line on order or return to select another lens.';
    }
    window.lensDeskRecovery = { fix, shortage, receipt, show, button, field, json,
        current: id => revision === id && dialog.open,
        lock: state => { busy = body.inert = actions.inert = state; }
    };
    const warehouse = () =>
        document.querySelector(
            "#oos-warehouse, #warehouse_id, [name=warehouse_id], #ld-form [name=warehouse]"
        )?.value;
    function handle(box) {
        if (!box || dialog.open || !box.getClientRects().length) return;
        const message = box.innerText.trim();
        if (!message) return;
        if (/Check the Delivery income mapping/i.test(message)) {
            show("Delivery income setup", message);
            const link = document.createElement("a");
            link.className = "btn btn-primary";
            link.href = config.mappings;
            link.target = "_blank";
            link.rel = "noopener";
            link.textContent = "Open account mappings in new tab";
            actions.append(link);
            return;
        }
        if (/Set up GST delivery/i.test(message) && window.lensDeskRecovery.delivery) {
            window.lensDeskRecovery.delivery();
            return;
        }
        if (/GST|HSN|SAC code|tax category|place of supply/i.test(message) && window.lensDeskRecovery.gst) {
            window.lensDeskRecovery.gst(message);
            return;
        }
        const order = message.match(
            /outsourced [RL] lens for order #(\d+)/i
        )?.[1];
        if (
            order ||
            /stock|insufficient|outsourced|receipt required/i.test(message)
        ) {
            shortage(message, { order, warehouse: warehouse() });
            return;
        }
        let input;
        if (box.id === "oos-alert-box") {
            const row =
                document.querySelector(".oos-row-error:has(.oos-customer)") ||
                document.querySelector("#oos-tbody tr");
            const side = /\(L\)/i.test(message) ? "le" : "re";
            const key = message
                .match(/\b(axis|sph|cyl|addition)\b/i)?.[1]
                .toLowerCase();
            input = key
                ? document.querySelector(
                      '#oos-tbody input[data-block="' +
                          row?.dataset.block +
                          '"][data-eye="' +
                          side +
                          '"][data-field="' +
                          key +
                          '"]'
                  )
                : /warehouse/i.test(message)
                ? document.getElementById("oos-warehouse")
                : /rate|price/i.test(message) ? row?.querySelector(".oos-rate")
                : /date/i.test(message) ? document.getElementById("oos-date")
                : row?.querySelector(
                      /lens|product/i.test(message)
                          ? "select.oos-product"
                          : "select.oos-customer"
                  );
        } else {
            input = document.querySelector(
                "#sale-entry-form .is-invalid, #challan-entry-form .is-invalid"
            );
        }
        fix(
            message,
            input,
            input && box.id === "oos-alert-box"
                ? () => box.classList.add("d-none")
                : null
        );
    }
    const notices =
        "#ld-stock-error, #oos-alert-box, #material-document-error, .alert.alert-danger[role=status], .commercial-workspace-view .alert-warning";
    const observer = new MutationObserver((records) => {
        for (const r of records) {
            const target =
                r.target.nodeType === 1 ? r.target : r.target.parentElement;
            if (!target || dialog.contains(target)) continue;
            handle(target.closest(notices));
            for (const n of r.addedNodes) if (n.matches?.(notices)) handle(n);
        }
    });
    observer.observe(document.body, {
        childList: true,
        subtree: true,
        characterData: true,
        attributes: true,
        attributeFilter: ["class", "style"],
    });
    document.querySelectorAll(notices).forEach(handle);
})();
