(() => {
    "use strict";
    const cfg = document.currentScript.dataset,
        api = window.lensDeskRecovery;
    if (!api || api.gst) return;
    const { show, button, field, json, current, lock } = api;
    const find = (selector) => document.querySelector(selector);
    const dialog = find("#ld-recovery"),
        body = find("#ld-recovery-body"),
        error = find("#ld-recovery-error");
    const select = (label, options, value = "") =>
        field(label, "select", value, [["", "Choose…"], ...options]);
    const link = (root, title, url) => {
        const a = document.createElement("a");
        a.className = "btn btn-sm btn-outline-primary m-1";
        a.textContent = title;
        a.href = url;
        a.target = "_blank";
        a.rel = "noopener";
        root.append(a);
    };
    api.billLink = (root, id) =>
        link(
            root,
            "Open in Sales Bill",
            cfg.sales + "?sales_order_id=" + encodeURIComponent(id)
        );
    const history = async (id, back) => {
        const url = cfg.history.replace(/0$/, String(id));
        const rev = show("Order history", "Loading saved prescription…");
        try {
            const order = await json(url);
            if (!current(rev)) return;
            show(
                order.reference,
                order.date +
                    " · " +
                    (order.editable
                        ? "Review prescription and notes. Changes are recorded against the original order."
                        : "Read only. Check edit access, receipts and fulfilment.")
            );
            const lines = order.items.map((item) => {
                const label = document.createElement("strong");
                label.textContent =
                    item.product + " · " + item.eye + " · ₹" + item.rate;
                body.append(label);
                const row = document.createElement("div");
                row.className = "form-row";
                const inputs = {};
                for (const key of ["sph", "cyl", "axis", "addition"]) {
                    const input = field(
                        key === "addition" ? "ADD" : key.toUpperCase(),
                        "text",
                        item.rx[key] ?? ""
                    );
                    input.required = key === "sph";
                    input.readOnly = !order.editable;
                    input.parentElement.classList.add("col-3");
                    row.append(input.parentElement);
                    inputs[key] = input;
                }
                body.append(row);
                return { id: item.id, inputs };
            });
            const note = field("Order note", "text", order.note || "");
            note.required = false;
            note.readOnly = !order.editable;
            for (const change of order.changes) {
                const p = document.createElement("p");
                p.className = "small mb-1";
                p.textContent = [change.created_at, change.event, change.reason]
                    .filter(Boolean)
                    .join(" · ");
                body.append(p);
            }
            button("History", back);
            if (!order.editable) return;
            const reason = field("Reason for change", "text");
            reason.minLength = 3;
            const date = field("Change date", "date", cfg.today);
            date.min = order.date;
            const token = crypto.randomUUID();
            button("Save changes", async () => {
                if (
                    ![...body.querySelectorAll("input")].every((i) =>
                        i.reportValidity()
                    )
                )
                    return;
                const items = lines.map(({ id, inputs }) => ({
                    id,
                    ...Object.fromEntries(
                        Object.entries(inputs).map(([key, input]) => [
                            key,
                            input.value,
                        ])
                    ),
                }));
                lock(true);
                try {
                    const result = await json(url, {
                        token,
                        version: order.version,
                        items,
                        reason: reason.value,
                        date: date.value,
                        note: note.value,
                    });
                    show(
                        "Order updated",
                        result.saved +
                            " · Review any previous lab instructions before fulfilment."
                    );
                    button("History", back);
                } catch (e) {
                    error.textContent = e.message;
                } finally {
                    lock(false);
                }
            });
        } catch (e) {
            if (current(rev)) error.textContent = e.message;
        }
    };
    const recent = async (page = 1, q = "") => {
        const rev = show(
            "Order history",
            "Saved optical orders for the selected branch and year. Open a bill only when ready."
        );
        const search = field("Customer or order number", "search", q);
        search.required = false;
        const run = () => recent(1, search.value.trim());
        search.onkeydown = (e) => {
            if (e.key === "Enter") {
                e.preventDefault();
                run();
            }
        };
        button("Search", run);
        try {
            const data = await json(
                cfg.recent + "?" + new URLSearchParams({ page, q })
            );
            if (!current(rev)) return;
            if (!data.orders.length)
                body.append(
                    "No matching orders. Check the branch, year and unsaved drafts."
                );
            if (page > 1) button("Previous", () => recent(page - 1, q));
            if (data.next) button("Next", () => recent(page + 1, q));
            for (const order of data.orders) {
                const row = document.createElement("div");
                row.className =
                    "d-flex justify-content-between align-items-center flex-wrap border-bottom py-1";
                row.textContent = [
                    order.reference_no,
                    order.customer?.name,
                    order.business_date,
                    order.status,
                ].join(" · ");
                const edit = document.createElement("button");
                edit.type = "button";
                edit.className = "btn btn-sm btn-link";
                edit.textContent = "View / edit";
                edit.onclick = () => history(order.id, () => recent(page, q));
                row.append(edit);
                if (["open", "partial"].includes(order.status))
                    api.billLink(row, order.id);
                body.append(row);
            }
            link(body, "Sales Orders", cfg.sales + "?orders=1");
        } catch (e) {
            if (current(rev)) error.textContent = e.message;
        }
    };
    const narrow = matchMedia("(max-width: 1440px), (max-height: 820px)");
    function bindFocus(control, target, className) {
        let automatic = true;
        const set = state => {
            target.classList.toggle(className, state);
            control.textContent = state ? "Exit focus" : "Focus";
            control.setAttribute("aria-pressed", String(state));
            window.dispatchEvent(new Event("resize"));
        };
        const choose = state => {
            automatic = false;
            set(state);
        };
        narrow.addEventListener("change", event => {
            if (automatic) set(event.matches);
        });
        document.addEventListener("keydown", event => {
            if (event.key === "Escape" && !event.defaultPrevented && !dialog.open &&
                !find(".modal.show,.dropdown-menu.show,dialog[open]") &&
                find(".ld-focus,.ld-desk-focus")) choose(false);
        }, true);
        control.onclick = () => choose(!target.classList.contains(className));
        set(narrow.matches);
        return choose;
    }

    // Commercial controls and modals stay in their original DOM and stacking contexts.
    const deskBar = find(".commercial-workspace-view .command-center-nav, .material-document-workspace .comm-command-bar, .due-hub-header, #ld-stock .comm-bar");
    if (deskBar) {
        const focusButton = document.createElement("button");
        focusButton.type = "button";
        focusButton.className = "btn btn-sm btn-outline-primary flex-shrink-0";
        deskBar.prepend(focusButton);
        const focus = bindFocus(focusButton, document.body, "ld-desk-focus");
        const list = find("#btn-header-toggle-list");
        if (list) {
            const showList = document.createElement("button");
            showList.id = "ld-show-list";
            showList.type = "button";
            showList.className = focusButton.className;
            showList.textContent = "Bill list";
            showList.onclick = () => list.click();
            focusButton.after(showList);
        }
        // Reveal the existing register without accidentally closing an already-open drawer.
        document.addEventListener("click", event => {
            if (!document.body.classList.contains("ld-desk-focus") ||
                !event.target.closest("#btn-header-toggle-list,#toggle-drawer-btn,#material-list-link")) return;
            const open = find("#comm-split-grid:not(.drawer-collapsed)")?.getClientRects().length;
            focus(false);
            if (open) {
                event.preventDefault();
                event.stopPropagation();
            }
        }, true);
    }
    const sheet = find(".oos-page"),
        page = sheet || find("#ld-page");
    const toolbar = find(".oos-command-actions") || find("#ld-mode");
    if (page && toolbar) {
        page.classList.add("ld-work");
        const tool = (title, click) => {
            const b = document.createElement("button");
            b.type = "button";
            b.className =
                "btn btn-sm " +
                (sheet ? "btn-outline-light" : "btn-outline-primary");
            b.textContent = title;
            b.onclick = click;
            toolbar.append(b);
            return b;
        };
        // Keep the original inputs, picker instances and draft bindings intact.
        const grid = sheet?.querySelector("#oos-table");
        const layout = () => {
            if (!grid) return;
            const stacked = sheet.classList.contains("ld-compact");
            for (const re of grid.querySelectorAll("tr.oos-row-re")) {
                const le = re.nextElementSibling;
                if (!le?.matches(".oos-row-le") || le.dataset.block !== re.dataset.block ||
                    re.hasAttribute("data-stacked") === stacked) continue;
                const get = (row, name) => row.querySelector(".oos-col-" + name);
                const host = stacked ? re : le;
                const brand = get(host, "brand"), type = get(host, "type"), disc = get(host, "disc");
                if (!brand || !type || !disc) continue;
                for (const cell of [brand, type, disc, get(re,"customer"), get(re,"product"), get(re,"rate")])
                    cell.rowSpan = stacked ? 1 : 2;
                if (stacked) {
                    le.prepend(brand, type);
                    le.append(disc);
                    get(re,"ord").append(get(re,"rate").querySelector(".oos-row-meta"));
                } else {
                    get(re,"product").before(brand, type);
                    get(re,"rate").after(disc);
                    get(re,"rate").append(get(re,"ord").querySelector(".oos-row-meta"));
                }
                re.toggleAttribute("data-stacked", stacked);
            }
        };
        if (grid?.tBodies[0])
            new MutationObserver(layout).observe(grid.tBodies[0], {childList:true});
        const toggle = (name, on, off, active) => {
            const update = (state) => {
                page.classList.toggle(name, state);
                if (name === "ld-compact") layout();
                b.textContent = state ? off : on;
                b.setAttribute("aria-pressed", String(state));
            };
            const b = tool(on, () => update(!page.classList.contains(name)));
            update(active);
            return update;
        };
        const small = narrow.matches;
        const fold = toggle(
            "ld-fold",
            "Hide details",
            "Show details",
            !!sheet && small
        );
        if (sheet) {
            const compact = toggle(
                "ld-compact",
                "Compact",
                "Wide columns",
                true
            );
            narrow.addEventListener("change", (e) => {
                compact(e.matches);
                fold(e.matches);
            });
            const strip = find("#oos-source-strip");
            if (strip) {
                const preview = find("#oos-source-media");
                const refresh = () =>
                    strip.toggleAttribute(
                        "hidden",
                        !preview?.childElementCount &&
                            !find(
                                "#oos-source-transcript"
                            )?.textContent.trim() &&
                            !find("#oos-source-meta")?.textContent.trim()
                    );
                refresh();
                new MutationObserver(refresh).observe(strip, {
                    childList: true,
                    subtree: true,
                    characterData: true,
                });
            }
            const result = find("#oos-result-banner");
            if (result)
                new MutationObserver(() => {
                    for (const chip of result.querySelectorAll(
                        ".oos-result-chip:not([data-ld])"
                    )) {
                        chip.dataset.ld = "1";
                        const url = chip.querySelector("a")?.href;
                        const id =
                            url &&
                            new URL(url).pathname.match(/\/(\d+)\/?$/)?.[1];
                        if (id) api.billLink(chip, id);
                    }
                }).observe(result, { childList: true });
        }
        bindFocus(tool("Focus", null), page, "ld-focus");
        page.addEventListener("invalid", () => fold(false), true);
        tool("Order history", () => recent());
    }
    dialog.addEventListener("keydown", (e) => e.stopPropagation());
    document.addEventListener(
        "keydown",
        (e) => {
            if (dialog.open && e.ctrlKey && e.key === "Enter") {
                e.preventDefault();
                e.stopImmediatePropagation();
            }
        },
        true
    );
    api.addRate = (data, target) => {
        const newRate = document.createElement("button");
        newRate.type = "button";
        newRate.className = "btn btn-sm btn-link";
        newRate.textContent = "Add GST category";
        body.append(newRate);
        newRate.onclick = () => {
            newRate.hidden = true;
            const group = document.createElement("fieldset");
            const name = field("Category name", "text");
            const supply = select(
                "Supply type",
                ["taxable", "exempt", "nil_rated", "non_gst"].map(
                    (t) => [t, t]
                )
            );
            const rate = field("GST rate (%)", "number");
            rate.step = "0.01";
            rate.min = "0";
            rate.max = "100";
            const from = field("Effective from", "date");
            const credit = select("Input credit allowed", [
                ["1", "Yes"],
                ["0", "No"],
            ]);
            const add = document.createElement("button");
            add.type = "button";
            add.textContent = "Create company category";
            add.className = "btn btn-sm btn-primary";
            group.append(
                ...[name, supply, rate, from, credit].map(
                    (i) => i.parentElement
                ),
                add
            );
            newRate.after(group);
            add.onclick = async () => {
                if (
                    ![name, supply, rate, from, credit].every((i) =>
                        i.reportValidity()
                    )
                )
                    return;
                if (
                    supply.value !== "taxable" &&
                    Number(rate.value) !== 0
                ) {
                    error.textContent =
                        "Select taxable for a nonzero rate.";
                    return;
                }
                lock(true);
                try {
                    const category = await json(cfg.category, {
                        name: name.value,
                        supply_type: supply.value,
                        rate: rate.value,
                        effective_from: from.value,
                        input_credit_allowed: credit.value,
                    });
                    data.rates[category.id] = category.name;
                    target.add(
                        new Option(
                            category.name,
                            category.id,
                            true,
                            true
                        )
                    );
                    group.remove();
                    newRate.hidden = false;
                    error.textContent = "";
                } catch (e) {
                    error.textContent = e.message;
                } finally {
                    lock(false);
                }
            };
        };
    };
    api.gst = async (message, ids, customer) => {
        if (dialog.open) return;
        const rev = show("Check GST details", message);
        const row = find("#oos-tbody .oos-row-error") || find("#oos-tbody tr");
        const products =
            ids ||
            [
                ...document.querySelectorAll(
                    "#sale-entry-form .row-product-id,select.oos-product,#ld-form select[name=product]"
                ),
            ].map((el) => el.value);
        const party =
            customer ||
            row?.querySelector("select.oos-customer")?.value ||
            find("#sale-entry-form [name=customer_id]")?.value ||
            find("#ld-form [name=customer]")?.value;
        try {
            const data = await json(cfg.options, {
                products: [...new Set(products.filter((id) => Number(id) > 0))],
                customer: Number(party) || null,
            });
            if (!current(rev)) return;
            const modes = [["company", "Company registration"]];
            if (data.customer)
                modes.unshift(["customer", "Customer · " + data.customer.name]);
            if (data.products.length)
                modes.unshift(["product", "Product GST and HSN / SAC"]);
            const suggested = /party|customer|GSTIN or state/i.test(message)
                ? "customer"
                : /registration|company GST/i.test(message)
                ? "company"
                : "product";
            const kind = select(
                "Correct",
                modes,
                modes.some(([k]) => k === suggested) ? suggested : ""
            );
            const render = () => {
                body.replaceChildren(kind.parentElement);
                const inputs = {};
                if (kind.value === "product") {
                    const match = data.products.filter((p) =>
                        message.includes(p.name)
                    );
                    const selected =
                        match.length === 1
                            ? match[0]
                            : data.products.length === 1
                            ? data.products[0]
                            : null;
                    inputs.id = select(
                        "Product",
                        data.products.map((p) => [
                            p.id,
                            p.code + " · " + p.name,
                        ]),
                        selected?.id || ""
                    );
                    inputs.tax_category_id = select(
                        "GST category",
                        Object.entries(data.rates)
                    );
                    inputs.hsn_code = field("HSN / SAC", "text");
                    inputs.id.onchange = () => {
                        const product = data.products.find(
                            (p) => String(p.id) === inputs.id.value
                        );
                        inputs.tax_category_id.value =
                            product?.tax_category_id || "";
                        inputs.hsn_code.value = product?.hsn_code || "";
                    };
                    inputs.id.onchange();
                    api.addRate(data, inputs.tax_category_id);
                } else if (kind.value) {
                    const company = kind.value === "company";
                    if (company) {
                        inputs.legal_name = field("Legal name", "text");
                        inputs.address = field("Registered address", "text");
                        inputs.registration_type = select("Registration type", [
                            ["regular", "Regular"],
                            ["composition", "Composition"],
                            ["unregistered", "Unregistered"],
                        ]);
                        inputs.effective_from = field("Effective from", "date");
                    }
                    inputs.state_code = select(
                        "State",
                        Object.entries(data.states)
                    );
                    inputs.gstin = field(
                        "GSTIN (leave blank only if unregistered)",
                        "text",
                        company ? "" : data.customer.tax_no || ""
                    );
                    inputs.gstin.required = false;
                    inputs.gstin.oninput = () => {
                        if (inputs.gstin.value.length >= 2)
                            inputs.state_code.value = inputs.gstin.value.slice(
                                0,
                                2
                            );
                    };
                    inputs.gstin.oninput();
                }
                link(body, "GST settings", cfg.settings);
                return inputs;
            };
            let inputs = render();
            kind.onchange = () => {
                error.textContent = "";
                inputs = render();
            };
            button("Save GST details", async () => {
                if (
                    ![kind, ...Object.values(inputs)].every((i) =>
                        i.reportValidity()
                    )
                )
                    return;
                const payload = { kind: kind.value };
                if (kind.value === "customer") payload.id = data.customer.id;
                for (const [key, input] of Object.entries(inputs))
                    payload[key] = input.value.trim();
                lock(true);
                try {
                    const result = await json(cfg.save, payload);
                    if (!result.saved)
                        throw Error("Check GST settings before retrying.");
                    show(
                        "GST details saved",
                        "Your entries are still here. Review taxes and submit your form again."
                    );
                } catch (e) {
                    error.textContent = e.message;
                } finally {
                    lock(false);
                }
            });
        } catch (e) {
            if (current(rev)) {
                error.textContent = e.message;
                link(body, "GST settings", cfg.settings);
            }
        }
    };
    const $ = window.jQuery;
    const salesForm = find("#sale-entry-form");
    if (salesForm) {
        const setup = document.createElement("button");
        setup.type = "button";
        setup.textContent = "GST setup";
        setup.className = "btn btn-sm btn-outline-primary my-1";
        setup.onclick = () =>
            api.gst(
                "Check the customer, product or company registration before billing."
            );
        salesForm.before(setup);
        // The sales grid initially loads commercial quantities only. Apply the
        // matching saved eye once, without replacing a manual correction.
        const table = find("#order-table-body");
        if ($ && table) {
            const pending = new Map();
            const fill = () => {
                if (!pending.size) return;
                const order = salesForm.querySelector(
                    "[name=sales_order_id]"
                )?.value;
                for (const row of table.querySelectorAll(
                    "tr[data-order-item-id]"
                )) {
                    const item = pending.get(row.dataset.orderItemId);
                    if (
                        !item ||
                        String(item.order_id) !== order ||
                        String(item.product_id) !==
                            row.querySelector(".row-product-id")?.value
                    )
                        continue;
                    pending.delete(row.dataset.orderItemId);
                    for (const key of [
                        "lr",
                        "sph",
                        "cyl",
                        "axis",
                        "addition",
                        "dia",
                        "base",
                    ]) {
                        const input = row.querySelector(".row-" + key);
                        const value = item.optical_spec_json?.[key];
                        if (input && !input.value && value != null)
                            input.value = value;
                    }
                    window.zoloDocumentWorkspace?.touch();
                }
            };
            new MutationObserver(fill).observe(table, {
                childList: true,
                subtree: true,
                attributes: true,
                attributeFilter: ["data-order-item-id"],
            });
            $(document).on("ajaxSuccess.lensdesk", (_, xhr, options) => {
                const url = new URL(options.url, location.href);
                if (
                    url.origin !== location.origin ||
                    !/\/commercial\/orders\/sale\/\d+$/.test(url.pathname)
                )
                    return;
                pending.clear();
                for (const item of xhr.responseJSON?.data?.items || [])
                    if (item.optical_spec_json)
                        pending.set(String(item.id), item);
                fill();
            });
        }
    }
    if ($ && find("#btn-submit-settlement")) {
        $.ajaxPrefilter((options) => {
            const path = new URL(options.url, location.href);
            if (
                path.origin !== location.origin ||
                ![cfg.dues, cfg.batch].some(
                    (url) => new URL(url).pathname === path.pathname
                )
            )
                return;
            options.error = (xhr) => {
                $("#btn-submit-settlement")
                    .prop("disabled", false)
                    .text("Record settlement (Ctrl+Enter)");
                const data = xhr.responseJSON || {};
                const text =
                    Object.values(data.errors || {})
                        .flat()
                        .join(" ") ||
                    data.message ||
                    "";
                const msg = /AccountOpenItem|No query results/i.test(text)
                    ? "No matching receivable. Ask accounting to check this bill’s journal and outstanding balance."
                    : xhr.status === 422
                    ? text
                    : "Could not verify payment. Check the payment register before retrying.";
                const key = /account/i.test(msg)
                    ? "account"
                    : /date/i.test(msg)
                    ? "date"
                    : /amount/i.test(msg)
                    ? "amount"
                    : /method/i.test(msg)
                    ? "method"
                    : null;
                if (key && !data.review_bills)
                    return api.fix(msg, find("#form-" + key));
                show("Check payment", msg);
                if (data.review_bills) {
                    const list = document.createElement("p");
                    list.textContent = data.review_bills.join(", ");
                    body.append(list);
                    button("Copy bill references", async () => {
                        try {
                            await navigator.clipboard.writeText(
                                list.textContent
                            );
                            error.textContent = "Copied.";
                        } catch {
                            error.textContent =
                                "Select and copy the bill references above.";
                        }
                    });
                }
            };
        });
    }
})();
