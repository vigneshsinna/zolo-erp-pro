const { chromium } = require("playwright"),
    assert = require("node:assert/strict");
(async () => {
    const base = "http://127.0.0.1:18092";
    assert.match(process.env.DB_DATABASE, /^zolo_test_/);
    assert.equal(process.env.ERP_TEST_MYSQL, "1");
    assert.match(process.env.ADMIN_USER, /^br_opt_[A-Z0-9]+$/);
    assert.ok(process.env.ADMIN_PASSWORD);
    const browser = await chromium.launch({ channel: "msedge" });
    const p = await browser.newPage({
        baseURL: base,
        viewport: { width: 1280, height: 720 },
    });
    p.setDefaultTimeout(30000);
    await p.route("**/*", (r) =>
        new URL(r.request().url()).origin === base ? r.continue() : r.abort()
    );
    const errors = [];
    p.on("pageerror", (e) => errors.push(e.message.slice(0, 120)));
    p.on("response", (r) => {
        if (
            r.request().resourceType() === "document" ||
            r.url().includes("/lens-desk/") ||
            r.request().method() === "POST"
        )
            console.log(r.status(), new URL(r.url()).pathname);
    });
    p.on("dialog", (d) =>
        d.type() === "beforeunload" ? d.accept() : d.dismiss()
    );
    const go = (path) => p.goto(path, { waitUntil: "domcontentloaded" });
    const nav = async (sel) =>
        Promise.all([
            p.waitForNavigation({ waitUntil: "domcontentloaded" }),
            p.click(sel),
        ]);
    try {
        await go("/login");
        await p.fill("#login-username", process.env.ADMIN_USER);
        await p.fill("#login-password", process.env.ADMIN_PASSWORD);
        await nav("#login-form [type=submit]");
        if (p.url().includes("select-company"))
            await nav("form.cp-card [type=submit]");
        await go("/lens-desk/settings");
        assert.equal(
            await p.getByText("Disable LensDesk", { exact: true }).count(),
            1
        );
        if (process.env.LENS_DESK_TEST_SHEET === "1") {
            await go("/sales");
            await p.setViewportSize({width:1113,height:625});
            const rows = p.locator(".ld-sheet-row");
            await p.waitForSelector("#ld-sheet-open");
            const loads=[];
            let draftReads=0;
            p.on("request",r=>{
                if (new URL(r.url()).pathname==="/commercial/sale/drafts" && r.method()==="GET") draftReads++;
            });
            p.on("request", r=>{if(new URL(r.url()).pathname==="/sales" && r.method()==="GET")loads.push(r);});
            const editor = i => rows.nth(i).frameLocator("iframe");
            const ready = i => editor(i).locator("body.ld-sheet-bill").waitFor({state:"attached"});
            await p.click("#ld-sheet-open");
            await Promise.all([ready(0),ready(1)]);
            assert.equal(await editor(0).locator("nav.side-navbar").count(),0);
            assert.equal(await editor(0).locator('script[src*="dataTables.buttons"]').count(),0);
            assert.equal(await p.locator(".ld-sheet-list").evaluate(el=>el.scrollTop),0);
            assert.equal(draftReads,1,"Opening the first two rows shares one draft list");
            assert.equal(loads.length,1,"Reuse one pristine form for both bills");
            const keys=await p.locator(".ld-sheet-editor").evaluateAll(frames=>frames.slice(0,2).map(frame=>
                frame.contentDocument.querySelector('#sale-entry-form [name="idempotency_key"]').value));
            assert.ok(keys[0] && keys[1] && keys[0]!==keys[1]);
            const second = await rows.nth(1).boundingBox();
            assert.ok(second.y+second.height<=625);
            const count = await rows.count();
            const add = p.getByRole("button",{name:"+ New bill",exact:true});
            const date = await p.inputValue("#ld-common-bill_date");
            const marker = "Sheet "+Date.now();
            for (const [i,name] of ["Second Optical","Lens Gate Customer"].entries()){
                await add.click();
                const index = count+i;
                await ready(index);
                const f=editor(index);
                assert.equal(await f.locator("#bill_date").inputValue(),date);
                await f.locator("button[data-id=customer_id]").click();
                await f.locator(".bs-container > .dropdown-menu.show").evaluate(menu => {
                    const list = menu.querySelector(".inner");
                    if (list.clientHeight < 32) throw Error("Customer results clipped");
                });
                await f.locator(".bs-container .bs-searchbox input").fill(name);
                await f.locator(".dropdown-menu.show").getByText(name).first().click();
                await rows.nth(index).getByRole("button").press("Enter");
                await f.locator("#inline-end-user-name").fill(marker+i);
                await f.locator("#inline-fitting-charge").fill("2"+i);
                await rows.nth(index).getByRole("button").click();
                assert.equal(await f.locator("#inline-end-user-name").isVisible(),false);
                await f.locator("#order-table .row-item-name").first().fill("LB-36");
                await f.locator(".ui-autocomplete:visible .item-code-badge").filter({hasText:"LB-364"}).first().click();
                assert.ok(+await f.locator("#order-table .row-product-id").first().inputValue()>0);
            }
            await editor(count).locator("#btn-form-review").click();
            await editor(count).getByText(/Reviewed by server/).waitFor();
            await editor(count).locator(".ld-plus-line").click();
            assert.equal(await editor(count).locator("#order-table .order-item-row").count(),2);
            assert.equal(await editor(count+1).locator("#order-table .order-item-row").count(),1);
            for (const [width,height] of [[390,844],[1024,640],[1920,1080],[1366,768]]) {
                await p.setViewportSize({width,height});
                assert.ok(await p.locator(".ld-sheet-list").evaluate(el=>el.scrollWidth<=el.clientWidth+1));
            }
            await Promise.all([p.waitForNavigation({waitUntil:"domcontentloaded"}),p.getByText("Back to Sales",{exact:true}).click()]);
            await p.click("#ld-sheet-open");
            await ready(0);
            await rows.first().getByRole("button").click();
            await p.reload({waitUntil:"domcontentloaded"});
            await ready(0);
            assert.equal(await rows.first().getByRole("button").getAttribute("aria-expanded"),"true");
            const seen = new Set();
            for(let i=0;i<await rows.count();i++){
                await rows.nth(i).scrollIntoViewIfNeeded();
                await ready(i);
                const f=editor(i);
                const wearer=await f.locator("#inline-end-user-name").inputValue();
                if(!wearer.startsWith(marker))continue;
                const n=wearer.slice(-1);
                assert.equal(await f.locator("#inline-fitting-charge").inputValue(),"2"+n);
                assert.ok((await f.locator("#customer_id option:checked").textContent()).includes(n==="0"?"Second Optical":"Lens Gate Customer"));
                seen.add(n);
            }
            assert.equal(seen.size,2);
            assert.deepEqual(errors,[]);
            console.log("Multi-bill sheet passed");
            if(process.env.LENS_DESK_ONLY_SHEET==="1") return;
            await go("/sales");
        }
        if (process.env.LENS_DESK_TEST_CARDS === "1") {
            await go("/sales");
            await p.setViewportSize({width:1113,height:625});
            await p.waitForSelector("#ld-extra");
            const room = async () => {
                const grid = p.locator("#sale-entry-form .items-container > .table-responsive");
                await p.waitForFunction(() => document.querySelector("#sale-entry-form .items-container > .table-responsive").clientHeight >= 200);
                assert.ok((await grid.boundingBox()).height >= 200);
                assert.ok(await p.evaluate(()=>document.documentElement.scrollWidth <= innerWidth + 1));
            };
            await room();
            await p.click("#ld-cards");
            await p.click("#document-tab-add");
            const party = async name => p.evaluate(text => {
                const field = document.getElementById("customer_id");
                const option = Array.from(field.options).find(o=>o.text.includes(text));
                window.jQuery(field).val(option.value).trigger("change").selectpicker("refresh");
            },name);
            await party("Second Optical");
            await p.click("#ld-extra");
            await p.fill("#inline-end-user-name","First wearer");
            await p.fill("#inline-fitting-charge","22.50");
            await p.fill("#ld-shipping","12");
            const date = await p.inputValue("#bill_date");
            await p.click("#document-tab-add");
            await p.waitForFunction(()=>document.getElementById("customer_id").value==="");
            assert.equal(await p.inputValue("#bill_date"),date);
            assert.equal(await p.inputValue("#inline-end-user-name"),"");
            assert.equal(await p.inputValue("#hidden-shipping-cost"),"0");
            await party("Lens Gate Customer");
            await p.click("#ld-extra");
            await p.fill("#inline-end-user-name","Second wearer");
            await Promise.all([p.waitForResponse(r=>r.url().endsWith("/sale/drafts") && r.request().method()==="POST" && r.ok()),p.click("#btn-form-save-as")]);
            await p.locator(".document-tab-open").filter({hasText:"Second Optical"}).last().click();
            await p.waitForFunction(()=>document.getElementById("inline-end-user-name").value==="First wearer");
            assert.equal(await p.inputValue("#inline-fitting-charge"),"22.50");
            assert.equal(await p.inputValue("#hidden-shipping-cost"),"12.00");
            if(await p.isVisible("#inline-end-user-name")) await p.click("#ld-extra");
            for(const [width,height] of [[1366,768],[1113,625],[390,844]]) {
                await p.setViewportSize({width,height});
                await room();
            }
            await p.click("#ld-cards");
            assert.equal(await p.inputValue("#inline-end-user-name"),"First wearer");
            assert.equal(await p.locator("#ld-cards").getAttribute("aria-pressed"),"false");
            await p.setViewportSize({width:1280,height:720});
        }
        await go("/commercial/optical/order-sheet?desk=default");
        await p.click("[data-lens-switch=simple]");
        await p.waitForURL("**/lens-desk/orders/create");
        const pick = async (selector, text) => {
            console.log("pick", text);
            const field = p.locator(selector).first();
            await field
                .locator("option")
                .filter({ hasText: text })
                .first()
                .waitFor({ state: "attached" });
            const btn = field
                .locator("..")
                .locator("button.dropdown-toggle")
                .first();
            if (await btn.isVisible()) {
                await btn.click();
                await p
                    .locator(".dropdown-menu.show li a:visible")
                    .filter({ hasText: text })
                    .first()
                    .click();
            } else
                await field.selectOption({
                    label: await field
                        .locator("option")
                        .filter({ hasText: text })
                        .first()
                        .innerText(),
                });
        };
        await pick("#ld-form select[name=customer]", "Lens Gate Customer");
        await pick("#ld-form select[name=product]", "LB-364");
        await pick("#ld-form select[name=source]", "Third-party");
        await pick("#ld-form select[name=supplier]", "Lens Stock");
        await pick("#ld-form select[name=side]", "Right only");
        await p.fill("[name=re_sph]", "-2.00");
        await p.fill("[name=re_cyl]", "-0.50");
        await p.click("#ld-add");
        const popup = p.locator("#ld-recovery[open]");
        await popup.locator("input").fill("90");
        await popup.getByText("Apply correction").click();
        assert.equal(await p.inputValue("[name=re_axis]"), "90");
        await p.click("#ld-add");
        assert.match(await p.innerText("#ld-lines"), /Awaiting receipt/);
        await p.reload({ waitUntil: "domcontentloaded" });
        await p.waitForSelector("#ld-lines tr");
        assert.match(await p.innerText("#ld-lines"), /Awaiting receipt/);
        const submit = async (selector, path) => {
            const response = p.waitForResponse(
                (r) =>
                    r.request().method() === "POST" &&
                    new URL(r.url()).pathname === path
            );
            await p.click(selector);
            const result = await response;
            const data = await result.json();
            assert.equal(result.status(), 201);
            return data;
        };
        const simple = await submit(
            "#ld-form button[type=submit]:last-child",
            "/lens-desk/orders"
        );
        await p.waitForSelector("#ld-saved:not(.d-none)");
        const bill = process.env.LENS_DESK_TEST_BILL;
        if (bill) {
            await p.getByText("Receive lenses", { exact: true }).click();
            const reference = popup.getByLabel("Supplier bill reference");
            await reference.fill("unknown-test-bill");
            await popup.getByText("Review receipt").click();
            await p.waitForFunction(
                () =>
                    document.querySelector("#ld-recovery-error").textContent
                        .length > 0
            );
            await reference.fill(bill);
            await popup.getByText("Review receipt").click();
            await popup.getByText("Confirm receipt").click();
            await popup.getByText("Receipt posted").waitFor();
            await popup.getByText("Back to form").click();
        }
        await nav("[data-lens-switch=default]");
        assert.ok(await p.locator(".ld-compact").count());
        await p.getByText("Exit focus", { exact: true }).waitFor();
        assert.ok(await p.locator(".ld-focus").count());
        for (const [width,height] of [[1024,640],[1280,720],[1366,768]]) {
            await p.setViewportSize({width,height});
            await p.locator(".oos-row-le .oos-discount").first().waitFor({state:"visible"});
            await p.waitForFunction(()=>{
                const grid=document.querySelector(".oos-table-wrap");
                return grid.scrollWidth<=grid.clientWidth+1 && grid.clientHeight>300 && document.documentElement.scrollWidth<=innerWidth;
            });
        }
        await p.getByText("Exit focus", { exact: true }).click();
        await pick("select.oos-customer", "Lens Gate Customer");
        await pick("select.oos-product", "LB-364");
        await p.locator("[data-eye=re][data-field=sph]").first().fill("-1.00");
        await p.locator("[data-eye=le][data-field=sph]").first().fill("PL");
        await p.locator(".oos-rate").first().fill("450");
        await p.locator("[data-eye=re][data-field=cyl]").first().fill("-0.50");
        await p.click("#oos-btn-create");
        await popup.locator("input").fill("80");
        await popup.getByText("Apply correction").click();
        assert.equal(
            await p
                .locator("[data-eye=re][data-field=axis]")
                .first()
                .inputValue(),
            "80"
        );
        const sheet = await submit(
            "#oos-btn-create",
            "/commercial/optical/order-sheet"
        );
        await p.waitForSelector("#oos-result-banner:not(.d-none)");
        await p.getByText("Order history", { exact: true }).click();
        const row = popup
            .locator("#ld-recovery-body > div")
            .filter({ hasText: sheet.orders[0].reference_no });
        assert.ok(
            (
                await row.getByText("Open in Sales Bill").getAttribute("href")
            ).endsWith("sales_order_id=" + sheet.orders[0].id)
        );
        await row.getByText("View / edit").click();
        await popup.getByLabel("SPH").first().fill("-1.25");
        await popup.getByLabel("Reason for change").fill("Review right eye");
        await popup.getByText("Save changes").click();
        await popup.getByText("Order updated").waitFor();
        await popup.getByText("History", { exact: true }).click();
        await row.getByText("View / edit").click();
        assert.equal(
            await popup.getByLabel("SPH").first().inputValue(),
            "-1.25"
        );
        await popup.getByText("Back to form").click();
        await go("/lens-desk/stock");
        assert.equal(simple.total, 225);
        assert.equal(sheet.orders[0].net_total, 450);
        assert.notEqual(simple.id, sheet.orders[0].id);
        assert.equal(
            await p.locator("tr").filter({ hasText: simple.reference }).count(),
            bill ? 0 : 1
        );
        assert.equal(
            await p
                .locator("tr")
                .filter({ hasText: sheet.orders[0].reference_no })
                .count(),
            0
        );
        assert.equal(/Read only/.test(await p.innerText("body")), !bill);
        await go("/sales?sales_order_id=" + sheet.orders[0].id);
        await p.waitForFunction(
            () =>
                document.querySelector("tr[data-order-item-id] .row-sph")
                    ?.value === "-1.25"
        );
        const exitFocus = p.getByRole("button", { name: "Exit focus", exact: true });
        await exitFocus.waitFor();
        if (process.env.LENS_DESK_TEST_CARDS === "1") {
            await p.setViewportSize({width:1113,height:625});
            await p.click("#ld-cards");
            await p.waitForFunction(()=>document.body.classList.contains("ld-cards") &&
                document.querySelector("#sale-entry-form .items-container > .table-responsive").clientHeight >= 200);
            assert.equal(await p.locator("tr[data-order-item-id]").count(),2);
        }
        for (const [width, height] of [[1024,640],[1280,720],[1366,768],[390,844]]) {
            await p.setViewportSize({width,height});
            await p.waitForFunction(() => {
                const entry = document.querySelector("#comm-entry-workspace");
                return entry.clientWidth > innerWidth * .9 &&
                    !document.querySelector(".desk-bill-list-panel").getClientRects().length &&
                    document.documentElement.scrollWidth <= innerWidth + 1;
            });
        }
        await p.setViewportSize({width:1280,height:720});
        await exitFocus.click();
        await p.getByRole("button", { name: "Focus", exact: true }).click();
        await p.locator("#ld-shipping").fill("12.50");
        await p.locator("#ld-extras").fill("2.25");
        assert.equal(await p.inputValue("#hidden-shipping-cost"), "14.75");
        await p.selectOption("#ld-tax", "non_gst");
        assert.equal(await p.inputValue("#hidden-is-non-gst"), "1");
        await p.selectOption("#ld-tax", "gst");
        assert.equal(await p.inputValue("#hidden-is-non-gst"), "0");
        assert.equal(
            await p
                .locator("tr[data-order-item-id] .row-lr")
                .first()
                .inputValue(),
            "R"
        );
        assert.equal(
            await p
                .locator("tr[data-order-item-id] .row-lr")
                .nth(1)
                .inputValue(),
            "L"
        );
        assert.deepEqual(errors, []);
        if (process.env.LENS_DESK_TEST_DELIVERY === "1") {
            // Only run on the disposable fixture with a classified delivery service.
            const response = p.waitForResponse(r => r.request().method() === "POST" &&
                new URL(r.url()).pathname === "/sales");
            await p.click("#btn-form-save");
            const posted = await response;
            assert.equal(posted.status(), 201);
            const sale = (await posted.json()).data;
            assert.ok(sale.sale_note.includes("Delivery [Shipping ₹12.50, extras ₹2.25]"));
            assert.equal(Number(sale.shipping_cost), 0);
            assert.ok(Number(sale.total_tax) > 0);
            const invoice = await p.request.get(base + "/sales/gen_invoice/" + sale.id);
            assert.equal(invoice.status(), 200);
            const print = await invoice.text();
            assert.match(print, /TAX INVOICE/i);
            assert.match(print, /Delivery charges/i);
            await p.waitForURL(base + "/sales");
            for (const view of ["party_wise", "bill_wise"]) {
                const response = await go("/transactions/dues?tab=sales&view=" + view);
                assert.equal(response.status(), 200);
            }
        }
        console.log(
            "PASS: authenticated Simple and Default order creation and pending queue"
        );
    } catch (e) {
        console.error(e.message);
        process.exitCode = 1;
    } finally {
        await browser.close();
    }
})();
