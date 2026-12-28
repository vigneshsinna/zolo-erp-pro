(function ($) {
    'use strict';
    if (!window.zoloAiMultimodalConfig?.conversationEnabled) return;
    const ws = window.zoloAiWorkspace;
    if (!ws) return;
    const recordLabel = $('#btn-ai-record-audio').attr('aria-label') || 'Record voice note';
    const dictateLabel = $('#btn-dictate').attr('aria-label') || 'Start voice input';
    let active = null, busy = false, pending = null;
    const supplierAction = 'setup.supplier.create.v1';
    const partyActions = new Set([supplierAction, 'setup.customer.create.v1', 'setup.customer.update.v1']);
    const header = $('<div id="ai-active-task-header" class="ai-active-task-header" aria-live="polite" hidden></div>').insertBefore('#chat-messages');
    const errorBox = $('<div id="ai-conversation-error" role="alert" class="alert alert-warning small" hidden></div>').insertBefore('#chat-form');
    const headers = {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': ws.csrfToken, 'X-AI-Scope': ws.scopeHeader};
    const request = (method, path, body) => $.ajax({url: ws.aiBaseUrl + path, method, headers, data: body === undefined ? undefined : JSON.stringify(body)});

    function setBusy(value) {
        busy = value;
        $('#btn-send, [data-conversation-action]').prop('disabled', value);
        $('#chat-messages').attr('aria-busy', String(value));
        $('#ai-response-status').text(value ? 'Checking your reply…' : 'Connected to your ERP');
    }

    function fail(xhr) {
        const error = xhr.responseJSON || {};
        errorBox.prop('hidden', false).text(error.error_message || error.message || 'Reply failed. Your draft and input are preserved.');
        if (xhr.status === 409) { pending = null; reload(); }
    }

    function reset() {
        active = null; pending = null; header.empty().prop('hidden', true); errorBox.prop('hidden', true);
        $('#chat-input').attr('placeholder', 'Ask your ERP…');
        $('#btn-ai-record-audio').attr('aria-label', recordLabel);
        $('#btn-dictate').attr('aria-label', dictateLabel);
    }

    function render(state) {
        if (state?.batch_task_id) {
            $(document).trigger('zolo:ai:refresh-guided-batch', [state.batch_task_id]);
        }
        if (!state?.task_id) return;
        const subject = (state.action_key || 'purchase_order').split('.')[0].replaceAll('_', ' ');
        const title = subject.charAt(0).toUpperCase() + subject.slice(1);
        if (active?.task_id === state.task_id && state.task_revision < active.task_revision) { reload(); return; }
        if (partyActions.has(state.action_key)) {
            if (state.readiness) {
                const card = $('.ai-party-readiness').filter((_, el) => el.dataset.taskId === state.task_id);
                card.remove();
                if (!['cancelled', 'completed', 'proposal_created'].includes(state.status)) {
                    const evidence = $('<section class="ai-party-readiness ai-proposal-list-card" aria-live="polite"></section>')
                        .attr('data-task-id', state.task_id).appendTo('#chat-messages');
                    $('<strong></strong>').text(state.readiness.ready_to_stage ? 'Ready for review' : 'Details needed').appendTo(evidence);
                    $('<p class="mb-1"></p>').text(state.readiness.next_action).appendTo(evidence);
                    const labels = state.readiness.fields || {};
                    const optional = (state.readiness.missing_optional || []).map(field => labels[field] || field);
                    if (optional.length) $('<small class="text-muted"></small>').text('Optional · ' + optional.join(', ')).appendTo(evidence);
                }
            } else if (['cancelled', 'completed', 'proposal_created'].includes(state.status)) {
                $('.ai-party-readiness').filter((_, el) => el.dataset.taskId === state.task_id).remove();
            }
            $('.ai-proposal-review-card[data-supplier-task-id]').filter((_, element) =>
                element.dataset.supplierTaskId === state.task_id && Number(element.dataset.taskRevision) < state.task_revision
            ).find('button').prop('disabled', true);
            if (['completed', 'cancelled'].includes(state.status)) {
                if (active?.task_id === state.task_id) reset();
                return;
            }
            active = {...state};
            const isCustUpdate = state.action_key === 'setup.customer.update.v1';
            const isCustCreate = state.action_key === 'setup.customer.create.v1';
            const label = isCustUpdate ? 'Customer update draft' : (isCustCreate ? 'Customer draft' : 'Supplier draft');
            const noun = isCustUpdate || isCustCreate ? 'customer' : 'supplier';
            header.empty().prop('hidden', false).append($('<strong></strong>').text(label));
            $('#chat-input').attr('placeholder', 'Reply with ' + noun + ' details…');
            $('#btn-ai-record-audio').attr('aria-label', 'Record ' + noun + ' details');
            $('#btn-dictate').attr('aria-label', 'Dictate ' + noun + ' details');
            return;
        }
        const log = $('#chat-messages');
        const wasAtEnd = log[0].scrollHeight - log.scrollTop() - log.innerHeight() < 80;
        let root = $('.ai-conversation-task').filter((_, element) => element.dataset.taskId === state.task_id).first();
        const hadFocus = root.length && root[0].contains(document.activeElement);
        if (!root.length) root = $('<section class="ai-conversation-task card p-3 mb-3" aria-label="Purchase order draft"></section>').attr('data-task-id', state.task_id).appendTo(log);
        root.empty().attr('aria-label', title + ' draft').appendTo(log);
        const terminal = ['cancelled', 'completed'].includes(state.status);
        if (terminal) {
            root.append($('<p class="mb-0"></p>').text(state.status === 'completed' ? 'Purchase order created. See the order register for its receipt.' : 'Draft cancelled.'));
            if (active?.task_id === state.task_id) reset();
            return;
        }
        active = {...state};
        header.empty().prop('hidden', false).append($('<strong></strong>').text(title + ' draft'));
        header.append($('<button type="button" data-conversation-action class="btn btn-sm btn-link ml-2">Resume</button>').on('click', () => submit('resume')));
        header.append($('<button type="button" data-conversation-action class="btn btn-sm btn-link">Discard draft</button>').on('click', () => submit('cancel')));
        root.append($('<div class="small text-muted mb-2"></div>').text(state.status === 'proposal_created' ? 'Proposal ready · Explicit approval required' : state.can_prepare_proposal ? 'Ready for review' : 'ERP validation pending'));
        const question = $('<h6 tabindex="-1" class="ai-conversation-question"></h6>').text(state.message || 'Which remaining details would you like to provide?');
        root.append(question);
        const missing = state.master_required_inputs || state.required_inputs || [];
        for (const [key, issue] of Object.entries(missing)) {
            const label = issue?.label || issue?.field || key;
            $('<div class="small text-muted"></div>').text([label, issue?.reason].filter(Boolean).join(' — ')).appendTo(root);
        }
        const candidates = state.question?.issue?.candidates || [];
        if (candidates.length) $('<p class="small"></p>').text(candidates.slice(0, 5).map(c => c.name).join(' · ')).appendTo(root);
        (state.warnings || []).forEach(warning => root.append($('<p class="small text-warning"></p>').text(warning)));
        if (state.master_proposal) {
            const proposal = state.master_proposal;
            const preview = proposal.preview || JSON.parse(proposal.preview_json || '{}');
            const panel = $('<div class="border rounded p-2 mb-2"></div>').append($('<strong></strong>').text('Master creation review'));
            Object.entries(preview).filter(([key, value]) => !key.endsWith('_id') && value !== null && typeof value !== 'object')
                .forEach(([key, value]) => panel.append($('<div class="small"></div>').text(key.replaceAll('_', ' ') + ': ' + value)));
            panel.append($('<button type="button" data-conversation-action class="btn btn-sm btn-primary mt-2"></button>').text(proposal.status === 'completed' ? 'Resume parent draft' : 'Approve master creation').on('click', async () => {
                if (busy) return;
                setBusy(true);
                try {
                    const result = await request('POST', '/workflow-tasks/' + state.task_id + '/dependent-masters/approve-and-execute', {
                        field: state.master_schema.field, master_proposal_id: proposal.id, expected_version: proposal.version,
                    });
                    if (result.workflow) receive({workflow: result.workflow, message: result.workflow.message});
                    else errorBox.prop('hidden', false).text(result.message || 'Master created. Resume the parent draft to review remaining details.');
                } catch (error) { fail(error); } finally { setBusy(false); }
            }));
            root.append(panel);
        }
        const details = $('<div class="ai-conversation-details"></div>');
        root.append(details);
        if (state.status === 'proposal_created' && state.preview) {
            window.zoloAiMedia?.renderUnifiedWorkflowCard({status: 'proposal_created', task_id: state.task_id, task_revision: state.task_revision,
                action_key: state.action_key, proposal: {id: state.proposal_id, version: state.version, action_key: state.action_key, preview: state.preview}}, '', null, details);
        }
        $('#chat-input').attr('placeholder', 'Reply with ' + subject + ' details…');
        $('#btn-ai-record-audio').attr('aria-label', 'Record answer for purchase order');
        $('#btn-dictate').attr('aria-label', 'Dictate answer for purchase order');
        if (hadFocus) question[0].focus({preventScroll: true});
        if (wasAtEnd) log.scrollTop(log[0].scrollHeight);
    }

    function receive(result) {
        if (result.thread_id) ws.setCurrentThreadId(result.thread_id);
        const facts = (result.facts || []).filter(fact => fact.tool !== 'workflow.clarification.v1');
        if (result.message) ws.appendMessage('assistant', result.message, result.sources, result.warnings, facts);
        if (result.workflow) render(result.workflow);
        if (result.workflow?.replayed) reload();
    }

    async function reload() {
        if (!active) return;
        try {
            const result = await request('GET', '/workflow-tasks/' + active.task_id);
            if (partyActions.has(active.action_key)) {
                if (['cancelled', 'completed', 'expired', 'executing', 'rejected'].includes(result.proposal?.status || result.task.status)) {
                    reset();
                } else {
                    render({...active, task_revision: result.task.revision});
                }
                return;
            }
            if (['completed', 'cancelled'].includes(result.proposal?.status || result.task.status)) return render({...active, status: result.proposal?.status || result.task.status});
            if (result.dependent_master) {
                const master = result.dependent_master;
                return render({...active, task_revision: result.task.revision, status: master.proposal ? 'master_proposal_created' : 'master_needs_input',
                    master_schema: {field: master.field, entity_type: master.entity_type, prefilled: master.draft_data || {}}, master_proposal: master.proposal,
                    message: master.proposal ? 'Review the master proposal, then resume the parent draft.' : 'Continue providing the remaining named master details.'});
            }
            if (result.evaluation?.is_ready) {
                const ready = await request('POST', '/workflow-tasks/' + active.task_id + '/prepare-proposal', {});
                render({status: 'proposal_created', task_id: active.task_id, task_revision: ready.task_revision || result.task.revision,
                    action_key: result.task.action_key, proposal_id: ready.proposal.id, version: ready.proposal.version, preview: ready.proposal.preview});
            } else render(result.clarification || {...active, task_revision: result.task.revision});
        } catch (error) { errorBox.prop('hidden', false).text('Draft could not be refreshed. Reload this conversation before continuing.'); }
    }

    async function submit(message, extra = {}, options = {}) {
        if (busy || !message) return;
        setBusy(true); errorBox.prop('hidden', true);
        try {
            let threadId = ws.getCurrentThreadId();
            if (!threadId) {
                const thread = await request('POST', '/threads', {title: message.slice(0, 60)});
                threadId = thread.id; ws.setCurrentThreadId(threadId); sessionStorage.setItem('ai_active_thread', threadId); ws.loadThreads();
            }
            const body = {message, thread_id: threadId, ...extra};
            if (active) Object.assign(body, {active_task_id: active.task_id, expected_task_revision: active.task_revision});
            const fingerprint = JSON.stringify(body);
            if (!pending || pending.fingerprint !== fingerprint) pending = {fingerprint, id: crypto.randomUUID()};
            body.client_turn_id = pending.id;
            if (!options.silent) ws.appendMessage('user', message);
            const result = await request('POST', '/chat', body);
            pending = null;
            if ($('#chat-input').val().trim() === message) $('#chat-input').val('').trigger('input');
            $('.ai-conversation-voice, .ai-conversation-initial-voice, .ai-supplier-photo-review').remove();
            receive(result);
        } catch (error) { fail(error); } finally { setBusy(false); }
    }

    function reviewInitialVoice(result) {
        if (!result?.media?.id || !result?.extraction?.revision
            || !result.thread_id || result.thread_id !== ws.getCurrentThreadId()) {
            errorBox.prop('hidden', false).text('The voice instruction is not bound to this conversation. No ERP task was staged.');
            return;
        }
        $('.ai-conversation-initial-voice').remove();
        const panel = $('<section class="ai-conversation-initial-voice card border rounded p-3 mb-3"></section>')
            .attr('aria-label', 'Confirm voice transaction');
        panel.append($('<h6 class="mb-2"></h6>').text('Review your voice instruction'));
        const purchaseOrder = result.intent_key === 'purchase_order.create.v1';
        panel.append($('<p class="small mb-2"></p>').text(result.intent_key === supplierAction
            ? 'Confirm the wording below to start a supplier draft.'
            : purchaseOrder
            ? 'I heard a request to create a Purchase Order. Confirm the wording below before Copilot finds suppliers, products and warehouses.'
            : 'Correct the transcript to state the intended action, such as creating a purchase order or supplier.'));
        const label = $('<label class="font-weight-bold small" for="ai-voice-initial-transcript"></label>').text('Transcribed instruction');
        const input = $('<textarea class="form-control mb-2" id="ai-voice-initial-transcript" rows="3"></textarea>')
            .val(result.extraction.extracted?.transcript_text || '');
        panel.append(label, input);
        (result.extraction.extracted?.warnings || []).forEach(warning =>
            panel.append($('<p class="small text-warning mb-1"></p>').text(warning)));
        const action = $('<button type="button" data-conversation-action class="btn btn-primary btn-sm"></button>')
            .text('Confirm transcript & continue');
        const hint = $('<p class="small text-muted mt-2 mb-0"></p>')
            .text('Your confirmed words determine the action. Unclear or different document types will not be converted automatically.');
        action.on('click', async () => {
            const transcript = input.val().trim();
            if (!transcript || busy) return;
            setBusy(true);
            errorBox.prop('hidden', true);
            try {
                const confirmed = await request('POST', '/media/' + result.media.id + '/confirm', {
                    expected_revision: result.extraction.revision, transcript_text: transcript,
                });
                result.extraction = confirmed.extraction;
                setBusy(false);
                await submit(transcript, {media_ids: [result.media.id],
                    voice_extraction_revision: confirmed.extraction.revision});
            } catch (xhr) {
                fail(xhr);
            } finally {
                setBusy(false);
            }
        });
        panel.append(action, hint);
        $('#chat-messages').append(panel);
        $('#chat-messages').scrollTop($('#chat-messages')[0].scrollHeight);
        input[0].focus();
    }

    function reviewVoice(result) {
        if (!active || result.task_id !== active.task_id || result.thread_id !== ws.getCurrentThreadId()) return errorBox.prop('hidden', false).text('Voice context changed. Reopen the intended draft before sending.');
        const panel = $('<div class="ai-conversation-voice border rounded p-3 mt-2"></div>');
        const input = $('<textarea id="ai-voice-reply-transcript" class="form-control mb-2" rows="3"></textarea>').val(result.extraction.extracted?.transcript_text || '');
        panel.append('<label for="ai-voice-reply-transcript">Review and correct voice transcript</label>', input);
        (result.extraction.extracted?.warnings || []).forEach(warning => panel.append($('<p class="small text-warning"></p>').text(warning)));
        panel.append($('<button type="button" data-conversation-action class="btn btn-sm btn-primary">Confirm transcript and send</button>').on('click', async () => {
            if (busy || !input.val().trim()) return;
            setBusy(true);
            try {
                const confirmed = await request('POST', '/media/' + result.media.id + '/confirm', {expected_revision: result.extraction.revision, transcript_text: input.val().trim()});
                result.extraction = confirmed.extraction;
                setBusy(false);
                await submit(input.val().trim(), {media_ids: [result.media.id], voice_extraction_revision: confirmed.extraction.revision});
            } catch (error) { fail(error); } finally { setBusy(false); }
        }));
        $('.ai-conversation-voice').remove();
        if (active.action_key === supplierAction) {
            const log = $('#chat-messages');
            log.append(panel).scrollTop(log[0].scrollHeight);
        } else {
            $('.ai-conversation-task').filter((_, element) => element.dataset.taskId === active.task_id).append(panel);
        }
        input[0].focus();
    }

    function reviewSupplierPhoto(result) {
        if (active?.action_key !== supplierAction || active.task_id !== result.task_id
            || active.task_revision !== result.task_revision || ws.getCurrentThreadId() !== result.thread_id) return;
        const data = result.extraction.extracted || {};
        const details = [
            ['Supplier name', data.supplier_name], ['Phone', data.supplier_phone], ['GSTIN', data.supplier_gstin]
        ].filter(([, value]) => value);
        const panel = $('<section class="card border rounded p-3 mb-3 ai-supplier-photo-review" aria-label="Supplier photo review"></section>');
        panel.append($('<h6></h6>').text('Review supplier details from the photo'));
        if (!details.length) {
            panel.append($('<p class="mb-0"></p>').text('No supplier name, phone, or GSTIN was found. Try a clearer photo or reply with the details.'));
        } else {
            for (const [label, value] of details) panel.append($('<p class="mb-1"></p>').text(label + ': ' + value));
            panel.append($('<button type="button" class="btn btn-sm btn-primary align-self-start">Use these details</button>').on('click', async () => {
                if (busy || active?.task_id !== result.task_id || active.task_revision !== result.task_revision) return;
                setBusy(true);
                try {
                    const confirmed = await request('POST', '/media/' + result.media.id + '/confirm', {expected_revision: result.extraction.revision});
                    setBusy(false);
                    await submit('Use confirmed supplier details', {media_ids: [result.media.id], supplier_photo_revision: confirmed.extraction.revision});
                } catch (error) { fail(error); } finally { setBusy(false); }
            }));
        }
        $('.ai-supplier-photo-review').remove();
        $('#chat-messages').append(panel);
        $('#chat-messages').scrollTop($('#chat-messages')[0].scrollHeight);
    }

    window.zoloAiConversation = {
        getActiveTask: () => active, isBusy: () => busy, render, receive, reviewVoice, reviewInitialVoice, reviewSupplierPhoto, reload,
        interceptSubmit(message) {
            // First voice instructions must reach transcription review even if
            // the typed companion text is generic or empty.
            if (window.zoloAiMedia?.hasStagedVoiceAttachment()) {
                if (!busy) { setBusy(true); window.zoloAiMedia.submitStagedAttachment(message, ws.getCurrentThreadId(), () => setBusy(false)); }
                return true;
            }
            if (!active && !/\b(?:create|prepare|raise|make|start)\s+(?:a\s+|new\s+)?(?:purchase\s+order|po)\b/i.test(message)
                && !/^(?:please\s+)?(?:create|add)\s+(?:a\s+)?(?:supplier|customer)\b/i.test(message)
                && !/^(?:the\s+)?customer\s+name\s+(?:is\s+)?wrong\b/i.test(message)
                && !/^(?:please\s+)?(?:change|update|correct|rename|complete|edit|fill)\s+(?:the\s+)?(?:customer|phone|mobile|whatsapp|email|gstin|gst|address|city|state|postal\s+code|pincode|pin|credit|alias)\b/i.test(message)) return false;
            if (window.zoloAiMedia?.hasStagedAttachment()) {
                if (!busy) { setBusy(true); window.zoloAiMedia.submitStagedAttachment(message, ws.getCurrentThreadId(), () => setBusy(false)); }
            } else submit(message);
            return true;
        },
    };
    $(document).on('ai:conversation:reset', reset).on('ai:conversation:history', reload);
    $(document).on('ai:workflow:card-state', (_, state) => {
        if (!active || state.task_id !== active.task_id) return;
        if (partyActions.has(active.action_key) && state.status === 'completed') {
            reset();
            return;
        }
        if (state.status === 'completed') {
            const root = $('.ai-conversation-task').filter((_, element) => element.dataset.taskId === state.task_id);
            root.children('div').first().text('Step 3/3 · Purchase order created');
            root.find('.ai-conversation-question').text('Purchase order created. Review the receipt below.');
            root.find('[data-conversation-action]').prop('disabled', true);
            reset();
        }
        else if (state.task_revision && state.task_revision !== active.task_revision) reload();
    });
})(jQuery);
