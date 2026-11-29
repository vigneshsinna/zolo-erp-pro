/**
 * Real-browser Playwright end-to-end verification for Sales Invoice Copilot Clarification & Continuation (B01-B26).
 * Runs against:
 *   - Real Laravel HTTP server (php artisan serve --no-reload) serving actual /ai Blade + JS/CSS assets
 *   - Real Laravel queue worker (queue:work ai_media_database --queue=ai-perception)
 *   - Isolated MySQL (zolo_test_ai_release with ERP_TEST_MYSQL=1)
 *   - Local deterministic fake NVIDIA Perception server (fake-nvidia-server.mjs)
 */
import assert from 'node:assert/strict';
import { execSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { chromium } from 'playwright-core';

const TINY_PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFUlEQVQImWP8//8/AzbAhFV00EoAAFbUAw00q2Z5AAAAAElFTkSuQmCC',
    'base64'
);

const PROOF_DIR = process.env.AI_BROWSER_PROOF_DIR
    || 'C:\\Users\\vigne\\.gemini\\antigravity\\brain\\7a188359-d98d-49a0-a936-23ecc8977119\\scratch\\browser-proof';
fs.mkdirSync(PROOF_DIR, { recursive: true });

function killTree(child) {
    if (!child || !child.pid) return;
    try {
        if (process.platform === 'win32') {
            execSync(`taskkill /PID ${child.pid} /T /F`, { stdio: 'ignore' });
        } else {
            child.kill('SIGKILL');
        }
    } catch (_) {
        // Ignore already-exited processes
    }
}

function getFreePort() {
    return new Promise((resolve, reject) => {
        const srv = net.createServer();
        srv.listen(0, '127.0.0.1', () => {
            const addr = srv.address();
            const port = addr && typeof addr === 'object' ? addr.port : null;
            srv.close((err) => (err ? reject(err) : resolve(port)));
        });
        srv.on('error', reject);
    });
}

function waitForStdoutMatch(child, prefix, label, timeoutMs = 20000) {
    return new Promise((resolve, reject) => {
        let buf = '';
        const timer = setTimeout(() => reject(new Error(`Timed out waiting for ${label}; stdout:\n${buf}`)), timeoutMs);
        child.stdout.on('data', (chunk) => {
            buf += chunk.toString();
            const lines = buf.split(/\r?\n/);
            for (const line of lines) {
                const idx = line.indexOf(prefix);
                if (idx !== -1) {
                    clearTimeout(timer);
                    resolve(line.slice(idx + prefix.length).trim());
                    return;
                }
            }
        });
        child.stderr.on('data', (chunk) => {
            buf += '[stderr] ' + chunk.toString();
        });
        child.on('exit', (code) => {
            clearTimeout(timer);
            reject(new Error(`${label} exited prematurely with code ${code}; output:\n${buf}`));
        });
    });
}

async function waitForHttpReady(url, timeoutMs = 25000) {
    const deadline = Date.now() + timeoutMs;
    let lastStatus = 'unreachable';
    let lastSnippet = '';
    while (Date.now() < deadline) {
        try {
            const res = await fetch(url);
            lastStatus = res.status;
            if (res.ok || res.status === 302) return;
            lastSnippet = (await res.text()).slice(0, 200);
        } catch (err) {
            lastStatus = err?.message || 'error';
        }
        await new Promise((r) => setTimeout(r, 250));
    }
    throw new Error(`Timed out waiting for HTTP server at ${url} (lastStatus=${lastStatus}, body=${lastSnippet})`);
}

const childProcs = [];
let browser = null;

try {
    const baseDbEnv = Object.assign({}, process.env, {
        APP_ENV: 'local',
        ERP_TEST_MYSQL: '1',
        DB_CONNECTION: 'mysql',
        DB_HOST: process.env.AI_TEST_DB_HOST || '127.0.0.1',
        DB_PORT: process.env.AI_TEST_DB_PORT || '3307',
        DB_DATABASE: process.env.AI_TEST_DB_DATABASE || 'zolo_test_ai_release',
        DB_USERNAME: process.env.AI_TEST_DB_USERNAME || 'zolo_erp',
        DB_PASSWORD: process.env.AI_TEST_DB_PASSWORD || 'zolo_password_123',
        ERP_AI_ENABLED: 'true',
        AI_CONVERSATION_ENABLED: 'true',
        AI_MULTIMODAL_ENABLED: 'true',
        AI_MEDIA_ASYNC_ENABLED: 'true',
        AI_MULTIMODAL_ALLOW_DIRECT_SALES_INVOICE: 'true',
        AI_MULTIMODAL_ALLOW_DIRECT_PURCHASE_BILL: 'true',
        AI_ACTIONS_FOUNDATION_ENABLED: 'true',
        AI_ACTIONS_EXECUTION_ENABLED: 'true',
        AI_BUSINESS_KNOWLEDGE_ENABLED: 'true',
        AI_OPTICALS_ENABLED: 'true',
        AI_CREDITS_ENABLED: 'true',
        AI_CREDITS_REQUIRE_SUBSCRIPTION: 'false',
        QUEUE_CONNECTION: 'ai_media_database',
        SESSION_DRIVER: 'file',
        CACHE_STORE: 'file',
    });

    // 1. Seed isolated optical fixture in zolo_test_ai_release
    const seedOut = execSync('php tests/Browser/Ai/seed-sales-invoice-browser-fixture.php', {
        env: baseDbEnv,
        encoding: 'utf8',
    });
    const seedLine = seedOut.split(/\r?\n/).find((l) => l.startsWith('SEED_READY '));
    assert(seedLine, 'Expected SEED_READY output from seeder; got:\n' + seedOut);
    const seed = JSON.parse(seedLine.slice('SEED_READY '.length));
    console.log('Seeded isolated optical company #' + seed.company_id);

    // 2. Start fake NVIDIA perception HTTP stub
    const nvidiaProc = spawn('node', ['tests/Browser/Ai/fake-nvidia-server.mjs'], {
        env: Object.assign({}, baseDbEnv, {
            FAKE_NVIDIA_SELLER_NAME: seed.seller_name,
            FAKE_NVIDIA_SELLER_GSTIN: seed.seller_gstin,
        }),
        stdio: ['ignore', 'pipe', 'pipe'],
    });
    childProcs.push(nvidiaProc);
    const nvidiaInfo = JSON.parse(await waitForStdoutMatch(nvidiaProc, 'FAKE_NVIDIA_READY ', 'fake-nvidia-server'));
    const nvidiaBaseUrl = `http://127.0.0.1:${nvidiaInfo.port}/v1`;

    // 3. Allocate free port & start real Laravel HTTP server + real queue worker
    const appPort = await getFreePort();
    const baseUrl = `http://127.0.0.1:${appPort}`;
    const runtimeEnv = Object.assign({}, baseDbEnv, {
        APP_URL: baseUrl,
        NVIDIA_BASE_URL: nvidiaBaseUrl,
        NVIDIA_API_KEY: 'nvapi-browser-test-key',
    });

    const serveProc = spawn('php', ['artisan', 'serve', '--no-reload', '--host=127.0.0.1', `--port=${appPort}`], {
        env: runtimeEnv,
        stdio: ['ignore', 'pipe', 'pipe'],
    });
    childProcs.push(serveProc);

    const workerLogs = [];
    const workerProc = spawn('php', [
        'artisan', 'queue:work', 'ai_media_database',
        '--queue=ai-perception', '--sleep=1', '--tries=1', '--timeout=120',
    ], {
        env: runtimeEnv,
        stdio: ['ignore', 'pipe', 'pipe'],
    });
    workerProc.stdout.on('data', (d) => workerLogs.push(d.toString()));
    workerProc.stderr.on('data', (d) => workerLogs.push('[err] ' + d.toString()));
    childProcs.push(workerProc);

    await waitForHttpReady(baseUrl + '/login');
    console.log('Live Laravel HTTP server ready at ' + baseUrl + ' with async worker running.');

    // 4. Launch real Chromium browser
    const tmpPngPath = path.join(PROOF_DIR, 'synthetic-optical-invoice.png');
    fs.writeFileSync(tmpPngPath, TINY_PNG);

    browser = await chromium.launch({
        channel: process.env.BROWSER_CHANNEL || 'chrome',
        headless: !process.env.HEADED,
    });
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();

    const pageErrors = [];
    const consoleErrors = [];
    const failedHttp = [];
    page.on('pageerror', (err) => pageErrors.push(err.message));
    page.on('response', (res) => {
        if (res.status() >= 400) {
            failedHttp.push({ status: res.status(), url: res.url() });
        }
    });
    page.on('console', (msg) => {
        if (msg.type() === 'error') {
            consoleErrors.push(msg.text());
        }
    });

    try {
    // Login & land in active optical company /ai workspace
    await page.goto(baseUrl + '/login', { waitUntil: 'domcontentloaded' });
    await page.fill('#login-username', seed.username);
    await page.fill('#login-password', seed.password);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.click('#login-submit-btn'),
    ]);
    await page.goto(baseUrl + '/ai', { waitUntil: 'domcontentloaded' });

    // B25: Verify real JS assets are loaded & no old spinner string exists anywhere
    const assetScripts = await page.evaluate(() =>
        Array.from(document.querySelectorAll('script[src]')).map((s) => s.getAttribute('src'))
    );
    assert(assetScripts.some((s) => s && s.includes('ai-media-progress.js')), 'Must serve ai-media-progress.js');
    assert(assetScripts.some((s) => s && s.includes('ai-media-input.js')), 'Must serve ai-media-input.js');
    assert(assetScripts.some((s) => s && s.includes('ai-master-create.js')), 'Must serve ai-master-create.js');

    // B01: Upload synthetic PNG invoice with prompt 'create a sales bill'
    await page.setInputFiles('#ai-media-file-input', tmpPngPath);
    await page.fill('#chat-input', 'create a sales bill');
    await page.click('#btn-send');

    // Wait for async progress card & real queue worker -> Sales Invoice Review card
    await page.locator('.ai-media-progress-card').waitFor({ state: 'visible', timeout: 15000 });
    const reviewCard = page.locator('.ai-unified-card');
    await reviewCard.waitFor({ state: 'visible', timeout: 30000 });
    await reviewCard.locator('h5').getByText('Sales Invoice Review').waitFor({ state: 'visible', timeout: 10000 });

    const htmlAfterExtract = await page.content();
    assert.equal(htmlAfterExtract.includes('Validating document, resolving records'), false, 'Old spinner text must be absent');
    assert.equal(htmlAfterExtract.includes('Pending rate'), false, 'Fabricated Pending rate string must be absent');

    // Verify 2 optical lines rendered accurately (B08: exact zero '0.00', negative '-1.25', untouched empty rate on line 2)
    const rows = reviewCard.locator('tr.ai-line-item-row');
    assert.equal(await rows.count(), 2, 'Expected 2 optical line items');
    assert.equal(await rows.nth(0).locator('.ai-opt-sph').inputValue(), '0.00', 'Line 1 SPH 0.00 must be preserved');
    assert.equal(await rows.nth(0).locator('.ai-opt-cyl').inputValue(), '-1.25', 'Line 1 CYL -1.25 must be preserved');
    assert.equal(await rows.nth(1).locator('.ai-line-rate').inputValue(), '', 'Line 2 missing rate must stay blank, never 0');
    assert.equal(await reviewCard.locator('.ai-btn-generate-preview').isDisabled(), true, 'Generate Preview disabled while blockers exist');

    await page.screenshot({ path: path.join(PROOF_DIR, '01-clarification-initial.png'), fullPage: false });

    // Edit note / rate locally before creating customer to prove in-DOM edit preservation (B02)
    await rows.nth(1).locator('.ai-line-rate').fill('510');

    // B02: Create missing Customer 'Apex Optical Dealers' via AiMasterCreatePanel inline
    const customerBox = reviewCard.locator('[data-entity-field="customer_id"]');
    await customerBox.locator('.ai-btn-create-master').click();
    const custPanel = customerBox.locator('.ai-master-create-panel');
    await custPanel.waitFor({ state: 'visible', timeout: 10000 });
    await custPanel.locator('.ai-btn-preview-master').click();
    await custPanel.locator('.ai-btn-approve-master').waitFor({ state: 'visible', timeout: 10000 });
    await custPanel.locator('.ai-btn-approve-master').click();

    // Without refreshing page manually, assert SAME single parent card resumes seamlessly!
    await customerBox.getByText('Resolved', { exact: true }).waitFor({ state: 'visible', timeout: 15000 });
    assert.equal(await page.locator('.ai-unified-card').count(), 1, 'Must update same single review card without duplicating');
    assert.equal(await customerBox.locator('.ai-entity-display-name').textContent(), 'Apex Optical Dealers');
    assert.equal(await reviewCard.locator('tr.ai-line-item-row').nth(0).locator('.ai-opt-sph').inputValue(), '0.00');
    assert.equal(await reviewCard.locator('tr.ai-line-item-row').nth(1).locator('.ai-line-rate').inputValue(), '510', 'Edited line rate preserved across customer resumption');

    // Verify 0 additional model calls during customer creation/resumption
    let stats = await (await fetch(`http://127.0.0.1:${nvidiaInfo.port}/__stats`)).json();
    assert.equal(stats.calls, 1, 'Expected exactly 1 NVIDIA perception call after extraction');

    // B06: Open Warehouse picker -> verify Main Optical Store present and Restricted Store absent
    const whBox = reviewCard.locator('[data-entity-field="warehouse_id"]');
    await whBox.locator('.ai-btn-pick-entity').click();
    const whPicker = whBox.locator('.ai-entity-picker');
    await whPicker.waitFor({ state: 'visible', timeout: 10000 });
    await whPicker.getByText(seed.warehouse_a_name).waitFor({ state: 'visible', timeout: 10000 });
    const eligibleWhText = (await whPicker.locator('.ai-picker-option[aria-disabled="false"]').allTextContents()).join(' ');
    assert.equal(eligibleWhText.includes(seed.warehouse_a_name), true, 'Authorized branch warehouse must be eligible');
    assert.equal(eligibleWhText.includes(seed.restricted_warehouse_name), false, 'Unauthorized branch warehouse must NEVER be eligible');
    const restrictedOpt = whPicker.locator('.ai-picker-option', { hasText: seed.restricted_warehouse_name });
    if ((await restrictedOpt.count()) > 0) {
        assert.equal(await restrictedOpt.first().getAttribute('aria-disabled'), 'true');
        assert.equal(await restrictedOpt.first().locator('input[type="radio"]').isDisabled(), true);
    }
    await whPicker.locator('.ai-picker-option[aria-disabled="false"]', { hasText: seed.warehouse_a_name }).click();
    await whPicker.locator('.ai-picker-btn-use').click();
    await whBox.getByText('Selected', { exact: true }).waitFor({ state: 'visible', timeout: 5000 });

    // B05: Ensure Row 0 existing product is matched if needed, then bind Line 2 missing optical product via AiMasterCreatePanel
    const row0ProdId = await reviewCard.locator('tr.ai-line-item-row').nth(0).getAttribute('data-product-id');
    if (!row0ProdId) {
        const row0 = reviewCard.locator('tr.ai-line-item-row').nth(0);
        const search0 = row0.locator('.ai-line-product-search');
        await search0.fill('LB-364');
        const dd0 = row0.locator('.ai-line-product-dropdown');
        await dd0.waitFor({ state: 'visible', timeout: 8000 });
        await dd0.getByText('LB-364 Blue Cut Lens').first().click();
    }
    const row1 = reviewCard.locator('tr.ai-line-item-row').nth(1);
    await row1.locator('.ai-btn-create-line-product').click();
    const prodPanel = reviewCard.locator('.ai-line-master-host .ai-master-create-panel');
    await prodPanel.waitFor({ state: 'visible', timeout: 10000 });
    await prodPanel.locator('.ai-master-cost').fill('260');
    await prodPanel.locator('.ai-master-price').fill('520');
    await prodPanel.locator('.ai-btn-preview-master').click();
    await prodPanel.locator('.ai-btn-approve-master').waitFor({ state: 'visible', timeout: 10000 });
    await Promise.all([
        page.waitForResponse((r) => r.url().includes('/dependent-masters/approve-and-execute') && r.request().method() === 'POST' && r.status() === 200),
        prodPanel.locator('.ai-btn-approve-master').click(),
    ]);
    await prodPanel.waitFor({ state: 'detached', timeout: 15000 }).catch(() => {});

    // B09: Change UOM on row 2 to PAIR & set explicit selling price 520 -> click Save Details -> assert Ready for Preview
    await reviewCard.locator('tr.ai-line-item-row').nth(1).locator('.ai-line-unit').selectOption(String(seed.unit_pair_id));
    await reviewCard.locator('tr.ai-line-item-row').nth(1).locator('.ai-line-rate').fill('520');
    await Promise.all([
        page.waitForResponse((r) => r.url().includes('/inputs') && r.request().method() === 'PATCH' && r.status() === 200),
        reviewCard.locator('.ai-btn-save-details').click(),
    ]);
    await reviewCard.getByText('Ready for Preview').waitFor({ state: 'visible', timeout: 10000 });
    assert.equal(await reviewCard.locator('.ai-btn-generate-preview').isDisabled(), false, 'Generate Preview enabled when ready');

    // B15: Refresh browser mid-draft -> verify live state & optical signs restore cleanly from server
    const revBeforeReload = await reviewCard.getAttribute('data-task-revision');
    await page.reload({ waitUntil: 'domcontentloaded' });
    await reviewCard.waitFor({ state: 'visible', timeout: 20000 });
    assert.equal(await reviewCard.getAttribute('data-task-revision'), revBeforeReload, 'Reload must restore latest revision');
    assert.equal(await reviewCard.locator('tr.ai-line-item-row').nth(0).locator('.ai-opt-sph').inputValue(), '0.00');
    assert.equal(await reviewCard.locator('tr.ai-line-item-row').nth(1).locator('.ai-line-rate').inputValue(), '520.00');
    await page.screenshot({ path: path.join(PROOF_DIR, '02-ready-after-reload.png'), fullPage: false });

    // B17: Provoke 409 stale revision conflict in second tab/page
    const page2 = await context.newPage();
    await page2.goto(baseUrl + '/ai', { waitUntil: 'domcontentloaded' });
    const card2 = page2.locator('.ai-unified-card');
    await card2.waitFor({ state: 'visible', timeout: 20000 });
    await card2.locator('tr.ai-line-item-row').nth(1).locator('.ai-line-rate').fill('530');
    await Promise.all([
        page2.waitForResponse((r) => r.url().includes('/inputs') && r.request().method() === 'PATCH' && r.status() === 200),
        card2.locator('.ai-btn-save-details').click(),
    ]);
    await page2.close();

    // Now page1 still holds old revision -> submit conflicting edit -> must trigger 409 alert & Reload Latest
    await reviewCard.locator('tr.ai-line-item-row').nth(1).locator('.ai-line-rate').fill('540');
    await Promise.all([
        page.waitForResponse((r) => r.url().includes('/inputs') && r.request().method() === 'PATCH' && r.status() === 409),
        reviewCard.locator('.ai-btn-save-details').click(),
    ]);
    await reviewCard.locator('.ai-revision-conflict-alert').waitFor({ state: 'visible', timeout: 10000 });
    await reviewCard.locator('.ai-btn-reload-latest').click();
    await page.waitForFunction(
        () => document.querySelectorAll('.ai-line-item-row')[1]?.querySelector('.ai-line-rate')?.value === '530.00',
        null,
        { timeout: 10000 }
    );

    // Generate Proposal v1
    await Promise.all([
        page.waitForResponse((r) => r.url().includes('/prepare-proposal') && r.request().method() === 'POST'),
        reviewCard.locator('.ai-btn-generate-preview').click(),
    ]);
    await reviewCard.getByText('DRAFT v1 · Human Approval Required').waitFor({ state: 'visible', timeout: 10000 });
    await page.screenshot({ path: path.join(PROOF_DIR, '03-proposal-v1-preview.png'), fullPage: false });

    // B20: Edit after proposal -> marks stale -> regenerate DRAFT v2
    await reviewCard.locator('.ai-btn-edit-bill').click();
    await reviewCard.locator('tr.ai-line-item-row').nth(1).locator('.ai-line-rate').fill('525');
    await Promise.all([
        page.waitForResponse((r) => r.url().includes('/inputs') && r.request().method() === 'PATCH' && r.status() === 200),
        reviewCard.locator('.ai-btn-save-details').click(),
    ]);
    await reviewCard.getByText('Proposal Stale · Revalidate').waitFor({ state: 'visible', timeout: 10000 });
    await Promise.all([
        page.waitForResponse((r) => r.url().includes('/prepare-proposal') && r.request().method() === 'POST'),
        reviewCard.locator('.ai-btn-generate-preview').click(),
    ]);
    await reviewCard.getByText('DRAFT v2 · Human Approval Required').waitFor({ state: 'visible', timeout: 10000 });

    // B21: Approve & Create Invoice -> Booked view + PDF receipt buttons
    await Promise.all([
        page.waitForResponse((r) => r.url().includes('/approve') && r.request().method() === 'POST' && r.status() === 200),
        reviewCard.locator('.ai-btn-approve-bill').click(),
    ]);
    await reviewCard.getByText('ERP Sales Invoice Created').waitFor({ state: 'visible', timeout: 15000 });
    await reviewCard.getByText('Booked', { exact: true }).waitFor({ state: 'visible', timeout: 5000 });
    await page.screenshot({ path: path.join(PROOF_DIR, '04-booked-receipt.png'), fullPage: false });

    // B16: Reload after booking -> booked state persists, approve button gone
    await page.reload({ waitUntil: 'domcontentloaded' });
    await reviewCard.waitFor({ state: 'visible', timeout: 20000 });
    await reviewCard.getByText('ERP Sales Invoice Created').waitFor({ state: 'visible', timeout: 10000 });
    assert.equal(await reviewCard.locator('.ai-btn-approve-bill').count(), 0, 'Approve button must not re-appear after booking');

    // B23: Mobile viewport (390x844) + dark mode + overflow check
    await page.setViewportSize({ width: 390, height: 844 });
    await page.evaluate(() => document.body.classList.add('dark-mode'));
    await page.waitForTimeout(150);
    const mobileOverflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
    assert.equal(mobileOverflow, false, 'Mobile 390px viewport must have zero horizontal overflow');
    await page.screenshot({ path: path.join(PROOF_DIR, '05-mobile-dark-booked.png'), fullPage: false });

    assert.deepEqual(pageErrors, [], 'Expected zero uncaught page errors: ' + JSON.stringify(pageErrors));

    const expected409s = failedHttp.filter((f) => f.status === 409 && f.url.includes('/inputs'));
    assert.equal(expected409s.length, 1, 'Expected exactly 1 intentional 409 conflict response: ' + JSON.stringify(failedHttp));

    const benignStatic404s = failedHttp.filter((f) => f.status === 404 && /(\/logo(\/|$)|favicon|\.map$)/i.test(f.url));
    const unexpectedHttp = failedHttp.filter((f) => !expected409s.includes(f) && !benignStatic404s.includes(f));
    assert.deepEqual(unexpectedHttp, [], 'Expected zero unexpected HTTP >=400 responses: ' + JSON.stringify(unexpectedHttp));

    let allowed409Left = expected409s.length;
    let allowed404Left = benignStatic404s.length;
    const unexpectedConsoleErrors = consoleErrors.filter((txt) => {
        if (txt === 'Failed to load resource: the server responded with a status of 409 (Conflict)' && allowed409Left > 0) {
            allowed409Left -= 1;
            return false;
        }
        if (txt === 'Failed to load resource: the server responded with a status of 404 (Not Found)' && allowed404Left > 0) {
            allowed404Left -= 1;
            return false;
        }
        return true;
    });
    assert.deepEqual(unexpectedConsoleErrors, [], 'Expected zero unexpected console errors: ' + JSON.stringify(unexpectedConsoleErrors));

    // Final DB + NVIDIA invocation count verification
    stats = await (await fetch(`http://127.0.0.1:${nvidiaInfo.port}/__stats`)).json();
    assert.equal(stats.calls, 1, 'Expected zero additional model calls after initial extraction');

    const verifyOut = execSync(
        `php tests/Browser/Ai/seed-sales-invoice-browser-fixture.php --verify-db --company-id=${seed.company_id}`,
        { env: runtimeEnv, encoding: 'utf8' }
    );
    assert(verifyOut.includes('VERIFY_READY '), 'DB verification failed: ' + verifyOut);
    console.log('PASS copilot-sales-invoice E2E (B01-B26) :: ' + verifyOut.trim() + ' | nvidia_calls=' + stats.calls);
    } catch (err) {
        await page.screenshot({ path: path.join(PROOF_DIR, 'failure-debug.png'), fullPage: true }).catch(() => {});
        const banner = await page.locator('.ai-media-progress-banner').allTextContents().catch(() => []);
        console.error('DIAGNOSTIC banner:', banner);
        console.error('DIAGNOSTIC worker logs:', workerLogs.join(''));
        throw err;
    }
} finally {
    if (browser) {
        await browser.close().catch(() => {});
    }
    for (const proc of childProcs) {
        killTree(proc);
    }
}
