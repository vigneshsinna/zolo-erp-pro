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
            const loadingCard = $('<div class="d-flex mb-3 justify-content-start" id="' + placeholderId + '"></div>')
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
        const loadingCard = $('<div class="d-flex mb-3 justify-content-start" id="' + placeholderId + '"></div>')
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
        const loadingCard = $('<div class="d-flex mb-3 justify-content-start" id="' + placeholderId + '"></div>')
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

    function renderDecisionCard(res, companionText, mount) {
        const ws = getWs();
        const decision = res.decision || {};
        const allowed = Array.isArray(decision.allowed_next_actions) ? decision.allowed_next_actions : [];
        const wrap = $('<div class="d-flex mb-3 justify-content-start ai-decision-card-wrap"></div>');
        const bubble = $('<div class="chat-bubble chat-assistant shadow-sm w-100 ai-media-review-bubble"></div>');
        const card = $('<div class="card border shadow-none ai-decision-card" data-status="' + escapeText(res.status || '') + '"></div>');

        const titleMap = {
            needs_intent_confirmation: 'Confirm Transaction Type',
            source_role_conflict: 'Source Party / Direction Mismatch',
            needs_source_confirmation: 'Confirm Source Handling',
            active_task_conflict: 'Active Draft Conflict',
            readonly_summary: 'Read-Only Source Summary',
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
        header.append($('<span class="badge px-2 py-1 font-weight-bold"></span>').addClass(badgeMap[res.status] || 'badge-warning').text(decision.reason_code || res.status));
        card.append(header);

        const body = $('<div class="card-body p-3 bg-white"></div>');
        body.append($('<p class="small text-dark mb-2"></p>').text(res.message || decision.message || 'Confirm how zoloERP should proceed with this source document.'));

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
            container = $('<div class="d-flex mb-3 justify-content-start ai-unified-workflow-wrap"></div>');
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
                body.append('<div class="alert alert-warning py-2 px-3 small mb-3">Draft inputs were edited after this proposal was generated. Click <strong>' + escapeText(meta.editBtn) + '</strong> to regenerate an up-to-date preview before approval.</div>');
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

            btnEdit.on('click', function () {
                refreshView('clarification', currentNorm.raw);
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

        function renderClarificationView(norm) {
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
        const container = $('<div class="d-flex mb-3 justify-content-start"></div>');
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
