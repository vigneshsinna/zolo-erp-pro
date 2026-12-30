// Each row owns one original Sales form. Separate documents isolate the ERP's
// fixed IDs, selectpickers, row handlers, draft version and posting key.
(() => {
    "use strict";
    const config = document.currentScript.dataset;
    const host = window.frameElement;
    if (host?.hasAttribute("data-lens-bill")) {
        // Only the first list read for this exact Sales editor can be shared.
        // Version checks, saves, deletes, individual reads and retries use native transport.
        const source = host.lensDraftSource;
        if (source && source.scope === config.sheetScope) {
            let consumed = false;
            window.jQuery.ajaxTransport("+json", (options) => {
                if (
                    consumed ||
                    options.type !== "GET" ||
                    new URL(options.url, location.href).href !== source.url
                )
                    return;
                consumed = true;
                delete host.lensDraftSource;
                let cancelled = false;
                return {
                    send(_, complete) {
                        source.data.then((text) => {
                            if (cancelled) return;
                            if (text) complete(200, "OK", { text });
                            else complete(503, "Draft list unavailable");
                        });
                    },
                    abort() {
                        cancelled = true;
                    },
                };
            });
        }
        return;
    }
    const byId = (id) => document.getElementById(id);
    const defaults = [
        "bill_date",
        "entry_date",
        "series_id",
        "form_warehouse_id",
        "form_biller_id",
    ];
    const node = (tag, cls, text) => {
        const el = document.createElement(tag);
        el.className = cls;
        if (text) el.textContent = text;
        return el;
    };
    function button(text, action, tone = "secondary") {
        const el = node("button", "btn btn-sm btn-" + tone, text);
        el.type = "button";
        el.onclick = action;
        return el;
    }
    function mount() {
        const ws = window.zoloDocumentWorkspace;
        const form = byId("sale-entry-form");
        if (
            !config.billScope ||
            !ws?.canSaveDraft() ||
            !form ||
            form.dataset.ordersMode === "1"
        )
            return;
        const params = new URLSearchParams(location.search);
        const bills = document.querySelector(
            '.command-center-nav [data-nav-tab="bills"]'
        );
        if (
            !bills ||
            params.get("edit") ||
            params.get("returns") === "1" ||
            params.get("orders") === "1" ||
            params.get("view") === "orders"
        )
            return;
        const launch = button("Bill sheet", open, "primary");
        launch.id = "ld-sheet-open";
        launch.setAttribute("aria-haspopup", "dialog");
        bills.after(launch);
        const dialog = node("dialog", "ld-bill-sheet");
        dialog.setAttribute("aria-label", "Multi-bill sheet");
        document.body.append(dialog);
        const header = node("div", "ld-sheet-head");
        const list = node("div", "ld-sheet-list");
        const title = node("strong", "", "Bill sheet");
        const add = button("+ New bill", () => append(null, true), "primary");
        const leave = button("Back to Sales", exit);
        const status = node("span", "ld-sheet-status");
        status.setAttribute("role", "status");
        const shared = node("div", "ld-sheet-common");
        const controls = new Map();
        const rows = new Set();
        // Share one pristine same-origin response for this sheet only. Never
        // serialize the live document, which may contain edits or linked items.
        let template;
        const scope = config.sheetScope;
        const recoveryKey = "ld.sheet." + scope;
        // Store presentation only. Bills and their versions always come from the workspace.
        let recovery, exited = false;
        try {
            if (performance.getEntriesByType("navigation")[0]?.type === "reload" &&
                !params.size && !location.hash) {
                recovery = JSON.parse(sessionStorage.getItem(recoveryKey));
            }
            sessionStorage.removeItem(recoveryKey);
        } catch { /* Storage can be unavailable. */ }
        window.addEventListener("beforeunload", event => {
            if (!dialog.open || exited) return;
            if ([...rows].some(row => row.busy || row.ws?.isDirty())) {
                event.preventDefault();
                event.returnValue = true;
            }
        });
        window.addEventListener("pagehide", () => {
            if (!dialog.open || exited || !scope) return;
            try {
                sessionStorage.setItem(recoveryKey, JSON.stringify({
                    count: rows.size,
                    expanded: [...rows].filter(r => r.el.classList.contains("ld-open"))
                        .map(r => String(r.ws?.activeDraftId() || r.draft || "blank-" + r.number)),
                }));
            } catch { /* The ERP still owns draft persistence. */ }
        });
        const draftUrl = new URL(ws.adapter.baseUrl + "/drafts", location.href);
        // Fetch once per visible group, concurrently with the form. Keep no
        // draft data in browser storage. Later groups request current versions.
        function readDrafts() {
            return fetch(draftUrl, {
                mode: "same-origin",
                cache: "no-store",
                redirect: "error",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
            })
                .then((response) => {
                    if (
                        !response.ok ||
                        !response.headers
                            .get("content-type")
                            ?.includes("application/json")
                    )
                        throw Error("Unable to load drafts");
                    return response.text();
                })
                .catch(() => null);
        }
        async function loadForm() {
            const source = new URL(config.sales);
            source.searchParams.set("new", "1");
            if (source.origin !== location.origin)
                throw Error("Invalid Sales origin");
            const response = await fetch(source, {
                headers: { "X-LensDesk-Editor": scope },
                redirect: "error",
                cache: "no-store",
            });
            if (
                !response.ok ||
                !response.headers.get("Content-Type")?.includes("text/html")
            )
                throw Error("Sales unavailable");
            const html = await response.text();
            if (!html.includes('data-sheet-scope="' + scope + '"'))
                throw Error("Sales context changed");
            return html;
        }
        // Restore only visible bills. Once opened, keep each editor mounted so it
        // retains its selection, validation and draft version during scrolling.
        const visible = new IntersectionObserver(
            (entries) => {
                let group;
                for (const entry of entries) {
                    // Earlier editors expand in this same callback. Recheck the
                    // current bounds before starting a row pushed below the fold.
                    if (
                        !entry.isIntersecting ||
                        entry.target.getBoundingClientRect().top >=
                            list.getBoundingClientRect().bottom
                    )
                        continue;
                    visible.unobserve(entry.target);
                    const row = [...rows].find((r) => r.el === entry.target);
                    if (!row) continue;
                    group ??= readDrafts();
                    row.start(group);
                }
            },
            { root: list }
        );
        const max =
            Number(byId("document-tab-count").textContent.split("/")[1]) || 10;
        let serial = 0;
        let closing = false;
        header.append(title, status, add, leave);
        dialog.append(header, shared, list);
        const notice = document.querySelector("#content > .z-license-banner");
        if (notice) header.after(notice.cloneNode(true));
        dialog.addEventListener("cancel", (e) => {
            e.preventDefault();
            exit();
        });
        const values = () =>
            Object.fromEntries([...controls].map(([id, el]) => [id, el.value]));
        function update() {
            [...rows].forEach(
                (r, i) =>
                    r.ws &&
                    r.frame.contentDocument?.body.classList.toggle(
                        "ld-even",
                        i % 2 === 1
                    )
            );
            title.textContent = "Bill sheet · " + rows.size + " / " + max;
            add.disabled = closing || rows.size >= max;
        }
        function buildDefaults() {
            shared.replaceChildren(node("strong", "", "New bill defaults"));
            controls.clear();
            for (const id of defaults) {
                const source = byId(id);
                if (!source) continue;
                const copy = source.cloneNode(true);
                copy.id = "ld-common-" + id;
                copy.removeAttribute("name");
                copy.removeAttribute("tabindex");
                copy.removeAttribute("aria-hidden");
                copy.className = "form-control form-control-sm";
                copy.value = source.value;
                const label = node(
                    "label",
                    "",
                    source.closest("[data-bill-field]")?.dataset
                        .billFieldLabel || id
                );
                label.append(copy);
                controls.set(id, copy);
                shared.append(label);
                copy.onchange = () => {
                    for (const row of rows) {
                        row.fit?.();
                        if (
                            !row.draft &&
                            !row.ws?.activeDraftId() &&
                            !row.ws?.isDirty()
                        ) {
                            row.initial = values();
                            if (row.apply) {
                                row.ws.mute(row.apply);
                                row.ws.markClean();
                            }
                        }
                    }
                };
            }
        }
        // Start the isolated form request on intent, never on ordinary Sales navigation.
        const warm = () => {
            if (template || dialog.open || byId("edit-sale-id")?.value) return;
            const pending = template = loadForm();
            pending.catch(() => { if (template === pending) template = null; });
            setTimeout(() => {
                if (!dialog.open && template === pending) template = null;
            }, 15000);
        };
        launch.addEventListener("pointerenter", warm);
        launch.addEventListener("focus", warm);
        async function open() {
            if (dialog.open || launch.disabled) return;
            if (
                byId("edit-sale-id")?.value ||
                byId("comm-entry-workspace").classList.contains("is-view-mode")
            ) {
                ws.status(
                    "Close the saved bill before opening Bill sheet.",
                    true
                );
                return;
            }
            launch.disabled = true;
            try {
                // A linked order can be populated without a user edit. Preserve it before opening the sheet.
                const populated = !ws.adapter.empty(ws.snapshot());
                if (populated && !ws.activeDraftId()) {
                    if (!(await ws.saveDraft())) return;
                } else if (ws.isDirty() && !(await ws.flush())) return;
                buildDefaults();
                dialog.showModal();
                const saved = ws.tabs.filter((t) => t.draftId);
                const current = ws.activeDraftId();
                saved.sort(
                    (a, b) =>
                        Number(b.draftId === current) -
                        Number(a.draftId === current)
                );
                for (const tab of saved) append(tab);
                const count = Number.isInteger(recovery?.count) ? recovery.count : 2;
                while (rows.size < Math.min(max, Math.max(2, count))) append();
            } finally {
                launch.disabled = false;
            }
        }
        async function exit() {
            if (closing) return;
            closing = leave.disabled = true;
            update();
            try {
                list.inert = true;
                for (const row of rows) {
                    if (!row.ws) continue;
                    if (
                        row.busy ||
                        row.frame.contentDocument?.getElementById(
                            "btn-form-save"
                        )?.disabled ||
                        !(await row.ws.flush()) ||
                        row.ws.isDirty()
                    ) {
                        status.textContent =
                            "Check bill " + row.number + " before leaving.";
                        row.el.scrollIntoView({ block: "nearest" });
                        return;
                    }
                }
                ws.leave();
                exited = true;
                location.assign(config.sales);
            } finally {
                list.inert = false;
                closing = leave.disabled = false;
                update();
            }
        }
        function remove(row, message) {
            visible.unobserve(row.el);
            rows.delete(row);
            row.el.remove();
            status.textContent = message;
            update();
        }
        function append(tab, scroll = false) {
            if (rows.size >= max) return;
            const number = ++serial;
            const el = node("div", "ld-sheet-row");
            el.setAttribute("aria-label", "Bill " + number);
            const side = node("div", "ld-sheet-side");
            el.setAttribute("role", "group");
            const frame = node("iframe", "ld-sheet-editor");
            frame.setAttribute("data-lens-bill", "");
            frame.inert = true;
            frame.title = "Bill " + number;
            const loading = node(
                "span",
                "ld-sheet-loading",
                tab?.partyName || "Loading bill…"
            );
            const lines = tab?.snapshot?.form?.lines || [];
            const first = lines[0]?.controls?.find(
                (c) => c.name === "product_name_text[]"
            )?.value;
            if (first)
                loading.append(
                    node(
                        "small",
                        "ld-sheet-preview",
                        first +
                            (lines.length > 1 ? " +" + (lines.length - 1) : "")
                    )
                );
            loading.setAttribute("role", "status");
            frame.id = "ld-editor-" + number;
            const row = {
                number,
                el,
                frame,
                draft: tab?.draftId,
                initial: values(),
            };
            const details = button("⌄", () =>
                expand(!el.classList.contains("ld-open"))
            );
            details.setAttribute("aria-controls", frame.id);
            details.setAttribute("aria-label", "Details for bill " + number);
            details.setAttribute("aria-expanded", "false");
            details.disabled = true;
            const info = node("small", "ld-sheet-state");
            side.append(
                node("strong", "", String(number).padStart(2, "0")),
                details,
                info
            );
            el.append(side, loading);
            rows.add(row);
            update();
            function expand(open) {
                el.classList.toggle("ld-open", open);
                frame.contentDocument.body.classList.toggle(
                    "ld-sheet-extra",
                    open
                );
                details.textContent = open ? "⌃" : "⌄";
                details.setAttribute("aria-expanded", String(open));
                row.fit?.();
            }
            function unavailable() {
                loading.classList.remove("ld-starting");
                loading.hidden = false;
                loading.textContent =
                    "Bill unavailable. Return to Sales and check this draft.";
                frame.hidden = true;
                row.ws = null;
                details.disabled = true;
            }
            const connect = () => {
                const w = frame.contentWindow,
                    d = frame.contentDocument;
                if (!rows.has(row)) return;
                if (!d) return unavailable();
                const script = d.querySelector("script[data-bill-scope]");
                if (
                    script?.dataset.sheetScope !== scope ||
                    !d.getElementById("sale-entry-form")
                )
                    return unavailable();
                const ready = () => {
                    const editor = w.zoloDocumentWorkspace;
                    if (
                        !editor?.canSaveDraft() ||
                        (row.draft &&
                            Number(editor.activeDraftId()) !==
                                Number(row.draft))
                    )
                        return unavailable();
                    if (!row.draft && editor.activeDraftId())
                        return unavailable();
                    row.ws = editor;
                    const get = (id) => d.getElementById(id);
                    const bill = get("sale-entry-form");
                    // Server-rendered forms contain a per-submission key. Each
                    // isolated editor must have its own before it becomes usable.
                    const key = bill.querySelector('[name="idempotency_key"]');
                    if (key)
                        key.value = key.defaultValue = w.crypto.randomUUID();
                    const fields = bill.querySelector(".doc-primary-fields");
                    fields.classList.remove("z-essential");
                    d.body.classList.add("ld-sheet-bill", "ld-desk-focus");
                    update();
                    const jq = w.jQuery;
                    // Bootstrap's automatic size uses the short iframe viewport.
                    // Bound the list instead and let the frame follow the menu.
                    jq(bill).find("select.selectpicker").each(function () {
                        const picker = jq(this).data("selectpicker");
                        if (!picker) return;
                        picker.options.size = 6;
                        picker.options.dropupAuto = false;
                    });
                    jq(d).on("shown.bs.select hidden.bs.select", () => row.fit?.());
                    row.apply = () => {
                        for (const [id, value] of Object.entries(row.initial)) {
                            const field = get(id);
                            if (field && field.value !== value && value)
                                jq(field).val(value).trigger("change");
                        }
                    };
                    if (!row.draft) {
                        editor.mute(row.apply);
                        editor.markClean();
                    }
                    const plus = button("+ Item", () =>
                        get("btn-add-item-row").click()
                    );
                    plus.classList.add("ld-plus-line");
                    bill.querySelector(".standard-mode-actions").prepend(plus);
                    const banner = get("document-draft-banner");
                    const state = get("document-tab-status");
                    const sync = () => {
                        info.textContent = state.classList.contains("is-error")
                            ? "Check"
                            : editor.activeDraftId()
                            ? "Draft"
                            : "New";
                        info.title = state.textContent;
                        if (
                            !banner.hidden ||
                            state.classList.contains("is-error")
                        )
                            expand(true);
                    };
                    const observe = new MutationObserver(sync);
                    observe.observe(state, {
                        childList: true,
                        attributes: true,
                    });
                    observe.observe(banner, {
                        childList: true,
                        attributes: true,
                    });
                    sync();
                    if (
                        !get("order-table-body").querySelector(
                            ".order-item-row"
                        )
                    ) {
                        editor.mute(() => get("btn-add-item-row").click());
                        editor.markClean();
                    }
                    bill.addEventListener("invalid", () => expand(true), true);
                    // The native form focuses newly inserted item rows. Keep background
                    // editors inert through initialization so they cannot steal the cursor.
                    frame.inert = false;
                    loading.hidden = true;
                    details.disabled = false;
                    if (recovery?.expanded?.includes(String(row.draft || "blank-" + number)))
                        expand(true);
                    const resize = () => {
                        const full = !!d.querySelector(
                            "dialog[open],.modal.show,.modal.in,.swal2-container,.modal-backdrop"
                        );
                        el.classList.toggle("ld-overlay", full);
                        if (full) return;
                        let popup = jq(
                            ".dropdown-menu:not(.inner):visible, .ui-autocomplete:visible"
                        )
                            .toArray()
                            .reduce(
                                (bottom, menu) =>
                                    Math.max(
                                        bottom,
                                        Math.ceil(
                                            menu.getBoundingClientRect().bottom
                                        ) + 8
                                    ),
                                0
                            );
                        // Popper can initially shift the list over the button in
                        // a short viewport. Reserve space for its natural placement.
                        for (const toggle of bill.querySelectorAll(
                            '.bootstrap-select > button[aria-expanded="true"]'
                        )) {
                            const menu = jq(toggle.parentElement.querySelector("select"))
                                .data("selectpicker")?.$menu?.[0];
                            if (menu?.offsetHeight)
                                popup = Math.max(popup, Math.ceil(toggle.getBoundingClientRect().bottom)
                                    + menu.offsetHeight + 12);
                        }
                        const overrides = defaults.filter(
                            (id) =>
                                get(id) &&
                                controls.has(id) &&
                                get(id).value !== controls.get(id).value
                        );
                        const hint = overrides
                            .map(
                                (id) =>
                                    controls.get(id).parentElement.firstChild
                                        .textContent +
                                    " " +
                                    (get(id).selectedOptions?.[0]?.text ||
                                        get(id).value)
                            )
                            .join(", ");
                        const label = hint
                            ? "Own settings: " + hint
                            : "Show or hide bill details";
                        if (details.title !== label) details.title = label;
                        const height = Math.ceil(
                            bill.getBoundingClientRect().bottom
                        );
                        const target = Math.max(height, popup, 110) + "px";
                        if (frame.style.height !== target)
                            frame.style.height = target;
                    };
                    let pending = false;
                    row.fit = () => {
                        if (pending) return;
                        pending = true;
                        w.requestAnimationFrame(() => {
                            pending = false;
                            if (rows.has(row)) resize();
                        });
                    };
                    bill.addEventListener("change", row.fit);
                    new ResizeObserver(row.fit).observe(bill);
                    new MutationObserver(row.fit).observe(d.body, {
                        subtree: true,
                        childList: true,
                        attributes: true,
                        attributeFilter: ["class", "open", "hidden"],
                    });
                    row.fit();
                    w.addEventListener(
                        "keydown",
                        (e) => {
                            if (
                                !el.classList.contains("ld-overlay") &&
                                e.key === "F2"
                            ) {
                                e.preventDefault();
                                e.stopImmediatePropagation();
                                add.click();
                            }
                        },
                        true
                    );
                    jq(d).on("ajaxSend.ldSheet", (_, xhr, opts) => {
                        if (
                            opts.type !== "POST" ||
                            new URL(opts.url, w.location.href).pathname !==
                                new URL(bill.action).pathname
                        )
                            return;
                        row.busy = true;
                        xhr.always(() => {
                            row.busy = false;
                        });
                        xhr.done((result) => {
                            if (result?.data?.id || result?.id) {
                                editor.leave();
                                setTimeout(
                                    () =>
                                        remove(
                                            row,
                                            "Bill " + number + " saved."
                                        ),
                                    0
                                );
                            }
                        });
                    });
                    // Only close the sheet row when the existing discard confirmation succeeds.
                    new MutationObserver(() => {
                        if (
                            !d.querySelector("#document-tab-list .is-active") &&
                            !editor.activeDraftId() &&
                            !editor.isDirty()
                        ) {
                            remove(row, "Bill " + number + " closed.");
                        }
                    }).observe(get("document-tab-list"), { childList: true });
                };
                if (w.zoloDocumentWorkspace?.ready) ready();
                else
                    d.addEventListener("zolo-workspace-ready", ready, {
                        once: true,
                    });
            };
            const url = new URL(config.sales);
            url.searchParams.set(row.draft ? "draft" : "new", row.draft || "1");
            row.start = async (data) => {
                loading.classList.add("ld-starting");
                frame.lensDraftSource = {
                    scope,
                    url: draftUrl.href,
                    data,
                };
                try {
                    template ??= loadForm();
                    const html = await template;
                    if (!rows.has(row)) return;
                    el.append(frame);
                    const doc = frame.contentDocument;
                    doc.open();
                    frame.contentWindow.history.replaceState(
                        null,
                        "",
                        url.href
                    );
                    doc.addEventListener("DOMContentLoaded", connect, {
                        once: true,
                    });
                    doc.write(html);
                    doc.close();
                } catch {
                    // Standard navigation also covers browsers without document.open support.
                    frame.onload = connect;
                    frame.src = url.href;
                    if (!frame.isConnected) el.append(frame);
                }
            };
            visible.observe(el);
            list.append(el);
            if (scroll) el.scrollIntoView({ block: "nearest" });
        }
        if (recovery && !ws.isDirty() && ws.adapter.empty(ws.snapshot())) open();
    }
    if (window.zoloDocumentWorkspace?.ready) mount();
    else
        document.addEventListener("zolo-workspace-ready", mount, {
            once: true,
        });
})();
