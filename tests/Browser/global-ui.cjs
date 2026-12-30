// Run against the disposable LensDesk fixture only. See docs/ui-migration-status.md.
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
        for (let path of [
            "/sales",
            "/commercial/optical/order-sheet?desk=default",
            "/products",
            "/purchases",
            "/transactions/dues?tab=sales",
            "/lens-desk/stock",
            "/dashboard",
            "/accounting/general-ledger",
            "/report/stock_report",
            "/setting/general_setting",
            "/ai",
            "/expenses",
            "/quotations",
        ]) {
            await p.setViewportSize({ width: 1366, height: 768 });
            let res = await go(path);
            await p.waitForTimeout(450);
            let bad = [];
            for (let [width, height] of [
                [1920, 1080],
                [1600, 900],
                [1440, 900],
                [1366, 768],
                [1280, 720],
                [1024, 768],
                [768, 1024],
                [390, 844],
            ]) {
                await p.setViewportSize({ width, height });
                await p.waitForTimeout(310);
                let dims = await p.evaluate(() => [
                    document.documentElement.scrollWidth,
                    document.querySelector("#content")?.scrollWidth,
                    document.querySelector("#content")?.clientWidth,
                    document.querySelector(".oos-table-wrap")?.clientHeight,
                ]);
                if (
                    dims[0] > width + 1 ||
                    dims[1] > dims[2] + 2 ||
                    dims[3] < 200
                )
                    bad.push([width, ...dims]);
            }
            assert.equal(res.status(), 200, path);
            assert.deepEqual(bad, [], path);
            console.log("Widths OK", path);
        }
        await p.setViewportSize({ width: 1280, height: 720 });
        await go("/sales");
        p.setDefaultTimeout(5000);
        await p.fill("#inline-fitting-charge", "25.50");
        await p.click("#z-bill-details");
        assert.equal(await p.isVisible("#inline-fitting-charge"), false);
        assert.equal(await p.isVisible("#customer_id + button"), true);
        await p.click("#z-bill-summary");
        assert.match(await p.innerText("#z-invoice"), /25.50/);
        await p.keyboard.press("Escape");
        assert.equal(await p.isVisible("#z-invoice"), false);
        await p.click("#z-bill-details");
        assert.equal(await p.inputValue("#inline-fitting-charge"), "25.50");
        await go("/commercial/optical/order-sheet?desk=default");
        await p.click("#z-sheet-settings");
        await p.locator("[data-z-width=customer]").press("End");
        await p.click("#z-sheet-layout [data-z-density]");
        await p.keyboard.press("Escape");
        await p.reload({ waitUntil: "domcontentloaded" });
        assert.equal(
            await p.locator("html").getAttribute("data-density"),
            "compact"
        );
        assert.equal(
            await p.locator("[data-z-width=customer]").inputValue(),
            "400"
        );
        await p.click("#z-sheet-settings");
        await p.click("#z-reset-widths");
        await p.keyboard.press("Escape");
        await p.locator(".oos-power").first().fill("1");
        await p.keyboard.press("Control+d");
        await p.locator(".oos-rate").first().fill("450");
        await p.locator(".oos-gst_rate").first().fill("12");
        assert.equal(await p.innerText("#oos-summary-total"), "₹504.00");
        await go("/products");
        await p.fill("#side-menu-search", "Stock");
        await p.waitForTimeout(300);
        assert.ok(await p.isVisible("#side-search-results"));
        await p.fill("#side-menu-search", "");
        await p.click("#toggle-btn");
        await p.waitForTimeout(400);
        assert.equal(
            (await p.locator("nav.side-navbar").boundingBox()).width,
            64
        );
        assert.deepEqual(errors, []);
        console.log("Interactions passed");
    } finally {
        await browser.close();
    }
})().catch((e) => {
    console.error(e);
    process.exitCode = 1;
});
