/**
 * zoloERP Phase 2.3 — Multimodal AI Input, Voice Recorder & Extraction Review Card
 * Strictly uses session-authenticated private endpoints and never stores media in localStorage.
 * Supports staged attachments (separate attachment from extraction) and displays recorded perception model.
 */
(function ($) {
    'use strict';

    const cfg = window.zoloAiMultimodalConfig || {};
    if (!cfg.enabled && !cfg.conversationEnabled) {
        return;
    }

    function buildAssistantLabel() {
        if (typeof window.zoloAiWorkspace?.buildMessageLabel === 'function') {
            return window.zoloAiWorkspace.buildMessageLabel('assistant');
        }
        return $('<div class="ai-message-label ai-message-label-assistant"></div>')
            .append($('<span class="ai-role-avatar ai-role-avatar-assistant" aria-hidden="true"></span>')
                .append('<i class="dripicons-conversation" aria-hidden="true"></i>'))
            .append($('<span class="ai-message-sender"></span>').text('zoloERP Copilot'))
            .append($('<span class="ai-role-badge">AI</span>'));
    }

    let mediaRecorder = null;
    let mediaStream = null;
    let recordedChunks = [];
    let recordedBlob = null;
    let recordedMime = 'audio/wav';
    let recordedUrl = null;
    let recordTimerInterval = null;
    let recordSeconds = 0;

    let audioContext = null;
    let audioProcessor = null;
    let audioSource = null;
    let audioPcmChunks = [];
    let isPcmRecording = false;

    function stopAudioContext() {
        isPcmRecording = false;
        if (audioProcessor) {
            try { audioProcessor.disconnect(); } catch (_) { }
            audioProcessor = null;
        }
        if (audioSource) {
            try { audioSource.disconnect(); } catch (_) { }
            audioSource = null;
        }
        if (audioContext && audioContext.state !== 'closed') {
            try { audioContext.close(); } catch (_) { }
            audioContext = null;
        }
    }

    function encodePcm16Wav(pcmChunks, sampleRate) {
        let totalSamples = 0;
        for (let i = 0; i < pcmChunks.length; i++) {
            totalSamples += pcmChunks[i].length;
        }
        if (totalSamples === 0) return null;

        const merged = new Float32Array(totalSamples);
        let offset = 0;
        for (let i = 0; i < pcmChunks.length; i++) {
            merged.set(pcmChunks[i], offset);
            offset += pcmChunks[i].length;
        }

        const targetRate = 16000;
        let resampled;
        if (sampleRate === targetRate) {
            resampled = merged;
        } else {
            const ratio = sampleRate / targetRate;
            const newLength = Math.round(totalSamples / ratio);
            resampled = new Float32Array(newLength);
            for (let i = 0; i < newLength; i++) {
                const srcIdx = i * ratio;
                const left = Math.floor(srcIdx);
                const right = Math.min(left + 1, totalSamples - 1);
                const frac = srcIdx - left;
                resampled[i] = merged[left] * (1 - frac) + merged[right] * frac;
            }
        }

        const numFrames = resampled.length;
        const dataByteCount = numFrames * 2;
        const buffer = new ArrayBuffer(44 + dataByteCount);
        const view = new DataView(buffer);

        function writeString(idx, s) {
            for (let i = 0; i < s.length; i++) {
                view.setUint8(idx + i, s.charCodeAt(i));
            }
        }

        writeString(0, 'RIFF');
        view.setUint32(4, 36 + dataByteCount, true);
        writeString(8, 'WAVE');
        writeString(12, 'fmt ');
        view.setUint32(16, 16, true);
        view.setUint16(20, 1, true);
        view.setUint16(22, 1, true);
        view.setUint32(24, targetRate, true);
        view.setUint32(28, targetRate * 2, true);
        view.setUint16(32, 2, true);
        view.setUint16(34, 16, true);
        writeString(36, 'data');
        view.setUint32(40, dataByteCount, true);

        let dataOffset = 44;
        for (let i = 0; i < numFrames; i++) {
            const s = Math.max(-1, Math.min(1, resampled[i]));
            const val = s < 0 ? s * 0x8000 : s * 0x7FFF;
            view.setInt16(dataOffset, val, true);
            dataOffset += 2;
        }

        return new Blob([view], { type: 'audio/wav' });
    }

    // Staged attachment waiting for user prompt & send click
    let stagedAttachment = null;

    // Media IDs attached to chat turns once confirmed
    const attachedMedia = new Map();

    // Monotonic scope/thread epoch to discard stale asynchronous extraction/handoff responses
    let activeScopeEpoch = 0;

    function createProgressController() {
        if (!window.zoloAiMediaProgress || typeof window.zoloAiMediaProgress.createController !== 'function') {
            return null;
        }
        return window.zoloAiMediaProgress.createController({
            getScopeEpoch: function () { return activeScopeEpoch; },
            isResponseCurrent: isResponseCurrent,
            baseHeaders: baseHeaders,
            processingTasksBaseUrl: function () { return cfg.processingTasksUrl || mediaUrl('/processing-tasks'); },
            processingTaskUrl: function (taskId) {
                return (cfg.processingTasksUrl || mediaUrl('/processing-tasks')) + '/' + encodeURIComponent(taskId);
            },
            pollAfterMs: Number(cfg.pollAfterMs || 2000),
            onTerminalResult: function (snapshot, entry) {
                const ws = getWs();
                const res = snapshot.result || {};
                if (res.status === 'voice_intent_review_ready' && window.zoloAiConversation) {
                    window.zoloAiConversation.reviewInitialVoice(res);
                } else if (res.status === 'voice_reply_ready' && window.zoloAiConversation) {
                    window.zoloAiConversation.reviewVoice(res);
                } else if (res.status === 'supplier_photo_review_ready' && window.zoloAiConversation) {
                    window.zoloAiConversation.reviewSupplierPhoto(res);
                } else if (res.status === 'incomplete_extraction' && res.media && res.extraction) {
                    renderExtractionCard(res.media, res.extraction, entry?.companionText || null);
                } else {
                    renderUnifiedWorkflowCard(res, entry?.companionText || null, entry?.stagedRef || null);
                }
                if (ws && ws.loadTelemetry) ws.loadTelemetry();
                if (ws && ws.loadCreditsBalance) ws.loadCreditsBalance();
            },
        });
    }

    const progressController = createProgressController();

    function clearScopedMediaState() {
        activeScopeEpoch += 1;
        document.getElementById('ai-stock-rules')?.close();
        if (progressController) {
            progressController.disposeAll();
        }
        clearStagedAttachment();
        attachedMedia.clear();
        renderAttachedChips();
        $('.ai-unified-workflow-wrap, .ai-media-review-bubble, .ai-decision-card-wrap, .ai-media-progress-wrap').remove();
    }

    $(document).on('zolo:ai:scope-changed', function () {
        clearScopedMediaState();
    });

    function isResponseCurrent(reqEpoch, responseThreadId) {
        if (reqEpoch !== activeScopeEpoch) {
            return false;
        }
        const ws = getWs();
        const activeThreadId = ws && ws.getCurrentThreadId ? ws.getCurrentThreadId() : null;
        if (responseThreadId && activeThreadId && String(responseThreadId) !== String(activeThreadId)) {
            return false;
        }
        return true;
    }

    function formatOpticalSpecSummary(item) {
        if (!item || typeof item !== 'object') {
            return '';
        }
        const spec = (item.optical_spec && typeof item.optical_spec === 'object') ? item.optical_spec : item;
        const parts = [];
        const lr = spec.lr || item.lr;
        if (lr) parts.push(String(lr));
        if (spec.sph != null && spec.sph !== '') parts.push('SPH ' + spec.sph);
        else if (item.sph != null && item.sph !== '') parts.push('SPH ' + item.sph);
        if (spec.cyl != null && spec.cyl !== '') parts.push('CYL ' + spec.cyl);
        else if (item.cyl != null && item.cyl !== '') parts.push('CYL ' + item.cyl);
        if (spec.axis != null && spec.axis !== '') parts.push('AXIS ' + spec.axis);
        else if (item.axis != null && item.axis !== '') parts.push('AXIS ' + item.axis);
        const add = spec.addition ?? item.addition;
        if (add != null && add !== '') parts.push('ADD ' + add);
        const dia = spec.dia ?? item.dia;
        if (dia != null && dia !== '') parts.push('DIA ' + dia);
        return parts.join(' · ');
    }

    function getWs() {
        return window.zoloAiWorkspace || null;
    }

    function escapeText(value) {
        return $('<div>').text(value == null ? '' : String(value)).html();
    }

    function formatFileSize(bytes) {
        if (!bytes || bytes <= 0) return '0 B';
        const k = 1024;
        const sizes = ['B', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
    }

    function formatModelDisplayName(modelKey, provider) {
        if (!modelKey) {
            return provider ? (String(provider).toUpperCase() + ' Perception') : 'NVIDIA Nemotron 3 Nano Omni';
        }
        const cleanKey = String(modelKey).toLowerCase();
        if (cleanKey.includes('nemotron-3-nano-omni') || cleanKey.includes('nano-omni')) {
            return 'NVIDIA Nemotron 3 Nano Omni';
        }
        if (cleanKey.includes('nemotron-3.5-lightning') || cleanKey.includes('lightning')) {
            return 'Nemotron 3.5 Lightning';
        }
        if (cleanKey.includes('gemini-2.0-flash')) {
            return 'Google Gemini 2.0 Flash';
        }
        if (cleanKey.includes('gemini-1.5-pro')) {
            return 'Google Gemini 1.5 Pro';
        }
        if (cleanKey.includes('whisper')) {
            return 'OpenAI Whisper';
        }
        const parts = modelKey.split('/');
        const base = parts[parts.length - 1];
        return base.replace(/[-_]/g, ' ').replace(/\b\w/g, function (l) { return l.toUpperCase(); });
    }

    function baseHeaders(isJson) {
        const ws = getWs();
        const csrf = (ws && ws.csrfToken) || $('meta[name="csrf-token"]').attr('content') || '';
        const h = {
            'Accept': 'application/json',
            'X-CSRF-TOKEN': csrf,
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (ws && ws.scopeHeader) {
            h['X-AI-Scope'] = ws.scopeHeader;
        }
        if (isJson) {
            h['Content-Type'] = 'application/json';
        }
        return h;
    }

    function resolveAiBaseUrl() {
        const ws = getWs();
        const base = (ws && ws.aiBaseUrl) ? ws.aiBaseUrl : (cfg.mediaBaseUrl || '/ai');
        return base.replace(/\/$/, '');
    }

    function mediaUrl(suffix) {
        return resolveAiBaseUrl() + '/media' + (suffix || '');
    }

    function formatTimer(sec) {
        const m = String(Math.floor(sec / 60)).padStart(2, '0');
        const s = String(sec % 60).padStart(2, '0');
        return m + ':' + s;
    }

    function showRecorderStatus(msg, isError) {
        const box = $('#ai-voice-recorder-status');
        box.removeClass('text-danger text-muted text-success');
        box.addClass(isError ? 'text-danger' : 'text-muted').text(msg);
    }

    function stopStreamTracks() {
        if (mediaStream) {
            mediaStream.getTracks().forEach(function (track) {
                try {
                    track.stop();
                } catch (_err) {
                    // Ignore stop failures on already-ended tracks
                }
            });
            mediaStream = null;
        }
    }

    function resetRecorderState(hideTray) {
        if (recordTimerInterval) {
            clearInterval(recordTimerInterval);
            recordTimerInterval = null;
        }
        stopAudioContext();
        stopStreamTracks();
        audioPcmChunks = [];
        if (recordedUrl) {
            try {
                URL.revokeObjectURL(recordedUrl);
            } catch (_err) {
                // Ignore
            }
            recordedUrl = null;
        }
        mediaRecorder = null;
        recordedChunks = [];
        recordedBlob = null;
        recordedMime = 'audio/wav';
        recordSeconds = 0;

        $('#ai-voice-timer').text('00:00');
        $('#ai-voice-replay').addClass('d-none').removeAttr('src');
        $('#btn-ai-voice-stop').addClass('d-none');
        $('#btn-ai-voice-upload').addClass('d-none').prop('disabled', false);
        $('#btn-ai-record-audio').prop('disabled', false).removeClass('active');
        if (hideTray) {
            $('#ai-voice-recorder-tray').addClass('d-none');
        }
    }

    function renderAttachedChips() {
        const bar = $('#ai-media-attached-bar');
        bar.empty();

        if (!stagedAttachment && attachedMedia.size === 0) {
            bar.addClass('d-none');
            return;
        }
        bar.removeClass('d-none');

        // 1) Render staged attachment (selected, ready to send with instruction)
        if (stagedAttachment) {
            const chip = $('<div class="d-inline-flex align-items-center bg-white border border-primary rounded p-1 px-2 mr-2 mb-1 shadow-sm ai-staged-chip"></div>');

            if (stagedAttachment.previewUrl && !stagedAttachment.isAudio) {
                const thumb = $('<img class="rounded mr-2" style="width:28px; height:28px; object-fit:cover;" alt="preview">')
                    .attr('src', stagedAttachment.previewUrl);
                chip.append(thumb);
            } else {
                const icon = $('<i class="mr-2 text-primary font-weight-bold"></i>')
                    .addClass(stagedAttachment.isAudio ? 'dripicons-microphone' : 'dripicons-document');
                chip.append(icon);
            }

            const info = $('<div class="d-flex flex-column mr-2" style="line-height:1.2;"></div>');
            info.append($('<span class="font-weight-bold small text-dark"></span>').text(stagedAttachment.fileName));
            info.append($('<span class="text-muted" style="font-size:11px;"></span>').text(
                (stagedAttachment.isAudio ? 'Voice instruction · ' : 'Attachment · ') + formatFileSize(stagedAttachment.fileSize) + ' (ready to send)'
            ));
            chip.append(info);

            const removeBtn = $('<button type="button" class="btn btn-sm btn-link text-danger p-0 ml-1" title="Remove attachment" aria-label="Remove attachment">&times;</button>');
            removeBtn.on('click', function () {
                clearStagedAttachment();
            });
            chip.append(removeBtn);
            bar.append(chip);
        }

        // 2) Render confirmed attached media (context for subsequent chat turns)
        attachedMedia.forEach(function (entry, id) {
            const chip = $('<span class="badge badge-pill ai-media-chip mr-2 mb-1 d-inline-flex align-items-center py-1 px-2"></span>');
            chip.append($('<i class="mr-1"></i>').addClass(entry.sourceKind === 'audio' ? 'dripicons-microphone' : 'dripicons-document'));
            chip.append($('<span></span>').text(entry.label + ' (Verified Context)'));

            const removeBtn = $('<button type="button" class="close ml-2 ai-chip-remove" aria-label="Remove attached media">&times;</button>');
            removeBtn.on('click', function () {
                attachedMedia.delete(id);
                renderAttachedChips();
            });
            chip.append(removeBtn);
            bar.append(chip);
        });
    }

    function stageFile(file, fileName) {
        if (!file) return;
        clearStagedAttachment();
        const isAudio = (file.type && file.type.startsWith('audio/')) || /\.(wav|webm|mp3|ogg|flac|m4a)$/i.test(fileName || file.name || '');
        const isImage = (file.type && file.type.startsWith('image/')) || /\.(png|jpe?g|webp)$/i.test(fileName || file.name || '');
        let previewUrl = null;
        if (isImage || isAudio) {
            try {
                previewUrl = URL.createObjectURL(file);
            } catch (_) { }
        }
        stagedAttachment = {
            file: file,
            fileName: fileName || file.name || 'document',
            fileSize: file.size || 0,
            mimeType: file.type || (isAudio ? 'audio/wav' : 'application/octet-stream'),
            isAudio: isAudio,
            previewUrl: previewUrl,
        };
        renderAttachedChips();
        $('#chat-input').focus();
    }

    function clearStagedAttachment() {
        if (stagedAttachment) {
            if (stagedAttachment.previewUrl) {
                try {
                    URL.revokeObjectURL(stagedAttachment.previewUrl);
                } catch (_) { }
            }
            stagedAttachment = null;
        }
        renderAttachedChips();
    }

    function attachMediaForChat(media, extraction) {
        const label = media.file_name || (media.source_kind === 'audio' ? 'Voice Note' : 'Document');
        attachedMedia.set(media.id, {
            id: media.id,
            sourceKind: media.source_kind,
            label: label,
            revision: extraction ? extraction.revision : 1,
        });
        renderAttachedChips();
    }

    function submitStagedAttachment(companionText, threadId, callback) {
        if (!stagedAttachment) {
            if (callback) callback(new Error('No staged attachment.'));
            return;
        }
        const targetStaged = stagedAttachment;
        stagedAttachment = null;
        renderAttachedChips();

        const ws = getWs();
        const promptText = companionText || (targetStaged.isAudio ? 'Analyze this voice instruction' : 'Extract and analyze ' + targetStaged.fileName);

        if (ws && ws.appendMessage) {
            ws.appendMessage('user', promptText, null, null, null, [targetStaged]);
        }

        function submitAsyncInThread(effectiveThreadId) {
            progressController.submitAsync(
                targetStaged,
                companionText,
                effectiveThreadId,
                $('#chat-messages'),
                function (snapshot) {
                    if (targetStaged.previewUrl) {
                        try { URL.revokeObjectURL(targetStaged.previewUrl); } catch (_) { }
                    }
                    if (callback) callback(null, snapshot);
                },
                function (xhr) {
                    if (xhr && xhr.status && xhr.status !== 413 && xhr.status !== 0 && xhr.status !== 502 && xhr.status !== 504) {
                        stagedAttachment = targetStaged;
                        renderAttachedChips();
                    }
                    if (callback) callback(xhr?.responseJSON || new Error('Upload could not be admitted.'));
                }
            );
        }

        function prepareSyncInThread(effectiveThreadId) {
            const placeholderId = 'ai-media-loading-' + Date.now();
            const loadingCard = $('<div class="ai-message ai-message-assistant" id="' + placeholderId + '"></div>')
                .append(buildAssistantLabel())
                .append($('<div class="chat-bubble chat-assistant shadow-sm small"></div>')
                    .append('<span class="spinner-border spinner-border-sm mr-2" role="status"></span>')
                    .append($('<span></span>').text('Processing attachment ' + (targetStaged.fileName || '') + '…')));
            $('.ai-welcome-box').remove();
            $('#chat-messages').append(loadingCard);
            $('#chat-messages').scrollTop($('#chat-messages')[0].scrollHeight);

            const fd = new FormData();
            fd.append('file', targetStaged.file, targetStaged.fileName);
            fd.append('prepare_now', '1');
            if (companionText) {
                fd.append('companion_text', companionText);
            }
            if (effectiveThreadId) {
                fd.append('thread_id', effectiveThreadId);
            }
            const replyTask = window.zoloAiConversation?.getActiveTask();
            if (replyTask && (targetStaged.isAudio || replyTask.action_key === 'setup.supplier.create.v1')) {
                fd.append('workflow_task_id', replyTask.task_id);
                fd.append('expected_task_revision', replyTask.task_revision);
            }

            const prepareEpoch = activeScopeEpoch;
            $.ajax({
                url: mediaUrl('/prepare'),
                method: 'POST',
                headers: baseHeaders(false),
                data: fd,
                processData: false,
                contentType: false,
                success: function (res) {
                    $('#' + placeholderId).remove();
                    if (targetStaged.previewUrl) {
                        try { URL.revokeObjectURL(targetStaged.previewUrl); } catch (_) { }
                    }
                    if (!isResponseCurrent(prepareEpoch, res?.media?.thread_id)) {
                        return;
                    }
                    try {
                        if (res.status === 'voice_intent_review_ready' && window.zoloAiConversation) {
                            window.zoloAiConversation.reviewInitialVoice(res);
                        } else if (res.status === 'voice_reply_ready' && window.zoloAiConversation) {
                            window.zoloAiConversation.reviewVoice(res);
                        } else if (res.status === 'supplier_photo_review_ready' && window.zoloAiConversation) {
                            window.zoloAiConversation.reviewSupplierPhoto(res);
                        } else if (targetStaged.isAudio && cfg.conversationEnabled) {
                            throw new Error('Voice instruction requires explicit transcript review. No ERP action was staged.');
                        } else {
                            renderUnifiedWorkflowCard(res, companionText, targetStaged);
                        }
                        if (ws && ws.loadTelemetry) {
                            ws.loadTelemetry();
                        }
                    } catch (cardErr) {
                        console.error('Error rendering unified workflow card:', cardErr);
                        if (ws && ws.appendMessage) {
                            ws.appendMessage('assistant', 'Could not display the verified ERP workflow: ' + (cardErr.message || 'Unknown error'));
                        }
                    } finally {
                        if (callback) callback(null, res);
                    }
                },
                error: function (xhr) {
                    $('#' + placeholderId).remove();
                    try {
                        const err = xhr.responseJSON || {};
                        const code = err.error_code || ('HTTP_' + xhr.status);
                        const msg = err.error_message || err.message || 'Media upload or preparation failed.';
                        const details = err.details || {};

                        if (xhr.status !== 413) {
                            stagedAttachment = targetStaged;
                            renderAttachedChips();
                        } else if (targetStaged.previewUrl) {
                            try { URL.revokeObjectURL(targetStaged.previewUrl); } catch (_) { }
                        }

                        let errMsg = '[' + code + '] ' + msg;
                        if (details.failures && Array.isArray(details.failures) && details.failures.length > 0) {
                            const failCodes = details.failures.map(function (f) { return 'P' + f.page + ':' + f.error_code; }).join(', ');
                            errMsg += ' (' + failCodes + ')';
                        }

                        if (ws && ws.appendMessage) {
                            const msgEl = ws.appendMessage('assistant', errMsg);
                            if (details.media_id && details.is_retryable !== false) {
                                const retryBtn = $('<button type="button" class="btn btn-sm btn-outline-primary mt-2 d-inline-flex align-items-center"><i class="dripicons-clockwise mr-1"></i> Retry Preparation</button>');
                                retryBtn.on('click', function () {
                                    retryBtn.prop('disabled', true).text('Retrying...');
                                    retryPreparation(details.media_id, companionText, function () {
                                        retryBtn.remove();
                                    });
                                });
                                if (msgEl && msgEl.find) {
                                    msgEl.find('.chat-bubble').append($('<div class="mt-2"></div>').append(retryBtn));
                                }
                            }
                        }
                    } finally {
                        if (callback) callback(xhr.responseJSON || new Error('Upload or preparation failed'));
                    }
                }
            });
        }

        const useAsyncPath = Boolean(cfg.asyncEnabled && progressController);
        const effectiveThreadId = threadId || (ws && ws.getCurrentThreadId && ws.getCurrentThreadId());

        if ((targetStaged.isAudio && cfg.conversationEnabled && !effectiveThreadId) || (useAsyncPath && !effectiveThreadId)) {
            $.ajax({
                url: resolveAiBaseUrl() + '/threads',
                method: 'POST',
                headers: baseHeaders(true),
                data: JSON.stringify({ title: targetStaged.isAudio ? 'Voice instruction' : (targetStaged.fileName || 'Attachment') }),
                success: function (thread) {
                    if (ws && ws.setCurrentThreadId) ws.setCurrentThreadId(thread.id);
                    sessionStorage.setItem('ai_active_thread', thread.id);
                    if (ws && ws.loadThreads) ws.loadThreads();
                    if (useAsyncPath) {
                        submitAsyncInThread(thread.id);
                    } else {
                        prepareSyncInThread(thread.id);
                    }
                },
                error: function (xhr) {
                    stagedAttachment = targetStaged;
                    renderAttachedChips();
                    if (ws && ws.appendMessage) {
                        ws.appendMessage('assistant', 'Unable to create a scoped conversation for this attachment.');
                    }
                    if (callback) callback(xhr.responseJSON || new Error('Conversation creation failed'));
                },
            });
            return;
        }

        if (useAsyncPath) {
            submitAsyncInThread(effectiveThreadId);
        } else {
            prepareSyncInThread(effectiveThreadId);
        }
    }

    function retryPreparation(mediaId, companionText, onDone) {
        const ws = getWs();
        if (cfg.asyncEnabled && progressController) {
            const clientRequestId = (window.crypto && crypto.randomUUID)
                ? crypto.randomUUID()
                : ('retry-' + Date.now() + '-' + Math.random().toString(16).slice(2));
            const entry = progressController.mountCard({
                clientRequestId: clientRequestId,
                fileName: 'Saved attachment',
                companionText: companionText,
            }, $('#chat-messages'));
            $.ajax({
                url: (cfg.processingTasksUrl || mediaUrl('/processing-tasks')),
                method: 'POST',
                headers: baseHeaders(true),
                data: JSON.stringify({
                    media_id: mediaId,
                    thread_id: (ws && ws.getCurrentThreadId && ws.getCurrentThreadId()) || null,
                    companion_text: companionText || null,
                    client_request_id: clientRequestId,
                    force: true,
                }),
                success: function (res) {
                    if (onDone) onDone();
                    clearStagedAttachment();
                    progressController.applySnapshot(entry, res);
                },
                error: function (xhr) {
                    if (onDone) onDone();
                    entry.wrap.remove();
                    const err = xhr.responseJSON || {};
                    if (ws && ws.appendMessage) {
                        ws.appendMessage('assistant', '[' + (err.error_code || 'HTTP_' + xhr.status) + '] ' + (err.error_message || err.message || 'Retry preparation failed.'));
                    }
                }
            });
            return;
        }

        const placeholderId = 'ai-media-loading-' + Date.now();
        const loadingCard = $('<div class="ai-message ai-message-assistant" id="' + placeholderId + '"></div>')
            .append(buildAssistantLabel())
            .append('<div class="chat-bubble chat-assistant shadow-sm small"><span class="spinner-border spinner-border-sm mr-2" role="status"></span>Retrying document preparation…</div>');
        $('#chat-messages').append(loadingCard);
        $('#chat-messages').scrollTop($('#chat-messages')[0].scrollHeight);

        $.ajax({
            url: mediaUrl('/' + encodeURIComponent(mediaId) + '/prepare'),
            method: 'POST',
            headers: baseHeaders(true),
            data: JSON.stringify({
                force: true,
                companion_text: companionText || null,
            }),
            success: function (res) {
                $('#' + placeholderId).remove();
                if (onDone) onDone();
                clearStagedAttachment();
                renderUnifiedWorkflowCard(res, companionText);
                if (ws && ws.loadTelemetry) {
                    ws.loadTelemetry();
                }
            },
            error: function (xhr) {
                $('#' + placeholderId).remove();
                if (onDone) onDone();
                const err = xhr.responseJSON || {};
                const code = err.error_code || ('HTTP_' + xhr.status);
                const msg = err.error_message || err.message || 'Retry preparation failed.';
                if (ws && ws.appendMessage) {
                    ws.appendMessage('assistant', '[' + code + '] ' + msg);
                }
            }
        });
    }

    function retryExtraction(mediaId, companionText, onDone) {
        const ws = getWs();
        if (cfg.asyncEnabled && progressController) {
            retryPreparation(mediaId, companionText, onDone);
            return;
        }

        const placeholderId = 'ai-media-loading-' + Date.now();
        const loadingCard = $('<div class="ai-message ai-message-assistant" id="' + placeholderId + '"></div>')
            .append(buildAssistantLabel())
            .append('<div class="chat-bubble chat-assistant shadow-sm small"><span class="spinner-border spinner-border-sm mr-2" role="status"></span>Retrying document extraction…</div>');
        $('#chat-messages').append(loadingCard);
        $('#chat-messages').scrollTop($('#chat-messages')[0].scrollHeight);

        $.ajax({
            url: mediaUrl('/' + encodeURIComponent(mediaId) + '/extract'),
            method: 'POST',
            headers: baseHeaders(true),
            data: JSON.stringify({
                force: true,
                companion_text: companionText || null,
            }),
            success: function (res) {
                $('#' + placeholderId).remove();
                if (onDone) onDone();
                clearStagedAttachment();
                if (res && res.media && res.extraction) {
                    renderExtractionCard(res.media, res.extraction, companionText);
                    const ext = res.extraction.extracted || {};
                    const partyName = ext.supplier_name || ext.buyer_name || 'party';
                    const totalAmt = ext.total_amount ? ('₹' + ext.total_amount) : '';
                    const docLabel = (ext.document_type || 'document').replace('_', ' ');
                    const modelBadge = formatModelDisplayName(res.extraction.model_key, res.extraction.model_provider);

                    let summaryMsg = 'Extraction succeeded on retry for ' + docLabel + ' from **' + escapeText(partyName) + '**';
                    if (totalAmt) {
                        summaryMsg += ' totaling **' + escapeText(totalAmt) + '**';
                    }
                    summaryMsg += ' using **' + escapeText(modelBadge) + '**.\n\nPlease review the extracted fields above and click **Confirm Extraction** to proceed.';
                    if (ws && ws.appendMessage) {
                        ws.appendMessage('assistant', summaryMsg);
                    }
                }
                if (ws && ws.loadTelemetry) {
                    ws.loadTelemetry();
                }
            },
            error: function (xhr) {
                $('#' + placeholderId).remove();
                if (onDone) onDone();
                const err = xhr.responseJSON || {};
                const code = err.error_code || ('HTTP_' + xhr.status);
                const msg = err.error_message || err.message || 'Retry extraction failed.';
                if (ws && ws.appendMessage) {
                    ws.appendMessage('assistant', '[' + code + '] ' + msg);
                }
            }
        });
    }

    function formatCurrencyVal(val) {
        if (val == null || val === '') return '—';
        const num = Number(val);
        if (isNaN(num)) return String(val);
        return '₹' + num.toLocaleString('en-IN', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    }

    let guidedReply = null;

    function bindQuestion(root, send, accepts) {
        const binding = {root, send, accepts, epoch: activeScopeEpoch};
        guidedReply = binding;
        root.on('focusin click', () => {
            if (binding.epoch === activeScopeEpoch && root[0].isConnected) guidedReply = binding;
        });
    }

    function interceptGuidedReply(message) {
        const pending = guidedReply;
        if (!pending || pending.epoch !== activeScopeEpoch || !pending.root[0].isConnected ||
            pending.root.closest('.ai-register-current[hidden]').length ||
            stagedAttachment || !message || !pending.accepts(message)) return false;
        pending.send(message, () => {
            if ($('#chat-input').val().trim() === message) $('#chat-input').val('').trigger('input');
        });
        return true;
    }

    function renderOrderSummary(review, preview) {
        $('<strong></strong>').text([preview.customer_name, preview.warehouse?.name, preview.date].join(' · ')).appendTo(review);
        if (preview.route) {
            $('<p></p>').text('Lab · ' + preview.route.replaceAll('_', ' ') + ' · ' + (preview.reference || 'No reference')).appendTo(review);
            preview.items.forEach(({eye, spec, qty, product}) => {
                $('<p></p>').text([eye, product?.code, product?.name, spec.lens_family, spec.coating, qty + ' pcs', 'SPH ' + spec.sph, 'CYL ' + spec.cyl,
                    'Axis ' + (spec.axis ?? '—'), 'Add ' + (spec.addition ?? '—'), 'Diameter ' + (spec.dia ?? '—'),
                    'Base ' + (spec.base_curve ?? '—')].filter(Boolean).join(' · ')).appendTo(review);
            });
            return;
        }
        preview.items.forEach(item => {
            $('<p class="mb-1 small"></p>').text([item.lr, item.product_name, item.product_code,
                'SPH ' + item.sph, 'CYL ' + item.cyl, 'Axis ' + (item.axis ?? '—'), 'Add ' + (item.addition ?? '—'),
                item.optical_spec?.lens_family, item.optical_spec?.coating, item.optical_spec?.lens_material,
                'Diameter ' + (item.optical_spec?.dia ?? '—'), 'Base ' + (item.optical_spec?.base_curve ?? '—'),
                item.note, item.qty + ' × ' + item.net_unit_price, 'Line total ' + item.line_total].filter(Boolean).join(' · ')).appendTo(review);
        });
        $('<p class="font-weight-bold"></p>').text('Tax ' + preview.totals.tax_total + ' · Total ' + preview.totals.grand_total).appendTo(review);
    }

    // One draft per customer dependency, including orders confirmed as belonging together.
    // Navigation updates only this tab's draft. Only Submit sends the answers.
    function customerQuestions(root, items, draft, addOther, submit) {
        const box = $('<section class="ai-customer-questions" aria-label="Customer details"></section>').appendTo(root);
        const heading = $('<div class="ai-cq-header"></div>').appendTo(box);
        $('<strong>Customer</strong>').appendTo(heading);
        const nav = $('<div class="ai-cq-nav"></div>').appendTo(heading);
        const back = $('<button type="button" aria-label="Previous customer">←</button>').appendTo(nav);
        const position = $('<span role="status"></span>').appendTo(nav);
        const forward = $('<button type="button" aria-label="Next customer">→</button>').appendTo(nav);
        const steps = $('<div class="ai-cq-steps"></div>').appendTo(box);
        const panel = $('<div class="ai-cq-panel"></div>').appendTo(box);
        const memoryBadge = $('<div class="mb-2" hidden></div>').appendTo(box);
        const alert = $('<div role="alert" class="small text-danger"></div>').appendTo(box);
        const footer = $('<div class="ai-cq-footer"></div>').appendTo(box);
        const labels = {
            name: 'Customer name',
            phone_number: 'Phone number',
            wa_number: 'WhatsApp number',
            email: 'Email',
            gst_registration_type: 'GST registration',
            tax_no: 'GSTIN',
            address: 'Address',
            city: 'City',
            state: 'State',
            postal_code: 'Postal code',
            country: 'Country',
            credit_limit: 'Credit limit',
            credit_days: 'Credit days',
            company_name: 'Company name',
            type: 'Type',
            search_alias: 'Search alias',
        };
        const optionalKeys = new Set(['company_name', 'type', 'search_alias']);
        const types = {phone_number: 'tel', wa_number: 'tel', email: 'email', credit_limit: 'number', credit_days: 'number'};
        const placeholders = {
            phone_number: 'Primary phone number',
            wa_number: 'WhatsApp number',
            email: 'example@domain.com',
            tax_no: '15-character GSTIN',
            address: 'Street address, building',
            city: 'City / Town',
            state: 'State name',
            postal_code: 'PIN code',
            country: 'India',
            credit_limit: '0 for unlimited',
            credit_days: '0 for immediate due',
        };
        const phonePattern = /^\+?(?=(?:\D*\d){7,15}\D*$)[0-9 ().-]+$/;
        const gstinPattern = /^(0[1-9]|[12][0-9]|3[0-8])[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/i;
        const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        const count = items.length;
        const withDefaults = item => ({
            name: item.name,
            country: 'India',
            credit_limit: '0',
            credit_days: '0',
            gst_registration_type: 'registered',
            ...(item.remembered_details?.fields || {}),
            ...item.details,
        });
        const answers = items.map(item => {
            if (!draft.answers.has(item.key)) {
                const base = withDefaults(item);
                if (base.credit_limit == null || base.credit_limit === '') base.credit_limit = '0';
                if (base.credit_days == null || base.credit_days === '') base.credit_days = '0';
                if (!base.country) base.country = 'India';
                if (!['registered', 'unregistered'].includes(base.gst_registration_type)) base.gst_registration_type = 'registered';
                draft.answers.set(item.key, {defer: false, fields: base});
            }
            return draft.answers.get(item.key);
        });
        const required = (item, fields) => {
            const set = new Set(Object.keys(labels).filter(k => !optionalKeys.has(k)));
            for (const f of (item.readiness?.missing_required || [])) {
                if (f !== 'customer_group_id') set.add(f);
            }
            if ((fields?.gst_registration_type || 'registered') === 'unregistered') {
                set.delete('tax_no');
            }
            return set;
        };
        const orders = item => (item.orders.length > 1 ? 'Orders ' : 'Order ') + item.orders.join(', ');
        const action = (to, text, fn, primary = false) => $('<button type="button" class="btn btn-sm"></button>')
            .addClass(primary ? 'btn-primary' : 'btn-outline-primary').text(text).on('click', fn).appendTo(to);
        function issue(index) {
            const {fields, defer} = answers[index];
            if (defer) return '';
            const needed = required(items[index], fields);
            for (const field of needed) {
                if (!String(fields[field] ?? '').trim()) {
                    if (field === 'tax_no') return 'GSTIN is required when GST registration is Registered. Select Unregistered if the customer has no GSTIN.';
                    return (labels[field] || field) + ' is required.';
                }
            }
            if (!phonePattern.test(String(fields.phone_number ?? '').trim())) return 'Enter a phone number with 7 to 15 digits.';
            if (!phonePattern.test(String(fields.wa_number ?? '').trim())) return 'Enter a WhatsApp number with 7 to 15 digits.';
            if (!emailPattern.test(String(fields.email ?? '').trim())) return 'Enter a valid email address.';
            if ((fields.gst_registration_type || 'registered') !== 'unregistered' && !gstinPattern.test(String(fields.tax_no ?? '').trim())) {
                return 'Enter a valid 15-character GSTIN or switch GST registration to Unregistered.';
            }
            if (Number(fields.credit_limit) < 0 || Number.isNaN(Number(fields.credit_limit))) return 'Credit limit must be 0 or greater.';
            const days = Number(fields.credit_days);
            if (!Number.isInteger(days) || days < 0 || days > 3650) return 'Credit days must be a whole number from 0 to 3650.';
            return '';
        }
        function updateSteps() {
            steps.children().each(function (i) {
                $(this).toggleClass('is-ready', !answers[i].defer && !issue(i))
                    .toggleClass('is-deferred', answers[i].defer)
                    .attr('aria-current', i === draft.index ? 'step' : null);
            });
        }
        items.forEach((item, i) => {
            const title = (i + 1) + '. ' + item.name;
            $('<button type="button"></button>').attr({'aria-label': title, title}).on('click', () => show(i)).appendTo(steps);
        });
        function show(index, message = '', focus = true) {
            draft.index = Math.max(0, Math.min(count, index));
            draft.save();
            const review = draft.index === count;
            position.text(review ? 'Review' : (draft.index + 1) + ' of ' + count);
            back.prop('disabled', draft.index === 0);
            forward.prop('disabled', review).attr('aria-label', draft.index === count - 1 ? 'Review answers' : 'Next customer');
            panel.empty();
            footer.empty();
            alert.text(message);
            updateSteps();
            if (review) {
                memoryBadge.prop('hidden', true).empty();
                const ready = answers.filter((a, i) => !a.defer && !issue(i)).length;
                const deferred = answers.filter(a => a.defer).length;
                const remaining = count - ready - deferred;
                $('<h4 tabindex="-1">Review answers</h4>').appendTo(panel);
                $('<div class="ai-proposal-meta"></div>').text(ready + ' ready · ' + deferred + ' deferred · ' + remaining + ' incomplete').appendTo(panel);
                items.forEach((item, i) => {
                    const {fields, defer} = answers[i];
                    const row = $('<div class="ai-cq-review"></div>').appendTo(panel);
                    const info = $('<div></div>').appendTo(row);
                    $('<strong></strong>').text(fields.name || item.name).appendTo(info);
                    const summary = defer ? 'Deferred' : issue(i) || [fields.phone_number, fields.email, fields.city, fields.gst_registration_type === 'unregistered' ? 'Unregistered' : 'GST Registered'].filter(Boolean).join(' · ');
                    $('<div class="ai-proposal-meta"></div>').text(orders(item) + ' · ' + summary).appendTo(info);
                    if (!defer) {
                        const extra = Object.keys(labels).filter(k => !['name', 'phone_number', 'email', 'city', 'gst_registration_type'].includes(k) && String(fields[k] ?? '').trim());
                        if (extra.length) $('<div class="ai-proposal-meta"></div>').text(extra.map(k => labels[k] + ' · ' + fields[k]).join(' / ')).appendTo(info);
                    }
                    action(row, 'Edit', () => show(i)).attr('aria-label', 'Edit ' + item.name);
                });
                $('<span class="ai-proposal-meta"></span>').text('Submitted answers prepare drafts for approval.').appendTo(footer);
                action(footer, remaining ? 'Finish answers' : 'Submit', () => {
                    const invalid = items.findIndex((_, i) => issue(i));
                    if (invalid >= 0) return show(invalid, issue(invalid));
                    const payload = items.map(({key}, i) => {
                        const {fields, defer} = answers[i];
                        if (defer) return {key, defer};
                        const out = {};
                        for (const k of Object.keys(labels)) {
                            if (k === 'tax_no' && fields.gst_registration_type === 'unregistered') continue;
                            const val = String(fields[k] ?? '').trim();
                            if (val !== '' || (k === 'company_name' && items[i].details?.company_name)) out[k] = val;
                        }
                        return {key, defer, fields: out};
                    });
                    submit(payload, (i, error) => show(i, error));
                }, true);
            } else {
                const i = draft.index, item = items[i], answer = answers[i];
                const memFields = item.remembered_details?.fields;
                memoryBadge.prop('hidden', !memFields).empty();
                if (memFields) {
                    $('<span class="ai-memory-pill"></span>')
                        .text('Prefilled from saved memory — review before submitting')
                        .appendTo(memoryBadge);
                }
                $('<div class="ai-proposal-meta"></div>').text(orders(item) + (item.orders.length > 1 ? ' · Shared customer' : '')).appendTo(panel);
                $('<h4 tabindex="-1"></h4>').text(item.name).appendTo(panel);
                const inputs = $('<div class="ai-cq-fields"></div>').appendTo(panel);
                const more = $('<details><summary>Optional details</summary></details>').appendTo(panel);
                if (item.readiness?.invalid_fields?.name && answer.fields.company_name) more.prop('open', true);
                const optional = $('<div class="ai-cq-fields"></div>').appendTo(more);
                const needed = required(item, answer.fields);
                let gstinLabelReq = null;
                let gstinControl = null;
                for (const [field, label] of Object.entries(labels)) {
                    const mandatory = needed.has(field);
                    const isOptional = optionalKeys.has(field);
                    const wrap = $('<label></label>').appendTo(isOptional ? optional : inputs);
                    $('<span></span>').text(label).appendTo(wrap);
                    const reqMark = $('<span class="ai-cq-req" aria-hidden="true">*</span>').toggle(!isOptional && mandatory).appendTo(wrap);
                    let control;
                    if (field === 'gst_registration_type') {
                        control = $('<select class="form-control form-control-sm"></select>')
                            .attr({'data-field': field, 'aria-label': label, 'aria-required': 'true'})
                            .append(new Option('GST Registered (GSTIN required)', 'registered'))
                            .append(new Option('Unregistered (No GSTIN)', 'unregistered'))
                            .val(answer.fields[field] === 'unregistered' ? 'unregistered' : 'registered')
                            .appendTo(wrap);
                        control.on('change', () => {
                            const val = control.val();
                            answer.fields[field] = val;
                            answer.defer = false;
                            const isUnreg = val === 'unregistered';
                            if (gstinControl) {
                                gstinControl.prop('disabled', isUnreg).attr('aria-required', String(!isUnreg));
                                if (isUnreg) {
                                    gstinControl.val('');
                                    answer.fields.tax_no = '';
                                }
                            }
                            if (gstinLabelReq) gstinLabelReq.toggle(!isUnreg);
                            draft.save();
                            defer.text('Defer');
                            alert.empty();
                            updateSteps();
                        });
                    } else {
                        control = $('<input class="form-control form-control-sm" autocomplete="off">')
                            .attr({type: types[field] || 'text', 'data-field': field, 'aria-label': label, 'aria-required': String(mandatory)})
                            .val(answer.fields[field] ?? '').appendTo(wrap);
                        if (placeholders[field]) control.attr('placeholder', placeholders[field]);
                        if (field === 'tax_no') {
                            gstinControl = control;
                            gstinLabelReq = reqMark;
                            const isUnreg = answer.fields.gst_registration_type === 'unregistered';
                            control.prop('disabled', isUnreg).addClass('text-uppercase');
                            reqMark.toggle(!isUnreg);
                        }
                        if (types[field] === 'number') control.attr({min: 0, step: field === 'credit_days' ? 1 : 'any'});
                        control.on('input', () => {
                            answer.fields[field] = field === 'tax_no' ? control.val().toUpperCase() : control.val();
                            answer.defer = false;
                            draft.save();
                            defer.text('Defer');
                            alert.empty();
                            updateSteps();
                        }).on('keydown', event => {
                            if (event.key === 'Enter' && !event.isComposing) {
                                event.preventDefault();
                                event.stopPropagation();
                                advance();
                            }
                        });
                    }
                }
                function advance() {
                    const problem = issue(i);
                    if (problem) return alert.text(problem);
                    const invalid = panel.find('input').toArray().find(el => !el.disabled && !el.checkValidity());
                    if (invalid) {
                        if (invalid.closest('details')) more.prop('open', true);
                        invalid.reportValidity();
                        return;
                    }
                    show(i + 1);
                }
                const defer = action(footer, answer.defer ? 'Undo defer' : 'Defer', () => {
                    answer.defer = !answer.defer;
                    show(answer.defer ? i + 1 : i);
                });
                addOther(footer, panel, item, change => {
                    if (!change || change.key !== item.key || draft.index !== i) return;
                    for (const [key, value] of Object.entries(change.fields || {})) {
                        if (Object.hasOwn(labels, key)) answer.fields[key] = String(value ?? '');
                    }
                    answer.defer = !!change.defer;
                    draft.save();
                    show(i, '', false);
                    if (answer.defer) return show(i + 1);
                    advance();
                });
                action(footer, i === count - 1 ? 'Review answers' : 'Next →', advance, true);
            }
            if (focus) (review ? panel.find('h4') : panel.find('[data-field="phone_number"]')).trigger('focus');
        }
        back.on('click', () => show(draft.index - 1));
        forward.on('click', () => show(draft.index + 1));
        show(draft.index, '', false);
        bindQuestion(box, (text, accepted) => {
            const i = draft.index;
            if (/^(defer|skip)$/i.test(text)) answers[i].defer = true;
            else {
                answers[i].fields.phone_number = text;
                answers[i].defer = false;
            }
            accepted?.();
            show(i + 1);
        }, text => draft.index < count && /^(?:defer|skip|\+?[\d ()-]{7,22})$/i.test(text));
    }

    // Browsing history never replays an answer. Only explicit edits request a new preview.
    function productContext(root, q) {
        if (!q.product_context) return;
        root.addClass('ai-product-question');
        const entries = Object.entries(q.product_context);
        if (!entries.length) return;
        const details = $('<dl class="ai-product-context"></dl>').appendTo(root);
        for (const [label, value] of entries) {
            const item = $('<div></div>').appendTo(details);
            $('<dt></dt>').text(label).appendTo(item);
            $('<dd></dd>').text(value).appendTo(item);
        }
    }

    function registerQuestions(root, view, navigation, savedAnswer) {
        const pages = [];
        const sections = {
            shared: ['duplicates', 'Duplicate customers'],
            match: ['matching', 'Customer matching'],
            name: ['matching', 'Customer matching'],
            masters: ['matching', 'Customer matching'],
            customer_details: ['customers', 'Customer details'],
        };
        if (view.stage) {
            sections.name = ['source', 'Check extracted names'];
            sections.masters = ['group', 'Customer group'];
        }
        const titles = {source: 'Check extracted details', route: 'Fulfilment', date: 'Business date', warehouse_id: 'Warehouse',
            product_type: 'Product type', product: 'Product matching', product_setup: 'Product setup', fulfilment: 'Fulfilment', shortage: 'Stock shortage',
            stock_rule: 'Product family', stock_correction: 'Check corrections', prescription: 'Prescription', lens: 'Lens selection', pricing: 'Pricing', quantity: 'Quantity'};
        function pageFor(q) {
            const section = sections[q.type];
            if (section) {
                const existing = pages.find(p => p.key === section[0]);
                if (existing) return existing;
            }
            const page = {key: section?.[0] || 'answer-' + pages.length, answers: [],
                title: section?.[1] || titles[q.field] || titles[q.entity] || titles[q.type] || 'Order details'};
            pages.push(page);
            return page;
        }
        for (const entry of view.question_history || []) pageFor(entry).answers.push(entry);
        const active = view.question ? pageFor(view.question) : null;
        if (!pages.length) return root;
        const current = active || pages[pages.length - 1];
        if (!active && view.stage) {
            root = $('<details class="mb-2"><summary>Previous answers</summary></details>').appendTo(root);
        }
        const box = $('<section class="ai-register-questions ai-guided-question-card" aria-label="Register questions"></section>').appendTo(root);
        const remembered = Array.isArray(view.remembered_answers) ? view.remembered_answers : [];
        if (remembered.length) {
            const memStrip = $('<details class="ai-memory-strip"></details>').appendTo(box);
            $('<summary></summary>').text('Reused ' + remembered.length + ' saved ' + (remembered.length === 1 ? 'answer' : 'answers') + ' from memory — not asked again').appendTo(memStrip);
            const memList = $('<div class="ai-memory-strip-list"></div>').appendTo(memStrip);
            for (const item of remembered) {
                const line = $('<div class="ai-memory-strip-item"></div>').appendTo(memList);
                const info = $('<div class="ai-register-answer-meta"></div>').appendTo(line);
                $('<span class="font-weight-semibold"></span>').text(item.message).appendTo(info);
                $('<span class="ai-answer-highlight is-memory"></span>').text(item.answer).appendTo(info);
                if (item.memory_id && item.editable && typeof savedAnswer.onForget === 'function') {
                    $('<button type="button" class="btn btn-sm btn-outline-secondary ai-guided-pill-btn"></button>')
                        .text('Forget')
                        .on('click', () => savedAnswer.onForget(item.memory_id))
                        .appendTo(line);
                }
            }
        }
        const header = $('<div class="ai-cq-header"></div>').appendTo(box);
        const heading = $('<strong></strong>').appendTo(header);
        const nav = $('<div class="ai-cq-nav"></div>').appendTo(header);
        const back = $('<button type="button" aria-label="Previous question">←</button>').appendTo(nav);
        const counter = $('<span role="status"></span>').appendTo(nav);
        const next = $('<button type="button" aria-label="Next question">→</button>').appendTo(nav);
        const saved = $('<div class="ai-register-answers"></div>').appendTo(box);
        const live = $('<div class="ai-register-current"></div>').appendTo(box);
        const resume = $('<button type="button" class="btn btn-sm btn-outline-primary mt-2">Return to current question</button>').appendTo(box);
        const signature = JSON.stringify([view.question?.id, view.revision, pages.length]);
        if (navigation.signature !== signature) navigation.index = pages.indexOf(current);
        navigation.signature = signature;
        function show(index) {
            const page = pages[index];
            if (!page) return;
            navigation.index = index;
            const isLive = page === active;
            live.prop('hidden', !isLive);
            resume.prop('hidden', isLive || !active);
            back.prop('disabled', index === 0);
            next.prop('disabled', index === pages.length - 1);
            heading.text(page.title);
            counter.text(view.stage ? (isLive ? 'Current step' : 'Saved answers') :
                'Question ' + (index + 1) + ' of ' + (view.question_count || pages.length));
            saved.empty();
            if (!page.answers.length) return;
            const container = isLive ? $('<details><summary></summary></details>').appendTo(saved) : saved;
            if (isLive) container.find('summary').text('Answered (' + page.answers.length + ')');
            for (const answer of page.answers) {
                const row = $('<div class="ai-register-answer"></div>').appendTo(container);
                const orders = answer.affected_rows || [];
                const isMemory = answer.source === 'answer_memory';
                const meta = [isMemory ? 'Remembered from memory' : (answer.reconstructed ? 'Saved decision' : 'Answered')];
                if (orders.length) meta.push((orders.length === 1 ? 'Order ' : 'Orders ') + orders.join(', '));
                const metaEl = $('<div class="ai-proposal-meta ai-register-answer-meta"></div>').appendTo(row);
                $('<span></span>').text(meta.join(' · ')).appendTo(metaEl);
                $('<div class="ai-guided-question-text"></div>').text(answer.message).appendTo(row);
                productContext(row, answer);
                const selectedLabel = savedAnswer(row, answer);
                if (selectedLabel) {
                    $('<span class="ai-selected-pill"></span>')
                        .toggleClass('ai-memory-pill', isMemory)
                        .text((isMemory ? 'Remembered: ' : 'Selected: ') + selectedLabel)
                        .appendTo(metaEl);
                }
                if (isMemory && answer.memory_id && answer.editable && typeof savedAnswer.onForget === 'function') {
                    $('<button type="button" class="btn btn-link btn-sm p-0 ml-1"></button>')
                        .text('Forget')
                        .on('click', () => savedAnswer.onForget(answer.memory_id))
                        .appendTo(metaEl);
                }
            }
            const anyEditable = (view.question_history || []).some(entry => entry.editable);
            const note = anyEditable ? 'You can change any answer until you submit.' : 'Submitted — answers are locked.';
            $('<p class="ai-register-status-note"></p>').text(note).prependTo(container);
        }
        back.on('click', () => show(navigation.index - 1));
        next.on('click', () => show(navigation.index + 1));
        resume.on('click', () => show(pages.indexOf(active)));
        show(navigation.index);
        return live;
    }

    // Catalogue decisions are separate from order answers. No OCR or chat values enter this request.
    function stockFamilyRules() {
        if (!cfg.canEditStockRules || document.querySelector('#ai-stock-rules')) return;
        const epoch = activeScopeEpoch;
        const dialog = $('<dialog id="ai-stock-rules" aria-labelledby="stock-rules-title"></dialog>').appendTo('body');
        const action = (root, label, click, primary = false) =>
            $('<button type="button" class="btn btn-sm"></button>').addClass(primary ? 'btn-primary' : 'btn-outline-primary')
                .text(label).on('click', click).appendTo(root);
        const header = $('<div class="rule-header"></div>').appendTo(dialog);
        const back = action(header, '‹ Back', () => showList()).attr('aria-label', 'Back to groups').prop('hidden', true);
        $('<h5 id="stock-rules-title">Product family rules</h5>').appendTo(header);
        action(header, 'Close', () => dialog[0].close());
        const status = $('<div class="rule-status" role="status"></div>').appendTo(dialog);
        const toolbar = $('<div class="rule-toolbar"></div>').appendTo(dialog);
        const content = $('<div class="rule-body" role="region" tabindex="0" aria-label="Product family rules"></div>').appendTo(dialog);
        const footer = $('<div class="rule-footer"></div>').appendTo(dialog);
        const count = n => Number(n).toLocaleString('en-US');
        const line = (root, text, cls = '') => $('<p></p>').addClass(cls).text(text).appendTo(root);
        const title = text => $('<h6></h6>').text(text).appendTo(content);
        let busy = false, changed = false, catalogue, section, listTop = 0, query = '';
        const deferred = new Map();
        dialog.on('cancel', e => { if (busy) e.preventDefault(); }).on('close', () => {
            dialog.remove();
            if (changed && epoch === activeScopeEpoch) $(document).trigger('zolo:ai:refresh-guided-batch');
        });
        dialog[0].showModal();

        // Keep navigation outside the single scrollable region, even on short screens.
        function screen(label, inGroup = true) {
            status.empty();
            back.prop('hidden', !inGroup);
            toolbar.empty();
            footer.empty();
            content.empty().attr('aria-label', label).scrollTop(0);
            content[0].focus({preventScroll: true});
        }
        function post(data, done) {
            if (busy || epoch !== activeScopeEpoch) return;
            busy = true;
            const locked = dialog.find('button:enabled,input:enabled').prop('disabled', true);
            const messages = {confirm: 'Registering matching products…', correction_confirm: 'Saving corrections…'};
            status.removeClass('text-danger').text(messages[data.action] || 'Checking the catalogue…');
            $.ajax({url: mediaUrl('/stock-family-rules'), method: 'POST', headers: baseHeaders(true), data: JSON.stringify(data)})
                .always(() => { busy = false; locked.prop('disabled', false); })
                .done(result => {
                    if (epoch !== activeScopeEpoch || !dialog[0].isConnected) return;
                    status.empty();
                    done(result);
                }).fail(xhr => {
                    if (epoch !== activeScopeEpoch || !dialog[0].isConnected) return;
                    status.addClass('text-danger').text(xhr.responseJSON?.error_message || 'Unable to verify the catalogue. Reload before continuing.');
                    action(status, 'Reload families', load);
                });
        }
        function load() {
            post({action: 'list'}, result => {
                catalogue = result;
                showList();
            });
        }
        function showList() {
            if (!catalogue) return load();
            const {families, corrections = [], excluded, checks = []} = catalogue;
            const hasCorrections = corrections.length > 0;
            if (!section || !hasCorrections) section = hasCorrections ? 'corrections' : 'signs';
            const correcting = section === 'corrections';
            screen('Product groups', false);
            const tabs = $('<div class="rule-tabs" role="group" aria-label="Choose a task"></div>').appendTo(toolbar);
            function tab(id, label, n) {
                action(tabs, label + ' (' + count(n) + ')', function () {
                    if (id === section) return;
                    section = id;
                    query = '';
                    listTop = 0;
                    showList();
                    toolbar.find('[aria-pressed="true"]').trigger('focus');
                }).attr('aria-pressed', String(id === section));
            }
            if (hasCorrections) tab('corrections', 'Corrections', corrections.length);
            tab('signs', 'Family signs', families.length);
            if (correcting) {
                title('Check suggested corrections');
                line(content, 'Compare nearby SKUs and approve the values to use for matching. Original products stay unchanged.');
            } else {
                title('Set power signs for a family');
                line(content, 'Choose how to read SPH and CYL for a group of products. You can review the matches before registration.');
                const search = $('<input type="search" class="form-control mb-3" aria-label="Search families" placeholder="Find a family or product type">')
                    .val(query).appendTo(content);
                search.on('input', () => { query = search.val(); listTop = 0; render(); });
            }
            const list = $('<div class="ai-rule-list"></div>').appendTo(content);
            function render() {
                list.empty();
                for (const group of correcting ? corrections : families) {
                    if (!correcting && ![group.title, ...group.types].join(' ').toLowerCase().includes(query.trim().toLowerCase())) continue;
                    const button = action(list, '', () => {
                        listTop = content.scrollTop();
                        if (correcting) reviewCorrections(group);
                        else review(group);
                    });
                    $('<strong></strong>').text(group.title).appendTo(button);
                    $('<span></span>').text(correcting ? count(group.count) + ' to review' +
                        (group.peers ? ' · ' + count(group.peers) + ' linked' : '') :
                        (group.saved ? 'Saved · ' : '') + count(group.count) + ' products').appendTo(button);
                }
                if (!list.children().length) line(list, 'No matching families found.');
            }
            render();
            if (excluded) {
                const details = $('<details class="rule-details"></details>').appendTo(content);
                $('<summary></summary>').text(count(excluded) + ' products need separate checks').appendTo(details);
                line(details, 'Family registration skips these products until their details are verified.');
                for (const check of checks) {
                    $('<strong></strong>').text(count(check.count) + ' · ' + check.reason).appendTo(details);
                    if (check.sku) productContext(details, {product_context: {
                        SKU: check.sku, Product: check.name, Type: check.type, Base: check.base,
                    }});
                }
            }
            content.scrollTop(listTop);
        }
        function success(heading, message, next) {
            catalogue = null;
            screen(heading, false);
            title(heading);
            line(content, message).attr('role', 'status');
            action(footer, next, load, true);
        }
        function reviewCorrections(group) {
            post({action: 'correction_preview', pattern: group.pattern}, preview => {
                const groupIndex = catalogue.corrections.indexOf(group);
                const nextGroup = catalogue.corrections[groupIndex + 1];
                // Only restore unchecked rows when the server confirms the same ordered preview.
                const skipped = deferred.get(preview.digest) || new Set();
                deferred.set(preview.digest, skipped);
                const rows = preview.rows.map((row, index) => ({...row, index}));
                const size = rows.length > 12 ? 25 : 4;
                const selectedCount = () => rows.length - skipped.size;
                let term = '', page = 0, lastTop = 0;

                function confirmSelection() {
                    lastTop = content.scrollTop();
                    screen('Review selected corrections');
                    const selected = rows.filter(row => !skipped.has(row.index));
                    const amount = count(selected.length) + (selected.length === 1 ? ' correction' : ' corrections');
                    line(content, preview.title, 'rule-step');
                    title('Save ' + amount + ' for lens matching?');
                    const types = new Map();
                    for (const r of selected) types.set(r.type, (types.get(r.type) || 0) + 1);
                    for (const [type, n] of types) line(content, type + ' · ' + count(n), 'rule-summary');
                    const peers = selected.filter(row => row.peer).length;
                    if (peers) line(content, count(peers) + ' linked SKUs keep their recorded powers and can be checked again for duplicates.');
                    line(content, count(skipped.size) + ' deferred. Original products and SKUs stay unchanged. Review signs separately before registration.');
                    action(footer, 'Edit selection', draw);
                    action(footer, 'Confirm ' + amount, () => {
                        post({action: 'correction_confirm', pattern: preview.pattern, skip: [...skipped],
                            confirmed: true, digest: preview.digest}, result => {
                            changed = true;
                            success('Corrections saved', count(result.approved) +
                                ' saved for matching. Original products and SKUs unchanged.', 'Review family rules');
                        });
                    }, true);
                }
                function draw() {
                    screen(preview.title);
                    line(content, 'Corrections · Group ' + (groupIndex + 1) + ' of ' + catalogue.corrections.length, 'rule-step');
                    title(preview.title);
                    line(content, preview.question);
                    line(content, 'Uncheck any SKU to defer it. Review includes selected SKUs on all pages, even when you search.', 'rule-hint');
                    const tools = $('<div class="rule-tools"></div>').appendTo(content);
                    const search = $('<input type="search" class="form-control" placeholder="Find SKU or type" aria-label="Find SKU or type">')
                        .val(term).appendTo(tools);
                    const results = $('<div class="rule-results"></div>').appendTo(content);
                    const pager = $('<div class="rule-pager" role="group" aria-label="Product pages"></div>').appendTo(footer);
                    const actions = $('<div class="rule-actions"></div>').appendTo(footer);
                    const total = $('<span role="status"></span>').appendTo(actions);
                    if (nextGroup) action(actions, 'Skip to next group', () => reviewCorrections(nextGroup));
                    else action(actions, 'Defer group', showList);
                    const review = action(actions, 'Review selection', confirmSelection, true);
                    function update() {
                        total.text(count(selectedCount()) + ' of ' + count(rows.length) + ' selected');
                        review.prop('disabled', !selectedCount());
                    }
                    function goTo(i) {
                        page = i;
                        render();
                        content.scrollTop(Math.max(0, tools[0].offsetTop - 12));
                        results.find('input').first()[0]?.focus({preventScroll: true});
                    }
                    function render() {
                        const filtered = rows.filter(r => (r.sku + ' ' + r.type).toLowerCase().includes(term.toLowerCase().trim()));
                        const start = page * size;
                        results.empty();
                        pager.empty();
                        if (!filtered.length) line(results, 'No matching SKUs. Clear the search to see the full group.');
                        for (const r of filtered.slice(start, start + size)) {
                            const item = $('<div class="rule-item"></div>').appendTo(results);
                            const label = $('<label></label>').appendTo(item);
                            $('<input type="checkbox">').prop('checked', !skipped.has(r.index)).on('change', function () {
                                if (this.checked) skipped.delete(r.index);
                                else skipped.add(r.index);
                                update();
                            }).appendTo(label);
                            $('<strong></strong>').text(r.sku + ' · ' + r.type).appendTo(label);
                            const name = r.base === r.recorded;
                            const comparison = $('<div class="rule-comparison"></div>').appendTo(item);
                            for (const [key, value] of [['Recorded', name ? r.original : r.recorded], ['Suggested', name ? r.name : r.base]]) {
                                const field = $('<div></div>').appendTo(comparison);
                                $('<small></small>').text(key).appendTo(field);
                                $('<span></span>').text(value).appendTo(field);
                            }
                            line(item, 'Compared with ' + r.evidence.join(' and '), 'rule-hint');
                            if (r.peer) line(item, r.peer + ' keeps ' + r.recorded + '.', 'rule-hint');
                        }
                        if (filtered.length > size) {
                            action(pager, 'Previous', () => goTo(page - 1)).prop('disabled', !page);
                            const end = Math.min(start + size, filtered.length);
                            const range = start + 1 === end ? 'SKU ' + count(end) : 'SKUs ' + count(start + 1) + '–' + count(end);
                            $('<span role="status"></span>').text(range + ' of ' + count(filtered.length)).appendTo(pager);
                            action(pager, 'Next SKUs', () => goTo(page + 1)).prop('disabled', start + size >= filtered.length);
                        }
                        update();
                    }
                    action(tools, 'Select entire group', () => { skipped.clear(); render(); });
                    action(tools, 'Clear selection', () => { rows.forEach(r => skipped.add(r.index)); render(); });
                    search.on('input', () => { term = search.val(); page = 0; render(); });
                    render();
                    content.scrollTop(lastTop);
                }
                draw();
            });
        }
        function review(family) {
            const steps = Object.entries(family.questions);
            const answers = {...family.saved};
            const fitting = family.axis_mode === 'fitting';
            const labels = {order: 'Power order', Plus: 'Plus prefix', Minus: 'Minus prefix', power: 'Power',
                first: 'First SKU block', second: 'Second SKU block'};
            function scope(key) {
                const details = $('<details class="rule-details"></details>').appendTo(content);
                const blocks = Object.keys(family.ranges || {}).length > 0;
                $('<summary></summary>').text('Included product types' + (blocks ? ' and SKU blocks' : '')).appendTo(details);
                for (const type of family.types) {
                    const range = family.ranges?.[type];
                    $('<strong></strong>').text(type).appendTo(details);
                    if (range) for (const id of ['first', 'second']) {
                        line(details, labels[id] + ' · ' + range.prefix + range[id][0] + ' – ' +
                            range.prefix + range[id][1], id === key ? 'rule-step' : 'rule-hint');
                    }
                }
            }
            function draw(i) {
                const [key, q] = steps[i];
                screen(family.title + ' · ' + labels[key]);
                line(content, 'Question ' + (i + 1) + ' of ' + steps.length + ' · ' + labels[key], 'rule-step');
                title(family.title + ' · ' + count(family.count) + ' products');
                const sample = q.sample;
                const message = key === 'power' && family.layout === 'sphere'
                    ? 'Should non-zero SPH values in this family be positive (+) or negative (−)?' : q.message;
                line(content, message);
                productContext(content, {product_context: {SKU: sample.sku, Product: sample.name, Base: sample.base, ADD: sample.add, LR: sample.lr}});
                if (key === 'first' || key === 'second') {
                    line(content, 'The same powers appear in two SKU ranges. Your answer applies to the ' +
                        key + ' range of each included type.', 'rule-hint');
                }
                const choices = $('<div class="ai-register-choices"></div>').appendTo(content);
                line(content, 'Check your original stock list. If the signs vary within this group, defer the family.', 'rule-hint');
                if (fitting) line(content, 'AXIS is set during fitting. Each order keeps its own axis. The same stock SKU covers every axis.', 'rule-hint');
                scope(key);
                if (i) action(footer, 'Previous', () => draw(i - 1));
                action(footer, 'Defer family', showList);
                const last = i === steps.length - 1;
                const next = action(footer, last ? 'Review answers' : 'Next question',
                    () => last ? requestPreview() : draw(i + 1), true).prop('disabled', !answers[key]);
                for (const [value, name] of Object.entries(q.options)) {
                    action(choices, name, function () {
                        answers[key] = value;
                        choices.find('button').attr('aria-pressed', 'false');
                        $(this).attr('aria-pressed', 'true');
                        next.prop('disabled', false);
                    }).attr('aria-pressed', String(answers[key] === value));
                }
            }
            function requestPreview() {
                post({action: 'preview', family: family.key, scope: family.scope, choices: answers}, preview => {
                    screen('Review ' + family.title);
                    line(content, 'Review registration · ' + family.title, 'rule-step');
                    title(count(preview.ready) + ' ready to register');
                    line(content, count(preview.existing) + ' already registered · ' +
                        count(preview.conflicts) + ' conflicts · ' + count(preview.invalid) + ' invalid');
                    if (preview.conflict_skus.length) line(content, 'Held for review · ' + preview.conflict_skus.join(', '), 'rule-hint');
                    for (const [i, [field, step]] of steps.entries()) {
                        const row = $('<div class="rule-summary"></div>').appendTo(content);
                        $('<span></span>').text(labels[field] + ' · ' + step.options[answers[field]]).appendTo(row);
                        if (!family.saved) action(row, 'Edit', () => draw(i)).attr('aria-label', 'Edit ' + labels[field]);
                    }
                    for (const ex of preview.examples) {
                        productContext(content, {product_context: {SKU: ex.sku, Base: ex.base, SPH: ex.sph, CYL: ex.cyl,
                            Axis: ex.axis ?? (fitting ? 'At fitting' : '—'), ADD: ex.addition ?? '—', Eye: ex.lr ?? 'Either'}});
                    }
                    if (!family.sided) line(content, 'These products will be available for either eye.', 'rule-hint');
                    scope();
                    if (!family.saved) action(footer, 'Previous', () => draw(steps.length - 1));
                    if (preview.ready) {
                        line(content, (fitting ? 'Only verified rows in these SKU blocks will be registered.'
                            : 'This saves the rule for this company and matching new products.') + ' Existing SKUs, stock and prices stay unchanged.');
                        action(footer, 'Confirm and register ' + count(preview.ready), () => {
                            post({action: 'confirm', confirmed: true, family: family.key, scope: family.scope, choices: answers, digest: preview.digest}, result => {
                                changed = true;
                                success(family.title + ' · Rule saved', count(result.registered) +
                                    ' lenses registered. SKUs unchanged.', 'Review another family');
                            });
                        }, true);
                    } else action(footer, 'All families', showList);
                });
            }
            if (family.saved) requestPreview();
            else draw(0);
        }
        load();
    }
    $(document).on('click', '[data-stock-family-rules]', stockFamilyRules);

    function guidedRegister(res, body) {
        const epoch = activeScopeEpoch;
        const url = (cfg.processingTasksUrl || mediaUrl('/processing-tasks')) + '/' +
            encodeURIComponent(res.register_task_id) + '/conversation';
        const navigation = {};
        const progress = $('<div aria-live="polite"></div>').appendTo(body);
        const controls = $('<div class="mt-3"></div>').appendTo(body);
        const error = $('<div role="alert" class="text-danger small mt-2"></div>').appendTo(body);
        let view, busy = false;
        const draftKey = ['ai-customer-answers', getWs()?.scopeHeader || '', res.register_task_id].join(':');
        let customerDraft, savedDraft;
        try { savedDraft = JSON.parse(sessionStorage.getItem(draftKey)); } catch (_) { /* Start a fresh draft. */ }
        function storeDraft(data) {
            savedDraft = data;
            try { sessionStorage.setItem(draftKey, JSON.stringify(data)); } catch (_) { /* Keep edits in memory. */ }
        }
        // Carry only this tab's edits across its own successful revisions. A split or
        // changed customer must never inherit the former customer's phone or address.
        function advanceDraft(next, invalid = []) {
            if (!savedDraft || savedDraft.revision !== view.revision) return;
            const edits = savedDraft.edits.map((entry, i) =>
                invalid.some(n => savedDraft.orders?.[i]?.includes(n)) ? null : entry);
            storeDraft({...savedDraft, revision: next.revision, edits});
            customerDraft = null;
        }
        function clearCustomerDraft() {
            customerDraft = savedDraft = null;
            try { sessionStorage.removeItem(draftKey); } catch (_) { /* Storage can be disabled. */ }
        }
        function answersFor(items, questionId) {
            const signature = JSON.stringify([questionId, items.map(item => [item.key, item.orders, item.details])]);
            if (customerDraft?.signature === signature) return customerDraft;
            const draft = {signature, index: 0, answers: new Map(), save() {
                // Retain edits only, never a copy of the whole ERP profile or extraction.
                const edits = items.map(item => {
                    const entry = draft.answers.get(item.key);
                    const original = {name: item.name, ...item.details};
                    const changed = Object.entries(entry.fields).filter(([key, value]) => value !== original[key]);
                    return {defer: entry.defer, fields: Object.fromEntries(changed)};
                });
                storeDraft({questionId, revision: view.revision, orders: items.map(item => item.orders),
                    keys: items.map(item => item.key), index: draft.index, edits});
            }};
            try {
                const previous = savedDraft;
                if (previous && previous.revision === view.revision) {
                    const currentKey = previous.keys[previous.index];
                    draft.index = previous.questionId === questionId && previous.index === previous.keys.length
                        ? items.length : Math.max(0, items.findIndex(item => item.key === currentKey));
                    items.forEach(item => {
                        const i = previous.keys.indexOf(item.key);
                        const edit = previous.edits[i];
                        if (!edit || (previous.orders && String(previous.orders[i]) !== String(item.orders))) return;
                        const fields = {name: item.name, ...item.details};
                        for (const [key, value] of Object.entries(edit.fields)) {
                            if (typeof value === 'string' && key !== 'customer_group_id') fields[key] = value;
                        }
                        draft.answers.set(item.key, {fields, defer: edit.defer === true});
                    });
                }
            } catch (_) { draft.answers.clear(); }
            return draft;
        }
        const button = (parent, label, callback, primary = false) =>
            $('<button type="button" class="btn btn-sm mr-2 mb-2"></button>')
                .addClass(primary ? 'btn-primary' : 'btn-outline-primary').text(label).on('click', callback).appendTo(parent);
        function request(endpoint, data, done, onFailure) {
            if (busy || epoch !== activeScopeEpoch) return;
            busy = true;
            error.empty();
            const locked = body.find('button:enabled, .ai-register-questions input:enabled, .ai-register-instruction textarea:enabled').prop('disabled', true);
            body.attr('aria-busy', 'true');
            $.ajax({url: endpoint, method: 'POST', headers: baseHeaders(true), data: JSON.stringify(data)})
                .always(() => {
                    busy = false;
                    locked.prop('disabled', false);
                    body.attr('aria-busy', 'false');
                })
                .done(result => { if (epoch === activeScopeEpoch) done(result); })
                .fail(xhr => {
                    if (epoch !== activeScopeEpoch) return;
                    const failure = xhr.responseJSON || {};
                    if (onFailure?.(failure)) return;
                    if (data.field === 'remember') {
                        controls.find('details[data-order-review]').filter((_, el) => el.dataset.orderReview === data.row_key)
                            .find('input[type=checkbox]').prop('disabled', false).prop('checked', !!view.checks[data.row_key]?.input?.remember);
                    }
                    error.text(Object.values(failure.errors || {}).flat()[0] || failure.message || 'Unable to refresh. Your reply is preserved.');
                    if (xhr.status === 409 && data.answer) refresh();
                    else button(error, 'Reload', () => refresh());
                });
        }
        function refresh() { request(url, {}, draw); }
        res.refreshGuided = refresh;
        const onReconnect = () => {
            if (epoch !== activeScopeEpoch || !body[0].isConnected) {
                window.removeEventListener('online', onReconnect);
                document.removeEventListener('visibilitychange', onVisibility);
                $(document).off('zolo:ai:refresh-guided-batch', onBatchRefresh);
                return;
            }
            if (view && !view.cancelled && (view.question || view.masters?.some(m => m.status === 'pending')
                || ['pending', 'approved', 'awaiting_receipt'].includes(view.procurement?.status))) {
                refresh();
            }
        };
        const onVisibility = () => {
            if (document.visibilityState === 'visible') onReconnect();
        };
        const onBatchRefresh = (_evt, targetTaskId) => {
            if (epoch !== activeScopeEpoch || !body[0].isConnected) {
                $(document).off('zolo:ai:refresh-guided-batch', onBatchRefresh);
                return;
            }
            if (!targetTaskId || targetTaskId === res.register_task_id) refresh();
        };
        window.addEventListener('online', onReconnect);
        document.addEventListener('visibilitychange', onVisibility);
        $(document).on('zolo:ai:refresh-guided-batch', onBatchRefresh);
        // Keep a custom instruction attached to its exact server question, even when
        // several questions concern the same customer or a previous answer is open.
        function otherChoice(actions, root, q, context = {}, applyCustomerDraft) {
            const trigger = $('<button type="button" class="btn btn-sm btn-outline-primary" aria-expanded="false">Other</button>').appendTo(actions);
            const panel = $('<div class="ai-register-instruction" hidden></div>').appendTo(root);
            const prompt = $('<label>What should I do for this question?</label>').appendTo(panel);
            const input = $('<textarea class="form-control" maxlength="1000" rows="2"></textarea>')
                .attr('placeholder', q.type === 'shared' ? 'For example, ' + (q.affected_rows || []).slice(0, 2)
                    .map((number, i) => 'order ' + number + ' is ' + (i ? 'Blue Optical' : 'Green Optical')).join(', ')
                    : q.type === 'customer_details' ? 'Set the phone number and city for this customer…'
                    : q.entity === 'prescription' ? 'Enter the signed value, for example −0.75'
                    : Object.keys(q.codes || {}).length ? 'Enter a displayed SKU, for example ' + Object.values(q.codes)[0]
                    : q.type === 'match' ? 'Enter a corrected customer name or confirm a displayed ID…'
                    : 'Describe the change you want…').appendTo(prompt);
            const alert = $('<div class="small text-danger" role="alert"></div>').appendTo(panel);
            input.on('input', () => alert.empty());
            function toggle(open) {
                trigger.attr('aria-expanded', String(open));
                panel.prop('hidden', !open);
                (open ? input : trigger).trigger('focus');
            }
            trigger.on('click', () => toggle(panel.prop('hidden')));
            button(panel, 'Apply instruction', () => {
                const instruction = input.val().trim();
                if (!instruction) return input.trigger('focus');
                if (instruction === q.instruction) return alert.text('This instruction is already saved.');
                alert.empty();
                const applying = $('<span role="status" class="ai-proposal-meta">Checking your instruction…</span>').appendTo(panel);
                request(url, {...context, revision: view.revision, question_id: q.id, instruction}, next => {
                    applying.remove();
                    if (applyCustomerDraft && next.customer_draft) return applyCustomerDraft(next.customer_draft);
                    const changed = next.changed_customer;
                    advanceDraft(next, changed?.orders || (['shared', 'match', 'name'].includes(q.type) ? q.affected_rows : []));
                    if (changed && savedDraft) {
                        const index = savedDraft.keys.indexOf(changed.key);
                        if (index >= 0) {
                            savedDraft.edits[index] = {fields: changed.fields, defer: false};
                            storeDraft(savedDraft);
                        }
                    }
                    draw(next);
                }, failure => {
                    applying.remove();
                    if (!failure.errors) return false;
                    alert.text(Object.values(failure.errors).flat()[0]);
                    input.trigger('focus');
                    return true;
                });
            }, true);
            button(panel, 'Cancel', () => toggle(false));
            input.on('keydown', event => {
                if (event.key === 'Escape') { event.preventDefault(); toggle(false); }
            });
            return trigger;
        }
        function wasSelected(entry, id, label) {
            if (entry.instruction) return false;
            if (entry.selected_option != null) return String(entry.selected_option) === id;
            if (entry.type === 'shared') {
                const reply = entry.answer.toLowerCase().split(' · ')[0];
                return label === 'Yes' ? ['yes', 'same', 'same customer', 'yes, same customer'].includes(reply)
                    : ['no', 'different', 'different customers'].includes(reply);
            }
            return label === entry.answer || (entry.reconstructed && entry.answer.endsWith(' #' + id));
        }
        function isStructuredOption(label, key) {
            return key !== 'none' && (String(label).includes(' · ') || String(label).length > 34);
        }
        function formatChoiceButton(btn, label) {
            const text = String(label || '');
            const parts = text.split(' · ').map(s => s.trim()).filter(Boolean);
            if (parts.length < 2) {
                btn.text(text);
                return btn;
            }
            const first = parts[0];
            let title = first;
            let idText = '';
            const idMatch = first.match(/^(.*?)\s+(#\d+)$/);
            if (idMatch) {
                title = idMatch[1];
                idText = idMatch[2];
            }
            const rest = [];
            let reason = '';
            const knownReasons = /^(?:Similar spelling|Previously approved|Exact name|Optical abbreviation|Remembered.*|Match.*)$/i;
            for (const part of parts.slice(1)) {
                const subId = part.match(/^(.*?)\s+(#\d+)$/);
                if (subId && !idText) {
                    if (subId[1]) rest.push(subId[1]);
                    idText = subId[2];
                } else if (!reason && knownReasons.test(part)) {
                    reason = part;
                } else {
                    rest.push(part);
                }
            }
            btn.addClass('ai-choice-card').empty();
            const body = $('<span class="ai-choice-card-body"></span>').appendTo(btn);
            $('<span class="ai-choice-card-title"></span>').text(title).appendTo(body);
            if (rest.length || idText) {
                const meta = $('<span class="ai-choice-card-meta"></span>').appendTo(body);
                if (rest.length) $('<span></span>').text(' ' + rest.join(' · ')).appendTo(meta);
                if (idText) $('<span class="ai-choice-id-pill"></span>').text(' ' + idText).appendTo(meta);
            }
            if (reason) {
                const strong = /^(?:Previously approved|Exact name|Remembered)/i.test(reason);
                $('<span class="ai-choice-reason-badge"></span>')
                    .addClass(strong ? 'is-strong' : 'is-hint')
                    .text(' ' + reason)
                    .appendTo(btn);
            }
            return btn;
        }
        function savedAnswer(row, entry) {
            const saved = $('<div class="ai-register-saved"></div>').appendTo(row);
            const options = Object.entries(entry.type === 'shared' ? ['Yes', 'No'] : entry.options || {});
            const hasStructured = options.some(([id, label]) => isStructuredOption(label, id));
            if (options.length || entry.instruction) {
                const choices = $('<div class="ai-register-choices" role="group"></div>')
                    .toggleClass('ai-choice-list', hasStructured)
                    .attr('aria-label', entry.message)
                    .appendTo(saved);
                let selectedLabel = null;
                for (const [id, label] of options) {
                    if (hasStructured && id === 'none') continue;
                    const same = wasSelected(entry, id, label);
                    if (same) selectedLabel = label;
                    const btn = button(choices, label, () => editAnswer(row, entry, saved, {id, label}))
                        .prop('disabled', same || !entry.editable).attr('aria-pressed', String(same));
                    if (isStructuredOption(label, id)) formatChoiceButton(btn, label);
                }
                const secondary = hasStructured ? $('<div class="ai-register-secondary-actions"></div>').appendTo(saved) : choices;
                if (hasStructured) {
                    const noneOpt = options.find(([id]) => id === 'none');
                    if (noneOpt) {
                        const [id, label] = noneOpt;
                        const same = wasSelected(entry, id, label);
                        if (same) selectedLabel = label;
                        button(secondary, label, () => editAnswer(row, entry, saved, {id, label}))
                            .prop('disabled', same || !entry.editable).attr('aria-pressed', String(same));
                    }
                }
                if (entry.instruction) selectedLabel = 'Other';
                button(secondary, 'Other', () => editAnswer(row, entry, saved, {other: true}))
                    .prop('disabled', !entry.editable).attr('aria-pressed', String(!!entry.instruction));
                if (entry.instruction) {
                    $('<div class="ai-saved-instruction"></div>').text(entry.instruction).appendTo(saved);
                } else if (!selectedLabel || (entry.type === 'shared' && !entry.reconstructed && entry.answer && entry.answer.includes(' · '))) {
                    $('<div class="ai-answer-highlight mt-2"></div>').toggleClass('is-memory', entry.source === 'answer_memory').text(entry.answer).appendTo(saved);
                }
                if (entry.editable && entry.reconstructed && entry.type === 'match') {
                    button(saved, 'Review matches', () => editAnswer(row, entry, saved)).addClass('mt-2');
                }
                return selectedLabel;
            }
            // Free-text answers and older entries may have no saved choice list.
            const reply = $('<div class="ai-register-reply"></div>').appendTo(saved);
            $('<strong class="ai-answer-highlight"></strong>').toggleClass('is-memory', entry.source === 'answer_memory').text(entry.answer).appendTo(reply);
            if (entry.editable) button(reply, 'Edit', () => editAnswer(row, entry, saved));
            return null;
        }
        savedAnswer.onForget = memoryId => {
            if (!view?.revision) return;
            request(url, {command: 'forget_memory', memory_id: memoryId, revision: view.revision}, next => draw(next));
        };
        function editAnswer(row, entry, trigger, selection) {
            const data = {command: 'revise', history_index: view.question_history.indexOf(entry), revision: view.revision};
            request(url, data, ({edit_question: q}) => {
                if (!row[0].isConnected) return;
                const editor = $('<div class="ai-register-editor"></div>').appendTo(row);
                trigger.prop('hidden', true);
                if (q.message !== entry.message) $('<div></div>').text(q.message).appendTo(editor);
                $('<div class="ai-proposal-meta mb-2"></div>').text(['shared', 'match', 'name'].includes(q.type)
                    ? 'Changing the customer resets details for the affected orders only.'
                    : 'Changing this answer may reopen later questions.').appendTo(editor);
                const choices = $('<div class="ai-register-choices"></div>').appendTo(editor);
                const status = $('<div role="alert" class="text-danger small"></div>').appendTo(editor);
                function save(value) {
                    if (!value.trim()) return status.text('Enter a replacement answer.');
                    if (!Object.keys(q.options || {}).length && value.trim() === entry.answer) return status.text('This is already your answer.');
                    request(url, {...data, question_id: q.id, value}, result => {
                        advanceDraft(result, ['shared', 'name', 'match'].includes(q.type) ? entry.affected_rows : []);
                        draw(result);
                    }, failure => {
                        if (!failure.errors) return false;
                        status.text(Object.values(failure.errors).flat()[0]);
                        return true;
                    });
                }
                const options = Object.entries(q.options || {});
                // Revalidate the saved choice against the current scoped options before applying it.
                if (selection?.id != null && q.options?.[selection.id] === selection.label) {
                    editor.remove();
                    trigger.prop('hidden', false);
                    status.appendTo(row);
                    return save(q.type === 'shared' ? selection.label : selection.id);
                }
                if (selection?.id != null) status.text('The choices changed. Select an available answer.');
                if (options.length) {
                    const editStructured = options.some(([id, label]) => isStructuredOption(label, id));
                    if (editStructured) choices.addClass('ai-choice-list');
                    const editSecondary = editStructured ? $('<div class="ai-register-secondary-actions"></div>').insertAfter(choices) : choices;
                    for (const [id, label] of options) {
                        const value = q.type === 'shared' ? label : id;
                        const same = !selection?.other && wasSelected(entry, id, label);
                        const target = editStructured && id === 'none' ? editSecondary : choices;
                        const btn = button(target, label, () => save(value)).prop('disabled', same).attr('aria-pressed', String(same));
                        if (editStructured && isStructuredOption(label, id)) formatChoiceButton(btn, label);
                    }
                    const other = otherChoice(editSecondary, editor, {...q, instruction: entry.instruction}, {history_index: data.history_index});
                    if (selection?.other) {
                        editor.find('textarea').val(entry.instruction || '');
                        other.trigger('click');
                    }
                    button(editor, 'Cancel edit', () => {
                        editor.remove();
                        trigger.prop('hidden', false).trigger('focus');
                    });
                    if (!selection?.other) choices.children(':enabled').first().trigger('focus');
                    return;
                } else {
                    const input = $('<input class="form-control form-control-sm mb-2" maxlength="250" aria-label="Replacement answer">')
                        .val(entry.answer).appendTo(choices);
                    button(choices, 'Save answer', () => save(input.val()), true);
                    input.on('keydown', event => {
                        if (event.key === 'Enter') { event.preventDefault(); save(input.val()); }
                    });
                }
                const other = otherChoice(choices, editor, {...q, instruction: entry.instruction}, {history_index: data.history_index});
                if (selection?.other) {
                    editor.find('textarea').val(entry.instruction || '');
                    other.trigger('click');
                }
                button(editor, 'Cancel edit', () => {
                    editor.remove();
                    trigger.prop('hidden', false).trigger('focus');
                });
                if (!selection?.other) choices.children(':enabled').first().trigger('focus');
            });
        }
        function respond(answer, accepted) {
            if (!view?.question) return;
            const question = view.question;
            request(url, {answer, revision: view.revision, question_id: question.id}, next => {
                accepted?.();
                advanceDraft(next);
                draw(next);
            });
        }
        function draw(next) {
            const openReview = controls.find('details[data-order-review][open]').map((_, el) => el.dataset.orderReview).get();
            view = next;
            res.guidedView = view;
            if (guidedReply?.root.closest('.ai-decision-card')[0] === body.parent()[0]) guidedReply = null;
            progress.empty();
            controls.empty();
            const all = Object.entries(view.checks || {});
            const ready = all.filter(([, check]) => check.check);
            const transactions = Object.entries(view.transactions || {});
            if (res.resumable_batch_task_id) {
                $('<div class="alert alert-warning py-2 px-3 small mb-2"></div>')
                    .text('An active batch already exists for this sheet (' + res.resumable_batch_task_id.slice(0, 8) + '). Review it before creating duplicates.')
                    .appendTo(progress);
            }
            const linked = (view.masters || []).filter(m => m.resource_id && m.orders?.length > 1);
            const intro = linked.length
                ? linked.map(m => 'I linked ' + m.preview.name + ' to orders ' + m.orders.join(', ') + '.').join(' ')
                : 'I found ' + view.total + (view.total === 1 ? ' order.' : ' orders.');
            $('<p class="ai-guided-intro"></p>').text(intro).appendTo(progress);
            const summary = view.summary || {};
            if (summary.original_goal_status === 'waiting_for_fulfilment') {
                $('<div class="alert alert-info py-2 px-3 small mb-3" role="status"></div>')
                    .text((view.goal === 'sales_order' ? 'Sales order' : 'Invoice') + ' is waiting for lab fulfilment. Quality checks and dispatch are separate steps.')
                    .appendTo(progress);
            }
            const hasOutcomes = summary.counts && Object.keys(summary.counts).length > 0;
            if (hasOutcomes) {
                const labels = {ready: 'ready for review', blocked: 'waiting for details', prepared: 'prepared for approval',
                    approved: 'approved', persisted: 'saved', requires_reconciliation: 'need verification',
                    waiting_for_fulfilment: 'waiting for fulfilment', deferred: 'on hold', failed: 'failed', paused: 'paused', cancelled: 'cancelled'};
                $('<p class="small" role="status"></p>').text(Object.entries(summary.counts)
                    .map(([status, count]) => count + ' ' + (labels[status] || status)).join(' · ')).appendTo(progress);
            }
            const extractedCount = summary.extracted ?? view.total;
            const resolvedCount = summary.resolved ?? view.resolved;
            const validatedCount = summary.validated ?? (ready.length + transactions.length);
            const preparedCount = summary.proposals_prepared ?? transactions.filter(([, item]) => !item.receipt && (item.status === 'pending' || item.status === 'approved')).length;
            const createdCount = summary.records_created ?? transactions.filter(([, item]) => item.receipt).length;

            const completedMasters = view.masters.filter(item => item.status === 'completed' && item.resource_id).length;
            const pendingMasters = view.masters.filter(item => item.status === 'pending').length;
            const totalCreated = createdCount + completedMasters + (view.procurement?.order_id ? 1 : 0);
            const totalPending = preparedCount + pendingMasters + (view.procurement?.status === 'pending' ? 1 : 0);

            // 2x2 KPI summary grid matching clean conversation-first reference layout
            const kpiGrid = $('<div class="ai-guided-kpi-grid"></div>').appendTo(progress);
            const pending = (summary.pending_duplicate_confirmation || 0) + (summary.pending_customer_matches || 0);
            const dupConfirmSub = [pending ? pending + ' need confirmation' : '',
                summary.unmatched_customers ? summary.unmatched_customers + ' unmatched' : ''].filter(Boolean).join(' · ');
            const kpis = [
                ['Orders extracted', extractedCount, extractedCount > 0, ''],
                ['Customer matches', resolvedCount, resolvedCount > 0, dupConfirmSub],
                ['Orders validated', validatedCount, validatedCount > 0, ''],
                [totalCreated > 0 ? 'Records created' : 'Proposals ready', totalCreated || totalPending, totalCreated + totalPending > 0, ''],
            ];
            for (const [label, val, positive, subnote] of kpis) {
                const tile = $('<div class="ai-guided-kpi-tile"></div>').appendTo(kpiGrid);
                $('<div class="ai-guided-kpi-label"></div>').text(label).appendTo(tile);
                $('<div class="ai-guided-kpi-value"></div>').toggleClass('is-positive', !!positive).text(String(val)).appendTo(tile);
                if (subnote) {
                    $('<div class="ai-kpi-subnote"></div>').text(subnote).appendTo(tile);
                }
            }

            if (!hasOutcomes && (summary.deferred > 0 || summary.exceptions > 0 || summary.waiting > 0)) {
                const metaRow = $('<div class="d-flex flex-wrap mb-2"></div>').appendTo(progress);
                if ((summary.waiting || 0) > 0) $('<span class="badge badge-light mr-2 mb-1"></span>').text('Waiting: ' + summary.waiting).appendTo(metaRow);
                if ((summary.deferred || 0) > 0) $('<span class="badge badge-secondary mr-2 mb-1"></span>').text('Deferred: ' + summary.deferred).appendTo(metaRow);
                if ((summary.exceptions || 0) > 0) $('<span class="badge badge-danger mr-2 mb-1"></span>').text('Exceptions: ' + summary.exceptions).appendTo(metaRow);
            }

            // Clean milestone card with plum progress bar and circular checks
            const stages = {
                extraction: 'Check duplicates and unclear entries',
                customer_matching: 'Match existing customers',
                customer_details: 'Review new customers',
                customer_approval: 'Customer approval',
                products: 'Products and fulfilment',
                product_approval: 'Product approval',
            };
            const milestones = [
                ['Check extracted orders', extractedCount > 0 && view.stage !== 'extraction'],
                ['Match or create customers', resolvedCount >= view.total && view.total > 0],
                ['Match or create products', validatedCount >= view.total && view.total > 0],
                ['Stock and price validation', validatedCount >= view.total && view.total > 0],
                ['Transaction preparation', (preparedCount + createdCount) > 0],
            ];
            const achieved = milestones.filter(([, done]) => done).length;
            const planCard = $('<div class="ai-plan-card"></div>').appendTo(progress);
            $('<h3 class="ai-plan-card-title"></h3>').text('Order processing').appendTo(planCard);
            const track = $('<div class="ai-progress-track" role="progressbar" aria-label="Order processing progress"></div>')
                .attr({'aria-valuemin': 0, 'aria-valuemax': milestones.length, 'aria-valuenow': achieved}).appendTo(planCard);
            $('<span class="ai-progress-fill"></span>').css('width', Math.max(10, Math.round((achieved / milestones.length) * 100)) + '%').appendTo(track);
            const stepList = $('<ul class="ai-step-list"></ul>').appendTo(planCard);
            for (const [label, done] of milestones) {
                const li = $('<li class="ai-step-row"></li>').toggleClass('is-pending', !done).appendTo(stepList);
                $('<span aria-hidden="true"></span>').addClass(done ? 'ai-step-check' : 'ai-step-dot').text(done ? '✓' : '').appendTo(li);
                $('<span></span>').text(label).appendTo(li);
            }
            const footerLinks = $('<div class="ai-card-footer-links"></div>').appendTo(planCard);
            const leftLinks = $('<div class="d-flex flex-wrap align-items-center"></div>').appendTo(footerLinks);
            $('<button type="button" class="ai-card-link-btn mr-3"></button>')
                .html('<i class="dripicons-view-list" aria-hidden="true"></i> Review orders')
                .on('click', () => res.openDesk?.()).appendTo(leftLinks);
            $('<button type="button" class="ai-card-link-btn text-muted mr-3"></button>')
                .text('Refresh').on('click', () => refresh()).appendTo(leftLinks);
            if (!view.cancelled) {
                if (view.deferred) {
                    $('<button type="button" class="ai-card-link-btn mr-3"></button>')
                        .text('Resume deferred').on('click', () => request(url, {command: 'resume', revision: view.revision}, draw)).appendTo(leftLinks);
                }
                $('<button type="button" class="ai-card-link-btn text-muted"></button>')
                    .text('Cancel pending work').on('click', () => {
                        if (window.confirm('Cancel pending work and withdraw outstanding proposals? Committed records will remain.')) {
                            request(url, {command: 'cancel', revision: view.revision}, draw);
                        }
                    }).appendTo(leftLinks);
            }
            if (res.media?.preview_url) {
                $('<a class="ai-card-link-btn" target="_blank" rel="noopener">View original</a>').attr('href', res.media.preview_url).appendTo(footerLinks);
            }
            if (view.cancelled) {
                $('<p class="small text-muted mt-2 mb-0">Batch cancelled. Existing ERP records are unchanged.</p>').appendTo(planCard);
            }

            const prefillChat = text => {
                const input = $('#chat-input');
                if (input.length) {
                    input.val(text).trigger('focus');
                }
            };
            const formatEyeSummary = values => {
                if (!Array.isArray(values) || !values.some(v => v !== null && v !== undefined && String(v).trim() !== '')) {
                    return '—';
                }
                return ['SPH', 'CYL', 'AX', 'ADD']
                    .map((lbl, idx) => values[idx] !== null && values[idx] !== undefined && String(values[idx]).trim() !== '' ? String(values[idx]) : '·')
                    .join(' / ');
            };

            const extractedOrders = Array.isArray(view.extracted_orders) ? view.extracted_orders : [];
            if (extractedOrders.length) {
                const tableCard = $('<details class="ai-proposal-list-card ai-orders-review-card"></details>')
                    .prop('open', extractedOrders.length <= 12)
                    .appendTo(progress);
                $('<summary></summary>')
                    .text('Extracted orders (' + extractedOrders.length + ')')
                    .appendTo(tableCard);
                const tblWrap = $('<div class="table-responsive mt-2"></div>').appendTo(tableCard);
                const tbl = $('<table class="table table-sm mb-0 ai-orders-review-table"></table>').appendTo(tblWrap);
                const thead = $('<thead></thead>').appendTo(tbl);
                const hrow = $('<tr></tr>').appendTo(thead);
                ['#', 'Ord', 'Customer', 'Lens / Finish', 'RE (SPH/CYL/AX/ADD)', 'LE (SPH/CYL/AX/ADD)', 'Qty', 'Remark', 'Status']
                    .forEach(col => $('<th></th>').text(col).appendTo(hrow));
                const tbody = $('<tbody></tbody>').appendTo(tbl);
                const statusBadges = {
                    created: ['badge-success', 'Created'],
                    prepared: ['badge-primary', 'Proposed'],
                    validated: ['badge-success', 'Validated'],
                    linked: ['badge-info', 'Matched'],
                    duplicate_check: ['badge-warning', 'Duplicate check'],
                    needs_confirmation: ['badge-warning', 'Confirm customer'],
                    needs_details: ['badge-secondary', 'Needs details'],
                    deferred: ['badge-light', 'Deferred'],
                    pending: ['badge-light', 'Pending'],
                };
                for (const ord of extractedOrders) {
                    const uncertain = new Set(Array.isArray(ord.uncertain_fields) ? ord.uncertain_fields : []);
                    const row = view.rows?.[ord.row_key];
                    for (const field of Object.keys(row?.verified_source || {})) uncertain.delete(field);
                    if (row?.corrected_name || row?.customer_id) uncertain.delete('customer');
                    const hasWarn = Array.isArray(ord.rx_warnings) && ord.rx_warnings.length > 0;
                    const tr = $('<tr></tr>').toggleClass('ai-row-has-warning', hasWarn).appendTo(tbody);
                    $('<td></td>').text(String(ord.index + 1)).appendTo(tr);
                    $('<td></td>').text(ord.no || '—').appendTo(tr);

                    const custTd = $('<td></td>').toggleClass('ai-cell-uncertain', uncertain.has('customer')).appendTo(tr);
                    $('<div class="ai-order-cust-name"></div>').text(ord.customer || '—').appendTo(custTd);
                    if (ord.ocr_customer && ord.customer && ord.ocr_customer !== ord.customer) {
                        $('<div class="ai-proposal-meta"></div>').text('OCR: ' + ord.ocr_customer).appendTo(custTd);
                    }
                    if (ord.linked_customer && ord.linked_customer !== ord.customer) {
                        $('<div class="ai-proposal-meta"></div>').text('Linked · ' + ord.linked_customer + ' #' + ord.customer_id).appendTo(custTd);
                    }
                    const topSug = Array.isArray(ord.suggestions) && ord.suggestions.length ? ord.suggestions[0] : null;
                    if (topSug && !view.cancelled) {
                        const active = view.question?.type === 'match' && view.question.affected_rows?.includes(ord.index + 1);
                        const label = [topSug.name, topSug.city, '#' + topSug.id].filter(Boolean).join(' · ');
                        if (active && view.question.affected_rows.length === 1 && view.question.options[topSug.id]) {
                            button(custTd, 'Link ' + label, () => respond(String(topSug.id))).attr('title', topSug.reason);
                        } else {
                            $('<div class="ai-proposal-meta"></div>').text('Suggested · ' + label).appendTo(custTd);
                        }
                    }

                    const lensTd = $('<td></td>')
                        .toggleClass('ai-cell-uncertain', uncertain.has('type') || uncertain.has('finish'))
                        .appendTo(tr);
                    $('<div></div>').text(ord.type || '—').appendTo(lensTd);
                    if (ord.type_choice?.name) {
                        $('<div class="ai-proposal-meta"></div>').text('Confirmed · ' + ord.type_choice.name).appendTo(lensTd);
                    }
                    if (ord.finish) {
                        $('<div class="ai-proposal-meta"></div>').text(ord.finish).appendTo(lensTd);
                    }

                    for (const eye of ['RE', 'LE']) {
                        const saved = view.rows?.[ord.row_key]?.eyes?.[eye] || {};
                        const unresolved = uncertain.has(eye) || ['sph', 'cyl', 'axis', 'add'].some(key =>
                            uncertain.has(eye + '.' + key) && saved[key === 'add' ? 'addition' : key] == null);
                        const cell = $('<td class="ai-rx-cell"></td>').toggleClass('ai-cell-uncertain', unresolved)
                            .text(formatEyeSummary(ord[eye])).appendTo(tr);
                        const verified = ['sph', 'cyl', 'axis', 'addition'].filter(key => saved[key] != null)
                            .map(key => key.toUpperCase() + ' ' + saved[key]);
                        if (verified.length) $('<div class="ai-proposal-meta"></div>').text('Confirmed · ' + verified.join(' · ')).appendTo(cell);
                        const code = view.checks?.[ord.row_key]?.product_codes?.[eye];
                        if (code) $('<div class="ai-proposal-meta"></div>').text('SKU ' + code).appendTo(cell);
                    }
                    $('<td></td>').toggleClass('ai-cell-uncertain', uncertain.has('qty')).text(ord.qty || '—').appendTo(tr);
                    $('<td></td>').toggleClass('ai-cell-uncertain', uncertain.has('remark')).text(ord.remark || '—').appendTo(tr);

                    const statusTd = $('<td></td>').appendTo(tr);
                    const meta = statusBadges[ord.status] || ['badge-light', ord.status || 'Pending'];
                    $('<span class="badge"></span>').addClass(meta[0]).text(meta[1]).appendTo(statusTd);
                    if (hasWarn) {
                        $('<div class="ai-rx-warning-note"></div>')
                            .attr('title', ord.rx_warnings.join(' · '))
                            .append($('<i class="dripicons-warning" aria-hidden="true"></i>'))
                            .append($('<span></span>').text(' ' + ord.rx_warnings.length + ' check' + (ord.rx_warnings.length > 1 ? 's' : '')))
                            .appendTo(statusTd);
                    }
                }
            }

            const q = view.question;
            const sharedCustomers = Array.isArray(view.shared_customers) ? view.shared_customers : [];
            if (sharedCustomers.some(item => item.status === 'pending_confirmation')) {
                const dupCard = $('<div class="ai-proposal-list-card ai-duplicate-customers-card"></div>').appendTo(progress);
                $('<h4 class="ai-proposal-list-title"></h4>')
                    .text('Duplicate customer check (' + sharedCustomers.length + ')')
                    .appendTo(dupCard);
                for (const item of sharedCustomers) {
                    const isActiveDup = q && q.type === 'shared' && q.key === item.key;
                    const row = $('<div class="ai-proposal-row"></div>').toggleClass('ai-row-active', !!isActiveDup).appendTo(dupCard);
                    const left = $('<div class="d-flex flex-column"></div>').appendTo(row);
                    $('<span class="ai-proposal-name"></span>')
                        .append($('<i class="dripicons-user text-muted" aria-hidden="true"></i>'))
                        .append($('<span></span>').text(item.name || 'Customer'))
                        .appendTo(left);
                    const orderList = Array.isArray(item.orders) ? item.orders : [];
                    const metaWrap = $('<span class="ai-proposal-meta"></span>')
                        .text('Orders ' + orderList.join(', ') + ' · ' + orderList.length + ' orders')
                        .appendTo(left);
                    if (item.db_match_name && item.status === 'pending_confirmation') {
                        $('<span class="badge badge-info ml-2"></span>')
                            .text('Matches ERP: ' + item.db_match_name)
                            .appendTo(metaWrap);
                    }
                    const badgeMeta = item.status === 'linked'
                        ? ['badge-success', 'Linked · Customer #' + item.resource_id]
                        : item.status === 'confirmed'
                            ? ['badge-success', 'Merged · Same customer']
                            : item.status === 'deferred'
                                ? ['badge-secondary', 'Deferred']
                                : ['badge-warning', 'Confirm if same customer'];
                    const right = $('<div class="d-flex flex-wrap align-items-center"></div>').appendTo(row);
                    if (isActiveDup) {
                        $('<span class="ai-proposal-meta mr-2">Active below ↓</span>').appendTo(right);
                    }
                    $('<span class="badge"></span>').addClass(badgeMeta[0]).text(badgeMeta[1]).appendTo(right);
                }
            }
            const askCustomers = q?.type === 'customer_details' && view.missing_customers?.length
                && view.missing_customers.every(item => item.key && item.orders?.length);
            if (view.cancelled || (!askCustomers && !view.question_history?.some(entry => entry.editable))) clearCustomerDraft();
            if (!askCustomers && view.missing?.length && (!view.stage || q?.type === 'masters')) {
                const missingItems = Array.isArray(view.missing_customers) && view.missing_customers.length
                    ? view.missing_customers
                    : view.missing.map(name => ({name, orders: []}));
                const list = $('<details class="ai-proposal-list-card ai-missing-customers-card" open></details>').appendTo(progress);
                $('<summary></summary>').text('Customers needing details (' + missingItems.length + ')').appendTo(list);
                const tblWrap = $('<div class="table-responsive mt-2"></div>').appendTo(list);
                const tbl = $('<table class="table table-sm mb-0 ai-missing-customers-table"></table>').appendTo(tblWrap);
                const thead = $('<thead></thead>').appendTo(tbl);
                const hrow = $('<tr></tr>').appendTo(thead);
                ['Customer (OCR)', 'Orders', 'Details needed', 'Action']
                    .forEach(col => $('<th></th>').text(col).appendTo(hrow));
                const tbody = $('<tbody></tbody>').appendTo(tbl);
                for (const item of missingItems) {
                    const tr = $('<tr></tr>').appendTo(tbody);
                    $('<td class="ai-order-cust-name"></td>').text(item.name || '').appendTo(tr);

                    const orderList = Array.isArray(item.orders) ? item.orders : [];
                    const ordTd = $('<td></td>').appendTo(tr);
                    if (orderList.length) {
                        const isShared = orderList.length > 1;
                        $('<span class="badge"></span>')
                            .addClass(isShared ? 'badge-info' : 'badge-light')
                            .text('Orders ' + orderList.join(', ') + (isShared ? ' (shared)' : ''))
                            .appendTo(ordTd);
                    } else {
                        ordTd.text('—');
                    }

                    const detailsTd = $('<td class="small"></td>').appendTo(tr);
                    if (item.remembered_details?.fields) {
                        $('<span class="ai-memory-pill mb-1">Memory ready</span>').appendTo(detailsTd);
                    }
                    if (item.readiness) {
                        const reqLabels = String(item.readiness.next_action || '')
                            .replace(/^Provide\s+/i, '').replace(/\.$/, '')
                            .split(',').map(s => s.trim()).filter(Boolean);
                        if (reqLabels.length > 2) {
                            const chips = $('<div class="ai-missing-chips"></div>').appendTo(detailsTd);
                            for (const lbl of reqLabels.slice(0, 5)) {
                                $('<span class="ai-missing-chip"></span>').text(lbl).appendTo(chips);
                            }
                            if (reqLabels.length > 5) {
                                $('<span class="ai-missing-chip is-optional"></span>')
                                    .attr('title', reqLabels.slice(5).join(', '))
                                    .text('+' + (reqLabels.length - 5) + ' more')
                                    .appendTo(chips);
                            }
                        } else {
                            $('<div class="text-muted"></div>').text(item.readiness.next_action).appendTo(detailsTd);
                        }
                        if (Array.isArray(item.readiness.missing_optional_labels) && item.readiness.missing_optional_labels.length) {
                            $('<div class="ai-proposal-meta mt-1"></div>')
                                .text('Optional: ' + item.readiness.missing_optional_labels.join(', '))
                                .appendTo(detailsTd);
                        }
                    } else {
                        detailsTd.text('—');
                    }

                    const actTd = $('<td class="ai-missing-actions"></td>').appendTo(tr);
                    if (!view.cancelled) {
                        $('<button type="button" class="btn btn-outline-secondary btn-sm ai-guided-pill-btn mb-1"></button>')
                            .text('Fix name')
                            .on('click', () => prefillChat('Rename ' + (item.name || '') + ' to '))
                            .appendTo(actTd);
                    }
                }
            }
            if (stages[view.stage] && !(view.stage === 'products' && !view.question && !ready.length)) {
                const stage = $('<div class="mb-2" role="status"></div>').appendTo(controls);
                $('<strong></strong>').text(stages[view.stage]).appendTo(stage);
                const next = {
                    extraction: 'Customer matching comes next.',
                    customer_matching: 'Only unmatched customers will need details.',
                    customer_details: 'Review one customer at a time. Products follow customer approval.',
                    customer_approval: 'Products follow once all customers are resolved or deferred.',
                }[view.stage];
                if (next) $('<div class="ai-proposal-meta"></div>').text(next).appendTo(stage);
            }
            const questionPanel = registerQuestions(controls, view, navigation, savedAnswer);
            if (askCustomers) {
                const items = q.key ? view.missing_customers.filter(item => item.key === q.key) : view.missing_customers;
                if (q.key && !items.length) return error.text('The customer list changed. Refresh the register.');
                if (q.key) {
                    const remaining = view.missing_customers.length - 1;
                    if (remaining) $('<p class="ai-proposal-meta"></p>').text(remaining + ' more to review after this customer.').appendTo(questionPanel);
                    const issues = Object.values(items[0].readiness?.invalid_fields || {});
                    if (issues.length) $('<p class="text-danger" role="alert"></p>').text(issues.join(' ')).appendTo(questionPanel);
                }
                customerDraft = answersFor(items, q.id);
                const addOther = (actions, panel, item, done) => otherChoice(actions, panel, q, {customer_key: item.key}, done);
                customerQuestions(questionPanel, items, customerDraft, addOther, (answers, correction) => {
                    request(url, {customer_answers: answers, revision: view.revision, question_id: q.id}, result => {
                        clearCustomerDraft();
                        draw(result);
                    }, failure => {
                        const key = Object.keys(failure.errors || {}).find(k => /^customer_answers\.\d+/.test(k));
                        if (!key) return false;
                        correction(Number(key.split('.')[1]), failure.errors[key][0]);
                        return true;
                    });
                });
            } else if (q) {
                const block = $('<section class="ai-guided-question" aria-label="Next question"></section>').appendTo(questionPanel);
                if (q.type === 'shared') {
                    $('<div class="mb-1"></div>')
                        .append($('<span class="badge badge-warning">Duplicate customer check</span>'))
                        .appendTo(block);
                }
                $('<p class="ai-guided-question-text"></p>').text(q.message).appendTo(block);
                productContext(block, q);
                if (q.affected_rows?.length || q.reason) {
                    const detailsText = [
                        !q.product_context && q.affected_rows?.length ? 'Affected orders: ' + q.affected_rows.join(', ') : '',
                        q.reason || '',
                    ].filter(Boolean).join(' · ');
                    $('<p class="small text-muted mb-2"></p>').text(detailsText).appendTo(block);
                }
                const options = Object.entries(q.options || {});
                const structured = options.some(([key, label]) => isStructuredOption(label, key)) && !q.codes;
                const choices = $('<div class="ai-register-choices"></div>')
                    .toggleClass('ai-choice-list', structured)
                    .appendTo(block);
                const secondaryOptions = [];
                options.forEach(([key, label]) => {
                    if (q.sku_entry && (key === 'search' || Object.hasOwn(q.route_options || {}, key))) return;
                    if (structured && key === 'none') {
                        secondaryOptions.push([key, label]);
                        return;
                    }
                    const value = (q.type === 'fulfilment' || q.type === 'match' || q.field === 'product_type' || q.product_context) ? key : label;
                    const choice = button(choices, label, () => respond(value));
                    const code = q.codes?.[key];
                    if (code && label.startsWith(code + ' · ')) {
                        choice.addClass('ai-product-option').empty();
                        $('<strong></strong>').text(code).appendTo(choice);
                        $('<span></span>').text(label.slice(code.length + 3)).appendTo(choice);
                    } else if (structured) {
                        formatChoiceButton(choice, label);
                    }
                });
                const actionRow = structured ? $('<div class="ai-register-secondary-actions"></div>').appendTo(block) : choices;
                secondaryOptions.forEach(([key, label]) => {
                    const value = (q.type === 'fulfilment' || q.type === 'match' || q.field === 'product_type' || q.product_context) ? key : label;
                    button(actionRow, label, () => respond(value));
                });
                if (q.sku_entry) {
                    const entry = $('<div class="d-flex align-items-center mt-2 mb-2"></div>').appendTo(block);
                    const field = $('<input class="form-control mr-2" type="text" maxlength="80" required autocomplete="off">')
                        .attr({'aria-label': 'SKU or product family', placeholder: 'Enter SKU or search by family'})
                        .css({minWidth: 0, maxWidth: '28rem'}).appendTo(entry);
                    const submit = () => {
                        field.val(field.val().trim());
                        if (field[0].reportValidity()) respond('sku:' + field.val());
                    };
                    button(entry, 'Use SKU', submit, true).removeClass('mb-2').addClass('text-nowrap');
                    field.on('keydown', event => {
                        if (event.key === 'Enter') { event.preventDefault(); submit(); }
                    });
                    const routes = Object.entries(q.route_options || {});
                    if (routes.length) {
                        const details = $('<details class="mb-2"></details>').appendTo(block);
                        $('<summary class="text-primary"></summary>').text('Choose fulfilment manually').appendTo(details);
                        $('<p class="small text-muted mb-1 mt-2"></p>').text('Set a default for orders without a fulfilment route.').appendTo(details);
                        const manual = $('<div class="ai-register-choices mt-2"></div>').appendTo(details);
                        for (const [key, label] of routes) button(manual, label, () => respond(key));
                    }
                }
                if (!q.sku_entry && !options.length && q.type === 'detail') {
                    const [label, max] = ({
                        'family.name': ['Product family name', 120], 'family.code': ['SKU / product code', 40],
                        'family.hsn_code': ['HSN code', 20], query: ['SKU or product family', 80],
                        type: ['Product type', 80], remark: ['Order remark', 250], axis: ['Axis', 3], addition: ['Addition', 8],
                        finish: ['Lens finish', 80], qty: ['Quantity', 12], rate: ['Selling rate', 14],
                        sph: ['Signed SPH', 8], cyl: ['Signed CYL', 8], date: ['Business date', 10],
                    })[q.field?.startsWith('family.') ? q.field : q.field?.split('.').pop()] || ['Your answer', 120];
                    const field = $('<input class="form-control" required>').attr({
                        'aria-label': label, placeholder: label, maxlength: max, type: q.field === 'date' ? 'date' : 'text',
                    }).insertBefore(choices);
                    const send = () => {
                        field.val(field.val().trim());
                        if (field[0].reportValidity()) respond(field.val());
                    };
                    button(choices, 'Next →', send);
                    field.on('keydown', event => {
                        if (event.key === 'Enter') { event.preventDefault(); send(); }
                    });
                }
                if (!options.length && q.type === 'name') {
                    const field = $('<input class="form-control form-control-sm" aria-label="Customer name" maxlength="120" placeholder="Enter customer name">').insertBefore(choices);
                    button(choices, 'Next →', () => field.val().trim() && respond(field.val().trim()), true);
                }
                if (!q.sku_entry && !q.conflict && q.entity !== 'source') otherChoice(actionRow, block, q);
                if (cfg.canEditStockRules && /^(RE|LE)\.(sku|route|identity|query)$/.test(q.field || '')) {
                    $('<button type="button" class="btn btn-link btn-sm mt-2" data-stock-family-rules>Product family rules</button>').appendTo(block);
                }
                if (['shared', 'masters', 'match', 'name', 'customer_details'].includes(q.type) || q.field === 'product_type' || q.product_context) {
                    $('<button type="button" class="btn btn-link btn-sm px-0 mt-1">Defer</button>').on('click', () => respond('defer')).appendTo(block);
                }
                const typedSku = message => q.sku_entry && Object.values(q.codes || {}).some(code =>
                    String(code).toLowerCase() === message.trim().toLowerCase());
                bindQuestion(block, (message, done) => respond(typedSku(message) ? 'sku:' + message.trim() : message, done), message => {
                    if (typedSku(message)) return true;
                    if (/^(?:show|list|report|explain|what|how|where|receivables|payables|stock\s+summary|trial\s+balance|balance\s+sheet|profit)/i.test(message)) return false;
                    if (q.entity === 'prescription' && /^(?:[+−＋－-]\s*\d{1,4}(?:\.\d{1,2})?|0+(?:\.00?)?|pl(?:ano)?)$/i.test(message)) return true;
                    if (view.question.type === 'shortage') return /^[\p{L}\d .&_-]{1,100}$/u.test(message);
                    return /^(yes|no|same( customer)?|different( customers)?|skip|defer|(yes, )?use the default customer group|yes, same customer)[.!]?$/i.test(message)
                        || options.some(([key, label]) => message === key || message.toLowerCase() === label.toLowerCase())
                        || (!options.length && /^[+-]?\d[\d.-]*$/.test(message));
                });
            }
            const canApprove = view.can_approve !== false;
            if (view.notice) $('<p class="small text-muted"></p>').text(view.notice).appendTo(controls);
            if (view.masters.length) {
                const masterCard = $('<div class="ai-proposal-list-card"></div>').appendTo(controls);
                const heading = completedMasters === view.masters.length ? 'Created records' : 'Master records for review';
                $('<h4 class="ai-proposal-list-title"></h4>').text(heading).appendTo(masterCard);
                for (const master of view.masters) {
                    const row = $('<div class="ai-proposal-row"></div>').appendTo(masterCard);
                    const entityLabel = master.entity === 'product' ? 'Product #' : 'Customer #';
                    const left = $('<div class="d-flex flex-column"></div>').appendTo(row);
                    $('<span class="ai-proposal-name"></span>')
                        .append($('<i class="text-muted" aria-hidden="true"></i>').addClass(master.entity === 'product' ? 'dripicons-box' : 'dripicons-user'))
                        .append($('<span></span>').text(master.preview.name))
                        .appendTo(left);
                    $('<span class="ai-proposal-meta"></span>').text([
                        master.orders?.length ? 'Orders ' + master.orders.join(', ') : '',
                        master.entity === 'product' && master.preview.code ? 'SKU ' + master.preview.code : '',
                        master.preview.tax_category || '', master.preview.hsn_code ? 'HSN ' + master.preview.hsn_code : '',
                        master.preview.phone_number || '',
                        master.preview.customer_group_id ? 'Group #' + master.preview.customer_group_id : '',
                        master.resource_id ? entityLabel + master.resource_id : '',
                    ].filter(Boolean).join(' · ')).appendTo(left);
                    if (master.status === 'pending' && master.entity === 'customer' && master.missing_details) {
                        $('<span class="ai-proposal-meta text-warning"></span>')
                            .text('Optional details · ' + master.missing_details)
                            .appendTo(left);
                    }
                    const right = $('<div class="d-flex flex-wrap align-items-center"></div>').appendTo(row);
                    if (master.resource_id && master.entity !== 'product') {
                        $('<a class="ai-card-link-btn mr-2" target="_blank" rel="noopener">View / Edit customer ↗</a>')
                            .attr('href', '/customer/' + encodeURIComponent(master.resource_id) + '/edit')
                            .appendTo(right);
                    }
                    if (master.status !== 'pending' || view.cancelled) {
                        $('<span class="ai-proposal-meta"></span>').text(master.status === 'completed' ? 'Created' : master.status).appendTo(right);
                        continue;
                    }
                    if (view.stage && master.id !== view.review_proposal_id) {
                        $('<span class="ai-proposal-meta">Awaiting review</span>').appendTo(right);
                        continue;
                    }
                    if (!canApprove) {
                        $('<span class="badge badge-warning">Pending authorized approver</span>').appendTo(right);
                        continue;
                    }
                    $('<span class="ai-proposal-meta mr-2">Proposed</span>').appendTo(right);
                    const decide = choice => request(resolveAiBaseUrl() + '/proposals/' + encodeURIComponent(master.id) + '/' + choice,
                        {expected_version: master.version}, refresh);
                    button(right, master.entity === 'product' ? 'Approve and create product' : 'Approve and create customer', () => decide('approve'), true).addClass('ai-guided-pill-btn mb-0');
                    button(right, 'Reject', () => decide('reject')).addClass('ai-guided-pill-btn mb-0 mr-0');
                }
            }
            const po = view.procurement;
            if (po) {
                const card = $('<section class="ai-proposal-list-card"></section>').appendTo(controls);
                $('<h4 class="ai-proposal-list-title">Purchase order for shortage</h4>').appendTo(card);
                if (po.supplier) {
                    $('<strong></strong>').text([po.supplier, po.warehouse, po.date, po.terms].join(' · ')).appendTo(card);
                }
                for (const item of po.items || []) {
                    const cost = po.costs?.[item.product_id];
                    $('<p class="mb-1"></p>').text(item.name + ' · ' + item.qty + ' base units' +
                        (cost == null ? '' : ' × ' + cost)).appendTo(card);
                }
                if (po.total) $('<strong></strong>').text('Total ' + po.currency + ' ' + po.total).appendTo(card);
                if (po.status !== 'collecting' && !view.notice) $('<p></p>').text(po.message).appendTo(card);
                if (['pending', 'stale'].includes(po.status) && !view.cancelled) {
                    const decide = choice => request(resolveAiBaseUrl() + '/proposals/' + encodeURIComponent(po.id) + '/' + choice,
                        {expected_version: po.version}, refresh);
                    if (!canApprove) {
                        $('<span class="badge badge-warning">Pending purchase approver</span>').appendTo(card);
                    } else {
                        if (po.status === 'pending') button(card, 'Approve and create purchase order', () => decide('approve'), true).addClass('ai-guided-pill-btn');
                        button(card, 'Reject purchase proposal', () => decide('reject')).addClass('ai-guided-pill-btn');
                    }
                }
            }
            if (transactions.length) {
                const txCard = $('<div class="ai-proposal-list-card"></div>').appendTo(controls);
                $('<h4 class="ai-proposal-list-title">Order proposals</h4>').appendTo(txCard);
                for (const [key, item] of transactions) {
                    const row = $('<div class="border-top py-2"></div>').appendTo(txCard);
                    const receipt = item.receipt ? ' · ' + item.receipt.erp_resource_type + ' #' + item.receipt.erp_resource_id : '';
                    $('<strong></strong>').text('Order ' + (Number(key.slice(4)) + 1) + ' · ' + item.status + receipt).appendTo(row);
                    if (item.receipt?.erp_resource_type === 'sale') {
                        $('<a class="ai-card-link-btn ml-2" target="_blank" rel="noopener">View sale ↗</a>').attr('href', '/sales/' + encodeURIComponent(item.receipt.erp_resource_id)).appendTo(row);
                    }
                    if (item.status !== 'pending' || view.cancelled) continue;
                    const detail = $('<details class="mt-2"><summary class="small text-muted">Review before approval</summary></details>').appendTo(row);
                    renderOrderSummary(detail, item.preview);
                    if (!canApprove) {
                        $('<div class="mt-2"><span class="badge badge-warning">Pending authorized approver</span></div>').appendTo(detail);
                        continue;
                    }
                    const decide = choice => request(resolveAiBaseUrl() + '/proposals/' + encodeURIComponent(item.id) + '/' + choice,
                        {expected_version: item.version}, refresh);
                    button(detail, item.action === 'optical.rx_batch.create.v1' ? 'Approve and create lab jobs' : item.action === 'sales_order.create.v1' ? 'Approve and create sales order' : 'Approve and post invoice', () => decide('approve'), true).addClass('ai-guided-pill-btn');
                    button(detail, 'Reject and revise', () => decide('reject')).addClass('ai-guided-pill-btn');
                }
            }
            if (all.length) {
                const checkWrap = $('<details class="small text-muted mt-2"><summary>Order checks (' + all.length + ')</summary></details>').appendTo(controls);
                for (const [key, check] of all) {
                    const index = Number(key.slice(4));
                    const line = $('<div class="small border-top py-2"></div>').appendTo(checkWrap);
                    $('<strong></strong>').text('Order ' + (index + 1) + ' · ').appendTo(line);
                    $('<span></span>').text(check.exception || check.issue || 'Ready for review').appendTo(line);
                    if (!check.check) continue;
                    const preview = check.preview;
                    const detail = $('<details class="mt-2"><summary>Review proposal details</summary></details>').appendTo(line);
                    detail.attr('data-order-review', key);
                    if (openReview.includes(key)) {
                        checkWrap.prop('open', true);
                        detail.prop('open', true);
                    }
                    renderOrderSummary(detail, preview);
                    const remember = $('<input type="checkbox" class="mr-1">').prop('checked', !!check.input.remember);
                    $('<label class="small d-block"></label>')
                        .text('After approval, suggest this customer and lens type for the same handwriting in this branch.')
                        .prepend(remember).appendTo(detail);
                    remember.on('change', () => {
                        const value = remember.prop('checked') ? '1' : '0';
                        remember.prop('disabled', true);
                        request(url, {command: 'correct', revision: view.revision, row_key: key, field: 'remember', value}, draw);
                    });
                    button(detail, 'I verified this order. Prepare for approval', () => request(
                        url.replace(/conversation$/, 'orders/' + index),
                        {...check.input, mode: 'prepare', confirmed: true, check: check.check}, refresh), true).addClass('ai-guided-pill-btn');
                }
            }
            if (totalCreated === 0 && !['requires_reconciliation', 'unavailable', 'approved'].includes(po?.status)) {
                $('<p class="ai-guided-disclaimer">No ERP records have been created yet. Each action requires your approval.</p>').appendTo(controls);
            }
            res.updateDesk?.(view);
        }
        refresh();
    }

    function opticalBatch(res, body) {
        const sheet = res.extraction.extracted;
        const top = $('<div class="rx-overview"></div>').appendTo(body);
        const count = $('<strong></strong>').appendTo(top);
        const open = $('<button type="button" class="btn btn-primary">Open order desk</button>').appendTo(top);
        if (res.guided) {
            count.hide();
            open.hide();
            top.hide();
            res.openDesk = () => {
                dialog[0].showModal();
                if (!entries.some(e => e.loaded) && entries.length) select(entries[0]);
            };
            guidedRegister(res, body);
        }
        const dialog = $('<dialog class="rx-desk" aria-label="Optical order desk"></dialog>').appendTo(body);
        const bar = $('<div class="rx-bar"></div>').appendTo(dialog);
        $('<strong></strong>').text('Order desk · ' + (sheet.invoice_date || 'Confirm date')).appendTo(bar);
        if (res.media?.preview_url) {
            $('<a target="_blank" rel="noopener">View original ↗</a>').attr('href', res.media.preview_url).appendTo(bar);
        }
        $('<button type="button" class="btn btn-outline-secondary">Back to chat</button>').on('click', () => dialog[0].close()).appendTo(bar);
        const layout = $('<div class="rx-layout"></div>').appendTo(dialog);
        const nav = $('<nav aria-label="Orders" class="rx-nav"></nav>').appendTo(layout);
        const filter = $('<select aria-label="Filter orders" class="form-control"></select>').appendTo(nav);
        const list = $('<div class="rx-list"></div>').appendTo(nav);
        const main = $('<section class="rx-main"></section>').appendTo(layout);
        const entries = [];
        function update() {
            const counts = {};
            entries.forEach(entry => counts[entry.state] = (counts[entry.state] || 0) + 1);
            const text = Object.entries(counts).map(([s, n]) => n + ' ' + s.toLowerCase()).join(' · ');
            count.text(sheet.optical_orders.length + ' orders · ' + text);
            const old = filter.val();
            filter.empty().append(new Option('All orders (' + entries.length + ')', ''));
            Object.entries(counts).forEach(([s, n]) => filter.append(new Option(s + ' (' + n + ')', s)));
            if (counts[old] && entries.some(e => e.btn.attr('aria-current') === 'true' && e.state === old)) filter.val(old);
            entries.forEach(e => e.btn.toggle(!filter.val() || e.state === filter.val()));
        }
        function select(e) {
            entries.forEach(x => {
                x.btn.attr('aria-current', String(x === e));
                x.panel.toggle(x === e);
            });
            if (!e.loaded) {
                e.loaded = true;
                if (res.guided) {
                    const row = res.guidedView?.rows?.['row-' + e.i] || {};
                    const current = res.guidedView?.extracted_orders?.[e.i] || e.order;
                    $('<h5></h5>').text(current.linked_customer || row.corrected_name || current.customer || 'Unknown customer').appendTo(e.panel);
                    $('<p></p>').text([e.state, row.customer_id && '#' + row.customer_id, row.route || res.guidedView?.route,
                        row.type_choice?.name || current.type, current.finish].filter(Boolean).join(' · ')).appendTo(e.panel);
                    for (const eye of ['RE', 'LE']) {
                        const original = e.order[eye] || [];
                        const saved = row.eyes?.[eye] || {};
                        if (!original.length && !Object.keys(saved).length) continue;
                        $('<strong></strong>').text(eye).appendTo(e.panel);
                        const sku = res.guidedView?.checks?.['row-' + e.i]?.product_codes?.[eye];
                        if (sku) $('<span></span>').text(' · SKU ' + sku).appendTo(e.panel);
                        $('<p></p>').text(['sph','cyl','axis','addition','qty','rate'].map((field, i) =>
                            field + ' ' + (saved[field] ?? (i < 4 ? original[i] : null) ?? '—')).join(' · ')).appendTo(e.panel);
                    }
                    $('<p class="text-muted"></p>').text('Send corrections for row ' + (e.i + 1) + ' in chat.').appendTo(e.panel);
                    main.scrollTop(0);
                    return;
                }
                opticalBillEditor(res, e.order, e.i, e.panel, state => {
                    e.state = state;
                    e.badge.text(state);
                    update();
                });
            }
            main.scrollTop(0);
        }
        sheet.optical_orders.forEach((order, i) => {
            const btn = $('<button type="button" class="rx-order"></button>').appendTo(list);
            $('<small></small>').text('Review row ' + (i + 1)).appendTo(btn);
            $('<strong></strong>').text(order.customer || 'Unknown customer').appendTo(btn);
            $('<span></span>').text([order.type, order.qty, order.no ? '#' + order.no : 'Unnumbered'].filter(Boolean).join(' · ')).appendTo(btn);
            const state = res.order_states?.['row-' + i] || (res.order_matches?.[i]?.customer === 'No match' ? 'Needs customer' : 'Unchecked');
            const badge = $('<small class="rx-state"></small>').text(state).appendTo(btn);
            const panel = $('<div></div>').hide().appendTo(main);
            const e = {btn, badge, panel, order, i, state};
            entries.push(e);
            btn.on('click', () => select(e));
        });
        filter.on('change', () => {
            select(entries.find(e => !filter.val() || e.state === filter.val()));
            update();
        });
        res.updateDesk = view => {
            for (const e of entries) {
                const key = 'row-' + e.i;
                const check = view.checks?.[key];
                const row = view.rows[key];
                e.state = view.transactions?.[key]?.status || (row.deferred ? 'Deferred' : check?.check ? 'Validated' : row.customer_id ? 'Customer matched' : 'Needs customer');
                e.badge.text(e.state);
                e.loaded = false;
                e.panel.empty();
                const current = view.extracted_orders?.[e.i] || e.order;
                e.btn.find('strong').text(current.linked_customer || row.corrected_name || current.customer || 'Unknown customer');
                e.btn.find('span').text([row.type_choice?.name || current.type, current.qty, current.no ? '#' + current.no : 'Unnumbered'].filter(Boolean).join(' · '));
                if (dialog[0].open && e.btn.attr('aria-current') === 'true') select(e);
            }
            update();
        };
        open.on('click', () => {
            dialog[0].showModal();
            if (!entries.some(e => e.loaded) && entries.length) select(entries[0]);
        });
        update();
    }

    function opticalBillEditor(res, order, index, panel, setState) {
        const sheet = res.extraction.extracted;
        const endpoint = (cfg.processingTasksUrl || mediaUrl('/processing-tasks')) + '/' +
            encodeURIComponent(res.register_task_id) + '/orders/' + index;
        const form = $('<div class="border rounded p-3 mb-3"></div>').appendTo(panel);
        const inputs = $('<fieldset></fieldset>').appendTo(form);
        $('<legend class="h6"></legend>').text('Row ' + (index + 1) + ' · ' + (order.customer || 'Unknown customer')).appendTo(inputs);
        $('<p class="small"></p>').text('Sheet quantity ' + (order.qty || 'unclear') + ' · Finish ' + (order.finish || 'unclear') +
            '. Enter the sale quantity for each eye in the selected unit. Verify signs, decimal points and any blank powers.').appendTo(inputs);
        const row = parent => $('<div class="d-flex flex-wrap align-items-end"></div>').appendTo(parent);
        function field(parent, title, value, kind = 'text') {
            const label = $('<label class="small mr-2 mb-2"></label>').text(title).appendTo(parent);
            const el = kind === 'select' ? $('<select></select>') : $('<input>').attr('type', kind).attr('size', 10);
            return el.attr('aria-label', title).addClass('form-control form-control-sm').val(value ?? '').appendTo(label);
        }
        const header = row(inputs);
        const saved = res.guidedView?.rows?.['row-' + index];
        let restore = !!saved;
        const search = field(header, 'Customer name or phone', saved?.corrected_name || order.customer);
        const customer = field(header, 'Customer', '', 'select');
        const warehouse = field(header, 'Warehouse', '', 'select');
        const date = field(header, res.guidedView?.goal === 'sales_order' ? 'Order date' : 'Invoice date', res.guidedView?.date || sheet.invoice_date, 'date');
        const route = field(header, 'Fulfilment', '', 'select').append(new Option(res.guidedView?.goal === 'sales_order' ? 'Stock order' : 'Stock invoice', 'stock'));
        const lab = () => route.val() !== 'stock';
        const reference = field(header, 'Lab reference', order.remark);
        reference.parent().hide();
        const hints = $('<p class="rx-hints"></p>').appendTo(inputs);
        let suggestion = {};
        const eyes = {};
        function suggestQuantities() {
            const active = Object.values(eyes).filter(c => c.toggle.prop('checked')).length;
            Object.entries(eyes).forEach(([eye, c]) => {
                const lens = c.line.identity.find(':selected').data('lens');
                const unit = lab() ? 'piece' : (lens?.unit || '').trim().toLowerCase();
                const pair = /^(pair|pairs|pr|prs)$/.test(unit);
                const piece = /^(pcs?|pieces?|nos?|each)$/.test(unit);
                const n = suggestion.pairs;
                const valid = n && (pair || piece) && active === (n === 0.5 ? 1 : 2)
                    && (!suggestion.side || suggestion.side === eye);
                const value = valid ? n * (piece ? 2 : 1) / active : null;
                c.suggest.toggle(!!value).text('Use ' + value + ' ' + (value > 1 && unit === 'piece' ? 'pieces' : unit)).off('click').on('click', () => {
                    c.line.qty.val(value).trigger('input');
                });
            });
        }
        ['RE', 'LE'].forEach(eye => {
            const section = $('<div class="border-top py-2"></div>').appendTo(inputs);
            const toggle = $('<input type="checkbox" class="mr-1">').prop('checked', order[eye]?.some(v => v != null && v !== ''));
            $('<label class="font-weight-bold"></label>').text(eye === 'RE' ? 'Right eye' : 'Left eye').prepend(toggle).appendTo(section);
            const details = $('<div></div>').appendTo(section);
            const specs = row(details);
            const line = { query: field(specs, 'Type, family or SKU', saved?.eyes?.[eye]?.query || saved?.type_choice?.name || order.type) };
            ['sph', 'cyl', 'axis', 'addition', 'dia', 'base_curve'].forEach((key, i) => {
                line[key] = field(specs, ['SPH', 'CYL', 'Axis', 'Add', 'Diameter', 'Base'][i], saved?.eyes?.[eye]?.[key] ?? order[eye]?.[i]);
            });
            line.finish = field(specs, 'Lab finish / coating', order.finish);
            const sale = row(details);
            line.identity = field(sale, 'Stock lens', '', 'select');
            line.qty = field(sale, 'Sale quantity', '');
            line.price_source = field(sale, 'Price source', '', 'select');
            line.rate = field(sale, 'Agreed unit rate', '');
            const unit = $('<div class="small text-muted"></div>').appendTo(details);
            function updateRate() {
                const lens = line.identity.find(':selected').data('lens');
                const priced = Number(lens?.price) > 0;
                line.finish.parent().toggle(lab());
                line.identity.parent().toggle(!lab());
                const label = lab() ? 'Lab quantity (pieces)' : 'Sale quantity';
                line.qty.attr('aria-label', label).parent()[0].firstChild.nodeValue = label;
                line.price_source.parent().toggle(!lab() && !!lens);
                const manual = line.price_source.val() === 'agreed' || (!priced && !line.price_source.val());
                line.rate.parent().toggle(!lab() && !!lens && manual);
                if (!manual || !lens || lab()) line.rate.val('');
                unit.toggle(!lab());
                unit.text(lens ? (priced ? lens.price + ' per ' + lens.unit + ' · ' + lens.source + ' · Check stock and price to see eligible customer plans.' : 'Rate required per ' + lens.unit) : '');
            }
            function resetPrice() {
                line.price_source.empty().append(new Option('Check eligible rates', ''), new Option('Agreed rate', 'agreed'));
                line.rate.val('');
                updateRate();
            }
            line.identity.on('change', resetPrice);
            line.price_source.on('change', updateRate);
            line.qty.on('input', resetPrice);
            specs.on('input', () => { line.identity.empty(); resetPrice(); suggestQuantities(); });
            toggle.on('change', () => details.toggle(toggle.prop('checked'))).trigger('change');
            const suggest = $('<button type="button" class="btn btn-sm btn-outline-primary"></button>').hide().appendTo(details);
            eyes[eye] = { line, toggle, updateRate, resetPrice, suggest };
            line.identity.add(toggle).on('change', suggestQuantities);
            updateRate();
        });
        function action(parent, text, fn, style = 'outline-primary') {
            return $('<button type="button" class="btn btn-sm mr-2 mb-2"></button>').addClass('btn-' + style)
                .text(text).on('click', fn).appendTo(parent);
        }
        const status = $('<div role="status" class="small mt-2"></div>').appendTo(form);
        const review = $('<div class="mt-2"></div>').appendTo(form);
        const errors = $('<div role="alert" class="text-danger small"></div>').appendTo(form);
        function fail(xhr) {
            const error = xhr.responseJSON || {};
            setState('Check failed');
            errors.text(Object.values(error.errors || {}).flat().join(' ') || error.error_message || error.message || 'Request failed. Reload the order to check its status.');
        }
        function options(select, list, describe) {
            const previous = select.val();
            select.empty().append(new Option('Choose…', ''));
            list.forEach(item => $('<option></option>').val(item.id).text(describe(item)).data('lens', item).appendTo(select));
            if (previous && list.some(item => String(item.id) === previous)) select.val(previous);
        }
        function summary(preview) {
            renderOrderSummary(review, preview);
        }
        function showProposal(proposal) {
            inputs.hide();
            review.empty();
            setState(proposal.status.charAt(0).toUpperCase() + proposal.status.slice(1));
            status.text('Proposal · ' + proposal.status);
            summary(proposal.preview);
            if (proposal.status !== 'pending') return;
            function decide(choice) {
                review.find('button').prop('disabled', true);
                errors.empty();
                $.ajax({
                    url: resolveAiBaseUrl() + '/proposals/' + encodeURIComponent(proposal.id) + '/' + choice,
                    method: 'POST', headers: baseHeaders(true), data: JSON.stringify({expected_version: proposal.version}),
                }).done(response => {
                    if (choice === 'reject') {
                        inputs.show();
                        setState('Unchecked');
                        request('search');
                    } else {
                        review.find('button').remove();
                        setState(response.status || 'Approved');
                        const jobs = response.execution?.receipt?.details?.jobs || {};
                        status.text((proposal.preview.route ? 'Lab · ' : 'Invoice · ') + (response.status || 'Approved') + ' ' + Object.values(jobs).join(', '));
                    }
                }).fail(xhr => { fail(xhr); review.find('button').prop('disabled', false); });
            }
            action(review, proposal.preview.route ? 'Approve and create lab jobs' : proposal.action === 'sales_order.create.v1' ? 'Approve and create sales order' : 'Approve and create this invoice', () => decide('approve'), 'success');
            action(review, 'Reject and revise', () => decide('reject'), 'outline-danger');
        }
        function request(mode, check) {
            const payload = { mode, extraction_id: res.extraction.id, customer: search.val(), customer_id: customer.val(),
                warehouse_id: warehouse.val(), date: date.val(), route: route.val(), reference: lab() ? reference.val() : null,
                remember: remember.prop('checked'), eyes: {} };
            Object.entries(eyes).forEach(([eye, controls]) => {
                if (!controls.toggle.prop('checked')) return;
                payload.eyes[eye] = Object.fromEntries(Object.entries(controls.line).map(([key, el]) => [key, el.val()]));
                const base = saved?.eyes?.[eye]?.product_id;
                if (lab() && base && payload.eyes[eye].query === (saved.eyes[eye].query || saved.type_choice?.name || order.type)) {
                    payload.eyes[eye].product_id = base;
                }
                if (saved?.type_choice?.id && payload.eyes[eye].query === saved.type_choice.name) {
                    payload.eyes[eye].product_type_id = saved.type_choice.id;
                }
            });
            if (mode === 'prepare') Object.assign(payload, {confirmed: true, check});
            inputs.prop('disabled', true);
            review.empty();
            errors.empty();
            status.text('Checking ERP records…');
            $.ajax({url: endpoint, method: 'POST', headers: baseHeaders(true), data: JSON.stringify(payload)})
                .done(result => {
                    if (result.proposal) return showProposal(result.proposal);
                    const current = route.val();
                    route.empty().append(new Option(res.guidedView?.goal === 'sales_order' ? 'Stock order' : 'Stock invoice', 'stock'));
                    (result.routes || []).forEach(r => route.append(new Option('Lab · ' + r.replaceAll('_', ' '), r)));
                    route.val(current);
                    const h = result.hints || {};
                    suggestion = h;
                    hints.text([h.pairs ? 'Sheet suggests ' + h.pairs + (h.pairs > 1 ? ' pairs' : ' pair') : 'Verify quantity', h.diameter ? 'Possible diameter ' + h.diameter : '',
                        h.family, order.remark ? 'Remark ' + order.remark : ''].filter(Boolean).join(' · '));
                    options(customer, result.customers, c => [c.name, c.company_name, c.city, c.prior_match ? 'Previously approved' : '', '#' + c.id].filter(Boolean).join(' · '));
                    options(warehouse, result.warehouses, w => w.name);
                    if (result.warehouses.length === 1) warehouse.val(result.warehouses[0].id);
                    const guided = res.guidedView;
                    if (guided && restore && mode === 'search') {
                        const fulfilment = saved.route || guided.route;
                        if (fulfilment && (result.routes || []).includes(fulfilment)) route.val(fulfilment).trigger('change');
                        const binding = guided.rows['row-' + index];
                        if (!customer.val() && binding.customer_id) customer.val(binding.customer_id);
                        if (!date.val() && guided.date) date.val(guided.date);
                        if (!warehouse.val() && guided.warehouse_id) warehouse.val(guided.warehouse_id);
                    }
                    Object.entries(eyes).forEach(([eye, controls]) => {
                        options(controls.line.identity, result.choices[eye] || [], lens =>
                            [lens.code, lens.name, lens.spec.lens_family, lens.spec.coating, lens.spec.lens_material,
                                lens.spec.refractive_index, lens.spec.dia, lens.unit].filter(Boolean).join(' · '));
                        const price = controls.line.price_source;
                        const previous = price.val();
                        const rates = result.prices?.[eye] || {};
                        price.empty().append(new Option('Choose rate…', ''));
                        Object.entries(rates).forEach(([key, opt]) => price.append(new Option(opt.label + ' · ' + opt.amount, key)));
                        price.append(new Option('Agreed rate', 'agreed'));
                        if (previous === 'agreed' || rates[previous]) price.val(previous);
                        if (restore) {
                            for (const [field, value] of Object.entries(saved.eyes?.[eye] || {})) {
                                controls.line[field]?.val(value);
                            }
                        }
                        controls.updateRate();
                    });
                    restore = false;
                    suggestQuantities();
                    status.empty();
                    [...result.guidance, ...result.questions].forEach(q => $('<div></div>').text(q).appendTo(status));
                    setState(result.preview ? (lab() ? 'Lab ready' : 'Ready') :
                        result.questions.some(q => q.includes('Insufficient stock')) ? 'Shortage' :
                        !customer.val() ? 'Needs customer' : 'Needs details');
                    if (!result.preview) {
                        if (mode === 'check') {
                            const needsRate = Object.keys(result.prices || {}).find(eye => !eyes[eye].line.price_source.val() && Object.keys(result.prices[eye]).length > 1);
                            if (needsRate) {
                                const chooser = eyes[needsRate].line.price_source;
                                chooser[0].scrollIntoView({block: 'nearest'});
                                setTimeout(() => chooser.trigger('focus'), 0);
                            }
                        }
                        return;
                    }
                    summary(result.preview);
                    const seen = new Set();
                    result.preview.items.forEach(item => {
                        if (result.preview.route || seen.has(item.product_id)) return;
                        seen.add(item.product_id);
                        $('<div class="small"></div>').text(item.product_code + ' · Base units required ' +
                            result.required[item.product_id] + ' · Available ' + result.available[item.product_id]).appendTo(status);
                    });
                    const verified = $('<input type="checkbox" class="mr-1">');
                    $('<label class="small d-block"></label>').text(lab()
                        ? 'I verified the prescription, lab route, finish and number of individual lenses for each eye.'
                        : 'I verified this order against the original, including both eyes, quantities and rates.').prepend(verified).appendTo(review);
                    const prepare = action(review, lab() ? 'Prepare lab jobs for approval' : 'Prepare this bill for approval', () => request('prepare', result.check), 'primary').prop('disabled', true);
                    verified.on('change', () => prepare.prop('disabled', !verified.prop('checked')));
                }).fail(xhr => { status.empty(); fail(xhr); }).always(() => inputs.prop('disabled', false));
        }
        inputs.on('input change', () => { setState('Edited'); review.empty(); status.text('Check again after editing.'); errors.empty(); });
        search.on('input', () => {
            customer.empty();
            Object.values(eyes).forEach(c => c.resetPrice());
        });
        const remember = $('<input type="checkbox" class="mr-1">').prop('checked', !!saved?.remember);
        $('<label class="small d-block"></label>').text('After approval, suggest these matches for similar handwriting in this branch.').prepend(remember).appendTo(inputs);
        action(inputs, 'Search customers and lenses', () => request('search'));
        if (res.guided) {
            action(inputs, 'Defer row', () => {
                const convUrl = (cfg.processingTasksUrl || mediaUrl('/processing-tasks')) + '/' +
                    encodeURIComponent(res.register_task_id) + '/conversation';
                const q = res.guidedView?.question;
                if (!q) {
                    setState('Deferred');
                    res.refreshGuided?.();
                    return;
                }
                $.ajax({
                    url: convUrl, method: 'POST', headers: baseHeaders(true),
                    data: JSON.stringify({answer: 'Defer row ' + (index + 1), revision: res.guidedView.revision, question_id: q.id}),
                }).done(() => { setState('Deferred'); res.refreshGuided?.(); }).fail(fail);
            }, 'outline-secondary');
        }
        const checkBtn = action(inputs, 'Check stock and price', () => request('check'), 'primary');
        route.on('change', () => {
            reference.parent().toggle(lab());
            checkBtn.text(lab() ? 'Check lab order' : 'Check stock and price');
            Object.values(eyes).forEach(({line, resetPrice}) => { line.qty.val(''); resetPrice(); });
            suggestQuantities();
        });
        customer.add(warehouse).add(date).on('change', () => Object.values(eyes).forEach(c => c.resetPrice()));
        request('search');
    }

    function renderDecisionCard(res, companionText, mount) {
        const ws = getWs();
        const decision = res.decision || {};
        const allowed = Array.isArray(decision.allowed_next_actions) ? decision.allowed_next_actions : [];
        const wrap = $('<div class="ai-message ai-message-assistant ai-decision-card-wrap"></div>');
        wrap.append(buildAssistantLabel());
        const bubble = $('<div class="chat-bubble chat-assistant w-100 ai-media-review-bubble"></div>');
        const sheet = res.extraction?.extracted;
        if (res.guided && res.register_task_id && Array.isArray(sheet?.optical_orders)) {
            const guidedBody = $('<div class="ai-decision-card ai-guided-flow" data-status="' + escapeText(res.status || '') + '"></div>');
            opticalBatch(res, guidedBody);
            bubble.append(guidedBody);
            wrap.append(bubble);
            $('.ai-welcome-box').remove();
            (mount || $('#chat-messages')).append(wrap);
            $('#chat-messages').scrollTop($('#chat-messages')[0].scrollHeight);
            return;
        }
        const card = $('<div class="card border shadow-none ai-decision-card" data-status="' + escapeText(res.status || '') + '"></div>');

        const titleMap = {
            needs_intent_confirmation: 'Confirm Transaction Type',
            source_role_conflict: 'Source Party / Direction Mismatch',
            needs_source_confirmation: 'Confirm Source Handling',
            active_task_conflict: 'Active Draft Conflict',
            readonly_summary: sheet?.optical_orders ? 'Optical order review' : 'Read-Only Source Summary',
        };
        const badgeMap = {
            needs_intent_confirmation: 'badge-warning',
            source_role_conflict: 'badge-danger',
            needs_source_confirmation: 'badge-warning',
            active_task_conflict: 'badge-info',
            readonly_summary: 'badge-secondary',
        };
        const header = $('<div class="card-header bg-white py-3 px-3 border-bottom d-flex justify-content-between align-items-center flex-wrap"></div>');
        header.append($('<h5 class="font-weight-bold mb-0 text-dark"></h5>').html('<i class="dripicons-warning mr-2 text-warning"></i>' + escapeText(titleMap[res.status] || 'Action Confirmation Required')));
        header.append($('<span class="badge px-2 py-1 font-weight-bold"></span>').addClass(badgeMap[res.status] || 'badge-warning').text(res.register_task_id ? 'Individual approval' : decision.reason_code || res.status));
        card.append(header);

        const body = $('<div class="card-body p-3 bg-white"></div>');
        if (!res.guided) body.append($('<p class="small text-dark mb-2"></p>').text(res.register_task_id ? 'Verify each order with the original. Choose stock or lab and review each proposal separately.' : res.message || decision.message || 'Confirm how zoloERP should proceed with this source document.'));

        if (res.register_task_id && Array.isArray(sheet?.optical_orders)) {
            opticalBatch(res, body);
        } else if (res.status === 'readonly_summary' && Array.isArray(sheet?.optical_orders)) {
            const table = $('<table class="table table-sm" aria-label="Optical orders for verification"></table>');
            const head = $('<tr></tr>');
            ['Order', 'Customer', 'Type', 'Qty', 'Eye', 'SPH', 'CYL', 'Axis', 'Add', 'Finish', 'Remark'].forEach(label =>
                head.append($('<th scope="col"></th>').text(label)));
            table.append($('<thead></thead>').append(head));
            const rows = $('<tbody></tbody>');
            sheet.optical_orders.forEach((order, index) => {
                const match = res.order_matches?.[index];
                ['RE', 'LE'].forEach((eye, side) => {
                    const row = $('<tr></tr>');
                    const shared = (value, hint) => {
                        const cell = $('<td rowspan="2"></td>').text(value ?? '—');
                        if (hint) cell.append($('<small class="d-block text-muted"></small>').text(hint));
                        row.append(cell);
                    };
                    if (!side) {
                        shared(order.no ?? 'Unnumbered');
                        shared(order.customer, match?.customer);
                        shared(order.type, match?.type);
                        shared(order.qty);
                    }
                    row.append($('<th scope="row"></th>').text(eye));
                    for (let i = 0; i < 4; i++) row.append($('<td></td>').text(order[eye]?.[i] ?? '—'));
                    if (!side) {
                        shared(order.finish);
                        shared(order.remark);
                    }
                    rows.append(row);
                });
            });
            if (sheet.invoice_date) body.append($('<p class="small"></p>').text('Sheet date · ' + sheet.invoice_date));
            body.append($('<div class="table-responsive"></div>').append(table.append(rows)));
        }

        const metaParts = [];
        if (decision.document_kind) metaParts.push('Detected Kind: ' + decision.document_kind);
        if (decision.company_role) metaParts.push('Active Company Role: ' + decision.company_role);
        if (decision.active_task_action) metaParts.push('Open Draft: ' + decision.active_task_action);
        if (metaParts.length > 0) {
            body.append($('<div class="small text-muted border rounded bg-light p-2 mb-3"></div>').text(metaParts.join(' · ')));
        }

        const feedbackBox = $('<div class="small mb-2 ai-decision-feedback"></div>');
        body.append(feedbackBox);

        const btnLabelMap = {
            record_purchase_instead: 'Record as Purchase Instead',
            record_sales_instead: 'Record as Sales Document',
            use_as_resale_reference: 'Use as Resale Reference Only',
            review_source: 'Review Extracted Source',
            confirm_intent: 'Confirm & Continue',
            start_new_task: 'Start New Draft',
            resume_active_task: 'Resume Open Draft',
            'sales_invoice.create.v1': 'Draft Sales Invoice',
            'sales_order.create.v1': 'Draft Sales Order',
            'purchase_order.create.v1': 'Draft Purchase Order',
            'purchase_bill.create.v1': 'Draft Purchase Bill',
            query_readonly: 'Summarize Only',
        };

        const btnGroup = $('<div class="d-flex flex-wrap align-items-center"></div>');
        const reqEpoch = activeScopeEpoch;
        allowed.forEach(function (optKey) {
            const btn = $('<button type="button" class="btn btn-sm mr-2 mb-1"></button>')
                .addClass(optKey === 'review_source' || optKey === 'resume_active_task' ? 'btn-outline-secondary' : 'btn-primary')
                .attr('data-resolution', optKey)
                .text(btnLabelMap[optKey] || optKey);
            btn.on('click', function () {
                if (optKey === 'review_source') {
                    if (res.media && res.extraction) {
                        wrap.remove();
                        renderExtractionCard(res.media, res.extraction, companionText);
                    }
                    return;
                }
                if (optKey === 'query_readonly') {
                    wrap.remove();
                    if (ws && ws.appendMessage) {
                        ws.appendMessage('assistant', res.message || 'Confirmed for read-only inspection; no ERP draft created.');
                    }
                    return;
                }
                btnGroup.find('button').prop('disabled', true);
                feedbackBox.html('<span class="text-muted"><span class="spinner-border spinner-border-sm mr-1"></span>Applying choice...</span>');

                const payload = {
                    companion_text: companionText || null,
                    thread_id: (ws && ws.getCurrentThreadId && ws.getCurrentThreadId()) || null,
                };
                if (optKey.indexOf('.') !== -1) {
                    payload.action_key = optKey;
                    payload.resolution_mode = 'confirm_intent';
                } else {
                    payload.resolution_mode = optKey;
                }

                const targetMediaId = (res.media && res.media.id) || res.media_id;
                $.ajax({
                    url: mediaUrl('/' + encodeURIComponent(targetMediaId) + '/handoff'),
                    method: 'POST',
                    headers: baseHeaders(true),
                    data: JSON.stringify(payload),
                    success: function (nextRes) {
                        if (!isResponseCurrent(reqEpoch, nextRes?.media?.thread_id)) {
                            return;
                        }
                        wrap.remove();
                        renderUnifiedWorkflowCard(nextRes, companionText, null, mount);
                    },
                    error: function (xhr) {
                        btnGroup.find('button').prop('disabled', false);
                        const err = xhr.responseJSON || {};
                        feedbackBox.html($('<div class="alert alert-warning py-1 px-2 mb-0"></div>').text(err.error_message || err.message || 'Could not apply selection.'));
                    }
                });
            });
            btnGroup.append(btn);
        });
        body.append(btnGroup);
        card.append(body);
        bubble.append(card);
        wrap.append(bubble);
        $('.ai-welcome-box').remove();
        (mount || $('#chat-messages')).append(wrap);
        $('#chat-messages').scrollTop($('#chat-messages')[0].scrollHeight);
    }

    const ACTION_META_MAP = {
        'sales_invoice.create.v1': {
            label: 'Sales Invoice', reviewTitle: 'Sales Invoice Review', partyRole: 'customer', partyLabel: 'Customer',
            rateField: 'net_unit_price', rateLabel: 'Unit Price (₹)', unitField: 'sale_unit_id', invoiceNoField: 'customer_reference_no',
            isSales: true, isPurchase: false, approveBtn: 'Approve & Create Invoice', editBtn: 'Edit Invoice', pdfDocType: 'sale',
        },
        'sales_order.create.v1': {
            label: 'Sales Order', reviewTitle: 'Sales Order Review', partyRole: 'customer', partyLabel: 'Customer',
            rateField: 'net_unit_price', rateLabel: 'Unit Price (₹)', unitField: 'sale_unit_id', invoiceNoField: 'customer_reference_no',
            isSales: true, isPurchase: false, approveBtn: 'Approve & Create SO', editBtn: 'Edit SO', pdfDocType: 'sales-order',
        },
        'quotation.create.v1': {
            label: 'Quotation', reviewTitle: 'Quotation Review', partyRole: 'customer', partyLabel: 'Customer',
            rateField: 'net_unit_price', rateLabel: 'Unit Price (₹)', unitField: 'sale_unit_id', invoiceNoField: 'customer_reference_no',
            isSales: true, isPurchase: false, approveBtn: 'Approve & Create Quotation', editBtn: 'Edit Quotation', pdfDocType: 'quotation',
        },
        'delivery_challan.create.v1': {
            label: 'Delivery Challan', reviewTitle: 'Delivery Challan Review', partyRole: 'customer', partyLabel: 'Customer',
            rateField: 'net_unit_price', rateLabel: 'Unit Price (₹)', unitField: 'sale_unit_id', invoiceNoField: 'customer_reference_no',
            isSales: true, isPurchase: false, approveBtn: 'Approve & Create Challan', editBtn: 'Edit Challan', pdfDocType: 'delivery-challan',
        },
        'purchase_bill.create.v1': {
            label: 'Purchase Bill', reviewTitle: 'Purchase Bill Review', partyRole: 'supplier', partyLabel: 'Supplier',
            rateField: 'net_unit_cost', rateLabel: 'Unit Cost (₹)', unitField: 'purchase_unit_id', invoiceNoField: 'supplier_invoice_no',
            isSales: false, isPurchase: true, approveBtn: 'Approve & Create Bill', editBtn: 'Edit Bill', pdfDocType: 'purchase',
        },
        'purchase_order.create.v1': {
            label: 'Purchase Order', reviewTitle: 'Purchase Order Review', partyRole: 'supplier', partyLabel: 'Supplier',
            rateField: 'net_unit_cost', rateLabel: 'Unit Cost (₹)', unitField: 'purchase_unit_id', invoiceNoField: 'note',
            isSales: false, isPurchase: true, approveBtn: 'Approve & Create PO', editBtn: 'Edit PO', pdfDocType: 'purchase-order',
        },
        'grn.create.v1': {
            label: 'Goods Received Note', reviewTitle: 'GRN Review', partyRole: 'supplier', partyLabel: 'Supplier',
            rateField: 'net_unit_cost', rateLabel: 'Unit Cost (₹)', unitField: 'purchase_unit_id', invoiceNoField: 'supplier_invoice_no',
            isSales: false, isPurchase: true, approveBtn: 'Approve & Create GRN', editBtn: 'Edit GRN', pdfDocType: 'grn',
        },
    };

    function parseJsonSafe(val, fallback) {
        if (!val) return fallback;
        if (typeof val === 'object') return val;
        if (typeof val === 'string') {
            try { return JSON.parse(val); } catch (_) { return fallback; }
        }
        return fallback;
    }

    function normalizeWorkflowReview(raw, fallbackActionKey) {
        const payload = raw || {};
        const task = payload.task || {};
        const actionKey = payload.action_key
            || payload.draft?.action_key
            || task.action_key
            || task.intent_action
            || payload.proposal?.action_key
            || payload.clarification?.action_key
            || fallbackActionKey
            || 'purchase_bill.create.v1';

        const meta = ACTION_META_MAP[actionKey] || {
            label: 'Commercial Action', reviewTitle: 'Commercial Action Review',
            partyRole: actionKey.startsWith('sales_') || actionKey.startsWith('quotation') || actionKey.startsWith('delivery_') ? 'customer' : 'supplier',
            partyLabel: actionKey.startsWith('sales_') ? 'Customer' : 'Supplier',
            rateField: actionKey.startsWith('purchase_') || actionKey.startsWith('grn') ? 'net_unit_cost' : 'net_unit_price',
            rateLabel: 'Rate (₹)', unitField: 'unit_id', invoiceNoField: 'note',
            isSales: !actionKey.startsWith('purchase_') && !actionKey.startsWith('grn'),
            isPurchase: actionKey.startsWith('purchase_') || actionKey.startsWith('grn'),
            approveBtn: 'Approve & Create', editBtn: 'Edit Details', pdfDocType: 'purchase',
        };

        let proposal = payload.proposal || null;
        if (proposal) {
            const decodedPreview = proposal.preview || parseJsonSafe(proposal.preview_json, {});
            const decodedPayload = proposal.payload || parseJsonSafe(proposal.payload_json, {});
            proposal = Object.assign({}, proposal, {
                id: proposal.id || proposal.proposal_id,
                preview: decodedPreview,
                payload: decodedPayload,
                version: Number(proposal.version || 1),
                is_stale: Boolean(proposal.is_stale),
            });
        }

        const legacyMissingFields = Array.isArray(payload.clarification?.missing_fields)
            ? payload.clarification.missing_fields
            : [];
        const rawReqInputs = Array.isArray(payload.evaluation?.required_inputs) && payload.evaluation.required_inputs.length > 0
            ? payload.evaluation.required_inputs
            : (Array.isArray(payload.clarification?.required_inputs) && payload.clarification.required_inputs.length > 0
                ? payload.clarification.required_inputs
                : legacyMissingFields.map(function (f) {
                    return {
                        field: f,
                        label: f,
                        reason: payload.clarification?.message || 'Required',
                    };
                }));

        const evaluation = payload.evaluation
            ? Object.assign({}, payload.evaluation, { required_inputs: rawReqInputs })
            : {
                is_ready: Boolean(payload.can_prepare_proposal),
                confirmed_fields: payload.clarification?.confirmed_fields || [],
                required_inputs: rawReqInputs,
                pending_checks: payload.clarification?.pending_checks || [],
            };

        const rawDraft = payload.draft || null;
        const preview = (proposal && proposal.preview) || {};
        const ext = payload.extraction?.extracted || {};
        const slots = task.slots || {};
        const rawLines = (rawDraft && Array.isArray(rawDraft.lines))
            ? rawDraft.lines
            : (preview.items || preview.lines || payload.clarification?.line_items || slots.items || ext.lines || []);

        const normalizedLines = rawLines.map(function (line, idx) {
            const opt = line.optical || (line.optical_spec && typeof line.optical_spec === 'object' ? line.optical_spec : {});
            const lrVal = opt.lr ?? line.lr ?? '';
            const sphVal = opt.sph ?? line.sph ?? '';
            const cylVal = opt.cyl ?? line.cyl ?? '';
            const axisVal = opt.axis ?? line.axis ?? '';
            const addVal = opt.addition ?? line.addition ?? '';
            const baseVal = opt.base ?? line.base ?? '';
            const diaVal = opt.dia ?? line.dia ?? '';
            const hasOpt = Boolean(opt.has_optical || lrVal !== '' || sphVal !== '' || cylVal !== '' || axisVal !== '' || addVal !== '' || baseVal !== '' || diaVal !== '');

            const rateVal = meta.isSales
                ? (line.net_unit_price !== undefined ? line.net_unit_price : (line.rate !== undefined ? line.rate : (line.unit_price !== undefined ? line.unit_price : null)))
                : (line.net_unit_cost !== undefined ? line.net_unit_cost : (line.rate !== undefined ? line.rate : null));

            return Object.assign({}, line, {
                index: line.index ?? idx,
                client_line_id: line.client_line_id || ('line-' + idx),
                product_id: line.product_id || null,
                product_name: line.product_name || line.name || line.product_query || line.description || '',
                product_query: line.product_query || line.product_name || line.description || '',
                product_code: line.product_code || line.sku_or_hsn || '',
                unit_id: line.unit_id ?? line[meta.unitField] ?? null,
                unit_label: line.unit_label || line.uom || '',
                qty: line.qty !== undefined && line.qty !== null ? String(line.qty) : (line.quantity !== undefined && line.quantity !== null ? String(line.quantity) : ''),
                rate: rateVal !== undefined && rateVal !== null ? String(rateVal) : '',
                line_total: line.line_total !== undefined && line.line_total !== null ? String(line.line_total) : (line.total !== undefined && line.total !== null ? String(line.total) : ''),
                optical: {
                    has_optical: hasOpt,
                    lr: lrVal !== null && lrVal !== undefined ? String(lrVal) : '',
                    sph: sphVal !== null && sphVal !== undefined ? String(sphVal) : '',
                    cyl: cylVal !== null && cylVal !== undefined ? String(cylVal) : '',
                    axis: axisVal !== null && axisVal !== undefined ? String(axisVal) : '',
                    addition: addVal !== null && addVal !== undefined ? String(addVal) : '',
                    base: baseVal !== null && baseVal !== undefined ? String(baseVal) : '',
                    dia: diaVal !== null && diaVal !== undefined ? String(diaVal) : '',
                },
            });
        });

        const draft = rawDraft ? Object.assign({}, rawDraft, { lines: normalizedLines }) : {
            action_key: actionKey,
            transaction_label: meta.label,
            review_title: meta.reviewTitle,
            party: {
                role: meta.partyRole,
                label: meta.partyLabel,
                id: meta.isSales ? (slots.customer_id || preview.customer?.id || null) : (slots.supplier_id || preview.supplier?.id || null),
                name: meta.isSales
                    ? (preview.customer?.name || preview.customer_name || slots.customer_query || ext.buyer_name || null)
                    : (preview.supplier?.name || slots.supplier_query || ext.supplier_name || null),
                status: (meta.isSales ? (slots.customer_id || preview.customer?.id) : (slots.supplier_id || preview.supplier?.id)) ? 'resolved' : 'missing',
            },
            warehouse: {
                id: slots.warehouse_id || preview.warehouse?.id || null,
                name: preview.warehouse?.name || slots.warehouse_name || slots.warehouse_query || null,
                status: (slots.warehouse_id || preview.warehouse?.id) ? 'resolved' : 'missing',
            },
            header: {
                date: slots.date || preview.date || preview.order_date || ext.invoice_date || null,
                invoice_number: slots[meta.invoiceNoField] || preview.supplier_invoice_no || preview.reference_no || ext.invoice_number || null,
                supplier_invoice_no: slots.supplier_invoice_no || preview.supplier_invoice_no || null,
                customer_reference_no: slots.customer_reference_no || preview.reference_no || null,
                payment_terms_type: slots.payment_terms_type || null,
                credit_days: slots.credit_days || null,
                is_non_gst: Boolean(slots.is_non_gst),
                note: slots.note || null,
                customer_order_no: slots.customer_order_no || null,
                doctor_name: slots.doctor_name || null,
                order_type: slots.order_type || null,
                patient_name: slots.patient_name || null,
                delivery_date: slots.delivery_date || null,
            },
            lines: normalizedLines,
            available_units: payload.available_units || [],
            totals: preview.totals || preview.summary || payload.clarification?.totals || {
                validated: false,
                subtotal: null,
                tax_total: null,
                grand_total: null,
            },
            source_totals: { total_amount: ext.total_amount ?? null },
            is_optical_profile: Boolean(normalizedLines.some(function (l) { return l.optical.has_optical; }) || slots.customer_order_no || slots.doctor_name || slots.order_type),
        };

        const receipt = payload.receipt || (payload.execution && payload.execution.receipt) || null;
        const canPrepareProposal = Boolean(
            payload.can_prepare_proposal !== undefined
                ? payload.can_prepare_proposal
                : (evaluation.is_ready && !receipt)
        );

        let canonicalStatus = payload.status || payload.task_status || task.status || null;
        if (!canonicalStatus) {
            canonicalStatus = receipt ? 'completed' : ((proposal && !proposal.is_stale) ? 'proposal_created' : 'needs_input');
        }

        return {
            raw: payload,
            contractVersion: Number(payload.contract_version || 1),
            status: canonicalStatus,
            taskStatus: payload.task_status || task.status || canonicalStatus,
            actionKey: actionKey,
            meta: meta,
            taskId: payload.task_id || task.id || payload.media?.workflow_task_id || null,
            taskRevision: Number(payload.task_revision ?? task.revision ?? payload.clarification?.task_revision ?? 1),
            task: task,
            evaluation: evaluation,
            clarification: payload.clarification || null,
            draft: draft,
            proposal: proposal,
            receipt: receipt,
            media: payload.media || null,
            extraction: payload.extraction || null,
            dependentMasters: payload.dependent_masters || {},
            dependentMaster: payload.dependent_master || null,
            canPrepareProposal: canPrepareProposal,
            message: payload.message || null,
            errorCode: payload.error_code || null,
        };
    }

    function newClientRequestId() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        return 'req-' + Date.now() + '-' + Math.random().toString(16).slice(2);
    }

    function renderUnifiedWorkflowCard(res, companionText, stagedRef, mount) {
        const aiBaseUrl = resolveAiBaseUrl();
        if (['needs_intent_confirmation', 'source_role_conflict', 'needs_source_confirmation', 'active_task_conflict', 'readonly_summary'].includes(res.status)) {
            renderDecisionCard(res, companionText, mount);
            return;
        }

        const actionCandidates = [
            res.action_key,
            res.draft?.action_key,
            res.task?.action_key,
            res.clarification?.action_key,
            res.proposal?.action_key,
            res.proposal?.preview?.action_key,
            res.normalized_input?.intent_key,
        ].filter(Boolean);
        const actionTypes = new Set(actionCandidates);
        const allowedActions = new Set(Object.keys(ACTION_META_MAP));

        if (actionTypes.size !== 1 || !allowedActions.has(actionCandidates[0])) {
            const warning = $('<section class="alert alert-warning my-3" role="alert"></section>')
                .text('The requested ERP transaction type is missing or conflicting. Nothing was prepared or approved. Confirm the intended transaction in chat.');
            (mount || $('#chat-messages')).append(warning);
            return;
        }

        const verifiedActionKey = actionCandidates[0];
        const initialMedia = res.media || {};
        const initialExtraction = res.extraction || {};
        const baseTaskId = res.task_id || (res.task && res.task.id) || initialMedia.workflow_task_id;

        // Replace existing card bound to the same task_id to prevent duplicate UI cards on live polls/resumes
        let existingWrap = baseTaskId ? $('.ai-unified-workflow-wrap .ai-unified-card[data-task-id="' + baseTaskId + '"]').closest('.ai-unified-workflow-wrap') : $();
        let card;
        let container;
        if (existingWrap.length > 0 && !mount) {
            container = existingWrap.first();
            card = container.find('.ai-unified-card').first();
            card.empty();
        } else {
            container = $('<div class="ai-message ai-message-assistant ai-unified-workflow-wrap"></div>');
            container.append(buildAssistantLabel());
            const bubble = $('<div class="chat-bubble chat-assistant shadow-sm w-100 ai-media-review-bubble"></div>');
            card = $('<div class="card border shadow-none ai-unified-card"></div>');
            bubble.append(card);
            container.append(bubble);
            $('.ai-welcome-box').remove();
            (mount || $('#chat-messages')).append(container);
        }

        card.attr('data-media-id', initialMedia.id || '').attr('data-task-id', baseTaskId || '');

        let currentNorm = normalizeWorkflowReview(res, verifiedActionKey);

        function notifyWorkflowSync(normState, viewStateName) {
            const rev = normState.taskRevision;
            const propVer = normState.proposal?.version || null;
            const propStatus = normState.proposal?.status || null;
            const mappedState = viewStateName === 'booked' ? 'completed' : viewStateName;
            card.attr('data-task-revision', rev)
                .attr('data-action-key', normState.actionKey)
                .attr('data-status', normState.status);
            if (progressController && typeof progressController.syncWorkflowState === 'function' && normState.taskId) {
                progressController.syncWorkflowState(normState.taskId, rev, propVer, propStatus, normState.status);
            }
            $(document).trigger('ai:workflow:card-state', [{
                task_id: normState.taskId || baseTaskId,
                task_revision: rev,
                status: mappedState,
            }]);
        }

        function refreshView(stateName, rawPayload) {
            const mergedPayload = Object.assign({}, rawPayload || currentNorm.raw || {});
            if (!mergedPayload.media && (currentNorm.media || initialMedia.id)) {
                mergedPayload.media = currentNorm.media || initialMedia;
            }
            if (!mergedPayload.extraction && (currentNorm.extraction || initialExtraction.id)) {
                mergedPayload.extraction = currentNorm.extraction || initialExtraction;
            }
            currentNorm = normalizeWorkflowReview(mergedPayload, verifiedActionKey);
            card.empty();

            if (stateName === 'booked') {
                renderBookedView(currentNorm);
            } else if (stateName === 'terminal_unavailable') {
                renderUnavailableView(currentNorm);
            } else if (stateName === 'proposal') {
                renderProposalView(currentNorm);
            } else {
                renderClarificationView(currentNorm);
            }
            notifyWorkflowSync(currentNorm, stateName);
            const chatEl = $('#chat-messages')[0];
            if (chatEl) {
                chatEl.scrollTop = chatEl.scrollHeight;
            }
        }

        function buildMediaPreviewBlock(mediaObj) {
            if (!mediaObj || (!mediaObj.preview_url && (!Array.isArray(mediaObj.pages) || mediaObj.pages.length === 0))) {
                return null;
            }
            const prevWrap = $('<div class="mb-3"></div>');
            const btnToggle = $('<button type="button" class="btn btn-xs btn-outline-secondary py-1 px-2 mb-2 ai-btn-toggle-doc-preview"><i class="dripicons-preview mr-1"></i><span>Preview Document</span></button>');
            const prevBox = $('<div class="border rounded p-2 bg-light text-center mb-2 d-none ai-source-evidence-box"></div>');
            if (mediaObj.source_kind === 'audio' && mediaObj.preview_url) {
                prevBox.append($('<audio controls class="w-100"></audio>').attr('src', mediaObj.preview_url));
            } else if (Array.isArray(mediaObj.pages) && mediaObj.pages.length > 0) {
                mediaObj.pages.forEach(function (pg) {
                    const url = pg.preview_url || pg.url || mediaObj.preview_url;
                    if (url) {
                        prevBox.append($('<img class="img-fluid rounded ai-doc-preview-img mb-1" alt="Source page">').attr('src', url));
                    }
                });
            } else if (mediaObj.preview_url) {
                prevBox.append($('<img class="img-fluid rounded ai-doc-preview-img" alt="Document preview">').attr('src', mediaObj.preview_url));
            }
            btnToggle.on('click', function () {
                prevBox.toggleClass('d-none');
                $(this).find('span').text(prevBox.hasClass('d-none') ? 'Preview Document' : 'Hide Preview');
            });
            return prevWrap.append(btnToggle).append(prevBox);
        }

        function renderUnavailableView(norm) {
            const label = norm.meta.reviewTitle || 'Workflow Review';
            const st = norm.status === 'expired' ? 'Expired' : 'Cancelled';
            const badgeCls = norm.status === 'expired' ? 'badge-warning' : 'badge-secondary';
            const header = $('<div class="card-header bg-white py-3 px-3 border-bottom d-flex justify-content-between align-items-center flex-wrap"></div>');
            header.append($('<h5 class="font-weight-bold mb-0 text-dark"></h5>').text(label));
            header.append($('<span class="badge px-2 py-1"></span>').addClass(badgeCls).text(st));
            const body = $('<div class="card-body p-3 bg-white"></div>');
            body.append($('<div class="alert alert-secondary mb-0 small"></div>').text(
                norm.status === 'expired'
                    ? 'This workflow draft has expired. No ERP records were written; start a new draft to continue.'
                    : 'This workflow draft was cancelled. No ERP records were written.'
            ));
            card.append(header).append(body);
        }

        function renderProposalView(norm) {
            const proposal = norm.proposal || {};
            const preview = proposal.preview || {};
            const draft = norm.draft || {};
            const meta = norm.meta;
            const media = norm.media || {};
            const ext = norm.extraction?.extracted || {};
            const proposalId = proposal.id;
            const version = proposal.version || 1;
            const isStale = Boolean(proposal.is_stale);
            const docTitle = draft.review_title || meta.reviewTitle;

            const header = $('<div class="card-header bg-white py-3 px-3 border-bottom"></div>');
            const topRow = $('<div class="d-flex justify-content-between align-items-center flex-wrap"></div>');
            const titleWrap = $('<div></div>');
            titleWrap.append($('<h5 class="font-weight-bold mb-1 text-dark"></h5>').html('<i class="dripicons-document mr-2 text-primary"></i>' + escapeText(docTitle)));
            const perceptionName = formatModelDisplayName(norm.extraction?.model_key || media.model_key, 'nvidia');
            titleWrap.append($('<div class="small text-muted"></div>').text(media.id ? 'Extracted by ' + perceptionName + ' · Verified by ERP Validation' : 'Prepared from workspace · Verified by ERP Validation'));
            topRow.append(titleWrap);

            const badgeWrap = $('<div class="d-flex align-items-center flex-wrap"></div>');
            badgeWrap.append('<span class="badge ' + (isStale ? 'badge-danger' : 'badge-warning') + ' mr-1 px-2 py-1 font-weight-bold">DRAFT v' + escapeText(version) + (isStale ? ' · Stale Proposal' : ' · Human Approval Required') + '</span>');
            if (norm.actionKey === 'sales_invoice.create.v1' && preview.route_kind) {
                const routeLabels = { direct_invoice: 'Direct Invoice', so_linked: 'SO-Linked', dc_linked: 'DC-Linked' };
                badgeWrap.append($('<span class="badge badge-info mr-1 px-2 py-1"></span>').text(routeLabels[preview.route_kind] || preview.route_kind));
            }
            badgeWrap.append($('<span class="badge ' + (isStale ? 'badge-secondary' : 'badge-success') + ' px-2 py-1 font-weight-bold"><i class="dripicons-checkmark mr-1"></i>' + (isStale ? 'Regeneration needed' : 'Validation passed') + '</span>'));
            topRow.append(badgeWrap);
            header.append(topRow);
            card.append(header);

            const body = $('<div class="card-body p-3 bg-white"></div>');
            if (isStale) {
                body.append('<div class="alert alert-warning py-2 px-3 small mb-3">Draft inputs were edited after this proposal was generated. Request an updated preview in chat before approval.</div>');
            }

            const prevElem = buildMediaPreviewBlock(media);
            if (prevElem) body.append(prevElem);

            const metaBox = $('<div class="row no-gutters ai-meta-grid p-2 mb-3 border rounded bg-light"></div>');
            const partyName = draft.party?.name || (meta.isPurchase ? (preview.supplier?.name || ext.supplier_name) : (preview.customer?.name || preview.customer_name || ext.buyer_name)) || '—';
            const invoiceNo = draft.header?.invoice_number || preview.supplier_invoice_no || preview.reference_no || ext.invoice_number || (['purchase_order.create.v1', 'sales_order.create.v1', 'sales_invoice.create.v1'].includes(norm.actionKey) ? 'Auto-generated on booking' : '—');
            const invoiceDate = draft.header?.date || preview.date || preview.order_date || ext.invoice_date || '—';
            const warehouseName = draft.warehouse?.name || preview.warehouse?.name || 'Not selected';

            metaBox.append('<div class="col-6 mb-2"><small class="text-muted d-block">' + escapeText(meta.partyLabel) + '</small><strong class="text-dark">' + escapeText(partyName) + '</strong></div>');
            metaBox.append('<div class="col-6 mb-2 text-right"><small class="text-muted d-block">Reference / Invoice No</small><strong class="text-dark">' + escapeText(invoiceNo) + '</strong></div>');
            metaBox.append('<div class="col-6"><small class="text-muted d-block">Document Date</small><strong class="text-dark">' + escapeText(invoiceDate) + '</strong></div>');
            metaBox.append('<div class="col-6 text-right"><small class="text-muted d-block">' + escapeText(meta.isPurchase ? 'Warehouse' : 'Dispatch Warehouse') + '</small><strong class="text-dark">' + escapeText(warehouseName) + '</strong></div>');
            body.append(metaBox);

            if (preview.payment_terms) {
                body.append($('<div class="alert alert-light border small ai-po-terms"></div>').text(
                    'Commercial terms: ' + preview.payment_terms.payment_terms_type + ' · ' + preview.payment_terms.credit_days +
                    ' days · ' + preview.payment_terms.due_date + '. No payment is posted by this order.'));
            }

            const items = (Array.isArray(preview.items) && preview.items.length > 0 ? preview.items : (Array.isArray(preview.lines) && preview.lines.length > 0 ? preview.lines : draft.lines)) || [];
            const tableWrap = $('<div class="table-responsive my-2"></div>');
            const table = $('<table class="table table-sm table-hover mb-0 ai-fact-table"></table>');
            table.append('<thead class="thead-light"><tr><th>Product / Optical Spec</th><th class="text-right">Qty</th><th class="text-right">' + escapeText(meta.rateLabel) + '</th><th class="text-right">Amount</th></tr></thead>');
            const tbody = $('<tbody></tbody>');

            if (items.length > 0) {
                items.forEach(function (item) {
                    const tr = $('<tr></tr>');
                    const prodName = item.product_name || item.description || 'Product';
                    const prodCode = item.product_code || item.sku_or_hsn || '';
                    const optSummary = item.optical_summary || formatOpticalSpecSummary(item);
                    const unitLbl = item.unit_label || item.uom || '';
                    const tdProd = $('<td></td>').append($('<div class="font-weight-bold"></div>').text(prodName));
                    if (prodCode) tdProd.append($('<small class="text-muted d-block"></small>').text(prodCode));
                    if (optSummary) tdProd.append($('<span class="badge badge-light border text-dark mt-1"></span>').text(optSummary));
                    tr.append(tdProd);
                    const qtyDisp = item.qty != null ? item.qty : (item.quantity != null ? item.quantity : '—');
                    tr.append($('<td class="text-right"></td>').text(unitLbl ? (qtyDisp + ' ' + unitLbl) : qtyDisp));
                    const unitRate = meta.isSales ? (item.net_unit_price ?? item.unit_price ?? item.rate) : (item.net_unit_cost ?? item.rate);
                    tr.append($('<td class="text-right"></td>').text(formatCurrencyVal(unitRate)));
                    const lineAmt = item.line_total ?? item.total;
                    tr.append($('<td class="text-right font-weight-bold"></td>').text(formatCurrencyVal(lineAmt)));
                    tbody.append(tr);
                });
            } else {
                tbody.append('<tr><td colspan="4" class="text-center text-muted small py-2">No product lines found.</td></tr>');
            }
            table.append(tbody);
            tableWrap.append(table);
            body.append(tableWrap);

            const totals = preview.totals || preview.summary || draft.totals || {};
            const subtotalVal = totals.subtotal ?? ext.subtotal;
            const taxVal = totals.tax_total ?? totals.total_tax ?? ext.tax_amount;
            const grandTotalVal = totals.grand_total ?? ext.total_amount;

            const totalsDiv = $('<div class="row justify-content-end no-gutters mt-2 mb-2"></div>');
            const totalsCol = $('<div class="col-sm-7 col-md-6 text-right"></div>');
            totalsCol.append('<div class="d-flex justify-content-between small text-muted mb-1"><span>Subtotal</span><strong class="text-dark font-weight-normal">' + formatCurrencyVal(subtotalVal) + '</strong></div>');
            totalsCol.append('<div class="d-flex justify-content-between small text-muted mb-2"><span>GST</span><strong class="text-dark font-weight-normal">' + formatCurrencyVal(taxVal) + '</strong></div>');
            const srcTotal = draft.source_totals?.total_amount ?? ext.total_amount;
            if (srcTotal != null && grandTotalVal != null) {
                const diffBadge = Math.abs(Number(srcTotal) - Number(grandTotalVal)) > 1
                    ? ' <span class="badge badge-warning ml-1">Diff</span>'
                    : ' <span class="badge badge-success ml-1">Match</span>';
                totalsCol.append('<div class="d-flex justify-content-between small text-muted mb-1"><span>Source Claimed Total</span><span>' + formatCurrencyVal(srcTotal) + diffBadge + '</span></div>');
            }
            totalsCol.append('<div class="d-flex justify-content-between align-items-baseline border-top pt-2"><span class="font-weight-bold text-dark">ERP Total</span><span class="h5 mb-0 font-weight-bold text-dark">' + formatCurrencyVal(grandTotalVal) + '</span></div>');
            totalsDiv.append(totalsCol);
            body.append(totalsDiv);

            body.append($('<div class="small text-muted border-top pt-2 mt-2 font-italic"></div>').text(
                'Document numbers, taxes, and stock validated by ERP. Real financial writes require explicit human approval.'
            ));

            const feedbackBox = $('<div class="small mt-2 mb-1 ai-action-feedback"></div>');
            body.append(feedbackBox);

            const footer = $('<div class="ai-review-card-actions pt-3 border-top mt-2"></div>');
            const btnEdit = $('<button type="button" class="btn btn-sm btn-outline-secondary py-1 px-3 ai-btn-edit-bill"></button>').text(meta.editBtn);
            const rightWrap = $('<div class="ai-review-btn-group"></div>');
            const pdfUrl = aiBaseUrl + '/proposals/' + proposalId + '/pdf';
            const btnDraft = $('<button type="button" class="btn btn-sm btn-outline-primary py-1 px-2 btn-preview-pdf" data-pdf-url="' + escapeText(pdfUrl) + '"><i class="dripicons-document mr-1"></i>Draft PDF</button>');
            const btnApprove = $('<button type="button" class="btn btn-sm btn-success px-3 py-1 font-weight-bold ai-btn-approve-bill"><i class="dripicons-checkmark mr-1"></i>' + escapeText(meta.approveBtn) + '</button>');

            if (isStale) {
                btnApprove.prop('disabled', true).attr('title', 'Proposal is stale; regenerate preview before approval.');
            }

            btnEdit.text('Reject').removeClass('ai-btn-edit-bill').on('click', () => {
                btnEdit.add(btnApprove).prop('disabled', true);
                $.ajax({url: aiBaseUrl + '/proposals/' + encodeURIComponent(proposalId) + '/reject',
                    method: 'POST', headers: baseHeaders(true), data: JSON.stringify({expected_version: version})})
                    .done(() => { footer.remove(); feedbackBox.text('Proposal rejected.'); })
                    .fail(xhr => {
                        btnEdit.prop('disabled', false);
                        btnApprove.prop('disabled', isStale);
                        feedbackBox.text(xhr.responseJSON?.message || 'Rejection failed.');
                    });
            });

            btnApprove.on('click', function () {
                if (isStale) return;
                btnApprove.prop('disabled', true).html('<span class="spinner-border spinner-border-sm mr-1"></span>Approving...');
                btnEdit.prop('disabled', true);
                feedbackBox.empty();

                $.ajax({
                    url: aiBaseUrl + '/proposals/' + proposalId + '/approve',
                    method: 'POST',
                    headers: baseHeaders(true),
                    data: JSON.stringify({ expected_version: version }),
                    success: function (resApprove) {
                        if (resApprove.status === 'completed') {
                            const nextRaw = Object.assign({}, currentNorm.raw, {
                                status: 'completed',
                                task_status: 'completed',
                                receipt: (resApprove.execution && resApprove.execution.receipt) || {},
                            });
                            refreshView('booked', nextRaw);
                        } else if (resApprove.status === 'queued') {
                            feedbackBox.html('<span class="badge badge-info p-2">Execution queued in background. Check back in a moment.</span>');
                        } else {
                            feedbackBox.html('<span class="badge badge-success p-2">Approved.</span>');
                        }
                    },
                    error: function (xhr) {
                        btnApprove.prop('disabled', false).html('<i class="dripicons-checkmark mr-1"></i>' + escapeText(meta.approveBtn));
                        btnEdit.prop('disabled', false);
                        const err = xhr.responseJSON || {};
                        const msg = err.message || err.error_message || 'Approval failed.';
                        feedbackBox.html($('<div class="alert alert-danger py-1 px-2 mb-0"></div>').text(msg));
                    }
                });
            });

            rightWrap.append(btnDraft).append(btnApprove);
            footer.append(btnEdit).append(rightWrap);
            body.append(footer);
            card.append(body);
        }

        function renderBookedView(norm) {
            const receipt = norm.receipt || {};
            const meta = norm.meta;
            const refNo = receipt.details?.reference_no || receipt.reference_no || receipt.resource_id || 'ERP-BOOKED';
            const resId = receipt.resource_id || receipt.details?.sale_id || receipt.details?.purchase_id || receipt.details?.purchase_order_id || receipt.details?.sales_order_id || receipt.details?.id || receipt.details?.reference_no;
            const pdfUrl = resId ? (aiBaseUrl + '/documents/' + meta.pdfDocType + '/' + encodeURIComponent(resId) + '/pdf') : null;
            const downloadUrl = pdfUrl ? (pdfUrl + (pdfUrl.indexOf('?') === -1 ? '?download=1' : '&download=1')) : null;

            const header = $('<div class="card-header bg-white py-3 px-3 border-bottom"></div>');
            const topRow = $('<div class="d-flex justify-content-between align-items-center flex-wrap"></div>');
            topRow.append($('<h5 class="font-weight-bold mb-0 text-success"></h5>').html('<i class="dripicons-checkmark mr-2"></i>ERP ' + escapeText(meta.label) + ' Created'));
            topRow.append($('<span class="badge badge-success px-2 py-1 font-weight-bold"><i class="dripicons-checkmark mr-1"></i>Booked</span>'));
            header.append(topRow);
            card.append(header);

            const body = $('<div class="card-body p-3 bg-white"></div>');
            const successBox = $('<div class="alert alert-success p-3 border-success mb-0"></div>');
            successBox.append('<h6 class="font-weight-bold text-success mb-1">Voucher Booked: ' + escapeText(refNo) + '</h6>');
            const bookedWarehouse = receipt.details?.warehouse_name || norm.draft?.warehouse?.name || 'warehouse';
            const impactDesc = norm.actionKey === 'sales_invoice.create.v1'
                ? ('Status: Successfully posted to Accounts Receivable and sales ledger from ' + bookedWarehouse + '.')
                : (norm.actionKey === 'purchase_order.create.v1' || norm.actionKey === 'sales_order.create.v1'
                    ? ('Status: Successfully posted to Orders in ' + bookedWarehouse + '.')
                    : ('Status: Successfully posted to Accounts Payable and inventory updated in ' + bookedWarehouse + '.'));
            successBox.append($('<div class="small text-muted mb-3"></div>').text(impactDesc));

            const btnRow = $('<div class="d-flex align-items-center flex-wrap"></div>');
            if (pdfUrl) {
                const downloadFilename = (refNo ? String(refNo).replace(/[^a-zA-Z0-9_\-]/g, '_') : 'Receipt') + '.pdf';
                btnRow.append($('<button type="button" class="btn btn-sm btn-outline-primary py-1 px-2 mr-2 mb-1 btn-preview-pdf"><i class="dripicons-preview mr-1"></i>View PDF in Chat</button>').attr('data-pdf-url', pdfUrl).attr('data-title', refNo));
                btnRow.append($('<a class="btn btn-sm btn-primary py-1 px-2 mb-1" target="_blank"><i class="dripicons-download mr-1"></i>Download PDF Receipt</a>').attr('href', downloadUrl).attr('download', downloadFilename));
            }
            successBox.append(btnRow);
            body.append(successBox);
            card.append(body);
        }

        function renderClarificationView(norm, expanded = false) {
            const currentTaskId = norm.taskId || baseTaskId;
            const currentRev = norm.taskRevision;
            const draft = norm.draft;
            const meta = norm.meta;
            const clarifyObj = norm.clarification || {};
            const reqInputs = Array.isArray(norm.evaluation?.required_inputs) && norm.evaluation.required_inputs.length > 0
                ? norm.evaluation.required_inputs
                : (Array.isArray(clarifyObj.required_inputs) ? clarifyObj.required_inputs : []);
            const mediaObj = norm.media || {};
            const docTitle = draft.review_title || meta.reviewTitle;
            const focus = clarifyObj.question;
            if (currentTaskId && cfg.guidedDialogue) {
                const summary = $('<section class="p-3" aria-live="polite"></section>').appendTo(card);
                $('<strong></strong>').text(docTitle).appendTo(summary);
                const preview = buildMediaPreviewBlock(mediaObj);
                if (preview) summary.append(preview);
                for (const line of draft.lines || []) {
                    $('<p class="small mb-1"></p>').text([line.product_name, line.qty, line.rate].filter(v => v != null).join(' · ')).appendTo(summary);
                }
                for (const issue of reqInputs) {
                    $('<div class="small"></div>').text([issue.label || issue.field, issue.reason].filter(Boolean).join(' — ')).appendTo(summary);
                }
                $('<p class="mt-2 mb-0"></p>').text(focus?.message || norm.raw.message ||
                    (norm.canPrepareProposal ? 'Say “prepare for review” in chat.' : 'Reply with the missing details in chat.')).appendTo(summary);
                return;
            }
            if (!expanded && focus && currentTaskId && !norm.canPrepareProposal && !norm.raw.dependent_master) {
                const block = $('<section class="p-3" aria-live="polite"></section>').appendTo(card);
                $('<strong></strong>').text(docTitle).appendTo(block);
                $('<p class="mt-2 mb-2"></p>').text(focus.message).appendTo(block);
                if (focus.guidance) $('<p class="small text-muted"></p>').text(focus.guidance).appendTo(block);
                const feedback = $('<div role="alert" class="small text-danger"></div>');
                const epoch = activeScopeEpoch;
                let saving = false;
                function submit(value, accepted) {
                    if (!String(value).trim() || saving || epoch !== activeScopeEpoch) return;
                    saving = true;
                    block.find('button').prop('disabled', true);
                    $.ajax({
                        url: aiBaseUrl + '/workflow-tasks/' + encodeURIComponent(currentTaskId) + '/inputs',
                        method: 'PATCH', headers: baseHeaders(true),
                        data: JSON.stringify({expected_revision: currentRev, client_request_id: window.crypto?.randomUUID?.(),
                            corrections: [{field: focus.field, value, confirmation: 'user_edited'}]}),
                    }).done(next => {
                        if (epoch !== activeScopeEpoch) return;
                        accepted?.();
                        refreshView('clarification', next);
                    }).fail(xhr => {
                        feedback.text(Object.values(xhr.responseJSON?.errors || {}).flat()[0] || xhr.responseJSON?.message || 'Check this value and try again.');
                    }).always(() => { saving = false; block.find('button').prop('disabled', false); });
                }
                const candidates = focus.issue.candidates || [];
                for (const option of candidates.slice(0, 6)) {
                    if (option.id == null) continue;
                    $('<button type="button" class="btn btn-sm btn-outline-primary mr-2 mb-2"></button>')
                        .text(option.label || option.name || option.id).on('click', () => submit(option.id)).appendTo(block);
                }
                if (focus.field !== 'items') {
                    const input = $('<input class="form-control mb-2">').attr('aria-label', focus.message).appendTo(block);
                    input.on('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); submit(input.val()); } });
                    $('<button type="button" class="btn btn-sm btn-primary mr-2">Continue</button>')
                        .on('click', () => submit(input.val())).appendTo(block);
                    bindQuestion(block, submit, value => /^[+-]?\d[\d.-]*$/.test(value) ||
                        candidates.some(c => String(c.name ?? '').toLowerCase() === value.toLowerCase()));
                }
                $('<button type="button" class="btn btn-sm btn-link">Review all details</button>').on('click', () => {
                    card.empty();
                    renderClarificationView(norm, true);
                }).appendTo(block);
                block.append(feedback);
                return;
            }

            // Track removals and dirty state locally for lossless Save vs Generate Preview separation
            const removedLineIds = new Set();
            let isDirty = false;

            const statusBadge = norm.proposal?.is_stale
                ? { cls: 'badge-danger', text: 'Proposal Stale · Revalidate' }
                : (norm.canPrepareProposal
                    ? { cls: 'badge-success', text: 'Ready for Preview' }
                    : { cls: 'badge-warning', text: 'Details Required' });

            const header = $('<div class="card-header bg-white py-3 px-3 border-bottom"></div>');
            const topRow = $('<div class="d-flex justify-content-between align-items-center flex-wrap"></div>');
            const titleWrap = $('<div></div>');
            titleWrap.append($('<h5 class="font-weight-bold mb-1 text-dark"></h5>').html('<i class="dripicons-document-edit mr-2 text-primary"></i>' + escapeText(docTitle)));
            const subtitle = norm.canPrepareProposal
                ? ('Revision #' + currentRev + ' · Ready to generate authoritative ERP preview')
                : ('Revision #' + currentRev + ' · ' + reqInputs.length + ' detail' + (reqInputs.length === 1 ? '' : 's') + ' need attention');
            titleWrap.append($('<div class="small text-muted"></div>').text(subtitle));
            topRow.append(titleWrap);
            topRow.append($('<span class="badge px-2 py-1 font-weight-bold ai-review-status-pill"></span>').addClass(statusBadge.cls).text(statusBadge.text));
            header.append(topRow);
            card.append(header);

            const body = $('<div class="card-body p-3 bg-white"></div>');

            // B19 Guard: Malformed / empty clarification must show actionable reload error, never fake zero dead end
            if (norm.status === 'needs_input' && !norm.canPrepareProposal && reqInputs.length === 0 && (!draft.lines || draft.lines.length === 0)) {
                const errBanner = $('<div class="alert alert-danger py-2 px-3 small mb-3 d-flex justify-content-between align-items-center flex-wrap"></div>');
                errBanner.append($('<span></span>').text('Clarification metadata is missing or incomplete. No ERP records were modified.'));
                const btnReloadMalformed = $('<button type="button" class="btn btn-xs btn-outline-danger ai-btn-reload-task">Reload Task</button>');
                btnReloadMalformed.on('click', function () {
                    btnReloadMalformed.prop('disabled', true).text('Reloading...');
                    $.ajax({ url: aiBaseUrl + '/workflow-tasks/' + currentTaskId, method: 'GET', headers: baseHeaders(false) })
                        .done(function (latest) { refreshView(latest.proposal && !latest.proposal.is_stale && latest.status === 'proposal_created' ? 'proposal' : 'clarification', latest); })
                        .fail(function () { btnReloadMalformed.prop('disabled', false).text('Reload Task'); });
                });
                errBanner.append(btnReloadMalformed);
                body.append(errBanner);
                card.append(body);
                return;
            }

            // B14 Guard: Master committed / parent resume failed banner
            if (norm.status === 'master_created_parent_pending' || norm.dependentMaster?.status === 'master_created_parent_pending' || norm.errorCode === 'PARENT_RESUMPTION_REQUIRED') {
                const pendBanner = $('<div class="alert alert-warning py-2 px-3 small mb-3 d-flex justify-content-between align-items-center flex-wrap ai-parent-pending-banner"></div>');
                pendBanner.append($('<span></span>').text(norm.message || 'Master record created in ERP. Review and save remaining parent draft fields to resume without creating duplicates.'));
                const btnResume = $('<button type="button" class="btn btn-xs btn-outline-primary ai-btn-retry-resume">Refresh Parent Task</button>');
                btnResume.on('click', function () {
                    btnResume.prop('disabled', true).text('Refreshing...');
                    $.ajax({ url: aiBaseUrl + '/workflow-tasks/' + currentTaskId, method: 'GET', headers: baseHeaders(false) })
                        .done(function (latest) { refreshView('clarification', latest); })
                        .fail(function () { btnResume.prop('disabled', false).text('Refresh Parent Task'); });
                });
                pendBanner.append(btnResume);
                body.append(pendBanner);
            }

            const prevElem = buildMediaPreviewBlock(mediaObj);
            if (prevElem) body.append(prevElem);

            // Helper: snapshot in-progress DOM edits before inline master creation re-renders parent state
            function snapshotUnsavedDomState() {
                const snap = { header: {}, linesById: {} };
                body.find('.ai-header-field').each(function () {
                    const $el = $(this);
                    const f = $el.attr('data-field');
                    const orig = $el.attr('data-orig') ?? '';
                    const cur = $el.is(':checkbox') ? ($el.is(':checked') ? '1' : '0') : String($el.val() ?? '');
                    if (f && cur !== orig) snap.header[f] = $el.is(':checkbox') ? $el.is(':checked') : cur;
                });
                body.find('tr.ai-line-item-row').each(function () {
                    const $r = $(this);
                    const lid = $r.attr('data-client-line-id');
                    if (!lid) return;
                    snap.linesById[lid] = {
                        qty: String($r.find('.ai-line-qty').val() ?? ''),
                        qtyDirty: String($r.find('.ai-line-qty').val() ?? '') !== String($r.find('.ai-line-qty').attr('data-orig') ?? ''),
                        rate: String($r.find('.ai-line-rate').val() ?? ''),
                        rateDirty: String($r.find('.ai-line-rate').val() ?? '') !== String($r.find('.ai-line-rate').attr('data-orig') ?? ''),
                        unit: String($r.find('.ai-line-unit').val() ?? ''),
                        unitDirty: String($r.find('.ai-line-unit').val() ?? '') !== String($r.find('.ai-line-unit').attr('data-orig') ?? ''),
                    };
                });
                return snap;
            }

            function restoreUnsavedDomState(snap) {
                if (!snap) return;
                Object.keys(snap.header || {}).forEach(function (f) {
                    const $el = card.find('.ai-header-field[data-field="' + f + '"]');
                    if ($el.length) {
                        if ($el.is(':checkbox')) $el.prop('checked', Boolean(snap.header[f]));
                        else $el.val(snap.header[f]);
                        isDirty = true;
                    }
                });
                Object.keys(snap.linesById || {}).forEach(function (lid) {
                    const saved = snap.linesById[lid];
                    const $r = card.find('tr.ai-line-item-row[data-client-line-id="' + lid + '"]');
                    if (!$r.length) return;
                    if (saved.qtyDirty) { $r.find('.ai-line-qty').val(saved.qty); isDirty = true; }
                    if (saved.rateDirty) { $r.find('.ai-line-rate').val(saved.rate); isDirty = true; }
                    if (saved.unitDirty && saved.unit) { $r.find('.ai-line-unit').val(saved.unit); isDirty = true; }
                    recalcDraftTotals();
                });
                updateFooterButtonStates();
            }

            // 1. Party, Warehouse & Header Controls
            const formRoot = $('<div class="ai-clarification-form"></div>');
            const controlsRow = $('<div class="row no-gutters mb-3"></div>');

            function renderEntityControlBox(colClass, title, fieldName, entityType, currentSummary, reqIssue) {
                const col = $('<div></div>').addClass(colClass);
                const box = $('<div class="border rounded p-2 bg-light h-100 ai-entity-control-box"></div>').attr('data-entity-field', fieldName);
                const top = $('<div class="d-flex justify-content-between align-items-center mb-1"></div>');
                top.append($('<small class="font-weight-bold text-dark"></small>').text(title));
                const isResolved = Boolean(currentSummary && currentSummary.id);
                const stBadge = $('<span class="badge"></span>')
                    .addClass(isResolved ? 'badge-success' : (reqIssue ? 'badge-warning' : 'badge-secondary'))
                    .text(isResolved ? 'Resolved' : (reqIssue ? 'Missing' : 'Optional'));
                top.append(stBadge);
                box.append(top);

                const hiddenId = $('<input type="hidden" class="ai-header-field ai-entity-id-input">')
                    .attr('data-field', fieldName)
                    .attr('data-orig', currentSummary?.id ? String(currentSummary.id) : '')
                    .val(currentSummary?.id ? String(currentSummary.id) : '');
                box.append(hiddenId);

                const dispRow = $('<div class="d-flex justify-content-between align-items-center mb-2"></div>');
                const dispName = $('<strong class="small text-dark ai-entity-display-name"></strong>')
                    .text(currentSummary?.name || (reqIssue?.current_value && typeof reqIssue.current_value === 'string' ? reqIssue.current_value : 'Not selected'));
                dispRow.append(dispName);
                box.append(dispRow);

                if (reqIssue?.reason) {
                    box.append($('<div class="small text-warning mb-2"></div>').text(reqIssue.reason));
                }

                const btnBar = $('<div class="d-flex flex-wrap align-items-center"></div>');
                const btnBrowseClass = entityType === 'warehouse' ? ' ai-btn-browse-warehouse' : '';
                const btnChoose = $('<button type="button" class="btn btn-xs btn-outline-secondary mr-1 mb-1 ai-btn-pick-entity' + btnBrowseClass + '"><i class="dripicons-search mr-1"></i>' + (isResolved ? 'Change' : 'Select') + '</button>');
                const canCreate = !reqIssue || !Array.isArray(reqIssue.resolution_options) || reqIssue.resolution_options.some(function (o) { return o.key === 'create_new' && o.can_create !== false; });
                btnBar.append(btnChoose);

                const slotEditClass = entityType === 'warehouse' ? ' ai-edit-picker-container' : '';
                const slotContainer = $('<div class="ai-inline-slot-container ai-entity-picker-slot' + slotEditClass + ' mt-2 d-none"></div>');
                btnChoose.on('click', function () {
                    if (!slotContainer.hasClass('d-none') && slotContainer.find('.ai-entity-picker').length > 0) {
                        slotContainer.addClass('d-none').empty();
                        return;
                    }
                    if (!window.AiEntityPicker) return;
                    slotContainer.removeClass('d-none');
                    window.AiEntityPicker.renderPicker(slotContainer, {
                        entityType: entityType,
                        taskId: currentTaskId,
                        taskRevision: currentRev,
                        fieldPath: fieldName,
                        selectedId: hiddenId.val() || null,
                        initialQuery: typeof reqIssue?.current_value === 'string' ? reqIssue.current_value : '',
                        aiBaseUrl: aiBaseUrl,
                        onSelect: function (ent) {
                            hiddenId.val(ent.id);
                            dispName.text(ent.name || ent.display);
                            stBadge.removeClass('badge-warning badge-secondary').addClass('badge-success').text('Selected');
                            btnChoose.html('<i class="dripicons-search mr-1"></i>Change');
                            slotContainer.addClass('d-none').empty();
                            markDirty();
                        },
                        onCreateRequested: function () { openInlineMasterCreate(); },
                        onCancel: function () { slotContainer.addClass('d-none').empty(); }
                    });
                });

                function openInlineMasterCreate() {
                    if (!window.AiMasterCreatePanel) return;
                    const domSnap = snapshotUnsavedDomState();
                    slotContainer.removeClass('d-none');
                    window.AiMasterCreatePanel.render(slotContainer, {
                        taskId: currentTaskId,
                        field: fieldName,
                        entityType: entityType,
                        initialName: (typeof reqIssue?.current_value === 'string' ? reqIssue.current_value : '') || currentSummary?.name || '',
                        expectedParentRevision: currentRev,
                        isOptical: Boolean(draft.is_optical_profile),
                        isSales: meta.isSales,
                        isPurchase: meta.isPurchase,
                        aiBaseUrl: aiBaseUrl,
                        baseHeaders: baseHeaders,
                        onUseExisting: function (ent) {
                            hiddenId.val(ent.id);
                            dispName.text(ent.name || ent.display);
                            stBadge.removeClass('badge-warning badge-secondary').addClass('badge-success').text('Selected');
                            slotContainer.addClass('d-none').empty();
                            markDirty();
                        },
                        onCompleted: function (execRes) {
                            slotContainer.addClass('d-none').empty();
                            if (execRes && (execRes.task || execRes.draft || execRes.status === 'master_created_parent_pending')) {
                                refreshView('clarification', execRes);
                                restoreUnsavedDomState(domSnap);
                            } else if (execRes && execRes.status === 'used_existing' && execRes.newly_created?.resource_id) {
                                hiddenId.val(execRes.newly_created.resource_id);
                                dispName.text(execRes.newly_created.name || 'Selected');
                                markDirty();
                            }
                        },
                        onCancel: function () { slotContainer.addClass('d-none').empty(); }
                    });
                }

                if (canCreate && window.AiMasterCreatePanel) {
                    const btnCreate = $('<button type="button" class="btn btn-xs btn-outline-primary mb-1 ai-btn-create-master"><i class="dripicons-plus mr-1"></i>Create New ' + escapeText(title) + '</button>')
                        .attr('data-field', fieldName)
                        .attr('data-entity-type', entityType);
                    btnCreate.on('click', openInlineMasterCreate);
                    btnBar.append(btnCreate);
                }

                box.append(btnBar).append(slotContainer);
                col.append(box);
                return col;
            }

            if (meta.partyRole) {
                const partyField = meta.partyRole === 'customer' ? 'customer_id' : 'supplier_id';
                const partyIssue = reqInputs.find(function (i) { return i.field === partyField; });
                controlsRow.append(renderEntityControlBox('col-md-6 pr-md-2 mb-2', meta.partyLabel, partyField, meta.partyRole, draft.party, partyIssue));
            }
            const whIssue = reqInputs.find(function (i) { return i.field === 'warehouse_id'; });
            controlsRow.append(renderEntityControlBox(meta.partyRole ? 'col-md-6 pl-md-2 mb-2' : 'col-12 mb-2', meta.isPurchase ? 'Warehouse' : 'Dispatch Warehouse', 'warehouse_id', 'warehouse', draft.warehouse, whIssue));
            formRoot.append(controlsRow);

            // Header Metadata Row (Date, Invoice/Ref No, Non-GST, Payment Terms, Optical Order Headers)
            const headerFieldsGrid = $('<div class="form-row border rounded p-2 mb-3 bg-light"></div>');
            const h = draft.header || {};
            headerFieldsGrid.append(
                '<div class="form-group col-sm-6 col-md-4 mb-2">' +
                '<label class="small font-weight-bold text-dark mb-1">Document Date</label>' +
                '<input type="date" class="form-control form-control-sm ai-header-field" data-field="date" data-orig="' + escapeText(h.date || '') + '" value="' + escapeText(h.date || '') + '">' +
                '</div>' +
                '<div class="form-group col-sm-6 col-md-4 mb-2">' +
                '<label class="small font-weight-bold text-dark mb-1">' + escapeText(meta.isPurchase ? 'Supplier Invoice / Ref' : 'Customer Reference') + '</label>' +
                '<input type="text" class="form-control form-control-sm ai-header-field" data-field="' + escapeText(meta.invoiceNoField) + '" data-orig="' + escapeText(h[meta.invoiceNoField] || h.invoice_number || '') + '" value="' + escapeText(h[meta.invoiceNoField] || h.invoice_number || '') + '">' +
                '</div>' +
                '<div class="form-group col-sm-6 col-md-4 mb-2 d-flex align-items-end">' +
                '<div class="form-check mb-1">' +
                '<input type="checkbox" class="form-check-input ai-header-field" id="ai-non-gst-' + escapeText(currentTaskId) + '" data-field="is_non_gst" data-orig="' + (h.is_non_gst ? '1' : '0') + '"' + (h.is_non_gst ? ' checked' : '') + '>' +
                '<label class="form-check-label small font-weight-bold text-dark" for="ai-non-gst-' + escapeText(currentTaskId) + '">Non-GST / Exempt Supply</label>' +
                '</div></div>'
            );

            const termsIssue = reqInputs.find(function (i) { return i.field === 'payment_terms_type'; });
            if (h.payment_terms_type || termsIssue || norm.actionKey === 'purchase_order.create.v1') {
                const curTerms = h.payment_terms_type || '';
                headerFieldsGrid.append(
                    '<div class="form-group col-sm-6 col-md-4 mb-2">' +
                    '<label class="small font-weight-bold text-dark mb-1">Payment Terms</label>' +
                    '<select class="form-control form-control-sm ai-header-field" data-field="payment_terms_type" data-orig="' + escapeText(curTerms) + '">' +
                    '<option value="">-- Select --</option>' +
                    '<option value="credit"' + (curTerms === 'credit' ? ' selected' : '') + '>Credit</option>' +
                    '<option value="cash"' + (curTerms === 'cash' ? ' selected' : '') + '>Cash</option>' +
                    '<option value="advance"' + (curTerms === 'advance' ? ' selected' : '') + '>Advance</option>' +
                    '</select></div>' +
                    '<div class="form-group col-sm-6 col-md-4 mb-2">' +
                    '<label class="small font-weight-bold text-dark mb-1">Credit Days</label>' +
                    '<input type="number" min="0" class="form-control form-control-sm ai-header-field" data-field="credit_days" data-orig="' + escapeText(h.credit_days ?? '') + '" value="' + escapeText(h.credit_days ?? '') + '">' +
                    '</div>'
                );
            }

            if (draft.is_optical_profile && meta.isSales) {
                headerFieldsGrid.append(
                    '<div class="form-group col-sm-4 mb-2">' +
                    '<label class="small text-muted font-weight-bold mb-1">Optical Order No</label>' +
                    '<input type="text" class="form-control form-control-sm ai-header-field" data-field="customer_order_no" data-orig="' + escapeText(h.customer_order_no || '') + '" value="' + escapeText(h.customer_order_no || '') + '">' +
                    '</div>' +
                    '<div class="form-group col-sm-4 mb-2">' +
                    '<label class="small text-muted font-weight-bold mb-1">Doctor / Optometrist</label>' +
                    '<input type="text" class="form-control form-control-sm ai-header-field" data-field="doctor_name" data-orig="' + escapeText(h.doctor_name || '') + '" value="' + escapeText(h.doctor_name || '') + '">' +
                    '</div>' +
                    '<div class="form-group col-sm-4 mb-2">' +
                    '<label class="small text-muted font-weight-bold mb-1">Patient / Wearer Name</label>' +
                    '<input type="text" class="form-control form-control-sm ai-header-field" data-field="patient_name" data-orig="' + escapeText(h.patient_name || '') + '" value="' + escapeText(h.patient_name || '') + '">' +
                    '</div>'
                );
            }
            formRoot.append(headerFieldsGrid);

            // Remaining blocking inputs (other than party, warehouse, header fields above, and item line fields rendered inline)
            const handledFields = new Set(['customer_id', 'supplier_id', 'warehouse_id', 'date', 'is_non_gst', 'payment_terms_type', 'credit_days', 'items', meta.invoiceNoField, 'customer_order_no', 'doctor_name', 'patient_name']);
            const remainingIssues = reqInputs.filter(function (inp) {
                if (!inp.field) return false;
                if (handledFields.has(inp.field)) return false;
                if (inp.field.indexOf('items[') === 0 || inp.field.indexOf('items.') === 0) return false;
                return true;
            });

            if (remainingIssues.length > 0) {
                const extraBox = $('<div class="border rounded p-2 mb-3 bg-light ai-extra-required-inputs"></div>');
                extraBox.append('<div class="small font-weight-bold text-dark mb-2"><i class="dripicons-warning text-warning mr-1"></i>Additional Required Details</div>');
                remainingIssues.forEach(function (inp) {
                    const fWrap = $('<div class="form-group mb-2"></div>');
                    fWrap.append($('<label class="small font-weight-bold text-dark mb-1"></label>').text(inp.label || inp.field));
                    if (inp.reason) fWrap.append($('<small class="text-muted d-block mb-1"></small>').text(inp.reason));
                    const cur = inp.current_value != null && typeof inp.current_value !== 'object' ? String(inp.current_value) : '';
                    if (Array.isArray(inp.candidates) && inp.candidates.length > 0) {
                        const sel = $('<select class="form-control form-control-sm ai-extra-field"></select>')
                            .attr('data-field', inp.field).attr('data-orig', cur);
                        sel.append('<option value="">-- Choose ' + escapeText(inp.label || 'Option') + ' --</option>');
                        inp.candidates.forEach(function (c) {
                            const o = $('<option></option>').attr('value', c.id).text(c.display || c.name || c.code);
                            if (cur !== '' && String(c.id) === cur) o.prop('selected', true);
                            sel.append(o);
                        });
                        fWrap.append(sel);
                    } else {
                        fWrap.append($('<input type="text" class="form-control form-control-sm ai-extra-field">')
                            .attr('data-field', inp.field).attr('data-orig', cur).val(cur));
                    }
                    extraBox.append(fWrap);
                });
                formRoot.append(extraBox);
            }

            // 2. Interactive Line Items & Optical Spec Table
            const linesPanel = $('<div class="border rounded p-2 mb-3 bg-white"></div>');
            const linesTop = $('<div class="d-flex justify-content-between align-items-center mb-2 flex-wrap"></div>');
            linesTop.append('<h6 class="font-weight-bold text-dark mb-0 small text-uppercase"><i class="dripicons-cart mr-1 text-primary"></i>Line Items &amp; Specifications</h6>');
            const btnAddLine = $('<button type="button" class="btn btn-xs btn-outline-primary ai-btn-add-line"><i class="dripicons-plus mr-1"></i>+ Add Line Item</button>');
            linesTop.append(btnAddLine);
            linesPanel.append(linesTop);

            const tableContainer = $('<div class="table-responsive"></div>');
            const linesTable = $('<table class="table table-sm table-bordered ai-clarify-lines-table mb-0"></table>');
            linesTable.append(
                '<thead class="thead-light"><tr>' +
                '<th class="ai-col-product">Product &amp; Specs</th>' +
                '<th class="ai-col-unit">UOM</th>' +
                '<th class="ai-col-qty text-right">Qty</th>' +
                '<th class="ai-col-rate text-right">' + escapeText(meta.rateLabel) + '</th>' +
                '<th class="ai-col-amount text-right">Amount</th>' +
                '<th class="ai-col-act"></th>' +
                '</tr></thead>'
            );
            const linesTbody = $('<tbody></tbody>');
            linesTable.append(linesTbody);
            tableContainer.append(linesTable);
            linesPanel.append(tableContainer);
            formRoot.append(linesPanel);

            // Totals & Source comparison summary bar
            const summaryBar = $('<div class="row no-gutters border rounded p-2 mb-3 bg-light align-items-center"></div>');
            const totalsSummaryCol = $('<div class="col-md-7 small text-muted ai-draft-totals-note"></div>');
            const totalsValuesCol = $('<div class="col-md-5 text-md-right small ai-draft-totals-values"></div>');
            summaryBar.append(totalsSummaryCol).append(totalsValuesCol);
            formRoot.append(summaryBar);

            const inlineMasterHost = $('<div class="ai-line-master-host mb-3 d-none"></div>');
            formRoot.append(inlineMasterHost);

            const availUnits = Array.isArray(draft.available_units) ? draft.available_units : [];
            let lineSeq = (draft.lines || []).length;

            function recalcDraftTotals() {
                let sum = 0;
                let hasPendingRate = false;
                let hasAnyLine = false;
                linesTbody.find('tr.ai-line-item-row').each(function () {
                    hasAnyLine = true;
                    const $row = $(this);
                    const qRaw = String($row.find('.ai-line-qty').val() ?? '').trim();
                    const rRaw = String($row.find('.ai-line-rate').val() ?? '').trim();
                    const q = qRaw !== '' ? Number(qRaw) : NaN;
                    const r = rRaw !== '' ? Number(rRaw) : NaN;
                    if (!isNaN(q) && q > 0 && !isNaN(r) && r >= 0) {
                        const lineAmt = q * r;
                        sum += lineAmt;
                        $row.find('.ai-line-total').removeClass('text-warning').addClass('text-dark').text(formatCurrencyVal(lineAmt));
                    } else {
                        hasPendingRate = true;
                        $row.find('.ai-line-total').removeClass('text-dark').addClass('text-warning').text('—');
                    }
                });

                if (draft.totals?.validated && !isDirty && !hasPendingRate) {
                    totalsSummaryCol.text('Authoritative ERP calculation verified.');
                    totalsValuesCol.html(
                        '<div>Subtotal: <strong>' + formatCurrencyVal(draft.totals.subtotal) + '</strong> · GST: <strong>' + formatCurrencyVal(draft.totals.tax_total) + '</strong></div>' +
                        '<div class="font-weight-bold text-dark">ERP Total: ' + formatCurrencyVal(draft.totals.grand_total) + '</div>'
                    );
                } else {
                    totalsSummaryCol.text(hasPendingRate
                        ? 'Enter all missing quantities and rates to calculate line subtotal.'
                        : 'Preliminary line subtotal only; GST & rounding calculate on Generate Preview.');
                    totalsValuesCol.html(
                        '<div class="font-weight-bold text-dark">Line Subtotal: ' + (hasAnyLine && !hasPendingRate ? formatCurrencyVal(sum) : 'Pending') + '</div>'
                    );
                }
            }

            const saveBtn = $('<button type="button" class="btn btn-sm btn-outline-primary px-3 ai-btn-submit-clarify ai-btn-save-details"><i class="dripicons-checkmark mr-1"></i>Save Details</button>');
            const previewBtn = $('<button type="button" class="btn btn-sm btn-primary px-3 font-weight-bold ai-btn-generate-preview"><i class="dripicons-preview mr-1"></i>Generate Preview</button>');

            function markDirty() {
                isDirty = true;
                updateFooterButtonStates();
            }

            function updateFooterButtonStates() {
                const canPrevNow = Boolean(norm.canPrepareProposal && !isDirty);
                previewBtn.prop('disabled', !canPrevNow);
                if (isDirty) {
                    previewBtn.attr('title', 'Click Save Details first before generating preview.');
                } else if (!norm.canPrepareProposal) {
                    previewBtn.attr('title', 'Resolve missing required fields before generating preview.');
                } else {
                    previewBtn.attr('title', 'Generate GST-validated ERP preview');
                }
            }

            function renderLineRow(lineData, isNewLine) {
                const clientLineId = lineData.client_line_id || ('line-' + (lineSeq++));
                const origProdId = lineData.product_id ? String(lineData.product_id) : '';
                const origProdName = lineData.product_name || lineData.product_query || '';
                const origUnitId = lineData.unit_id != null ? String(lineData.unit_id) : '';
                const origQty = lineData.qty != null ? String(lineData.qty) : '';
                const origRate = lineData.rate != null ? String(lineData.rate) : '';
                const opt = lineData.optical || { has_optical: false, lr: '', sph: '', cyl: '', axis: '', addition: '', base: '', dia: '' };

                const tr = $('<tr class="ai-line-item-row"></tr>')
                    .attr('data-client-line-id', clientLineId)
                    .attr('data-orig-product-id', origProdId)
                    .attr('data-product-id', origProdId)
                    .attr('data-orig-product-name', origProdName)
                    .attr('data-is-new', isNewLine ? '1' : '0');

                // Product + Optical cell
                const tdProd = $('<td data-label="Product & Specs" class="ai-col-product position-relative"></td>');
                const statusRow = $('<div class="d-flex flex-wrap align-items-center mb-1"></div>');
                const matched = Boolean(origProdId);
                statusRow.append($('<span class="badge mr-1 ai-line-status-badge"></span>')
                    .addClass(matched ? 'badge-success' : 'badge-warning')
                    .text(matched ? 'Matched' : 'Unresolved'));

                if (lineData.stock_availability && lineData.stock_availability.checked) {
                    const s = lineData.stock_availability;
                    const suf = s.sufficient !== false;
                    statusRow.append($('<span class="badge mr-1 ai-line-stock-badge"></span>')
                        .addClass(suf ? 'badge-light border text-dark' : 'badge-danger')
                        .text('Stock: ' + s.available));
                }
                if (lineData.product_code) {
                    statusRow.append($('<small class="text-muted mr-1"></small>').text(lineData.product_code));
                }
                tdProd.append(statusRow);

                const prodWrap = $('<div class="position-relative"></div>');
                const prodGroup = $('<div class="input-group input-group-sm"></div>');
                const prodInput = $('<input type="text" class="form-control form-control-sm ai-line-product-search" placeholder="Search product...">')
                    .val(origProdName);
                prodGroup.append(prodInput);

                if (window.AiMasterCreatePanel) {
                    const btnCreateProd = $('<button type="button" class="btn btn-outline-primary ai-btn-create-line-product" title="Create new product"><i class="dripicons-plus"></i></button>');
                    btnCreateProd.on('click', function () {
                        const domSnap = snapshotUnsavedDomState();
                        inlineMasterHost.removeClass('d-none');
                        window.AiMasterCreatePanel.render(inlineMasterHost, {
                            taskId: currentTaskId,
                            field: 'items[' + clientLineId + '].product_id',
                            entityType: 'product',
                            initialName: prodInput.val().trim() || origProdName,
                            expectedParentRevision: currentRev,
                            isOptical: Boolean(draft.is_optical_profile || opt.has_optical),
                            isSales: meta.isSales,
                            isPurchase: meta.isPurchase,
                            aiBaseUrl: aiBaseUrl,
                            baseHeaders: baseHeaders,
                            onCompleted: function (execRes) {
                                inlineMasterHost.addClass('d-none').empty();
                                if (execRes && (execRes.task || execRes.draft || execRes.status === 'master_created_parent_pending')) {
                                    refreshView('clarification', execRes);
                                    restoreUnsavedDomState(domSnap);
                                }
                            },
                            onCancel: function () { inlineMasterHost.addClass('d-none').empty(); }
                        });
                    });
                    prodGroup.append($('<div class="input-group-append"></div>').append(btnCreateProd));
                }
                prodWrap.append(prodGroup);

                const prodDropdown = $('<div class="ai-line-product-dropdown ai-prod-dropdown-menu border rounded bg-white shadow p-1 position-absolute w-100 d-none"></div>');
                prodWrap.append(prodDropdown);
                tdProd.append(prodWrap);

                // Optical fields grid
                const showOptNow = Boolean(draft.is_optical_profile || opt.has_optical);
                const optGrid = $('<div class="ai-line-optical-grid"></div>');
                if (!showOptNow) optGrid.addClass('d-none');

                const optDefs = [
                    { key: 'lr', label: 'L/R', val: opt.lr, type: 'text', ph: 'R/L' },
                    { key: 'sph', label: 'SPH', val: opt.sph, type: 'text', ph: '0.00' },
                    { key: 'cyl', label: 'CYL', val: opt.cyl, type: 'text', ph: '-0.50' },
                    { key: 'axis', label: 'AXIS', val: opt.axis, type: 'text', ph: '90' },
                    { key: 'addition', label: 'ADD', val: opt.addition, type: 'text', ph: '+1.50' },
                    { key: 'base', label: 'BASE', val: opt.base, type: 'text', ph: '' },
                    { key: 'dia', label: 'DIA', val: opt.dia, type: 'text', ph: '70' },
                ];
                optDefs.forEach(function (od) {
                    const cell = $('<div class="ai-line-optical-field"></div>');
                    cell.append($('<label></label>').text(od.label));
                    const inpEl = $('<input type="text" class="form-control form-control-sm">')
                        .addClass('ai-opt-' + od.key)
                        .attr('data-opt-key', od.key)
                        .attr('data-orig', od.val)
                        .attr('placeholder', od.ph)
                        .val(od.val);
                    inpEl.on('input change', markDirty);
                    cell.append(inpEl);
                    optGrid.append(cell);
                });
                tdProd.append(optGrid);

                if (!showOptNow) {
                    const btnOpt = $('<button type="button" class="btn btn-xs btn-link p-0 mt-1 ai-btn-toggle-optical">+ Optical Spec</button>');
                    btnOpt.on('click', function () {
                        optGrid.toggleClass('d-none');
                        btnOpt.text(optGrid.hasClass('d-none') ? '+ Optical Spec' : '- Hide Optical');
                    });
                    tdProd.append(btnOpt);
                }

                // Inline line issues from server
                if (Array.isArray(lineData.issues) && lineData.issues.length > 0) {
                    lineData.issues.forEach(function (iss) {
                        tdProd.append($('<div class="small text-danger mt-1 ai-line-issue-msg"></div>').text(iss.reason || iss.label || iss.field));
                    });
                }

                // Unit cell
                const tdUnit = $('<td data-label="UOM" class="ai-col-unit"></td>');
                const unitSel = $('<select class="form-control form-control-sm ai-line-unit"></select>').attr('data-orig', origUnitId);
                unitSel.append('<option value="">-- Unit --</option>');
                let hasCurrUnit = false;
                availUnits.forEach(function (u) {
                    const optEl = $('<option></option>').attr('value', String(u.id)).text(u.code || u.label);
                    if (origUnitId !== '' && String(u.id) === origUnitId) {
                        optEl.prop('selected', true);
                        hasCurrUnit = true;
                    }
                    unitSel.append(optEl);
                });
                if (origUnitId !== '' && !hasCurrUnit) {
                    unitSel.append($('<option selected></option>').attr('value', origUnitId).text(lineData.unit_label || ('Unit #' + origUnitId)));
                }
                unitSel.on('change', markDirty);
                tdUnit.append(unitSel);
                if (window.AiMasterCreatePanel) {
                    const btnNewUnit = $('<button type="button" class="btn btn-xs btn-link p-0 mt-1 ai-btn-create-line-unit">+ New Unit</button>');
                    btnNewUnit.on('click', function () {
                        const domSnap = snapshotUnsavedDomState();
                        inlineMasterHost.removeClass('d-none');
                        window.AiMasterCreatePanel.render(inlineMasterHost, {
                            taskId: currentTaskId,
                            field: 'items[' + clientLineId + '].' + meta.unitField,
                            entityType: 'unit',
                            initialName: '',
                            expectedParentRevision: currentRev,
                            aiBaseUrl: aiBaseUrl,
                            baseHeaders: baseHeaders,
                            onCompleted: function (execRes) {
                                inlineMasterHost.addClass('d-none').empty();
                                if (execRes && (execRes.task || execRes.draft)) {
                                    refreshView('clarification', execRes);
                                    restoreUnsavedDomState(domSnap);
                                }
                            },
                            onCancel: function () { inlineMasterHost.addClass('d-none').empty(); }
                        });
                    });
                    tdUnit.append(btnNewUnit);
                }

                // Qty cell (never fabricate '1'!)
                const tdQty = $('<td data-label="Qty" class="ai-col-qty"></td>');
                const qtyInput = $('<input type="number" min="0.0001" step="any" class="form-control form-control-sm text-right ai-line-qty" placeholder="Qty">')
                    .attr('data-orig', origQty)
                    .val(origQty);
                tdQty.append(qtyInput);

                // Rate cell (never fabricate '0' and strictly separate net_unit_price vs net_unit_cost)
                const tdRate = $('<td data-label="' + escapeText(meta.rateLabel) + '" class="ai-col-rate"></td>');
                const rateInput = $('<input type="number" min="0" step="any" class="form-control form-control-sm text-right ai-line-rate" placeholder="Required">')
                    .attr('data-orig', origRate)
                    .val(origRate);
                tdRate.append(rateInput);

                const tdAmount = $('<td data-label="Amount" class="ai-col-amount text-right align-middle font-weight-bold ai-line-total"></td>');

                const tdAction = $('<td data-label="Action" class="ai-col-act text-center align-middle"></td>');
                const btnRemove = $('<button type="button" class="btn btn-xs btn-link text-danger p-0 ai-line-remove-btn" title="Remove line"><i class="dripicons-trash"></i></button>');
                tdAction.append(btnRemove);

                tr.append(tdProd).append(tdUnit).append(tdQty).append(tdRate).append(tdAmount).append(tdAction);
                linesTbody.append(tr);

                // Search dropdown behavior
                let prodTimer = null;
                prodInput.on('input', function () {
                    const q = $(this).val().trim();
                    if (q !== origProdName) {
                        tr.attr('data-product-id', '');
                        tr.find('.ai-line-status-badge').removeClass('badge-success').addClass('badge-warning').text('Modified');
                    }
                    markDirty();
                    clearTimeout(prodTimer);
                    if (!q) {
                        prodDropdown.addClass('d-none').empty();
                        return;
                    }
                    prodTimer = setTimeout(function () {
                        prodDropdown.html('<div class="p-2 small text-muted"><span class="spinner-border spinner-border-sm mr-1"></span>Searching...</div>').removeClass('d-none');
                        $.ajax({
                            url: aiBaseUrl + '/entity-options',
                            method: 'GET',
                            headers: baseHeaders(false),
                            data: { type: 'product', task_id: currentTaskId, q: q },
                            success: function (resOpts) {
                                prodDropdown.empty();
                                const candidates = (resOpts.items || []).filter(function (o) { return o.eligible !== false; });
                                if (candidates.length === 0) {
                                    prodDropdown.html('<div class="p-2 small text-muted">No matching products. Use + Create button to add a new product.</div>');
                                    return;
                                }
                                candidates.forEach(function (optItem) {
                                    const rowOpt = $('<div class="p-2 border-bottom cursor-pointer hover-bg-light small"></div>');
                                    const rTop = $('<div class="d-flex justify-content-between"></div>');
                                    rTop.append($('<strong class="text-dark"></strong>').text(optItem.name));
                                    const rateDisp = meta.isSales
                                        ? (optItem.price > 0 ? ('Price: ₹' + optItem.price) : 'Rate not set')
                                        : (optItem.cost > 0 ? ('Cost: ₹' + optItem.cost) : 'No cost');
                                    rTop.append($('<span class="badge badge-light border"></span>').text(rateDisp));
                                    rowOpt.append(rTop);
                                    if (optItem.code) rowOpt.append($('<div class="text-muted ai-sku-hint"></div>').text('SKU: ' + optItem.code));

                                    rowOpt.on('click', function () {
                                        tr.attr('data-product-id', optItem.id);
                                        prodInput.val(optItem.name);
                                        tr.find('.ai-line-status-badge').removeClass('badge-warning').addClass('badge-success').text('Selected');
                                        prodDropdown.addClass('d-none');

                                        // Strict transaction separation: only suggest price on sales or cost on purchase if rate blank!
                                        if (String(rateInput.val() ?? '').trim() === '') {
                                            const suggested = meta.isSales ? optItem.price : optItem.cost;
                                            if (suggested != null && Number(suggested) > 0) {
                                                rateInput.val(suggested);
                                            }
                                        }
                                        const suggestedUnit = meta.isSales ? (optItem.sale_unit_id || optItem.unit_id) : (optItem.purchase_unit_id || optItem.unit_id);
                                        if (!unitSel.val() && suggestedUnit) {
                                            unitSel.val(String(suggestedUnit));
                                        }
                                        markDirty();
                                        recalcDraftTotals();
                                    });
                                    prodDropdown.append(rowOpt);
                                });
                            },
                            error: function () {
                                prodDropdown.html('<div class="p-2 small text-danger">Failed to load products.</div>');
                            }
                        });
                    }, 250);
                });

                $(document).on('click.prod_dd_' + currentTaskId + '_' + clientLineId, function (e) {
                    if (!prodWrap.is(e.target) && prodWrap.has(e.target).length === 0) {
                        prodDropdown.addClass('d-none');
                    }
                });

                qtyInput.on('input change', function () { markDirty(); recalcDraftTotals(); });
                rateInput.on('input change', function () { markDirty(); recalcDraftTotals(); });

                btnRemove.on('click', function () {
                    $(document).off('click.prod_dd_' + currentTaskId + '_' + clientLineId);
                    if (tr.attr('data-is-new') !== '1') {
                        removedLineIds.add(clientLineId);
                    }
                    tr.remove();
                    markDirty();
                    recalcDraftTotals();
                });
            }

            if (Array.isArray(draft.lines) && draft.lines.length > 0) {
                draft.lines.forEach(function (l) { renderLineRow(l, false); });
            }
            recalcDraftTotals();

            btnAddLine.on('click', function () {
                const newId = 'line-' + newClientRequestId().slice(0, 8);
                renderLineRow({ client_line_id: newId, qty: '', rate: '', optical: { has_optical: Boolean(draft.is_optical_profile) } }, true);
                markDirty();
                recalcDraftTotals();
            });

            formRoot.on('input change', '.ai-header-field, .ai-extra-field', function () {
                markDirty();
            });

            const feedback = $('<div class="small mb-2 ai-clarify-feedback"></div>');
            const footer = $('<div class="ai-review-card-actions pt-3 border-top"></div>');
            const footerHint = $('<small class="text-muted">Save changes before generating GST preview.</small>');
            const btnGroup = $('<div class="ai-review-btn-group"></div>');
            btnGroup.append(saveBtn).append(previewBtn);
            footer.append(footerHint).append(btnGroup);

            function collectPatchCorrections() {
                const corrections = [];

                // 1. Header + Entity fields (only changed values!)
                formRoot.find('.ai-header-field, .ai-extra-field').each(function () {
                    const $el = $(this);
                    const f = $el.attr('data-field');
                    const orig = $el.attr('data-orig') ?? '';
                    if (!f) return;
                    if ($el.is(':checkbox')) {
                        const checkedStr = $el.is(':checked') ? '1' : '0';
                        if (checkedStr !== orig) {
                            corrections.push({ field: f, value: $el.is(':checked'), confirmation: 'user_edited' });
                        }
                    } else {
                        const cur = String($el.val() ?? '').trim();
                        if (cur !== orig.trim()) {
                            corrections.push({
                                field: f,
                                value: $el.hasClass('ai-entity-id-input') && cur !== '' ? Number(cur) : (cur === '' ? null : cur),
                                confirmation: $el.hasClass('ai-entity-id-input') ? 'user_selected' : 'user_edited',
                            });
                        }
                    }
                });

                // 2. Removed existing lines
                removedLineIds.forEach(function (cid) {
                    corrections.push({ field: 'items', operation: 'remove_line', client_line_id: cid });
                });

                // 3. Added / Modified lines (never fabricate 1/0, strictly track changed attributes!)
                linesTbody.find('tr.ai-line-item-row').each(function () {
                    const $r = $(this);
                    const cid = $r.attr('data-client-line-id');
                    const isNew = $r.attr('data-is-new') === '1';
                    const origPid = $r.attr('data-orig-product-id') || '';
                    const curPid = $r.attr('data-product-id') || '';
                    const origPname = $r.attr('data-orig-product-name') || '';
                    const curPname = String($r.find('.ai-line-product-search').val() ?? '').trim();
                    const $qty = $r.find('.ai-line-qty');
                    const $rate = $r.find('.ai-line-rate');
                    const $unit = $r.find('.ai-line-unit');
                    const curQty = String($qty.val() ?? '').trim();
                    const curRate = String($rate.val() ?? '').trim();
                    const curUnit = String($unit.val() ?? '').trim();

                    if (isNew) {
                        const newLineObj = { client_line_id: cid };
                        if (curPid !== '') newLineObj.product_id = Number(curPid);
                        else if (curPname !== '') newLineObj.product_query = curPname;
                        if (curQty !== '') newLineObj.qty = curQty;
                        if (curRate !== '') newLineObj[meta.rateField] = curRate;
                        if (curUnit !== '') newLineObj[meta.unitField] = Number(curUnit);
                        $r.find('.ai-line-optical-field input').each(function () {
                            const k = $(this).attr('data-opt-key');
                            const v = String($(this).val() ?? '').trim();
                            if (v !== '') newLineObj[k] = v;
                        });
                        if (Object.keys(newLineObj).length > 1) {
                            corrections.push({ field: 'items', operation: 'add_line', value: newLineObj, confirmation: 'user_edited' });
                        }
                        return;
                    }

                    // Product change on existing line
                    if (curPid !== origPid) {
                        if (curPid !== '' && origPid !== '') {
                            corrections.push({
                                field: 'items', operation: 'replace_product', client_line_id: cid,
                                value: { product_id: Number(curPid) }, confirmation: 'user_selected',
                            });
                        } else if (curPid !== '') {
                            corrections.push({ field: 'items[' + cid + '].product_id', value: Number(curPid), confirmation: 'user_selected' });
                        }
                    } else if (curPid === '' && curPname !== origPname.trim() && curPname !== '') {
                        corrections.push({ field: 'items[' + cid + '].product_query', value: curPname, confirmation: 'user_edited' });
                    }

                    if (curQty !== String($qty.attr('data-orig') ?? '').trim()) {
                        corrections.push({ field: 'items[' + cid + '].qty', value: curQty === '' ? null : curQty, confirmation: 'user_edited' });
                    }
                    if (curRate !== String($rate.attr('data-orig') ?? '').trim()) {
                        corrections.push({ field: 'items[' + cid + '].' + meta.rateField, value: curRate === '' ? null : curRate, confirmation: 'user_edited' });
                    }
                    if (curUnit !== String($unit.attr('data-orig') ?? '').trim()) {
                        corrections.push({ field: 'items[' + cid + '].' + meta.unitField, value: curUnit === '' ? null : Number(curUnit), confirmation: 'user_selected' });
                    }

                    $r.find('.ai-line-optical-field input').each(function () {
                        const $inp = $(this);
                        const optK = $inp.attr('data-opt-key');
                        const origOptV = String($inp.attr('data-orig') ?? '').trim();
                        const curOptV = String($inp.val() ?? '').trim();
                        if (curOptV !== origOptV) {
                            corrections.push({
                                field: 'items[' + cid + '].' + optK,
                                value: curOptV === '' ? null : curOptV,
                                confirmation: 'user_edited',
                            });
                        }
                    });
                });

                return corrections;
            }

            saveBtn.on('click', function () {
                const corrections = collectPatchCorrections();
                feedback.empty();
                if (corrections.length === 0) {
                    feedback.html('<div class="alert alert-info py-1 px-2 mb-0">No pending edits to save.</div>');
                    return;
                }

                saveBtn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm mr-1"></span>Saving...');
                previewBtn.prop('disabled', true);

                $.ajax({
                    url: aiBaseUrl + '/workflow-tasks/' + currentTaskId + '/inputs',
                    method: 'PATCH',
                    headers: baseHeaders(true),
                    data: JSON.stringify({
                        client_request_id: newClientRequestId(),
                        expected_revision: currentRev,
                        corrections: corrections,
                    }),
                    success: function (resPatch) {
                        isDirty = false;
                        saveBtn.prop('disabled', false).html('<i class="dripicons-checkmark mr-1"></i>Save Details');
                        refreshView('clarification', resPatch);
                    },
                    error: function (xhr) {
                        saveBtn.prop('disabled', false).html('<i class="dripicons-checkmark mr-1"></i>Save Details');
                        updateFooterButtonStates();
                        const err = xhr.responseJSON || {};
                        if (xhr.status === 409) {
                            const conflictAlert = $('<div class="alert alert-warning py-2 px-3 mb-0 d-flex justify-content-between align-items-center flex-wrap ai-revision-conflict-alert"></div>');
                            conflictAlert.append($('<span></span>').text('Another tab or process updated this draft (stale revision). Reload latest state before saving.'));
                            const btnReload = $('<button type="button" class="btn btn-xs btn-warning ml-2 ai-btn-reload-latest">Reload Latest</button>');
                            btnReload.on('click', function () {
                                btnReload.prop('disabled', true).text('Reloading...');
                                $.ajax({ url: aiBaseUrl + '/workflow-tasks/' + currentTaskId, method: 'GET', headers: baseHeaders(false) })
                                    .done(function (latest) {
                                        refreshView(latest.status === 'completed' && latest.receipt ? 'booked' : (latest.proposal && !latest.proposal.is_stale && latest.status === 'proposal_created' ? 'proposal' : 'clarification'), latest);
                                    });
                            });
                            conflictAlert.append(btnReload);
                            feedback.empty().append(conflictAlert);
                            return;
                        }
                        feedback.html($('<div class="alert alert-danger py-1 px-2 mb-0"></div>').text(err.message || err.error_message || 'Failed to save details.'));
                    }
                });
            });

            previewBtn.on('click', function () {
                if (isDirty || !norm.canPrepareProposal) return;
                previewBtn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm mr-1"></span>Generating Preview...');
                saveBtn.prop('disabled', true);
                feedback.empty();

                $.ajax({
                    url: aiBaseUrl + '/workflow-tasks/' + currentTaskId + '/prepare-proposal',
                    method: 'POST',
                    headers: baseHeaders(true),
                    data: JSON.stringify({ expected_revision: currentRev }),
                    success: function (resPrep) {
                        if (resPrep && resPrep.proposal && !resPrep.proposal.is_stale) {
                            refreshView('proposal', resPrep);
                        } else {
                            refreshView('clarification', resPrep);
                        }
                    },
                    error: function (xhr) {
                        saveBtn.prop('disabled', false);
                        updateFooterButtonStates();
                        const err = xhr.responseJSON || {};
                        feedback.html($('<div class="alert alert-danger py-1 px-2 mb-0"></div>').text(err.message || err.error_message || 'Failed to generate proposal preview.'));
                    }
                });
            });

            updateFooterButtonStates();
            body.append(formRoot).append(feedback).append(footer);
            card.append(body);
        }

        // Initial view routing based on canonical status
        if (currentNorm.status === 'completed' || currentNorm.receipt) {
            refreshView('booked', currentNorm.raw);
        } else if (currentNorm.status === 'cancelled' || currentNorm.status === 'expired') {
            refreshView('terminal_unavailable', currentNorm.raw);
        } else if (currentNorm.proposal && !currentNorm.proposal.is_stale && currentNorm.status === 'proposal_created') {
            refreshView('proposal', currentNorm.raw);
        } else {
            refreshView('clarification', currentNorm.raw);
        }
    }

    function renderExtractionCard(media, extraction, companionText) {
        const ws = getWs();
        const container = $('<div class="ai-message ai-message-assistant"></div>');
        container.append(buildAssistantLabel());
        const bubble = $('<div class="chat-bubble chat-assistant shadow-sm w-100 ai-media-review-bubble"></div>');
        const card = $('<div class="card border shadow-none ai-media-review-card" data-media-id="' + escapeText(media.id) + '"></div>');

        const isAudio = media.source_kind === 'audio';
        let data = extraction.extracted || {};
        let currentRevision = Number(extraction.revision || 1);
        let confirmationStatus = extraction.confirmation_status || 'needs_review';

        const perceptionModelKey = extraction.model_key || media.model_key || cfg.multimodalModel || 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning';
        const perceptionProvider = extraction.model_provider || 'nvidia';
        const perceptionDisplayName = formatModelDisplayName(perceptionModelKey, perceptionProvider);

        // Dynamic Document Title based on extraction classification
        let docTypeTitle = 'Document Extraction Review';
        if (isAudio) {
            docTypeTitle = 'Voice Instruction Review';
        } else if (data.document_type === 'purchase_bill') {
            docTypeTitle = 'Purchase Bill Review';
        } else if (data.document_type === 'purchase_order') {
            docTypeTitle = 'Purchase Order Review';
        } else if (data.document_type === 'sales_invoice') {
            docTypeTitle = 'Sales Invoice Review';
        } else if (data.document_type === 'sales_order') {
            docTypeTitle = 'Sales Order Review';
        }

        const subtitleText = [
            data.invoice_number,
            data.supplier_name || data.buyer_name || data.party_name || media.file_name || 'Document'
        ].filter(Boolean).join(' · ');

        // Card Header (Title, Subtitle, Status Pill, Model Attribution)
        const header = $('<div class="card-header bg-white py-3 px-3 border-bottom"></div>');
        const topRow = $('<div class="d-flex justify-content-between align-items-start flex-wrap"></div>');
        const titleWrap = $('<div></div>');
        titleWrap.append($('<h5 class="font-weight-bold mb-1 text-dark"></h5>').text(docTypeTitle));
        if (subtitleText) {
            titleWrap.append($('<div class="text-muted small ai-card-subtitle"></div>').text(subtitleText));
        }
        topRow.append(titleWrap);

        const statusBadge = $('<span class="ai-status-pill"></span>')
            .addClass(confirmationStatus === 'confirmed' ? 'ai-status-pill-confirmed' : 'ai-status-pill-awaiting')
            .text(confirmationStatus === 'confirmed' ? 'Confirmed' : 'Awaiting Review');
        topRow.append(statusBadge);
        header.append(topRow);

        const modelLine = $('<div class="small text-muted mt-2 d-flex align-items-center"></div>');
        modelLine.append('<i class="dripicons-view-thumb mr-1 text-primary" aria-hidden="true"></i>');
        modelLine.append(document.createTextNode('Extracted by ' + perceptionDisplayName));
        header.append(modelLine);
        card.append(header);

        const body = $('<div class="card-body p-3 bg-white"></div>');

        // KPI Summary Tiles (Subtotal, GST, Total)
        let kpiRow = null;
        if (!isAudio) {
            kpiRow = $('<div class="ai-kpi-summary-row"></div>');
            kpiRow.append($('<div class="ai-kpi-card"></div>')
                .append('<div class="ai-kpi-label">Subtotal</div>')
                .append($('<div class="ai-kpi-val ai-kpi-subtotal"></div>').text(formatCurrencyVal(data.subtotal))));

            kpiRow.append($('<div class="ai-kpi-card"></div>')
                .append('<div class="ai-kpi-label">GST</div>')
                .append($('<div class="ai-kpi-val ai-kpi-gst"></div>').text(formatCurrencyVal(data.tax_amount))));

            kpiRow.append($('<div class="ai-kpi-card"></div>')
                .append('<div class="ai-kpi-label">Total</div>')
                .append($('<div class="ai-kpi-val ai-kpi-total"></div>').text(formatCurrencyVal(data.total_amount))));

            body.append(kpiRow);
        }

        // Collapsible Document / Audio Preview
        const previewWrap = $('<div class="mb-2"></div>');
        const btnTogglePreview = $('<button type="button" class="btn btn-xs btn-outline-secondary py-1 px-2 mb-2 ai-btn-toggle-preview"><i class="dripicons-preview mr-1"></i><span>Preview Document</span></button>');
        const previewBox = $('<div class="border rounded p-2 bg-light text-center ai-media-preview-collapsible mb-3 d-none"></div>');
        if (isAudio) {
            btnTogglePreview.html('<i class="dripicons-microphone mr-1"></i><span>Listen to Voice Note</span>');
            const audioEl = $('<audio controls class="w-100"></audio>').attr('src', media.preview_url);
            previewBox.append(audioEl);
            previewBox.append($('<div class="small text-muted mt-1"></div>').text('Normalized 16kHz Mono WAV · ' + (media.duration_seconds || '?') + 's'));
        } else {
            const imgEl = $('<img class="img-fluid rounded ai-media-preview-img" alt="Private document preview">').attr('src', media.preview_url);
            previewBox.append(imgEl);
            if (Array.isArray(media.pages) && media.pages.length > 1) {
                const pager = $('<div class="btn-group btn-group-sm mt-2 flex-wrap" role="group" aria-label="Document pages"></div>');
                media.pages.forEach(function (pg) {
                    const pBtn = $('<button type="button" class="btn btn-outline-secondary"></button>')
                        .toggleClass('active', pg.page === 1)
                        .text('Pg ' + pg.page);
                    pBtn.on('click', function () {
                        pager.find('button').removeClass('active');
                        $(this).addClass('active');
                        imgEl.attr('src', pg.preview_url);
                    });
                    pager.append(pBtn);
                });
                previewBox.append(pager);
            }
        }
        btnTogglePreview.on('click', function () {
            previewBox.toggleClass('d-none');
            const isShown = !previewBox.hasClass('d-none');
            $(this).find('span').text(isShown ? 'Hide Preview' : (isAudio ? 'Listen to Voice Note' : 'Preview Document'));
        });
        previewWrap.append(btnTogglePreview).append(previewBox);
        body.append(previewWrap);

        // Content Area (Full-Width View Table + Hidden Edit Pane)
        const formCol = $('<div class="w-100"></div>');
        if (isAudio) {
            renderAudioEditor(formCol, data);
        } else {
            renderInvoiceEditor(formCol, data);
        }
        body.append(formCol);

        // Warnings Section (Company Mismatch, Unverified Checks)
        const warnContainer = $('<div class="ai-media-warnings mt-2 mb-2"></div>');
        renderWarnings(warnContainer, data.warnings || []);
        body.append(warnContainer);

        // Companion Instruction Input
        const companionGroup = $('<div class="form-group mt-3 mb-2"></div>');
        companionGroup.append('<label class="small font-weight-bold text-muted mb-1">Optional Instruction / Warehouse Note</label>');
        const initialCompanion = companionText || (data.companion_text || '');
        const companionInput = $('<input type="text" class="form-control form-control-sm ai-media-companion-input" placeholder="e.g., Read this bill and prepare a Purchase Order">')
            .val(initialCompanion);
        companionGroup.append(companionInput);
        body.append(companionGroup);

        const isPurchaseBill = (data.document_type === 'purchase_bill');
        const canDirectBill = !!(cfg && cfg.allowDirectPurchaseBill);

        // Direct Purchase Bill Posting Restriction Notice
        const restrictionAlert = $('<div class="alert alert-warning py-2 px-3 small border-warning mt-2 mb-2" style="background-color: #fffbeb; border: 1px solid #fde68a; color: #92400e; border-radius: 6px;"></div>')
            .html('Direct Purchase Bill posting from AI is not enabled yet. Review the extracted bill above, or explicitly ask to draft a Purchase Order (<code>purchase_order.create.v1</code>) instead. (To enable direct bills, set <code>AI_MULTIMODAL_ALLOW_DIRECT_PURCHASE_BILL=true</code> in <code>.env</code>).');
        if (isPurchaseBill && !canDirectBill) {
            restrictionAlert.removeClass('d-none');
        } else {
            restrictionAlert.addClass('d-none');
        }
        body.append(restrictionAlert);

        // Action Feedback Area
        const actionFeedback = $('<div class="ai-media-action-feedback small mb-2"></div>');
        body.append(actionFeedback);

        // Footer Actions
        const footer = $('<div class="d-flex flex-wrap justify-content-between align-items-center pt-3 border-top mt-2"></div>');
        const leftBtns = $('<div class="d-flex flex-wrap align-items-center"></div>');
        const rightBtns = $('<div class="d-flex flex-wrap align-items-center"></div>');

        const btnConfirm = $('<button type="button" class="btn btn-sm btn-primary mr-2 mb-1 ai-btn-media-confirm">Confirm Extraction</button>')
            .prop('disabled', confirmationStatus === 'confirmed');

        const btnPreparePo = $('<button type="button" class="btn btn-sm btn-primary mr-2 mb-1 ai-btn-media-prepare-po">Prepare Purchase Order</button>')
            .prop('disabled', confirmationStatus !== 'confirmed')
            .toggleClass('d-none', !isPurchaseBill || canDirectBill);

        const handoffLabel = (isPurchaseBill && canDirectBill) ? 'Stage Purchase Bill Proposal' : 'Stage ERP Proposal';
        const btnHandoff = $('<button type="button" class="btn btn-sm btn-success mr-2 mb-1 ai-btn-media-handoff">' + handoffLabel + '</button>')
            .prop('disabled', confirmationStatus !== 'confirmed')
            .toggleClass('d-none', isPurchaseBill && !canDirectBill);

        const btnToggleEdit = $('<button type="button" class="btn btn-sm btn-outline-secondary mr-2 mb-1 ai-btn-media-toggle-edit">Edit Details</button>');
        const btnSave = $('<button type="button" class="btn btn-sm btn-outline-primary mr-2 mb-1 ai-btn-media-save d-none">Save Edits</button>');
        const btnAttach = $('<button type="button" class="btn btn-sm btn-outline-info mr-2 mb-1 ai-btn-media-attach">Attach to Chat</button>');
        const btnDiscard = $('<button type="button" class="btn btn-sm btn-outline-danger mb-1 ai-btn-media-discard">Discard Media</button>');

        leftBtns.append(btnConfirm).append(btnPreparePo).append(btnHandoff).append(btnToggleEdit).append(btnSave);
        rightBtns.append(btnAttach).append(btnDiscard);
        footer.append(leftBtns).append(rightBtns);
        body.append(footer);
        card.append(body);
        bubble.append(card);
        container.append(bubble);

        $('.ai-welcome-box').remove();
        $('#chat-messages').append(container);
        $('#chat-messages').scrollTop($('#chat-messages')[0].scrollHeight);

        function refreshCardState(updatedMedia, updatedExtraction) {
            currentRevision = Number(updatedExtraction.revision || currentRevision);
            confirmationStatus = updatedExtraction.confirmation_status || confirmationStatus;
            data = updatedExtraction.extracted || data;

            statusBadge
                .removeClass('ai-status-pill-awaiting ai-status-pill-confirmed')
                .addClass(confirmationStatus === 'confirmed' ? 'ai-status-pill-confirmed' : 'ai-status-pill-awaiting')
                .text(confirmationStatus === 'confirmed' ? 'Confirmed' : 'Awaiting Review');

            btnConfirm.prop('disabled', confirmationStatus === 'confirmed');

            const isPb = (data.document_type === 'purchase_bill');
            if (isPb && !canDirectBill) {
                restrictionAlert.removeClass('d-none');
                btnPreparePo.prop('disabled', confirmationStatus !== 'confirmed').removeClass('d-none');
                btnHandoff.addClass('d-none');
            } else if (isPb && canDirectBill) {
                restrictionAlert.addClass('d-none');
                btnPreparePo.addClass('d-none');
                btnHandoff.prop('disabled', confirmationStatus !== 'confirmed').removeClass('d-none').text('Stage Purchase Bill Proposal');
            } else {
                restrictionAlert.addClass('d-none');
                btnPreparePo.addClass('d-none');
                btnHandoff.prop('disabled', confirmationStatus !== 'confirmed').removeClass('d-none').text('Stage ERP Proposal');
            }

            // Refresh KPI Tiles
            card.find('.ai-kpi-subtotal').text(formatCurrencyVal(data.subtotal));
            card.find('.ai-kpi-gst').text(formatCurrencyVal(data.tax_amount));
            card.find('.ai-kpi-total').text(formatCurrencyVal(data.total_amount));

            renderWarnings(warnContainer, data.warnings || []);
        }

        btnToggleEdit.on('click', function () {
            const editPane = formCol.find('.ai-extraction-edit-pane');
            const viewPane = formCol.find('.ai-extraction-view-pane');
            editPane.toggleClass('d-none');
            viewPane.toggleClass('d-none');
            const isEditing = !editPane.hasClass('d-none');
            btnToggleEdit.text(isEditing ? 'Done Editing' : 'Edit Details');
            btnSave.toggleClass('d-none', !isEditing);
        });

        // Inline link in view table to open editor
        formCol.on('click', '.ai-btn-inline-toggle-edit', function (e) {
            e.preventDefault();
            btnToggleEdit.trigger('click');
        });

        btnSave.on('click', function () {
            const payload = collectEditorPatch(formCol, isAudio);
            payload.expected_revision = currentRevision;
            payload.companion_text = companionInput.val().trim() || null;

            btnSave.prop('disabled', true).text('Saving...');
            actionFeedback.empty();

            $.ajax({
                url: mediaUrl('/' + encodeURIComponent(media.id) + '/extraction'),
                method: 'PATCH',
                headers: baseHeaders(true),
                data: JSON.stringify(payload),
                success: function (res) {
                    refreshCardState(res.media, res.extraction);
                    if (isAudio) {
                        renderAudioEditor(formCol, res.extraction.extracted || {});
                    } else {
                        renderInvoiceEditor(formCol, res.extraction.extracted || {});
                    }
                    actionFeedback.html('<span class="text-success font-weight-medium">Saved Revision ' + currentRevision + '.</span>');
                },
                error: function (xhr) {
                    handleMediaActionError(xhr, actionFeedback, media.id, refreshCardState, formCol, isAudio);
                },
                complete: function () {
                    btnSave.prop('disabled', false).text('Save Edits');
                }
            });
        });

        btnConfirm.on('click', function () {
            const payload = collectEditorPatch(formCol, isAudio);
            payload.expected_revision = currentRevision;
            payload.companion_text = companionInput.val().trim() || null;

            btnConfirm.prop('disabled', true).text('Confirming...');
            actionFeedback.empty();

            $.ajax({
                url: mediaUrl('/' + encodeURIComponent(media.id) + '/confirm'),
                method: 'POST',
                headers: baseHeaders(true),
                data: JSON.stringify(payload),
                success: function (res) {
                    refreshCardState(res.media, res.extraction);
                    attachMediaForChat(res.media, res.extraction);
                    if (isAudio) {
                        renderAudioEditor(formCol, res.extraction.extracted || {});
                    } else {
                        renderInvoiceEditor(formCol, res.extraction.extracted || {});
                    }
                    const nextAction = (data.document_type === 'purchase_bill' && !canDirectBill) ? 'Prepare Purchase Order' : (data.document_type === 'purchase_bill' ? 'Stage Purchase Bill Proposal' : 'Stage ERP Proposal');
                    actionFeedback.html('<span class="text-success font-weight-bold">Confirmed at Revision ' + currentRevision + '. You can now click "' + nextAction + '" or ask Copilot below.</span>');
                },
                error: function (xhr) {
                    handleMediaActionError(xhr, actionFeedback, media.id, refreshCardState, formCol, isAudio);
                },
                complete: function () {
                    btnConfirm.prop('disabled', confirmationStatus === 'confirmed').text('Confirm Extraction');
                }
            });
        });

        function executeHandoff(actionKey) {
            const isPO = (actionKey === 'purchase_order.create.v1');
            const activeBtn = isPO ? btnPreparePo : btnHandoff;
            const originalText = isPO ? 'Prepare Purchase Order' : ((data.document_type === 'purchase_bill' && canDirectBill) ? 'Stage Purchase Bill Proposal' : 'Stage ERP Proposal');
            activeBtn.prop('disabled', true).text('Staging...');
            actionFeedback.empty();

            const bodyPayload = {
                companion_text: companionInput.val().trim() || null,
                thread_id: (ws && ws.getCurrentThreadId && ws.getCurrentThreadId()) || null,
            };
            if (actionKey) {
                bodyPayload.action_key = actionKey;
            }

            $.ajax({
                url: mediaUrl('/' + encodeURIComponent(media.id) + '/handoff'),
                method: 'POST',
                headers: baseHeaders(true),
                data: JSON.stringify(bodyPayload),
                success: function (res) {
                    if (res.status === 'needs_input' && res.clarification && ws && ws.appendMessage) {
                        ws.appendMessage(
                            'assistant',
                            res.clarification.message || 'Additional details are required before staging this proposal.',
                            [],
                            [],
                            [{ tool: 'workflow.clarification.v1', as_of: '', data: res.clarification }]
                        );
                    } else if (res.status === 'proposal_created' && res.proposal && ws && ws.appendMessage) {
                        ws.appendMessage(
                            'assistant',
                            'Prepared a draft `' + (res.action_key || 'workflow') + '` proposal from verified extraction for your human approval.',
                            [],
                            [],
                            [{
                                tool: res.action_key,
                                as_of: (res.proposal.preview && res.proposal.preview.date) || '',
                                data: Object.assign({}, res.proposal.preview || {}, {
                                    proposal_id: res.proposal.proposal_id,
                                    version: res.proposal.version,
                                    action_key: res.action_key,
                                    task_id: res.task_id
                                })
                            }]
                        );
                    } else if (res.message) {
                        actionFeedback.append($('<div class="text-info"></div>').text(res.message));
                    }
                },
                error: function (xhr) {
                    const err = xhr.responseJSON || {};
                    const msg = err.error_message || err.message || 'Workflow handoff failed.';
                    actionFeedback.empty().append($('<div class="alert alert-warning py-1 px-2 mb-0"></div>').text(msg));
                },
                complete: function () {
                    activeBtn.prop('disabled', confirmationStatus !== 'confirmed').text(originalText);
                }
            });
        }

        btnPreparePo.on('click', function () {
            executeHandoff('purchase_order.create.v1');
        });

        btnHandoff.on('click', function () {
            const isPb = (data.document_type === 'purchase_bill');
            executeHandoff(isPb && canDirectBill ? 'purchase_bill.create.v1' : null);
        });

        btnAttach.on('click', function () {
            attachMediaForChat(media, { revision: currentRevision });
            actionFeedback.html('<span class="text-info">Attached to your next chat message.</span>');
        });

        btnDiscard.on('click', function () {
            btnDiscard.prop('disabled', true).text('Deleting...');
            $.ajax({
                url: mediaUrl('/' + encodeURIComponent(media.id)),
                method: 'DELETE',
                headers: baseHeaders(true),
                success: function () {
                    attachedMedia.delete(media.id);
                    renderAttachedChips();
                    card.replaceWith('<div class="text-muted small py-2"><i class="dripicons-trash mr-1"></i>Media asset purged from private storage.</div>');
                },
                error: function () {
                    btnDiscard.prop('disabled', false).text('Discard Media');
                }
            });
        });
    }

    function handleMediaActionError(xhr, feedbackBox, mediaId, refreshCallback, formCol, isAudio) {
        const err = xhr.responseJSON || {};
        if (xhr.status === 409 && err.error_code === 'REVISION_CONFLICT') {
            feedbackBox.empty().append(
                $('<div class="alert alert-danger py-1 px-2 mb-0"></div>')
                    .text((err.error_message || 'Revision conflict detected.') + ' Reloading latest saved revision...')
            );
            $.ajax({
                url: mediaUrl('/' + encodeURIComponent(mediaId) + '/extraction'),
                method: 'GET',
                headers: baseHeaders(false),
                success: function (latest) {
                    if (latest && latest.extraction) {
                        refreshCallback(latest.media, latest.extraction);
                        formCol.empty();
                        if (isAudio) {
                            renderAudioEditor(formCol, latest.extraction.extracted || {});
                        } else {
                            renderInvoiceEditor(formCol, latest.extraction.extracted || {});
                        }
                    }
                }
            });
            return;
        }
        feedbackBox.empty().append(
            $('<div class="alert alert-danger py-1 px-2 mb-0"></div>').text(err.error_message || err.message || 'Update failed.')
        );
    }

    function renderWarnings(container, warnings) {
        container.empty();
        if (!Array.isArray(warnings) || warnings.length === 0) {
            return;
        }
        warnings.forEach(function (w) {
            const callout = $('<div class="ai-warning-callout d-flex align-items-center mb-2"></div>');
            callout.append('<i class="dripicons-warning mr-2 text-warning" aria-hidden="true"></i>');
            callout.append($('<span></span>').text(w));
            container.append(callout);
        });
    }

    function renderInvoiceEditor(formCol, data) {
        formCol.empty();

        // 1. Clean View Table (matching mockup media_1794636475790_42e57597.png)
        const viewPane = $('<div class="ai-extraction-view-pane"></div>');
        const viewTableWrap = $('<div class="ai-extraction-table-wrapper"></div>');
        const viewTable = $('<table class="table table-borderless table-sm ai-extraction-table mb-0"></table>');
        viewTable.append('<thead><tr><th style="min-width: 180px;">Product</th><th class="text-right" style="width: 80px;">Qty</th><th class="text-right" style="width: 110px;">Rate</th></tr></thead>');
        const viewTbody = $('<tbody></tbody>');

        const lines = Array.isArray(data.lines) ? data.lines : [];
        const isOpticalDoc = !!data.optical_profile || lines.some(function (l) {
            return !!(l && (l.optical_spec || l.sph != null || l.cyl != null || l.axis != null || l.lr));
        });
        if (lines.length > 0) {
            lines.forEach(function (line) {
                const tr = $('<tr></tr>');
                const optSummary = formatOpticalSpecSummary(line);
                const tdProd = $('<td class="font-weight-medium"></td>').text(line.product_name || line.description || 'Unnamed item');
                if (optSummary) {
                    tdProd.append($('<div class="small"><span class="badge badge-light border text-dark"></span></div>').find('span').text(optSummary).end());
                }
                tr.append(tdProd);
                tr.append($('<td class="text-right"></td>').text(line.quantity == null ? '—' : String(line.quantity)));
                tr.append($('<td class="text-right"></td>').text(line.unit_price == null ? '—' : formatCurrencyVal(line.unit_price)));
                viewTbody.append(tr);
            });
        } else {
            viewTbody.append('<tr><td colspan="3" class="text-center text-muted small py-2">No product lines detected in document.</td></tr>');
        }
        viewTable.append(viewTbody);
        viewTableWrap.append(viewTable);
        viewPane.append(viewTableWrap);

        const editLinkWrap = $('<div class="text-right mb-2"></div>');
        editLinkWrap.append('<a href="javascript:void(0);" class="small text-muted ai-btn-inline-toggle-edit"><i class="dripicons-pencil mr-1"></i> Edit extracted fields and lines</a>');
        viewPane.append(editLinkWrap);
        formCol.append(viewPane);

        // 2. Full Edit Pane (initially hidden, revealed on Edit Details)
        const editPane = $('<div class="ai-extraction-edit-pane border rounded p-3 bg-light mb-3 d-none"></div>');
        editPane.append('<h6 class="font-weight-bold text-dark small mb-2"><i class="dripicons-pencil mr-1 text-primary"></i> Edit Document Details</h6>');

        const grid = $('<div class="form-row"></div>');
        const fields = [
            { key: 'document_type', label: 'Document Type', col: 'col-sm-4' },
            { key: 'supplier_name', label: 'Issuer / Supplier', col: 'col-sm-4' },
            { key: 'buyer_name', label: 'Buyer / Customer', col: 'col-sm-4' },
            { key: 'invoice_number', label: 'Invoice / Ref #', col: 'col-sm-4' },
            { key: 'invoice_date', label: 'Date (YYYY-MM-DD)', col: 'col-sm-4' },
            { key: 'supplier_gstin', label: 'Issuer GSTIN', col: 'col-sm-4' },
            { key: 'subtotal', label: 'Subtotal', col: 'col-sm-4' },
            { key: 'tax_amount', label: 'Tax Amount', col: 'col-sm-4' },
            { key: 'total_amount', label: 'Printed Total', col: 'col-sm-4' },
        ];

        fields.forEach(function (f) {
            const grp = $('<div class="form-group mb-2"></div>').addClass(f.col);
            grp.append($('<label class="small text-muted mb-1 font-weight-bold"></label>').text(f.label));

            if (f.key === 'document_type') {
                const sel = $('<select class="form-control form-control-sm ai-ext-scalar" data-field="document_type"></select>');
                const docTypes = [
                    { val: 'purchase_bill', label: 'Purchase Bill (Supplier Invoice)' },
                    { val: 'purchase_order', label: 'Purchase Order' },
                    { val: 'sales_invoice', label: 'Sales Invoice (Customer Bill)' },
                    { val: 'sales_order', label: 'Sales Order' },
                    { val: 'quotation', label: 'Quotation / Estimate' },
                    { val: 'rx_sheet', label: 'Optical Rx Sheet' },
                    { val: 'lab_slip', label: 'Optical Lab Slip' },
                    { val: 'unknown', label: 'Unknown / Other' },
                ];
                docTypes.forEach(function (dt) {
                    const opt = $('<option></option>').attr('value', dt.val).text(dt.label);
                    if (data[f.key] === dt.val) {
                        opt.prop('selected', true);
                    }
                    sel.append(opt);
                });
                grp.append(sel);
            } else {
                const input = $('<input type="text" class="form-control form-control-sm ai-ext-scalar">')
                    .attr('data-field', f.key)
                    .val(data[f.key] == null ? '' : String(data[f.key]));
                grp.append(input);
            }
            grid.append(grp);
        });
        editPane.append(grid);

        const editTableWrap = $('<div class="table-responsive mt-2"></div>');
        const editTable = $('<table class="table table-sm table-bordered bg-white mb-0 ai-fact-table"></table>');
        if (isOpticalDoc) {
            editTable.append('<thead class="thead-light"><tr><th style="min-width: 150px;">Lens / Product</th><th style="width:65px;">Eye</th><th style="width:72px;">SPH</th><th style="width:72px;">CYL</th><th style="width:60px;">AXIS</th><th style="width:72px;">ADD</th><th style="width:60px;">DIA</th><th style="width:70px;">Qty</th><th style="width:95px;">Unit Price</th><th style="width:100px;">Line Total</th></tr></thead>');
        } else {
            editTable.append('<thead class="thead-light"><tr><th style="min-width: 180px;">Description</th><th style="width:80px;">Qty</th><th style="width:75px;">UOM</th><th style="width:105px;">Unit Price</th><th style="width:110px;">Line Total</th></tr></thead>');
        }
        const editTbody = $('<tbody></tbody>');

        lines.forEach(function (line, idx) {
            const lineId = line.client_line_id || ('line_' + (idx + 1));
            const tr = $('<tr class="ai-ext-line-row"></tr>').attr('data-line-id', lineId).attr('data-optical', isOpticalDoc ? '1' : '0');
            if (isOpticalDoc) {
                const opt = line.optical_spec || {};
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm ai-line-product-name" placeholder="Lens name">').val(line.product_name || line.description || '')));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm ai-line-opt-lr" placeholder="R/L">').val(opt.lr ?? line.lr ?? '')));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm ai-line-opt-sph" placeholder="±0.00">').val(opt.sph ?? line.sph ?? '')));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm ai-line-opt-cyl" placeholder="±0.00">').val(opt.cyl ?? line.cyl ?? '')));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm ai-line-opt-axis" placeholder="0-180">').val(opt.axis ?? line.axis ?? '')));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm ai-line-opt-add" placeholder="+0.00">').val(opt.addition ?? line.addition ?? '')));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm ai-line-opt-dia" placeholder="mm">').val(opt.dia ?? line.dia ?? '')));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm text-right ai-line-qty">').val(line.quantity == null ? '' : String(line.quantity))));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm text-right ai-line-price">').val(line.unit_price == null ? '' : String(line.unit_price))));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm text-right ai-line-total">').val(line.line_total == null ? '' : String(line.line_total))));
            } else {
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm ai-line-desc">').val(line.description || '')));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm text-right ai-line-qty">').val(line.quantity == null ? '' : String(line.quantity))));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm ai-line-uom">').val(line.uom || '')));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm text-right ai-line-price">').val(line.unit_price == null ? '' : String(line.unit_price))));
                tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm text-right ai-line-total">').val(line.line_total == null ? '' : String(line.line_total))));
            }
            editTbody.append(tr);
        });

        if (lines.length === 0) {
            editTbody.append('<tr><td colspan="' + (isOpticalDoc ? 10 : 5) + '" class="text-center text-muted small py-2">No line items detected.</td></tr>');
        }

        editTable.append(editTbody);
        editTableWrap.append(editTable);
        editPane.append(editTableWrap);
        formCol.append(editPane);
    }

    function renderAudioEditor(formCol, data) {
        formCol.empty();

        const viewPane = $('<div class="ai-extraction-view-pane"></div>');
        if (data.transcript_text) {
            viewPane.append($('<div class="p-2 mb-2 rounded bg-light border text-dark font-italic small"></div>')
                .append('<i class="dripicons-quote mr-1 text-muted"></i>')
                .append(document.createTextNode(data.transcript_text)));
        }

        const items = Array.isArray(data.items) ? data.items : [];
        const viewTableWrap = $('<div class="ai-extraction-table-wrapper"></div>');
        const viewTable = $('<table class="table table-borderless table-sm ai-extraction-table mb-0"></table>');
        viewTable.append('<thead><tr><th style="min-width: 180px;">Product</th><th class="text-right" style="width: 80px;">Qty</th><th class="text-right" style="width: 110px;">Rate</th></tr></thead>');
        const viewTbody = $('<tbody></tbody>');

        if (items.length > 0) {
            items.forEach(function (item) {
                const tr = $('<tr></tr>');
                tr.append($('<td class="font-weight-medium"></td>').text(item.product_name || 'Unnamed item'));
                tr.append($('<td class="text-right"></td>').text(item.quantity == null ? '—' : String(item.quantity)));
                tr.append($('<td class="text-right"></td>').text(item.unit_price == null ? '—' : formatCurrencyVal(item.unit_price)));
                viewTbody.append(tr);
            });
        } else {
            viewTbody.append('<tr><td colspan="3" class="text-center text-muted small py-2">No product items detected in audio.</td></tr>');
        }
        viewTable.append(viewTbody);
        viewTableWrap.append(viewTable);
        viewPane.append(viewTableWrap);

        const editLinkWrap = $('<div class="text-right mb-2"></div>');
        editLinkWrap.append('<a href="javascript:void(0);" class="small text-muted ai-btn-inline-toggle-edit"><i class="dripicons-pencil mr-1"></i> Edit transcript &amp; items</a>');
        viewPane.append(editLinkWrap);
        formCol.append(viewPane);

        // Edit pane for audio
        const editPane = $('<div class="ai-extraction-edit-pane border rounded p-3 bg-light mb-3 d-none"></div>');
        editPane.append('<h6 class="font-weight-bold text-dark small mb-2"><i class="dripicons-pencil mr-1 text-primary"></i> Edit Voice Transcript &amp; Items</h6>');

        const txtGrp = $('<div class="form-group mb-2"></div>');
        txtGrp.append('<label class="small text-muted mb-1 font-weight-bold">Transcript Text (edit if misheard)</label>');
        txtGrp.append($('<textarea rows="3" class="form-control form-control-sm ai-ext-scalar" data-field="transcript_text"></textarea>').val(data.transcript_text || ''));
        editPane.append(txtGrp);

        const grid = $('<div class="form-row"></div>');
        [
            { key: 'intent_guess', label: 'Workflow Intent', col: 'col-sm-4' },
            { key: 'party_name', label: 'Supplier / Customer', col: 'col-sm-4' },
            { key: 'warehouse_name', label: 'Warehouse', col: 'col-sm-4' },
        ].forEach(function (f) {
            const grp = $('<div class="form-group mb-2"></div>').addClass(f.col);
            grp.append($('<label class="small text-muted mb-1 font-weight-bold"></label>').text(f.label));
            grp.append($('<input type="text" class="form-control form-control-sm ai-ext-scalar">').attr('data-field', f.key).val(data[f.key] == null ? '' : String(data[f.key])));
            grid.append(grp);
        });
        editPane.append(grid);

        const editTableWrap = $('<div class="table-responsive mt-2"></div>');
        const editTable = $('<table class="table table-sm table-bordered bg-white mb-0 ai-fact-table"></table>');
        editTable.append('<thead class="thead-light"><tr><th style="min-width: 180px;">Product</th><th style="width:85px;">Qty</th><th style="width:75px;">UOM</th><th style="width:105px;">Rate</th></tr></thead>');
        const editTbody = $('<tbody></tbody>');
        items.forEach(function (item, idx) {
            const lineId = item.client_line_id || ('line_' + (idx + 1));
            const tr = $('<tr class="ai-ext-item-row"></tr>').attr('data-line-id', lineId);
            tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm ai-item-name">').val(item.product_name || '')));
            tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm text-right ai-item-qty">').val(item.quantity == null ? '' : String(item.quantity))));
            tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm ai-item-uom">').val(item.uom || '')));
            tr.append($('<td></td>').append($('<input type="text" class="form-control form-control-sm text-right ai-item-price">').val(item.unit_price == null ? '' : String(item.unit_price))));
            editTbody.append(tr);
        });
        if (items.length === 0) {
            editTbody.append('<tr><td colspan="4" class="text-center text-muted small py-2">No items detected.</td></tr>');
        }
        editTable.append(editTbody);
        editTableWrap.append(editTable);
        editPane.append(editTableWrap);
        formCol.append(editPane);
    }

    function collectEditorPatch(formCol, isAudio) {
        const patch = {};
        formCol.find('.ai-ext-scalar').each(function () {
            const field = $(this).attr('data-field');
            if (field) {
                patch[field] = $(this).val().trim() || null;
            }
        });

        if (isAudio) {
            const itemsPatch = [];
            formCol.find('.ai-ext-item-row').each(function () {
                itemsPatch.push({
                    client_line_id: $(this).attr('data-line-id'),
                    product_name: $(this).find('.ai-item-name').val().trim() || null,
                    quantity: $(this).find('.ai-item-qty').val().trim() || null,
                    uom: $(this).find('.ai-item-uom').val().trim() || null,
                    unit_price: $(this).find('.ai-item-price').val().trim() || null,
                });
            });
            if (itemsPatch.length > 0) {
                patch.items_patch = itemsPatch;
            }
        } else {
            const linesPatch = [];
            formCol.find('.ai-ext-line-row').each(function () {
                const row = $(this);
                const isOpt = row.attr('data-optical') === '1';
                if (isOpt) {
                    const lr = row.find('.ai-line-opt-lr').val().trim() || null;
                    const sph = row.find('.ai-line-opt-sph').val().trim() || null;
                    const cyl = row.find('.ai-line-opt-cyl').val().trim() || null;
                    const axis = row.find('.ai-line-opt-axis').val().trim() || null;
                    const addition = row.find('.ai-line-opt-add').val().trim() || null;
                    const dia = row.find('.ai-line-opt-dia').val().trim() || null;
                    const prodName = row.find('.ai-line-product-name').val().trim() || null;
                    linesPatch.push({
                        client_line_id: row.attr('data-line-id'),
                        product_name: prodName,
                        description: prodName || lr || null,
                        quantity: row.find('.ai-line-qty').val().trim() || null,
                        unit_price: row.find('.ai-line-price').val().trim() || null,
                        line_total: row.find('.ai-line-total').val().trim() || null,
                        lr: lr,
                        sph: sph,
                        cyl: cyl,
                        axis: axis,
                        addition: addition,
                        dia: dia,
                        optical_spec: { lr: lr, sph: sph, cyl: cyl, axis: axis, addition: addition, dia: dia },
                    });
                } else {
                    linesPatch.push({
                        client_line_id: row.attr('data-line-id'),
                        description: row.find('.ai-line-desc').val().trim() || null,
                        quantity: row.find('.ai-line-qty').val().trim() || null,
                        uom: row.find('.ai-line-uom').val().trim() || null,
                        unit_price: row.find('.ai-line-price').val().trim() || null,
                        line_total: row.find('.ai-line-total').val().trim() || null,
                    });
                }
            });
            if (linesPatch.length > 0) {
                patch.lines_patch = linesPatch;
            }
        }

        return patch;
    }

    // Bind File Picker (stages file instead of immediate extraction)
    $('#btn-ai-attach-media').on('click', function () {
        $('#ai-media-file-input').trigger('click');
    });

    $('#ai-media-file-input').on('change', function () {
        const file = this.files && this.files[0];
        if (!file) return;
        this.value = '';
        stageFile(file, file.name);
    });

    // Drag & drop support onto composer footer (stages file)
    $('#chat-form').on('dragover', function (e) {
        e.preventDefault();
        $(this).addClass('ai-drop-active');
    }).on('dragleave drop', function (e) {
        e.preventDefault();
        $(this).removeClass('ai-drop-active');
        if (e.type === 'drop' && e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.files.length > 0) {
            const f = e.originalEvent.dataTransfer.files[0];
            stageFile(f, f.name);
        }
    });

    // Voice Recording Lifecycle (explicit consent, stages audio on stop/attach)
    $('#btn-ai-record-audio').on('click', async function () {
        const tray = $('#ai-voice-recorder-tray');
        tray.removeClass('d-none');

        const hasAudioApi = (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) &&
            (typeof MediaRecorder !== 'undefined' || !!(window.AudioContext || window.webkitAudioContext));

        if (!hasAudioApi) {
            showRecorderStatus('Browser voice recording is unavailable here. Use the paperclip button to upload a WAV/WebM audio file or type your prompt below.', true);
            return;
        }

        try {
            resetRecorderState(false);
            mediaStream = await navigator.mediaDevices.getUserMedia({ audio: true });

            let sampleRate = 16000;
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (AudioContextClass) {
                try {
                    audioContext = new AudioContextClass();
                    sampleRate = audioContext.sampleRate || 16000;
                    audioSource = audioContext.createMediaStreamSource(mediaStream);
                    audioProcessor = audioContext.createScriptProcessor(4096, 1, 1);
                    audioPcmChunks = [];
                    isPcmRecording = true;
                    audioProcessor.onaudioprocess = function (e) {
                        if (!isPcmRecording) return;
                        const channelData = e.inputBuffer.getChannelData(0);
                        audioPcmChunks.push(new Float32Array(channelData));
                    };
                    audioSource.connect(audioProcessor);
                    audioProcessor.connect(audioContext.destination);
                } catch (audioCtxErr) {
                    console.warn('AudioContext PCM capture unavailable, falling back to MediaRecorder:', audioCtxErr);
                    stopAudioContext();
                }
            }

            // Also keep MediaRecorder as fallback or companion
            let preferredMime = '';
            if (typeof MediaRecorder !== 'undefined') {
                preferredMime = MediaRecorder.isTypeSupported('audio/webm;codecs=opus')
                    ? 'audio/webm;codecs=opus'
                    : (MediaRecorder.isTypeSupported('audio/webm') ? 'audio/webm' : '');
                try {
                    mediaRecorder = preferredMime ? new MediaRecorder(mediaStream, { mimeType: preferredMime }) : new MediaRecorder(mediaStream);
                    recordedMime = preferredMime ? preferredMime.split(';')[0] : 'audio/webm';
                    recordedChunks = [];
                    mediaRecorder.ondataavailable = function (ev) {
                        if (ev.data && ev.data.size > 0) {
                            recordedChunks.push(ev.data);
                        }
                    };
                    mediaRecorder.start(250);
                } catch (recErr) {
                    console.warn('MediaRecorder start failed:', recErr);
                }
            }

            let isStopHandled = false;
            function handleRecordingStop() {
                if (isStopHandled) return;
                isStopHandled = true;

                if (recordTimerInterval) {
                    clearInterval(recordTimerInterval);
                    recordTimerInterval = null;
                }

                stopAudioContext();
                stopStreamTracks();
                $('#btn-ai-voice-stop').addClass('d-none');
                $('#btn-ai-record-audio').prop('disabled', false).removeClass('active');

                // Prefer pure 16kHz PCM WAV encoding from captured audio chunks
                if (audioPcmChunks && audioPcmChunks.length > 0) {
                    try {
                        const wavBlob = encodePcm16Wav(audioPcmChunks, sampleRate);
                        if (wavBlob && wavBlob.size > 44) {
                            recordedBlob = wavBlob;
                            recordedMime = 'audio/wav';
                        }
                    } catch (wavErr) {
                        console.warn('PCM WAV encoding failed, falling back to MediaRecorder blob:', wavErr);
                    }
                }

                // Fall back to MediaRecorder chunk blob if WAV was not produced
                if (!recordedBlob && recordedChunks.length > 0) {
                    recordedBlob = new Blob(recordedChunks, { type: recordedMime });
                }

                if (recordedBlob && recordedBlob.size > 44) {
                    recordedUrl = URL.createObjectURL(recordedBlob);
                    $('#ai-voice-replay').attr('src', recordedUrl).removeClass('d-none');
                    $('#btn-ai-voice-upload').removeClass('d-none');
                    showRecorderStatus('Recording stopped. Listen back or click "Attach Voice Note" to stage with your instruction.', false);
                } else {
                    showRecorderStatus('No audio captured. Please try again.', true);
                }
            }

            if (mediaRecorder) {
                mediaRecorder.onstop = handleRecordingStop;
            }

            $('#btn-ai-record-audio').prop('disabled', true).addClass('active');
            $('#btn-ai-voice-stop').removeClass('d-none');
            showRecorderStatus('Recording active. Audio stays on your device until you attach and send it.', false);

            const maxSec = Number(cfg.maxAudioSeconds || 120);
            recordSeconds = 0;
            $('#ai-voice-timer').text('00:00');
            recordTimerInterval = setInterval(function () {
                recordSeconds++;
                $('#ai-voice-timer').text(formatTimer(recordSeconds));
                if (recordSeconds >= maxSec) {
                    if (mediaRecorder && mediaRecorder.state === 'recording') {
                        mediaRecorder.stop();
                    }
                    handleRecordingStop();
                }
            }, 1000);
        } catch (_err) {
            resetRecorderState(false);
            showRecorderStatus('Microphone permission was denied or no microphone was found. You can attach an audio file or type your message.', true);
        }
    });

    $('#btn-ai-voice-stop').on('click', function () {
        if (mediaRecorder && mediaRecorder.state === 'recording') {
            mediaRecorder.stop();
        } else if (isPcmRecording) {
            stopAudioContext();
            resetRecorderState(false);
        }
    });

    $('#btn-ai-voice-discard').on('click', function () {
        if (mediaRecorder && mediaRecorder.state === 'recording') {
            recordedChunks = [];
            mediaRecorder.stop();
        }
        audioPcmChunks = [];
        stopAudioContext();
        resetRecorderState(true);
    });

    // Stage the recorded voice note with user instruction
    $('#btn-ai-voice-upload').on('click', function () {
        if (!recordedBlob) return;
        const blob = recordedBlob;
        const ext = recordedMime.includes('wav') ? 'wav' : (recordedMime.includes('ogg') ? 'ogg' : 'webm');
        const name = 'voice_note_' + Date.now() + '.' + ext;
        const previewUrl = recordedUrl;
        recordedUrl = null; // Transferred to stagedAttachment
        resetRecorderState(true);
        clearStagedAttachment();
        stagedAttachment = {
            file: blob,
            fileName: name,
            fileSize: blob.size,
            mimeType: recordedMime,
            isAudio: true,
            previewUrl: previewUrl,
        };
        renderAttachedChips();
        $('#chat-input').focus();
    });

    window.zoloAiMedia = {
        getAttachedMediaIds: function () {
            return Array.from(attachedMedia.keys());
        },
        clearAttachedMedia: function () {
            attachedMedia.clear();
            renderAttachedChips();
        },
        hasStagedAttachment: function () {
            return stagedAttachment !== null;
        },
        hasStagedVoiceAttachment: function () {
            return stagedAttachment !== null && stagedAttachment.isAudio === true;
        },
        clearStagedAttachment: clearStagedAttachment,
        stageFile: stageFile,
        submitStagedAttachment: submitStagedAttachment,
        interceptGuidedReply,
        renderExtractionCard: renderExtractionCard,
        renderUnifiedWorkflowCard: renderUnifiedWorkflowCard,
        restoreThreadTasks: function (threadId) {
            if (cfg.asyncEnabled && progressController && threadId) {
                progressController.restoreThreadTasks(threadId, $('#chat-messages'));
            }
        },
        disposeProgressTasks: function () {
            activeScopeEpoch += 1;
            if (progressController) {
                progressController.disposeAll();
            }
        },
    };
})(jQuery);
