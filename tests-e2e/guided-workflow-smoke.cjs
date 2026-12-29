// Run from the repository root with node tests-e2e/guided-workflow-smoke.cjs.
// Synthetic HTTP responses isolate the production renderer from live company data.
const {chromium} = require('@playwright/test');
const assert = require('node:assert/strict');
const path = require('node:path');
const os = require('node:os');

(async () => {
    const browser = await chromium.launch({channel: 'msedge', headless: true});
    try {
        for (const width of [1280, 390]) {
            const page = await browser.newPage({viewport: {width, height: 820}});
            const errors = [];
            let grouped = false, prepared = false, approved = false, ordered = false, lab = false;
            page.on('pageerror', e => errors.push(String(e)));
            await page.route('http://fixture.test/**', async route => {
                const request = route.request();
                if (request.method() === 'GET') return route.fulfill({contentType: 'text/html',
                    body: '<main class="container p-3"><div id="chat-messages"></div><input id="chat-input" class="form-control" placeholder="Reply or give another instruction"></main>'});
                if (request.method() === 'PATCH') {
                    assert.equal(request.postDataJSON().corrections[0].value, '4');
                    return route.fulfill({json: {status: 'needs_input', action_key: 'purchase_bill.create.v1',
                        task_id: 'bill', task_revision: 2, clarification: {question: {message: 'Which warehouse?', field: 'warehouse_id', issue: {}}}}});
                }
                const answered = request.postDataJSON().answer;
                if (request.url().endsWith('/proposals/master/approve')) {
                    assert.ok(prepared && !approved);
                    assert.equal(request.postDataJSON().expected_version, 1);
                    approved = true;
                    return route.fulfill({json: {status: 'completed'}});
                }
                if (request.url().endsWith('/proposals/po/approve')) {
                    assert.ok(prepared && !ordered && width === 1280);
                    assert.equal(request.postDataJSON().expected_version, 1);
                    ordered = true;
                    return route.fulfill({json: {status: 'completed'}});
                }
                if (answered === 'internal_lab') {
                    assert.ok(approved && !lab);
                    assert.equal(request.postDataJSON().question_id, 'choose-route');
                    lab = true;
                }
                if (answered === 'Retail') grouped = true;
                if (grouped && answered === '9876543210') prepared = true;
                const masters = prepared ? [{id: 'master', version: 1, orders: [2, 7],
                    entity: 'customer', dependency_key: 'customer-nila',
                    missing_details: 'GSTIN, Address / City / State, Credit Terms',
                    preview: {name: 'Nila Optical', customer_group_id: 2, phone_number: '9876543210'},
                    status: approved ? 'completed' : 'pending', resource_id: approved ? 34 : null}] : [];
                return route.fulfill({json: {goal: 'sales_order', revision: answered ? 2 : 1, total: 10, resolved: approved ? 10 : 8,
                    can_approve: width === 1280,
                    approval_mode: width === 1280 ? 'direct' : 'escalation_required',
                    summary: {counts: approved ? {waiting_for_fulfilment: 10} : {blocked: 10}, extracted: 10, resolved: approved ? 10 : 8, pending_duplicate_confirmation: answered ? 0 : 2, matched_existing_names: answered ? 0 : 1, validated: 0, proposals_prepared: 0, records_created: 0, waiting: approved ? 10 : 9, deferred: 0, exceptions: 0, original_goal_status: approved ? 'waiting_for_fulfilment' : null},
                    missing: prepared ? [] : ['Nila Optical'],
                    missing_customers: prepared ? [] : [{name: 'Nila Optical', orders: [2, 7], readiness: {next_action: grouped ? 'Provide phone number.' : 'Select a group.', missing_optional_labels: ['GSTIN', 'Address', 'City', 'State', 'Postal Code', 'Country', 'Credit Limit', 'Credit Days']}}],
                    shared_customers: [{key: 'customer', name: 'Nila Optical', orders: [2, 7],
                        db_match_id: 34, db_match_name: 'Nila Optical',
                        status: approved ? 'linked' : answered ? 'confirmed' : 'pending_confirmation',
                        resource_id: approved ? 34 : null}],
                    extracted_orders: Array.from({length: 10}, (_, i) => ({
                        index: i, row_key: 'row-' + i, no: String(i + 1).padStart(2, '0'),
                        ocr_customer: i === 1 || i === 6 ? 'Nila Optical' : 'Shop ' + i,
                        customer: i === 1 || i === 6 ? 'Nila Optical' : 'Shop ' + i,
                        type: 'KBF', finish: '65 thin', qty: '1 P', remark: null,
                        RE: ['-2.00', '-0.50', '90', null], LE: [null, null, null, null],
                        confidence: 0.92, uncertain_fields: i === 1 ? ['customer'] : [],
                        rx_warnings: i === 1 ? ['Verify unclear field(s): customer'] : [],
                        status: i === 1 || i === 6 ? (approved ? 'linked' : answered ? 'needs_details' : 'duplicate_check') : 'linked',
                        suggestions: [],
                    })),
                    masters, checks: {},
                    procurement: prepared ? {id: 'po', version: 1, status: ordered ? 'awaiting_receipt' : 'pending',
                        order_id: ordered ? 80 : null, supplier: 'Lens Supply',
                        warehouse: 'Main', date: '2026-12-29', terms: 'cash', total: '250.00', currency: 'INR',
                        message: ordered ? 'Purchase order #80 saved. Waiting for stock receipt.' : 'Review this purchase proposal.', items: [{product_id: 12, name: 'Test lens', qty: '1.0000'}],
                        costs: {12: '250'}} : null,
                    rows: Object.fromEntries(Array.from({length: 10}, (_, i) => ['row-' + i, i === 1 || i === 6
                        ? (approved ? {customer_id: 34} : {}) : {customer_id: 100 + i}])),
                    question: lab ? {type: 'detail', field: 'RE.qty', message: 'Confirm the right lens count.', options: {}} :
                        approved ? {type: 'fulfilment', id: 'choose-route', field: 'fulfilment', message: 'How should I fulfil these orders?', options: {internal_lab: 'Use internal Rx lab', transfer: 'Transfer available stock'}, affected_rows: [1,2,3,4,5,6,7,8,9,10], reason: 'Stock and lab jobs use different validators.'} :
                        prepared ? null : grouped ? {type: 'customer_details', message: 'Which phone number should I use?', options: {}} : answered ? {type: 'masters', message: 'Prepare the missing customer records?', options: {2: 'Retail'}, affected_rows: [2, 7], reason: 'Missing customers need a group.'} :
                        {type: 'shared', key: 'customer', message: 'Rows 2 and 7 say “Nila Optical”. Is this the same customer?', options: ['Yes', 'No'], affected_rows: [2, 7], reason: 'Repeated names are never merged silently.'}}});
            });
            await page.goto('http://fixture.test/');
            await page.addScriptTag({path: 'public/vendor/jquery/jquery.min.js'});
            for (const style of ['vendor/bootstrap/css/bootstrap.min.css', 'css/pages/ai-workspace.css', 'css/pages/ai-optical.css']) {
                await page.addStyleTag({path: 'public/' + style});
            }
            await page.evaluate(() => { window.zoloAiWorkspace = {}; window.zoloAiMultimodalConfig = {enabled: true, guidedDialogue: true, conversationEnabled: true}; });
            await page.addScriptTag({path: 'public/js/ai-media-input.js'});
            await page.addScriptTag({path: 'public/js/ai-conversation-workflow.js'});
            await page.evaluate(() => window.zoloAiMedia.renderUnifiedWorkflowCard({
                status: 'readonly_summary', register_task_id: 'source', guided: true, media: {preview_url: '/source'},
                extraction: {id: 'source', extracted: {optical_orders: Array.from({length: 10}, (_, i) =>
                    ({customer: i === 1 || i === 6 ? 'Nila Optical' : 'Shop ' + i}))}},
            }));
            page.setDefaultTimeout(4000);
            await page.getByText(/Rows 2 and 7/).waitFor();
            await page.getByText(/Affected orders: 2, 7/).waitFor();
            await page.getByRole('heading', {name: 'Duplicate customer check (1)'}).waitFor();
            await page.getByText('Confirm if same customer', {exact: true}).waitFor();
            await page.getByText('Extracted orders (10)').waitFor();
            await page.getByText('Matches ERP: Nila Optical').waitFor();
            await page.getByText('2 need confirmation').waitFor();
            await page.getByRole('button', {name: 'Yes', exact: true}).waitFor();
            await page.getByRole('button', {name: 'No', exact: true}).waitFor();
            assert.equal(await page.locator('dialog[open]').count(), 0);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true);
            await page.screenshot({path: path.join(os.tmpdir(), 'zolo-guided-' + width + '.png')});
            await page.getByRole('button', {name: 'Yes', exact: true}).click();
            await page.getByText('Merged · Same customer', {exact: true}).waitFor();
            await page.getByText('Orders 2, 7 (shared)', {exact: true}).waitFor();
            await page.getByRole('button', {name: 'Fix name'}).waitFor();
            assert.ok(await page.evaluate(() => window.zoloAiMedia.interceptGuidedReply('Retail')));
            await page.getByText('Customers needing details (1)').waitFor();
            await page.getByText('Provide phone number.').waitFor();
            await page.getByText('Optional: GSTIN, Address, City, State, Postal Code, Country, Credit Limit, Credit Days').waitFor();
            assert.equal(await page.getByText('Approve and create customer').count(), 0);
            assert.equal(await page.evaluate(() => window.zoloAiMedia.interceptGuidedReply('Rename row 1 and skip row 2')), false);
            assert.ok(await page.evaluate(() => window.zoloAiMedia.interceptGuidedReply('9876543210')));
            await page.locator('.ai-proposal-meta').filter({hasText: '9876543210'}).waitFor();
            await page.getByText('Test lens · 1.0000 base units × 250').waitFor();
            assert.equal(await page.getByText('Approve and create purchase order').count(), width === 1280 ? 1 : 0);
            await page.getByText('Purchase order for shortage', {exact: true}).locator('..')
                .screenshot({path: path.join(os.tmpdir(), 'zolo-shortage-' + width + '.png')});
            await page.getByText('Review orders').click();
            await page.locator('dialog[open]').waitFor();
            assert.equal(await page.locator('dialog input, dialog textarea, dialog form').count(), 0);
            await page.keyboard.press('Escape');
            if (width === 1280) {
                await page.getByText('Approve and create customer').waitFor();
                assert.equal(await page.locator('#chat-messages input, #chat-messages form').count(), 0);
                assert.equal(approved, false);
                await page.getByText('Approve and create purchase order').click();
                await page.getByText('Purchase order #80 saved. Waiting for stock receipt.').waitFor();
                assert.equal(await page.getByText('Approve and create purchase order').count(), 0);
                assert.equal(await page.getByText(/No ERP records have been created/).count(), 0);
                await page.getByText('Approve and create customer').click();
                await page.getByText('I linked Nila Optical to orders 2, 7.').waitFor();
                await page.getByText('Linked · Customer #34', {exact: true}).waitFor();
                await page.getByText('Created records', {exact: true}).waitFor();
                assert.equal(await page.getByText(/No ERP records have been created/).count(), 0);
                await page.getByText('Sales order is waiting for lab fulfilment').waitFor();
                await page.getByText('10 waiting for fulfilment').waitFor();
                await page.getByText('How should I fulfil these orders?').waitFor();
                await page.getByRole('button', {name: 'Transfer available stock'}).waitFor();
                await page.getByRole('button', {name: 'Use internal Rx lab'}).click();
                await page.getByText('Confirm the right lens count.').waitFor();
                assert.ok(lab);
            } else {
                await page.getByText('Pending authorized approver').waitFor();
                await page.getByText('10 waiting for details').waitFor();
                assert.equal(await page.getByText('Waiting: 9').count(), 0);
                assert.equal(await page.getByText('Approve and create customer').count(), 0);
            }
            assert.equal(await page.locator('dialog[open]').count(), 0);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true);
            await page.screenshot({path: path.join(os.tmpdir(), 'zolo-resumed-' + width + '.png')});
            await page.evaluate(() => {
                document.querySelector('#chat-messages').replaceChildren();
                window.zoloAiMedia.renderUnifiedWorkflowCard({status: 'needs_input', action_key: 'purchase_bill.create.v1',
                    task_id: 'bill', task_revision: 1, clarification: {question: {message: 'How many pieces?', field: 'items[line-1].qty', issue: {}}}});
            });
            await page.getByText('How many pieces?', {exact: true}).waitFor();
            assert.equal(await page.locator('#chat-messages input, #chat-messages form').count(), 0);
            await page.evaluate(() => window.zoloAiConversation.render({
                task_id: 'customer', task_revision: 1, action_key: 'setup.customer.create.v1', status: 'needs_input',
                readiness: {next_action: 'Provide Phone Number.', missing_optional: ['city'], fields: {city: 'City'}}
            }));
            await page.getByText('Optional · City').waitFor();
            assert.equal(await page.locator('#chat-messages input, #chat-messages form').count(), 0);
            assert.deepEqual(errors, []);
            await page.close();
            console.log('PASS', width, 'register and purchase bill');
        }
    } finally {
        await browser.close();
    }
})().catch(err => { console.error(err); process.exitCode = 1; });
