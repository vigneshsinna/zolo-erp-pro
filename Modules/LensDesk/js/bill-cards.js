// Optical add-on. Keep the one ERP form, draft engine, review and posting handlers.
(() => {
    "use strict";
    const scope = document.currentScript.dataset.billScope;
    const byId = (id) => document.getElementById(id);
    function mount() {
        const form = byId("sale-entry-form"),
            tabs = byId("document-tabs");
        const fields = form?.querySelector(".doc-primary-fields");
        const workspace = window.zoloDocumentWorkspace;
        const params = new URLSearchParams(location.search);
        if (
            !scope ||
            !fields ||
            !tabs ||
            !workspace?.canSaveDraft() ||
            byId("ld-cards") ||
            [
                "returns",
                "orders",
                "sales_order_id",
                "delivery_challan_id",
                "edit",
            ].some((k) => params.get(k)) ||
            params.get("view") === "orders" ||
            form.dataset.ordersMode === "1"
        )
            return;
        const nav = document.querySelector(
            ".commercial-workspace-view .command-center-nav"
        );
        if (!nav?.querySelector('[data-nav-tab="bills"]')) return;
        const button = (id, title) => {
            const el = document.createElement("button");
            el.type = "button";
            el.id = id;
            el.className = "btn btn-sm btn-secondary";
            el.textContent = title;
            return el;
        };
        const mode = button("ld-cards", "Bill cards");
        const arrow = button("ld-extra", "");
        const add = byId("document-tab-add");
        const originalLabel = add.querySelector("span").textContent;
        const choice = "lensdesk:cards:" + scope;
        const folded = new Map();
        const current = () =>
            tabs.querySelector(".is-active")?.dataset.tabId || "new";
        const common = [
            "bill_date",
            "entry_date",
            "series_id",
            "form_warehouse_id",
            "form_biller_id",
        ]
            .map(byId)
            .filter(Boolean);
        const commonLabel = document.createElement("strong");
        commonLabel.className = "ld-common";
        commonLabel.textContent = "Bill defaults";
        commonLabel.title =
            "Date, series, branch and biller carry forward to new bills. Existing drafts keep their own values.";
        fields.prepend(commonLabel);
        fields.append(arrow);
        if (!fields.id) fields.id = "ld-card-fields";
        arrow.setAttribute("aria-controls", fields.id);
        nav.querySelector('[data-nav-tab="bills"]').after(mode);
        const entry = byId("comm-entry-workspace");
        const marker = document.createComment("Draft strip");
        tabs.before(marker);
        const standard = byId("z-bill-details");
        const small = matchMedia("(max-width: 1150px), (max-height: 700px)");
        let cards = false;
        try {
            cards = localStorage.getItem(choice) === "1";
        } catch {}
        let autoFold = false;
        function expand(open) {
            form.classList.toggle("ld-expanded", open);
            arrow.textContent = open ? "▴ Less" : "▾ Details";
            arrow.setAttribute("aria-expanded", String(open));
        }
        // Each draft has two independently focusable buttons (open and discard).
        // A tablist cannot contain the discard buttons, so expose an ordinary list.
        const list = byId("document-tab-list");
        function labelDrafts() {
            list.setAttribute("role", "list");
            for (const item of list.querySelectorAll(".document-tab")) {
                item.setAttribute("role", "listitem");
                const open = item.querySelector(".document-tab-open");
                open.removeAttribute("role");
                open.removeAttribute("aria-selected");
                open.setAttribute(
                    "aria-current",
                    String(item.classList.contains("is-active"))
                );
            }
        }
        function describeCards() {
            for (const card of tabs.querySelectorAll(".document-tab")) {
                const tab = workspace.tabs.find(
                    (item) => item.id === card.dataset.tabId
                );
                const active = card.classList.contains("is-active");
                const count = active
                    ? workspace.snapshot().form.lines.length
                    : tab?.snapshot?.form?.lines?.length;
                const open = card.querySelector(".document-tab-open");
                let info = open.querySelector(".ld-lines");
                if (!info) {
                    info = document.createElement("small");
                    info.className = "ld-lines";
                    open.append(info);
                }
                info.textContent = tab?.conflict
                    ? "Review conflict"
                    : count == null
                    ? "Open bill"
                    : count + (count === 1 ? " item" : " items");
            }
        }
        function refresh() {
            const editable =
                !entry.classList.contains("is-view-mode") &&
                !byId("edit-sale-id")?.value &&
                form.dataset.ordersMode !== "1" &&
                !form.querySelector(
                    '[name="sales_order_id"][value]:not([value=""])'
                );
            const on = cards && editable;
            if (on && tabs.parentElement !== entry) entry.prepend(tabs);
            if (!on && tabs.parentElement === entry) marker.after(tabs);
            mode.disabled = !editable;
            mode.textContent = on ? "Draft tabs" : "Bill cards";
            mode.setAttribute("aria-pressed", String(on));
            document.body.classList.toggle("ld-cards", on);
            add.querySelector("span").textContent = on
                ? "New bill"
                : originalLabel;
            if (on && fields.classList.contains("z-essential"))
                fields.classList.remove("z-essential");
            if (!on && standard)
                fields.classList.toggle(
                    "z-essential",
                    standard.getAttribute("aria-expanded") === "false"
                );

            // Auto-fold the normal view only until the operator chooses a detail level.
            if (
                !on &&
                editable &&
                small.matches &&
                !autoFold &&
                standard?.getAttribute("aria-expanded") !== "false"
            ) {
                fields.classList.add("ld-small");
            } else fields.classList.remove("ld-small");
            expand(folded.get(current()) === false);
            labelDrafts();
            if (on) {
                describeCards();
                const active = list.querySelector(".is-active");
                if (active) {
                    const box = active.getBoundingClientRect();
                    const area = list.getBoundingClientRect();
                    if (
                        box.top < area.top ||
                        box.bottom > area.bottom ||
                        box.left < area.left ||
                        box.right > area.right
                    ) {
                        active.scrollIntoView({
                            block: "nearest",
                            inline: "nearest",
                        });
                    }
                }
            }
        }
        mode.onclick = () => {
            cards = !cards;
            try {
                localStorage.setItem(choice, cards ? "1" : "0");
            } catch {}
            refresh();
            window.dispatchEvent(new Event("resize"));
        };
        arrow.onclick = () => {
            const open = !form.classList.contains("ld-expanded");
            folded.set(current(), !open);
            expand(open);
        };
        function reveal() {
            autoFold = true;
            fields.classList.remove("ld-small");
            if (document.body.classList.contains("ld-cards")) {
                folded.set(current(), false);
                expand(true);
            }
        }
        fields.addEventListener("invalid", reveal, true);
        standard?.addEventListener("click", () => {
            autoFold = true;
            fields.classList.remove("ld-small");
        });
        for (const id of ["btn-toggle-bill-fields", "btn-navbar-bill-fields"])
            byId(id)?.addEventListener("click", reveal);
        // Use the ERP's reset event for both New bill and F2. Draft restoration must never inherit defaults.
        const defaults = new Map();
        function remember() {
            if (document.body.classList.contains("ld-cards"))
                common.forEach((el) => defaults.set(el, el.value));
        }
        add.addEventListener("click", remember, true);
        document.addEventListener(
            "keydown",
            (e) => {
                if (e.key === "F2") remember();
            },
            true
        );
        window.jQuery(document).on("command-center-reset.ldCards", () => {
            if (
                window._isRestoringWorkspace ||
                !document.body.classList.contains("ld-cards")
            ) {
                defaults.clear();
                return;
            }
            defaults.forEach((value, el) => {
                if (
                    !value ||
                    (el.options &&
                        !Array.from(el.options).some(
                            (opt) => opt.value === value && !opt.disabled
                        ))
                )
                    return;
                if (el.value !== value)
                    window.jQuery(el).val(value).trigger("change");
            });
            defaults.clear();
        });
        const observer = new MutationObserver(refresh);
        observer.observe(byId("document-tab-list"), { childList: true });
        observer.observe(entry, {
            attributes: true,
            attributeFilter: ["class"],
        });
        observer.observe(form, {
            attributes: true,
            attributeFilter: ["data-orders-mode"],
        });
        const rows = byId("order-table-body");
        if (rows)
            new MutationObserver(() => {
                if (document.body.classList.contains("ld-cards"))
                    describeCards();
            }).observe(rows, { childList: true });
        small.addEventListener("change", refresh);
        refresh();
    }
    if (window.zoloDocumentWorkspace?.ready) mount();
    else
        document.addEventListener("zolo-workspace-ready", mount, {
            once: true,
        });
})();
