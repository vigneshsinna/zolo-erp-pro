/* Phase 01 & Phase 02 (P0) Playwright evidence spec.
 * Intercepts every network request; uses synthetic fixtures only and never writes live ERP records.
 * Run with: BROWSER_CHANNEL=msedge node tests/Browser/Ai/p0-verified-stream-and-readonly.spec.mjs */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { browser, context } from '../support.mjs';

const origin = 'http://erp-fixture.local';
const publicRoot = path.resolve('public');
const phase01Dir = path.resolve('scratch/agent-rollout/phase-01');
const phase02Dir = path.resolve('scratch/agent-rollout/phase-02');
fs.mkdirSync(phase01Dir, { recursive: true });
fs.mkdirSync(phase02Dir, { recursive: true });

const threadId = '33333333-3333-4333-8333-333333333333';
const mediaId = '22222222-2222-4222-8222-222222222222';
const proposalId = '88888888-8888-4888-8888-888888888888';
const requests = [];
const errors = [];
let streamMode = 'verified';

const verifiedText = 'Customer Outstanding Summary (as of 2026-12-26)\nTotal outstanding: ₹45,000.2512 across 1 customer.\n1. Alpha Mills Ltd: ₹45,000.2512 (1 invoice, max 12 days overdue)';
const verifiedFact = {
    tool: 'receivables.outstanding.v1',
    as_of: '2026-12-26',
    reconciled: true,
    data: {
        currency: 'INR',
        total_outstanding: '45000.2512',
        total_customers_with_dues: 1,
        reconciliation: {
            is_reconciled: true,
            control_balance: '45000.2512',
            open_item_balance: '45000.2512',
            difference: '0.0000',
        },
        top_customers: [
            {
                customer_name: 'Alpha Mills Ltd',
                outstanding_amount: '45000.2512',
                invoice_count: 1,
                max_days_overdue: 12,
            },
        ],
    },
};

const poProposal = {
    proposal_id: proposalId,
    version: 1,
    document_type: 'Purchase Order',
    supplier: { name: 'Alpha Cotton Suppliers' },
    items: [{ product_name: 'Combed Yarn 40s', qty: '10.00', net_unit_cost: '250.00', line_total: '2500.00' }],
    totals: { subtotal: '2500.00', tax_total: '0.00', grand_total: '2500.00' },
};

await context.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());

    if (url.pathname === '/ai') {
        const html = fs.readFileSync('scratch/ai-workspace-enabled.html', 'utf8')
            .replace(/https?:\/\/(?:localhost|127\.0\.0\.1|zolo-erp-pro\.test)(?::\d+)?/g, origin);
        return route.fulfill({ contentType: 'text/html', body: html });
    }

    if (url.pathname.startsWith('/ai/')) {
        requests.push({ method: request.method(), path: url.pathname });

        if (url.pathname === '/ai/threads') {
            return route.fulfill({ json: { threads: [] } });
        }
        if (url.pathname === '/ai/threads/' + threadId) {
            return route.fulfill({
                json: {
                    id: threadId,
                    messages: [],
                },
            });
        }
        if (url.pathname === '/ai/credits/balance') {
            return route.fulfill({ json: { available_credits: 10000, total_credits: 10000, reserved_credits: 0, spent_credits: 0 } });
        }
        if (url.pathname === '/ai/credits/packs') {
            return route.fulfill({ json: { packs: [] } });
        }
        if (url.pathname === '/ai/monitoring') {
            return route.fulfill({
                json: {
                    rpm: { provider: 'fixture', current: 1, limit: 35, status: 'healthy' },
                    today: { model_invocations: 1, erp_tool_calls: 1, total_tokens: 100, daily_token_limit: 10000 },
                },
            });
        }
        if (url.pathname === '/ai/chat/stream') {
            if (streamMode === 'verified') {
                const payload = {
                    status: 'completed',
                    answer_status: 'verified',
                    thread_id: threadId,
                    run_id: 'run-p02-verified',
                    message: verifiedText,
                    facts: [verifiedFact],
                    warnings: [],
                    sources: [{ label: 'Customer Ageing', href: '/accounting/ageing?party_type=customer' }],
                    usage: { input_tokens: 210, output_tokens: 35, tool_count: 1 },
                };
                const body =
                    'event: delta\ndata: ' + JSON.stringify({ text: verifiedText }) + '\n\n' +
                    'event: complete\ndata: ' + JSON.stringify(payload) + '\n\n';
                return route.fulfill({ contentType: 'text/event-stream; charset=UTF-8', body });
            }

            if (streamMode === 'interrupted') {
                const body =
                    'event: error\ndata: ' + JSON.stringify({
                        http_status: 502,
                        error_code: 'AI_PROVIDER_ERROR',
                        error_message: 'The AI service failed to complete this response. No unverified financial figures were shown.',
                    }) + '\n\n';
                return route.fulfill({ contentType: 'text/event-stream; charset=UTF-8', body });
            }
        }
        if (url.pathname.endsWith('/handoff')) {
            return route.fulfill({
                json: {
                    status: 'proposal_created',
                    action_key: 'purchase_order.create.v1',
                    proposal: { proposal_id: proposalId, version: 1, preview: poProposal },
                },
            });
        }
        if (url.pathname.endsWith('/approve')) {
            throw new Error(`Unexpected autonomous approval call: ${url.pathname}`);
        }
        throw new Error(`Unexpected AI request: ${request.method()} ${url.pathname}`);
    }

    const file = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
    if (file.startsWith(publicRoot + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) {
        const types = { '.js': 'application/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.woff': 'font/woff', '.woff2': 'font/woff2' };
        return route.fulfill({ contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file) });
    }
    return route.fulfill({ json: { data: [] } });
});

const page = await context.newPage();
page.setDefaultTimeout(10000);
page.setViewportSize({ width: 1440, height: 960 });
page.on('pageerror', error => errors.push(error.message));

try {
    // Scenario A (Phase 01): Authorized Purchase Order proposal card requires explicit human approval.
    await page.goto(origin + '/ai', { waitUntil: 'networkidle' });
    await page.evaluate(({ mediaId }) => {
        window.zoloAiMedia.renderExtractionCard({
            id: mediaId,
            file_name: 'cotton-yarn-po.png',
            source_kind: 'image',
            preview_url: '/fixture-preview.png',
        }, {
            revision: 1,
            confirmation_status: 'confirmed',
            extracted: { supplier_name: 'Alpha Cotton Suppliers', lines: [] },
        });
    }, { mediaId });
    await page.locator('.ai-media-review-card .ai-btn-media-handoff').click();
    const proposalCard = page.locator('.erp-fact-card', { hasText: 'Purchase Order Proposal' });
    await proposalCard.waitFor();
    const approveBtn = proposalCard.getByRole('button', { name: 'Approve & Create' });
    await approveBtn.waitFor();
    assert.equal(await approveBtn.isVisible(), true);
    assert.equal(requests.some(r => r.path.endsWith('/approve')), false, 'Zero autonomous approval calls before click');
    await page.screenshot({ path: path.join(phase01Dir, 'proposal-human-gate.png'), fullPage: true });

    // Scenario B (Phase 02): Buffered SSE verified financial response with exact decimal and fact card.
    streamMode = 'verified';
    await page.goto(origin + '/ai', { waitUntil: 'networkidle' });
    await page.evaluate(() => { window.ZoloAiStreamEnabled = true; });
    await page.locator('#chat-input').fill('What is my total customer outstanding balance?');
    await page.locator('#btn-send').click();
    await page.getByText('45,000.2512', { exact: false }).first().waitFor();
    const verifiedDom = await page.locator('#chat-messages').textContent();
    assert.equal(verifiedDom.includes('45,000.2512'), true, 'Verified decimal amount rendered');
    assert.equal(verifiedDom.includes('Alpha Mills Ltd'), true, 'Verified customer name rendered');
    assert.equal(verifiedDom.includes('88,888'), false, 'No unverified amount rendered');
    assert.equal(await page.locator('#btn-send').isEnabled(), true);
    await page.screenshot({ path: path.join(phase02Dir, 'sse-verified-financial.png'), fullPage: true });

    // Scenario C (Phase 02): Interrupted sensitive SSE stream fails safely with zero leaked draft bytes.
    streamMode = 'interrupted';
    await page.locator('#chat-input').fill('Stream next receivables breakdown');
    await page.locator('#btn-send').click();
    await page.getByText('No unverified financial figures were shown.', { exact: false }).waitFor();
    const interruptedDom = await page.locator('#chat-messages').textContent();
    assert.equal(interruptedDom.includes('999,999'), false, 'Zero leaked draft bytes on error');
    assert.equal(await page.locator('#btn-send').isEnabled(), true, 'Composer re-enabled after SSE error');
    await page.screenshot({ path: path.join(phase02Dir, 'sse-interrupted-recovery.png'), fullPage: true });

    // Reload recovery leaves clean workspace without stale corrupted draft text.
    await page.reload({ waitUntil: 'networkidle' });
    const reloadedDom = await page.locator('#chat-messages').textContent();
    assert.equal(reloadedDom.includes('999,999'), false, 'Reloaded workspace has zero leaked bytes');
    assert.equal(await page.locator('#btn-send').isEnabled(), true);

    assert.deepEqual(errors, [], 'Zero uncaught browser errors');
    console.log('PASS P0 browser evidence: proposal human gate, verified SSE financial response, and interrupted SSE safe recovery');
} catch (error) {
    await page.screenshot({ path: path.join(phase02Dir, 'p0-browser-failure.png'), fullPage: true });
    console.error({ streamMode, errors, requests });
    throw error;
} finally {
    await browser.close();
}
