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
            let submissions = 0, reviewStarted = false, edits = 0, instructionCount = 0;
            let matched = false, grouped = false, prepared = false, approved = false, ordered = false, lab = false;
            let productStep = -1, registered = false;
            let staged = false, stagedApproval = false, corrected = false;
            const correction = {title: 'Shifted decimals', pattern: 'decimal', count: 5, peers: 1,
                question: 'Use the missing first value between matching powers in this row?'};
            const ruleSample = {sku: 'DEMO-17088', name: 'DEMO-4C-135°-Plus0.50/0.25-1-135-R', base: '0.50/0.25', add: '1', lr: '135-R'};
            const signs = {'++': 'SPH +  /  CYL +', '+-': 'SPH +  /  CYL −', '-+': 'SPH −  /  CYL +', '--': 'SPH −  /  CYL −'};
            const demo = {title: 'DEMO-4C', key: 'demo', scope: 'scope', types: ['DEMO-4C-135°'], sided: true, count: 216,
                questions: {
                    order: {sample: ruleSample, message: 'Which power comes first in the Base field?', options: {SC: 'SPH / CYL', CS: 'CYL / SPH'}},
                    Plus: {sample: ruleSample, message: 'Which powers apply to the Plus prefix?', options: signs},
                    Minus: {sample: {...ruleSample, name: 'DEMO-4C-135°-Minus0.50/0.25-1-135-R', sku: 'DEMO-19680'}, message: 'Which powers apply to the Minus prefix?', options: signs},
                }};
            const fitting = {...demo, key: 'fitting', title: 'TEST CYL only', axis_mode: 'fitting', sided: false,
                types: ['TEST-CYL'], questions: {first: {message: 'Which CYL sign applies?', options: {'+': 'CYL +', '-': 'CYL −'},
                    sample: {sku: 'TEST-100', name: 'TEST-100-TEST-CYL-0.25-0-CYL', base: '0.25', add: '0', lr: 'CYL'}}}};
            const product = {type: 'detail', field: 'RE.product_id', entity: 'product', id: 'sku', affected_rows: [1],
                message: 'Order 1 · Shop 0 · RE · Which base SKU should the lab use?',
                reason: 'Verify the finish and dimensions against the order. The prescription stays on the lab job. No stock is deducted.',
                product_context: {Source: 'PRO HMC', Finish: 'HMC', SPH: '-2.00', CYL: '-0.50', Axis: '90', ADD: '+0.75'},
                codes: {123: 'LB-12301', 124: 'LB-11909'},
                options: {123: 'LB-12301 · LB-11237-PRO-HMC-B-0.75-70mm · R · Base B · ADD 0.750',
                    124: 'LB-11909 · LB-5437-PRO-HMC-B-0.75-R · R · Base B · ADD 0.750',
                    search: 'Search another SKU', custom: 'Custom Rx without a base SKU'}};
            const missing = {...product, id: 'missing', field: 'LE.product_id', codes: {},
                message: 'Order 1 · Shop 0 · LE · No matching base SKU. How should I proceed?',
                options: {search: 'Search another SKU', custom: 'Custom Rx without a base SKU', create_family: 'Configure missing product'}};
            const setup = {...missing, id: 'family', entity: 'product_setup', field: 'family.name', product_context: {},
                message: 'What name should I use for the new product family?', reason: 'Product family masters are reusable across prescriptions.', options: {}};
            const sign = {type: 'detail', field: 'LE.cyl', entity: 'prescription', id: 'sign', affected_rows: [1],
                message: 'Order 1 · LE · Which CYL value is written on the order?',
                product_context: {Customer: 'Shop 0', 'Source CYL': '075'},
                reason: 'Check the sign above the digits. Use Other to correct the value.',
                options: {'+0.75': '+0.75', '-0.75': '-0.75'}};
            const sku = {...product, field: 'RE.sku', id: 'sku-first', sku_entry: true,
                message: 'Order 1 · Shop 0 · RE · Which SKU should I use?',
                codes: {'base:123': 'LB-12301', 'base:124': 'LB-11909'},
                route_options: {stock: 'Stock sale', internal_lab: 'Internal lab'},
                options: {'base:123': product.options[123], 'base:124': product.options[124], stock: 'Stock sale', internal_lab: 'Internal lab'}};
            const productQuestions = [sign, sku, {...missing, sku_entry: true}, setup,
                {...setup, field: 'family.code', id: 'code', message: 'What unique product code should be assigned?', product_context: {Name: 'Progressive HMC'}},
                {...setup, field: 'family.unit_id', id: 'unit', message: 'Which unit applies?', options: {91: 'Piece', 92: 'Pair'}},
                {...setup, field: 'family.tax_category_id', id: 'tax', message: 'Which GST category applies?', options: {64: 'GST 5%'}},
                {...setup, field: 'family.hsn_code', id: 'hsn', message: 'Which HSN code applies?'},
                {...setup, field: 'family.confirm', id: 'confirm', message: 'Prepare “Progressive HMC” (NPF-001) for approval?',
                    reason: 'Creating a product master requires explicit review and separate approval.',
                    product_context: {Name: 'Progressive HMC', SKU: 'NPF-001', Unit: 'Piece', GST: 'GST 5%', HSN: '9001'},
                    options: {yes: 'Prepare for approval', cancel: 'Cancel product family setup'}}];
            const productAnswers = ['-0.75', 'base:123', 'create_family', 'Progressive HMC', 'NPF-001', '91', '64', '9001'];
            page.on('pageerror', e => errors.push(String(e)));
            await page.route('http://fixture.test/**', async route => {
                const request = route.request();
                if (request.method() === 'GET') return route.fulfill({contentType: 'text/html',
                    body: '<main class="container p-3" style="max-width:682px"><div id="chat-messages"></div><input id="chat-input" class="form-control" placeholder="Reply or give another instruction"></main>'});
                if (request.method() === 'PATCH') {
                    assert.equal(request.postDataJSON().corrections[0].value, '4');
                    return route.fulfill({json: {status: 'needs_input', action_key: 'purchase_bill.create.v1',
                        task_id: 'bill', task_revision: 2, clarification: {question: {message: 'Which warehouse?', field: 'warehouse_id', issue: {}}}}});
                }
                if (request.url().endsWith('/stock-family-rules')) {
                    const data = request.postDataJSON();
                    if (data.action === 'correction_preview') {
                        if (data.pattern === 'plano') return route.fulfill({json: {
                            pattern: 'plano', title: 'Conflicting PLANO names', digest: 'plano-digest',
                            question: 'Use the assigned product type for matching?',
                            rows: Array.from({length: 9}, (_, i) => ({sku: 'OPT-' + (100 + i), type: 'TEST-HMC',
                                recorded: 'PLANO', base: 'PLANO', original: 'OPT-' + i + '-HC-PLANO-1-SP',
                                name: 'OPT-' + i + '-HMC-PLANO-1-SP', evidence: ['OPT-050-HC-PLANO-1-SP', 'OPT-160-HMC-0.25-1-SP']}))
                        }});
                        assert.equal(data.pattern, 'decimal');
                        return route.fulfill({json: {...correction, digest: 'correction-digest',
                            rows: Array.from({length: 5}, (_, i) => ({sku: 'SAMPLE-' + (200 + i), type: 'TEST-COM',
                                recorded: '0.5/1', base: '5/1', evidence: ['TEST-101 · 4.75/1', 'TEST-103 · 5.25/1'],
                                peer: i === 0 ? 'TEST-090' : null}))}});
                    }
                    if (data.action === 'correction_confirm') {
                        assert.deepEqual(data, {action: 'correction_confirm', digest: 'correction-digest',
                            pattern: 'decimal', confirmed: true, skip: [4]});
                        corrected = true;
                        return route.fulfill({json: {approved: 4}});
                    }
                    if (data.action === 'list') return route.fulfill({json: {corrections: corrected ? [] : [correction, {pattern: 'plano', title: 'Conflicting PLANO names', count: 9}],
                        families: [demo, fitting], excluded: 3,
                        checks: [{count: 3, reason: 'Invalid power format', sku: 'TEST-333', name: 'TEST-COM', type: 'TEST', base: '0.75/0,25'}]}});
                    assert.deepEqual(data.choices, {order: 'SC', Plus: '+-', Minus: '--'});
                    assert.equal(data.scope, 'scope');
                    if (data.action === 'confirm') {
                        assert.equal(data.digest, 'verified');
                        assert.equal(data.confirmed, true);
                        registered = true;
                        return route.fulfill({json: {registered: 216}});
                    }
                    return route.fulfill({json: {ready: 216, existing: 0, invalid: 0, conflicts: 0, conflict_skus: [], digest: 'verified',
                        examples: [{sku: ruleSample.sku, base: ruleSample.base, sph: '+0.50', cyl: '-0.25', axis: '135', addition: '+1.00', lr: 'R'},
                            {sku: 'DEMO-19680', base: ruleSample.base, sph: '-0.50', cyl: '-0.25', axis: '135', addition: '+1.00', lr: 'R'}]}});
                }
                const answered = request.postDataJSON().answer;
                if (staged) {
                    const data = request.postDataJSON();
                    if (data.customer_answers) {
                        assert.equal(data.customer_answers.length, 1);
                        assert.equal(data.customer_answers[0].key, 'aditya');
                        assert.equal(data.customer_answers[0].fields.city, 'Kochi');
                        stagedApproval = true;
                    }
                    const remaining = [
                        {key: 'aditya', name: 'Aditya', orders: [2]},
                        {key: 'hill', name: 'Hilltop', orders: [3]},
                    ].slice(stagedApproval ? 1 : 0);
                    return route.fulfill({json: {
                        review_proposal_id: stagedApproval ? 'staged' : null,
                        stage: stagedApproval ? 'customer_approval' : 'customer_details',
                        revision: stagedApproval ? 11 : 10, total: 3, resolved: 1,
                        question_history: [{type: 'match', message: 'Match Lensman Peroorkada', affected_rows: [1],
                            answer: 'Lensmax Peroorkada #173', editable: false}],
                        rows: {'row-0': {customer_id: 173}, 'row-1': {}, 'row-2': {}},
                        masters: stagedApproval ? [{id: 'staged', version: 1, status: 'pending',
                            entity: 'customer', orders: [2], preview: {name: 'Aditya'}}] : [],
                        missing: remaining.map(item => item.name), missing_customers: remaining,
                        question: stagedApproval ? null : {type: 'customer_details', key: 'aditya', id: 'single-customer'},
                    }});
                }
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
                if (productStep === 1 && answered === 'sku:LB-12301') {
                    assert.equal(request.postDataJSON().question_id, 'sku-first');
                    productStep++;
                } else if (productStep >= 0 && answered) {
                    assert.equal(request.postDataJSON().question_id, productQuestions[productStep].id);
                    assert.equal(answered, productAnswers[productStep]);
                    productStep++;
                }
                if (answered === 'internal_lab') {
                    assert.ok(approved && !lab);
                    assert.equal(request.postDataJSON().question_id, 'choose-route');
                    lab = true;
                }
                if (answered === 'Retail') grouped = true;
                if (answered === 'Yes') reviewStarted = true;
                if (answered === '173') matched = true;
                if (request.postDataJSON().customer_answers) {
                    const data = request.postDataJSON();
                    submissions++;
                    assert.equal(data.question_id, 'customer-questions');
                    assert.equal(data.customer_answers.length, 6);
                    assert.equal(data.customer_answers[0].fields.phone_number, '9876543210');
                    assert.equal(data.customer_answers[0].fields.city, 'Kochi');
                    assert.equal(data.customer_answers[1].fields.phone_number, '9876543211');
                    assert.deepEqual(data.customer_answers[2], {key: 'customer-2', defer: true});
                    if (submissions === 1) return route.fulfill({status: 422, json: {errors: {'customer_answers.1': ['Check this number.']}}});
                    prepared = true;
                }
                const duplicate = {type: 'shared', id: 'duplicate-2-7', key: 'customer', message: 'Rows 2 and 7 say “Nila Optical”. Is this the same customer?', options: ['Yes', 'No'], affected_rows: [2, 7], reason: 'Repeated names are never merged silently.'};
                const match = {type: 'match', id: 'match-1', message: 'Which customer matches “Hen-max Peroorkada”?', options: {173: 'Lensmax Peroorkada #173'}, affected_rows: [1]};
                const group = {type: 'masters', message: 'Which group should I use for missing customers?', options: {2: 'Retail'}, affected_rows: [2, 7], reason: 'Missing customers need a group.'};
                const input = request.postDataJSON();
                if (input.instruction) {
                    assert.ok(request.url().endsWith('/source/conversation'));
                    assert.equal(input.answer, undefined);
                    instructionCount++;
                    if (input.question_id === duplicate.id) {
                        assert.equal(input.revision, 1);
                        if (input.instruction === 'Please fix it') {
                            return route.fulfill({status: 422, json: {errors: {instruction: ['Which orders should I group?']}}});
                        }
                        assert.equal(input.instruction, 'These are the same customer');
                        reviewStarted = true;
                    } else if (input.question_id === match.id) {
                        assert.equal(input.history_index, 3);
                        assert.equal(input.revision, 4);
                        assert.equal(input.instruction, 'None of these');
                        edits++;
                    } else {
                        assert.equal(input.question_id, 'customer-questions');
                        assert.equal(input.customer_key, 'customer-1');
                        assert.equal(input.instruction, 'Set phone to 9876543211');
                        return route.fulfill({json: {customer_draft: {key: 'customer-1', fields: {phone_number: '9876543211'}}}});
                    }
                }
                if (input.command === 'revise') {
                    assert.equal(input.revision, 4 + edits);
                    if (!input.value) return route.fulfill({json: {edit_question: input.history_index === 0 ? duplicate :
                        {...match, options: {...match.options, none: 'None of these'}}}});
                    assert.equal(input.question_id, match.id);
                    assert.equal(input.value, edits ? '173' : 'none');
                    edits++;
                }
                const question_history = [];
                if (reviewStarted) question_history.push({...duplicate, answer: 'Yes', instruction: 'These are the same customer'});
                if (grouped) {
                    question_history.push({type: 'shared', message: 'Rows 9, 10 say “Hill Optical”. Is this the same customer?',
                        answer: 'Same customer', reconstructed: true, affected_rows: [9, 10]});
                    question_history.push({type: 'shared', message: 'Rows 5, 6 say “River Optical”. Is this the same customer?',
                        answer: 'No', selected_option: '1', options: ['Yes', 'No'], affected_rows: [5, 6]});
                }
                if (matched) question_history.push({...match, options: {...match.options, none: 'None of these'},
                    answer: edits === 1 ? 'None of these' : match.options[173], instruction: edits === 1 ? 'None of these' : undefined});
                if (grouped) question_history.push({...group, answer: 'Retail'});
                if (prepared) question_history.push({type: 'customer_details', message: 'Customer 3', answer: 'Deferred', affected_rows: [4]});
                if (lab) question_history.push({type: 'fulfilment', message: 'How should I fulfil these orders?', answer: 'Use internal Rx lab'});
                for (let i = 0; i < productStep; i++) {
                    const q = productQuestions[i], answer = productAnswers[i];
                    question_history.push({...q, selected_option: q.options[answer] ? answer : null, answer: q.options[answer] || answer});
                }
                question_history.forEach(q => { q.editable = !prepared; });
                const masters = prepared ? [{id: 'master', version: 1, orders: [2, 7],
                    entity: 'customer', dependency_key: 'customer-nila',
                    missing_details: 'GSTIN, Address / City / State, Credit Terms',
                    preview: {name: 'Nila Optical', customer_group_id: 2, phone_number: '9876543210'},
                    status: approved ? 'completed' : 'pending', resource_id: approved ? 34 : null}] : [];
                return route.fulfill({json: {goal: 'sales_order', revision: question_history.length + 1 + edits - (grouped ? 2 : 0), question_history, total: 10, resolved: approved ? 10 : 8,
                    can_approve: width === 1280,
                    approval_mode: width === 1280 ? 'direct' : 'escalation_required',
                    summary: {counts: approved ? {waiting_for_fulfilment: 10} : {blocked: 10}, extracted: 10, resolved: approved ? 10 : 8, pending_duplicate_confirmation: reviewStarted ? 0 : 2, matched_existing_names: reviewStarted ? 0 : 1, validated: 0, proposals_prepared: 0, records_created: 0, waiting: approved ? 10 : 9, deferred: 0, exceptions: 0, original_goal_status: approved ? 'waiting_for_fulfilment' : null},
                    missing: prepared ? [] : ['Nila Optical'],
                    missing_customers: prepared ? [] : grouped ? Array.from({length: edits === 1 ? 7 : 6}, (_, i) => ({
                        key: 'customer-' + i, name: i ? 'Customer ' + (i + 1) : 'Nila Optical', orders: i ? [i + 2] : [2, 7],
                        details: {customer_group_id: 2}, readiness: {missing_required: ['phone_number']}
                    })) : [{name: 'Nila Optical', orders: [2, 7], readiness: {next_action: grouped ? 'Provide phone number.' : 'Select a group.', missing_optional_labels: ['GSTIN', 'Address', 'City', 'State', 'Postal Code', 'Country', 'Credit Limit', 'Credit Days']}}],
                    shared_customers: [{key: 'customer', name: 'Nila Optical', orders: [2, 7],
                        db_match_id: 34, db_match_name: 'Nila Optical',
                        status: approved ? 'linked' : reviewStarted ? 'confirmed' : 'pending_confirmation',
                        resource_id: approved ? 34 : null}],
                    extracted_orders: Array.from({length: 10}, (_, i) => ({
                        index: i, row_key: 'row-' + i, no: String(i + 1).padStart(2, '0'),
                        ocr_customer: i === 1 || i === 6 ? 'Nila Optical' : 'Shop ' + i,
                        customer: i === 1 || i === 6 ? 'Nila Optical' : 'Shop ' + i,
                        type: 'KBF', finish: '65 thin', qty: '1 P', remark: null,
                        RE: ['-2.00', '-0.50', '90', null], LE: i === 0 && productStep >= 0 ? ['+0.25', '075', '90', null] : [null, null, null, null],
                        confidence: 0.92, uncertain_fields: i === 1 ? ['customer'] : [],
                        rx_warnings: i === 1 ? ['Verify unclear field(s): customer'] : [],
                        status: i === 1 || i === 6 ? (approved ? 'linked' : answered ? 'needs_details' : 'duplicate_check') : 'linked',
                        suggestions: [],
                    })),
                    masters, checks: productStep > 1 ? {'row-0': {product_codes: {RE: 'LB-12301'}}} : {},
                    procurement: prepared ? {id: 'po', version: 1, status: ordered ? 'awaiting_receipt' : 'pending',
                        order_id: ordered ? 80 : null, supplier: 'Lens Supply',
                        warehouse: 'Main', date: '2026-12-29', terms: 'cash', total: '250.00', currency: 'INR',
                        message: ordered ? 'Purchase order #80 saved. Waiting for stock receipt.' : 'Review this purchase proposal.', items: [{product_id: 12, name: 'Test lens', qty: '1.0000'}],
                        costs: {12: '250'}} : null,
                    rows: Object.fromEntries(Array.from({length: 10}, (_, i) => ['row-' + i, i === 1 || i === 6
                        ? (approved ? {customer_id: 34} : {}) : {customer_id: 100 + i, eyes: i === 0 && productStep > 0 ? {LE: {cyl: '-0.75'}} : {}}])),
                    question: productStep >= 0 ? productQuestions[productStep] : lab ? {type: 'detail', field: 'RE.qty', message: 'Confirm the right lens count.', options: {}} :
                        approved ? {type: 'fulfilment', id: 'choose-route', field: 'fulfilment', message: 'How should I fulfil these orders?', options: {internal_lab: 'Use internal Rx lab', transfer: 'Transfer available stock'}, affected_rows: [1,2,3,4,5,6,7,8,9,10], reason: 'Stock and lab jobs use different validators.'} :
                        prepared ? null : grouped ? {type: 'customer_details', id: 'customer-questions', message: 'Which phone number should I use?', options: {}} : matched ? group : reviewStarted ? match : duplicate}});
            });
            async function openRegister() {
                await page.goto('http://fixture.test/');
                await page.addScriptTag({path: 'public/vendor/jquery/jquery.min.js'});
                for (const style of [
                    'vendor/bootstrap/css/bootstrap.min.css',
                    'css/zolo-tokens.css',
                    'css/zolo-utilities.css',
                    'css/zolo-erp-neo.css',
                    'css/pages/ai-workspace.css',
                    'css/pages/ai-optical.css',
                    'css/zolo-components.css',
                ]) {
                    await page.addStyleTag({path: 'public/' + style});
                }
                await page.evaluate(() => { window.zoloAiWorkspace = {}; window.zoloAiMultimodalConfig = {enabled: true, canEditStockRules: true, guidedDialogue: true, conversationEnabled: true}; });
                await page.addScriptTag({path: 'public/js/ai-media-input.js'});
                await page.addScriptTag({path: 'public/js/ai-conversation-workflow.js'});
                await page.evaluate(staged => window.zoloAiMedia.renderUnifiedWorkflowCard({
                    status: 'readonly_summary', register_task_id: 'source', guided: true, media: {preview_url: '/source'},
                    extraction: {id: 'source', extracted: {optical_orders: Array.from({length: staged ? 3 : 10}, (_, i) =>
                        ({customer: i === 1 || i === 6 ? 'Nila Optical' : 'Shop ' + i}))}},
                }), staged);
            }
            await openRegister();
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
            const wizard = page.locator('.ai-register-questions');
            const outer = name => wizard.getByRole('button', {name, exact: true});
            assert.deepEqual(await wizard.locator('.ai-register-choices button').allTextContents(), ['Yes', 'No', 'Other']);
            await outer('Other').click();
            const instruction = wizard.getByRole('textbox', {name: 'What should I do for this question?'});
            await instruction.fill('Please fix it');
            await outer('Apply instruction').click();
            await wizard.getByText('Which orders should I group?').waitFor();
            assert.equal(await instruction.inputValue(), 'Please fix it');
            await instruction.fill('These are the same customer');
            await wizard.screenshot({path: path.join(os.tmpdir(), 'zolo-other-' + width + '.png')});
            await outer('Apply instruction').click();
            await outer('Lensmax Peroorkada #173').waitFor();
            assert.equal(await page.locator('.ai-duplicate-customers-card').count(), 0);
            await outer('Previous question').click();
            await wizard.getByText('These are the same customer', {exact: true}).waitFor();
            assert.equal(await outer('Other').getAttribute('aria-pressed'), 'true');
            await outer('Next question').click();
            await outer('Lensmax Peroorkada #173').click();
            await outer('Retail').waitFor();
            await page.getByText('Orders 2, 7 (shared)', {exact: true}).waitFor();
            await page.getByRole('button', {name: 'Fix name'}).waitFor();
            assert.ok(await page.evaluate(() => window.zoloAiMedia.interceptGuidedReply('Retail')));
            const box = page.locator('.ai-customer-questions');
            const button = name => box.getByRole('button', {name, exact: true});
            const fillMandatoryCustomer = async (phoneVal, gstType = 'unregistered') => {
                await box.getByLabel('Phone number', {exact: true}).fill(phoneVal);
                await box.getByLabel('WhatsApp number', {exact: true}).fill(phoneVal);
                await box.getByLabel('Email', {exact: true}).fill('cust-' + phoneVal + '@example.test');
                await box.getByLabel('GST registration', {exact: true}).selectOption(gstType);
                if (gstType === 'registered') {
                    await box.getByLabel('GSTIN', {exact: true}).fill('32ABCDE1234F1Z5');
                }
                await box.getByLabel('Address', {exact: true}).fill('12 Optical Road');
                await box.getByLabel('City', {exact: true}).fill('Kochi');
                await box.getByLabel('State', {exact: true}).fill('Kerala');
                await box.getByLabel('Postal code', {exact: true}).fill('682001');
                await box.getByLabel('Country', {exact: true}).fill('India');
                await box.getByLabel('Credit limit', {exact: true}).fill('0');
                await box.getByLabel('Credit days', {exact: true}).fill('0');
            };
            const phone = box.getByLabel('Phone number', {exact: true});
            await box.getByText('1 of 6').waitFor();
            await box.getByText('Orders 2, 7 · Shared customer').waitFor();
            assert.deepEqual(
                await box.locator('details .ai-cq-fields input').evaluateAll(els => els.map(el => el.dataset.field)),
                ['company_name', 'type', 'search_alias']
            );
            assert.equal(await box.getByLabel('GST registration', {exact: true}).inputValue(), 'registered');
            assert.equal(await box.getByLabel('GSTIN', {exact: true}).isDisabled(), false);
            assert.equal(await page.getByText('Approve and create customer').count(), 0);
            assert.equal(await page.evaluate(() => window.zoloAiMedia.interceptGuidedReply('Rename row 1 and skip row 2')), false);
            await phone.fill('9876543210');
            await box.getByLabel('WhatsApp number', {exact: true}).fill('9876543210');
            await box.getByLabel('Email', {exact: true}).fill('nila@example.test');
            await box.getByLabel('Address', {exact: true}).fill('12 Optical Road');
            await box.getByLabel('City', {exact: true}).fill('Kochi');
            await box.getByLabel('State', {exact: true}).fill('Kerala');
            await box.getByLabel('Postal code', {exact: true}).fill('682001');
            await button('Next →').click();
            await box.getByText(/GSTIN is required when GST registration is Registered/).waitFor();
            await box.getByLabel('GST registration', {exact: true}).selectOption('unregistered');
            assert.equal(await box.getByLabel('GSTIN', {exact: true}).isDisabled(), true);
            await phone.fill('123');
            await button('Next →').click();
            await box.getByText(/7 to 15 digits/).waitFor();
            await phone.fill('9876543210');
            await button('Next customer').click();
            await phone.fill('9876543200');
            await wizard.getByText('Question 3 of 3').waitFor();
            await outer('Previous question').click();
            await wizard.getByText('Lensmax Peroorkada #173', {exact: true}).waitFor();
            await wizard.getByText('Retail', {exact: true}).waitFor();
            assert.equal(await phone.isVisible(), false);
            assert.equal(await page.evaluate(() => window.zoloAiMedia.interceptGuidedReply('9876543219')), false);
            await wizard.screenshot({path: path.join(os.tmpdir(), 'zolo-register-answers-' + width + '.png')});
            const past = wizard.locator('.ai-register-answer');
            assert.equal(await past.first().locator('[aria-pressed=true]').textContent(), 'Lensmax Peroorkada #173');
            await past.first().getByRole('button', {name: 'Other'}).click();
            await instruction.fill('None of these');
            await outer('Apply instruction').click();
            await box.getByText('2 of 7').waitFor();
            assert.equal(await phone.inputValue(), '9876543200');
            await outer('Previous question').click();
            assert.equal(await past.first().locator('[aria-pressed=true]').textContent(), 'Other');
            await outer('Lensmax Peroorkada #173').click();
            await box.getByText('2 of 6').waitFor();
            assert.equal(await phone.inputValue(), '9876543200');
            await outer('Previous question').click();
            await outer('Previous question').click();
            await wizard.getByText('Question 1 of 3').waitFor();
            assert.ok(await outer('Previous question').isDisabled());
            assert.deepEqual(await past.locator('[aria-pressed=true]').allTextContents(), ['Other', 'Yes', 'No']);
            assert.deepEqual(await past.locator('.ai-selected-pill').allTextContents(), ['Selected: Other', 'Selected: Yes', 'Selected: No']);
            await wizard.getByText('You can change any answer until you submit.', {exact: true}).waitFor();
            assert.equal(await outer('Edit').count(), 0);
            for (const row of await past.all()) {
                assert.deepEqual(await row.locator('.ai-register-choices button').allTextContents(), ['Yes', 'No', 'Other']);
                const pressed = row.locator('[aria-pressed=true]');
                const style = await pressed.evaluate(el => {
                    const cs = getComputedStyle(el);
                    return {bg: cs.backgroundColor, color: cs.color, opacity: cs.opacity};
                });
                const normalFill = await row.locator('[aria-pressed=false]').first().evaluate(el => getComputedStyle(el).backgroundColor);
                assert.equal(style.bg, 'rgb(125, 40, 126)');
                assert.equal(style.color, 'rgb(255, 255, 255)');
                assert.equal(style.opacity, '1');
                assert.notEqual(style.bg, normalFill);
            }
            await wizard.screenshot({path: path.join(os.tmpdir(), 'zolo-previous-answers-' + width + '.png')});
            await page.evaluate(() => document.body.classList.add('dark-mode'));
            await page.waitForFunction(() => [...document.querySelectorAll('.ai-register-answer [aria-pressed="true"]')]
                .every(el => getComputedStyle(el).backgroundColor === 'rgb(154, 63, 155)'));
            for (const row of await past.all()) {
                const style = await row.locator('[aria-pressed=true]').evaluate(el => {
                    const cs = getComputedStyle(el);
                    return {bg: cs.backgroundColor, color: cs.color, opacity: cs.opacity};
                });
                assert.equal(style.bg, 'rgb(154, 63, 155)');
                assert.equal(style.color, 'rgb(255, 255, 255)');
                assert.equal(style.opacity, '1');
            }
            if (width === 1280) {
                await wizard.screenshot({path: path.join(os.tmpdir(), 'zolo-previous-answers-dark-' + width + '.png')});
            }
            await page.evaluate(() => document.body.classList.remove('dark-mode'));
            await past.first().getByRole('button', {name: 'Other'}).click();
            await instruction.waitFor();
            assert.equal(await instruction.inputValue(), 'These are the same customer');
            await outer('Cancel edit').click();
            await outer('Next question').click();
            await outer('Return to current question').click();
            await box.getByText('2 of 6').waitFor();
            assert.equal(await phone.inputValue(), '9876543200');
            assert.equal(submissions, 0);
            await wizard.screenshot({path: path.join(os.tmpdir(), 'zolo-register-questions-' + width + '.png')});
            await openRegister();
            await box.getByText('2 of 6').waitFor();
            assert.equal(await phone.inputValue(), '9876543200');
            await outer('Previous question').click();
            await outer('Previous question').click();
            assert.deepEqual(await past.locator('[aria-pressed=true]').allTextContents(), ['Other', 'Yes', 'No']);
            await outer('Return to current question').click();
            await button('Previous customer').click();
            assert.equal(await phone.inputValue(), '9876543210');
            await box.screenshot({path: path.join(os.tmpdir(), 'zolo-customers-' + width + '.png')});
            await button('Next →').click();
            assert.equal(await phone.inputValue(), '9876543200');
            await fillMandatoryCustomer('9876543200');
            await button('Other').click();
            await instruction.fill('Set phone to 9876543211');
            await button('Apply instruction').click();
            await box.getByText('3 of 6').waitFor();
            assert.equal(instructionCount, 4);
            assert.equal(submissions, 0);
            await button('Defer').click();
            for (let i = 3; i < 6; i++) {
                await fillMandatoryCustomer('987654321' + i);
                await box.locator('.ai-cq-footer button').last().click();
            }
            await box.getByText('5 ready · 1 deferred · 0 incomplete').waitFor();
            await button('Edit Nila Optical').click();
            assert.equal(await phone.inputValue(), '9876543210');
            await button('6. Customer 6').click();
            await box.locator('.ai-cq-footer button').last().click();
            assert.equal(submissions, 0);
            await box.screenshot({path: path.join(os.tmpdir(), 'zolo-answers-' + width + '.png')});
            await button('Submit').click();
            await box.getByText('Check this number.').waitFor();
            assert.equal(await phone.inputValue(), '9876543211');
            await button('6. Customer 6').click();
            await box.locator('.ai-cq-footer button').last().click();
            await button('Submit').click();
            await page.locator('.ai-proposal-meta').filter({hasText: /Orders 2, 7 .*9876543210/}).waitFor();
            assert.equal(submissions, 2);
            await outer('Previous question').click();
            await outer('Previous question').click();
            assert.deepEqual(await past.locator('[aria-pressed=true]').allTextContents(), ['Other', 'Yes', 'No']);
            assert.equal(await past.locator('button:enabled').count(), 0);
            await wizard.getByText('Submitted — answers are locked.', {exact: true}).waitFor();
            for (const row of await past.all()) {
                const style = await row.locator('[aria-pressed=true]').evaluate(el => {
                    const cs = getComputedStyle(el);
                    return {bg: cs.backgroundColor, color: cs.color, opacity: cs.opacity};
                });
                assert.equal(style.bg, 'rgb(125, 40, 126)');
                assert.equal(style.color, 'rgb(255, 255, 255)');
                assert.equal(style.opacity, '1');
            }
            await outer('Next question').click();
            await outer('Next question').click();
            assert.equal(await page.evaluate(() => Object.keys(sessionStorage).some(k => k.startsWith('ai-customer-answers:'))), false);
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
                await outer('Previous question').click();
                await wizard.getByText('Deferred', {exact: true}).waitFor();
                await outer('Next question').click();
                await page.getByText('Created records', {exact: true}).waitFor();
                assert.equal(await page.getByText(/No ERP records have been created/).count(), 0);
                await page.getByText('Sales order is waiting for lab fulfilment').waitFor();
                await page.getByText('10 waiting for fulfilment').waitFor();
                await page.getByText('How should I fulfil these orders?').waitFor();
                await page.getByRole('button', {name: 'Transfer available stock'}).waitFor();
                await page.getByRole('button', {name: 'Use internal Rx lab'}).click();
                await page.getByText('Confirm the right lens count.').waitFor();
                assert.ok(lab);
                await wizard.getByText('Question 5 of 5').waitFor();
                await outer('Previous question').click();
                await wizard.getByText('Use internal Rx lab', {exact: true}).waitFor();
                await outer('Return to current question').click();
                await wizard.getByText('Confirm the right lens count.').waitFor();
            } else {
                await page.getByText('Pending authorized approver').waitFor();
                await page.getByText('10 waiting for details').waitFor();
                assert.equal(await page.getByText('Waiting: 9').count(), 0);
                assert.equal(await page.getByText('Approve and create customer').count(), 0);
            }
            assert.equal(await page.locator('dialog[open]').count(), 0);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true);
            await page.screenshot({path: path.join(os.tmpdir(), 'zolo-resumed-' + width + '.png')});
            staged = true;
            await openRegister();
            await box.getByText('Aditya', {exact: true}).waitFor();
            assert.equal(await box.locator('[data-field="name"]').inputValue(), 'Aditya');
            assert.equal(await box.getByText('Hilltop').count(), 0);
            await fillMandatoryCustomer('9876543210');
            await box.locator('.ai-cq-footer').getByText('Review answers').click();
            await button('Submit').click();
            await page.getByText('Approve and create customer', {exact: true}).waitFor();
            assert.equal(await box.count(), 0);
            assert.equal(await page.getByText(/Customers needing details/).count(), 0);
            await page.getByText('Previous answers', {exact: true}).click();
            await wizard.getByText(/Match Lensman Peroorkada/).waitFor();
            assert.ok(stagedApproval);
            staged = false;
            productStep = 0;
            await openRegister();
            await wizard.getByText(sign.message).waitFor();
            await outer('+0.75').waitFor();
            await wizard.screenshot({path: path.join(os.tmpdir(), 'zolo-sign-' + width + '.png')});
            await outer('-0.75').click();
            await page.getByText('Confirmed · CYL -0.75', {exact: true}).waitFor();
            await wizard.getByText('Product matching', {exact: true}).waitFor();
            await wizard.getByText('+0.75', {exact: true}).waitFor();
            assert.equal(await wizard.locator('.ai-product-option').count(), 2);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true);
            await wizard.screenshot({path: path.join(os.tmpdir(), 'zolo-product-' + width + '.png')});
            const skuField = wizard.getByRole('textbox', {name: 'SKU or product family'});
            await skuField.waitFor();
            assert.equal(await outer('Stock sale').isVisible(), false);
            await wizard.getByText('Choose fulfilment manually').click();
            await outer('Stock sale').waitFor();
            if (width === 390) {
                await skuField.fill('LB-12301');
                await skuField.press('Enter');
            } else {
                await wizard.getByRole('button', {name: /LB-12301/}).click();
            }
            await wizard.getByText(missing.message).waitFor();
            await page.getByText('SKU LB-12301', {exact: true}).waitFor();
            await outer('Previous question').click();
            assert.equal(await wizard.getByRole('button', {name: /LB-12301/}).getAttribute('aria-pressed'), 'true');
            await outer('Next question').click();
            await outer('Configure missing product').click();
            const family = wizard.getByRole('textbox', {name: 'Product family name'});
            await family.fill('Progressive HMC');
            await family.press('Enter');
            await wizard.getByRole('textbox', {name: 'SKU / product code'}).waitFor();
            await wizard.getByText('Progressive HMC', {exact: true}).waitFor();
            await wizard.getByRole('textbox', {name: 'SKU / product code'}).fill('NPF-001');
            await outer('Next →').click();
            await outer('Piece').click();
            await outer('GST 5%').click();
            await wizard.getByRole('textbox', {name: 'HSN code'}).fill('9001');
            await outer('Next →').click();
            await outer('Prepare for approval').waitFor();
            await wizard.getByText('NPF-001', {exact: true}).waitFor();
            assert.equal(productStep, 8);
            await wizard.screenshot({path: path.join(os.tmpdir(), 'zolo-setup-' + width + '.png')});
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
            await page.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<button data-stock-family-rules>Product family rules</button>'));
            await page.locator('[data-stock-family-rules]').last().click();
            const rules = page.locator('#ai-stock-rules');
            const choose = name => rules.getByRole('button', {name, exact: true}).click();
            await page.setViewportSize({width, height: width === 390 ? 620 : 640});
            await rules.getByText('Shifted decimals', {exact: true}).waitFor();
            assert.equal(await rules.getByRole('button', {name: 'Back to groups'}).count(), 0);
            await rules.screenshot({path: path.join(os.tmpdir(), 'stock-groups-' + width + '.png')});
            await choose('Family signs (2)');
            await rules.getByRole('searchbox').fill('DEMO');
            assert.equal(await rules.getByText('TEST CYL only', {exact: true}).count(), 0);
            await choose('Corrections (2)');
            await rules.getByText('Shifted decimals', {exact: true}).click();
            const body = rules.locator('.rule-body');
            const visibleControl = async name => {
                const button = rules.getByRole('button', {name, exact: true});
                await button.waitFor();
                assert.ok(await button.evaluate(el => {
                    const r = el.getBoundingClientRect();
                    return r.top >= 0 && r.bottom <= innerHeight && r.left >= 0 && r.right <= innerWidth;
                }), name + ' must fit without scrolling');
            };
            await visibleControl('Next SKUs');
            await visibleControl('Review selection');
            assert.equal(await rules.getByText('Question 1 of 1').count(), 0);
            await body.hover();
            await page.mouse.wheel(0, 900);
            await page.waitForFunction(() => document.querySelector('#ai-stock-rules .rule-body').scrollTop > 0);
            await visibleControl('Next SKUs');
            await rules.getByText('TEST-090 keeps 0.5/1.').waitFor();
            assert.equal(await rules.evaluate(el => el.scrollWidth <= el.clientWidth), true);
            await rules.screenshot({path: path.join(os.tmpdir(), 'corrections-' + width + '.png')});
            await choose('Next SKUs');
            await rules.getByText('SKU 5 of 5').waitFor();
            await rules.getByRole('checkbox', {name: /SAMPLE-204/}).uncheck();
            await choose('Previous');
            await choose('Next SKUs');
            assert.equal(await rules.getByRole('checkbox', {name: /SAMPLE-204/}).isChecked(), false);
            await choose('Skip to next group');
            await rules.getByText('Corrections · Group 2 of 2').waitFor();
            await visibleControl('Back to groups');
            await rules.screenshot({path: path.join(os.tmpdir(), 'stock-plano-' + width + '.png')});
            await choose('Next SKUs');
            await rules.getByText('SKUs 5–8 of 9').waitFor();
            await choose('Next SKUs');
            await rules.getByText('SKU 9 of 9').waitFor();
            await visibleControl('Review selection');
            await choose('Defer group');
            assert.equal(corrected, false);
            await rules.getByText('Shifted decimals', {exact: true}).click();
            await rules.getByText('4 of 5 selected').waitFor();
            await rules.getByRole('searchbox').fill('SAMPLE-200');
            await rules.getByRole('checkbox', {name: /SAMPLE-200/}).waitFor();
            await choose('Review selection');
            assert.equal(corrected, false);
            await choose('Edit selection');
            await rules.getByText('4 of 5 selected').waitFor();
            await choose('Review selection');
            await choose('Confirm 4 corrections');
            await rules.getByText('4 saved for matching.', {exact: false}).waitFor();
            assert.equal(corrected, true);
            await choose('Review family rules');
            await rules.getByText('3 products need separate checks').click();
            await rules.getByText('TEST-333', {exact: true}).waitFor();
            await rules.getByText('TEST CYL only', {exact: true}).click();
            await rules.getByText('AXIS is set during fitting.', {exact: false}).waitFor();
            assert.equal(await rules.evaluate(el => el.scrollWidth <= el.clientWidth), true);
            await choose('Defer family');
            await rules.getByRole('searchbox').fill('DEMO');
            await rules.getByText('DEMO-4C', {exact: true}).click();
            await rules.getByText('Question 1 of 3', {exact: false}).waitFor();
            assert.equal(await rules.getByRole('button', {name: 'Next question'}).isDisabled(), true);
            await choose('SPH / CYL');
            await choose('Next question');
            await choose('Previous');
            assert.equal(await rules.getByRole('button', {name: 'SPH / CYL'}).getAttribute('aria-pressed'), 'true');
            await choose('Next question');
            await rules.getByText('Which powers apply to the Plus prefix?').waitFor();
            await rules.screenshot({path: path.join(os.tmpdir(), 'family-sign-' + width + '.png')});
            await choose('SPH + / CYL −');
            await choose('Next question');
            await rules.getByText('Question 3 of 3', {exact: false}).waitFor();
            await choose('SPH − / CYL −');
            await choose('Review answers');
            await rules.getByText('216 ready to register').waitFor();
            assert.equal(registered, false);
            await visibleControl('Confirm and register 216');
            assert.equal(await rules.getByText(/Question [0-9]/).count(), 0);
            assert.equal(await rules.evaluate(el => el.scrollWidth <= el.clientWidth), true);
            await rules.screenshot({path: path.join(os.tmpdir(), 'family-preview-' + width + '.png')});
            await choose('Confirm and register 216');
            await rules.getByText('216 lenses registered. SKUs unchanged.').waitFor();
            assert.equal(registered, true);
            await choose('Close');
            assert.deepEqual(errors, []);
            await page.close();
            console.log('PASS', width, 'register and purchase bill');
        }
    } finally {
        await browser.close();
    }
})().catch(err => { console.error(err); process.exitCode = 1; });
