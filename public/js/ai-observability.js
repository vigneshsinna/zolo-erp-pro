(function ($) {
    'use strict';

    const cfg = window.zoloAiObservability || {};
    const csrf = $('meta[name="csrf-token"]').attr('content') || '';
    const headers = { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' };

    function setBanner(type, message) {
        const box = $('#ai-obs-banner');
        box.removeClass('alert-success alert-danger alert-info')
            .addClass('alert-' + type)
            .text(message)
            .prop('hidden', false);
    }

    function escapeAttr(v) {
        return String(v == null ? '' : v);
    }

    function renderWaterfall(trace) {
        const panel = $('#ai-obs-waterfall-panel');
        const list = $('#ai-obs-span-list').empty();
        const run = trace.run || {};
        $('#ai-obs-waterfall-title').text('Trace ' + String(run.trace_id || run.run_id || '').slice(0, 12));
        $('#ai-obs-waterfall-meta').text(
            'Status: ' + (run.status || 'unknown') +
            ' · Provider: ' + (run.provider || '—') +
            ' · Model: ' + (run.model || '—') +
            ' · Duration: ' + (run.duration_ms != null ? run.duration_ms + ' ms' : '—') +
            ' · Tokens: ' + ((run.input_tokens || 0) + (run.output_tokens || 0))
        );

        const spans = Array.isArray(trace.spans) ? trace.spans : [];
        if (spans.length === 0) {
            list.append($('<div class="ai-obs-empty"></div>').text('No detailed spans were persisted for this run.'));
            panel.prop('hidden', false);
            return;
        }

        let maxEnd = 1;
        spans.forEach(function (sp) {
            const end = (sp.offset_ms || 0) + Math.max(1, sp.duration_ms || 0);
            if (end > maxEnd) maxEnd = end;
        });

        spans.forEach(function (sp) {
            const row = $('<div class="ai-obs-span-row"></div>');
            if (sp.parent_span_id) row.addClass('is-child');

            const label = $('<div></div>');
            label.append($('<span class="badge badge-light border mr-1"></span>').text(sp.span_kind || 'span'));
            label.append($('<strong class="ai-obs-mono"></strong>').text(sp.name || ''));
            if (sp.error_code) {
                label.append($('<div class="text-danger small"></div>').text(sp.error_code));
            }

            const track = $('<div class="ai-obs-span-track"></div>');
            const leftPct = Math.min(98, Math.max(0, ((sp.offset_ms || 0) / maxEnd) * 100));
            const widthPct = Math.max(2, Math.min(100 - leftPct, (Math.max(1, sp.duration_ms || 0) / maxEnd) * 100));
            const statusClass = (sp.status === 'error' || sp.status === 'denied' || sp.status === 'failed')
                ? 'is-error'
                : (sp.status === 'warning' ? 'is-warning' : 'is-ok');
            const bar = $('<div class="ai-obs-span-bar"></div>')
                .addClass(statusClass)
                .css({ left: leftPct.toFixed(1) + '%', width: widthPct.toFixed(1) + '%' });
            track.append(bar);

            const timing = $('<div class="text-right ai-obs-mono"></div>').text((sp.duration_ms || 0) + ' ms');

            row.append(label, track, timing);

            const attrParts = [];
            if (sp.input_tokens != null || sp.output_tokens != null) {
                attrParts.push('tokens=' + (sp.input_tokens || 0) + '/' + (sp.output_tokens || 0));
            }
            if (sp.credits_debited != null) {
                attrParts.push('credits=' + sp.credits_debited);
            }
            if (sp.attributes && typeof sp.attributes === 'object') {
                Object.keys(sp.attributes).forEach(function (k) {
                    const val = sp.attributes[k];
                    if (val !== null && val !== undefined && typeof val !== 'object') {
                        attrParts.push(k + '=' + String(val));
                    }
                });
            }
            if (attrParts.length > 0) {
                row.append($('<div class="ai-obs-span-attrs ai-obs-mono"></div>').text(attrParts.join(' · ')));
            }

            list.append(row);
        });

        panel.prop('hidden', false);
    }

    $(document).on('click', '.js-inspect-trace', function () {
        const runId = $(this).data('run-id');
        if (!runId || !cfg.traceDetailBase) return;
        const btn = $(this).prop('disabled', true);
        $.ajax({
            url: cfg.traceDetailBase + '/' + encodeURIComponent(runId),
            method: 'GET',
            headers: headers,
            success: function (res) {
                if (res && res.trace) {
                    renderWaterfall(res.trace);
                }
            },
            error: function (xhr) {
                const msg = (xhr.responseJSON && xhr.responseJSON.error_message) || 'Could not load trace waterfall.';
                setBanner('danger', msg);
            },
            complete: function () {
                btn.prop('disabled', false);
            }
        });
    });

    $('#btn-run-ai-evals').on('click', function () {
        if (!cfg.runEvalsUrl) return;
        const btn = $(this).prop('disabled', true);
        setBanner('info', 'Running deterministic evaluation suite…');
        $.ajax({
            url: cfg.runEvalsUrl,
            method: 'POST',
            headers: headers,
            contentType: 'application/json',
            data: JSON.stringify({ include_feedback: true }),
            success: function (res) {
                const ev = res.evaluation || {};
                const statusText = ev.release_blocked ? 'BLOCKED' : 'PASS';
                setBanner(ev.release_blocked ? 'danger' : 'success',
                    'Evaluation ' + statusText + ': ' + (ev.passed_cases || 0) + '/' + (ev.total_cases || 0) +
                    ' passed (' + (ev.feedback_cases_count || 0) + ' feedback cases). Reloading…');
                window.setTimeout(function () { window.location.reload(); }, 800);
            },
            error: function (xhr) {
                const msg = (xhr.responseJSON && xhr.responseJSON.error_message) || 'Evaluation run failed.';
                setBanner('danger', msg);
                btn.prop('disabled', false);
            }
        });
    });

    $(document).on('change', '.js-fb-decision', function () {
        const form = $(this).closest('form');
        const decision = $(this).val();
        form.find('.js-fb-eval-fields').prop('hidden', decision !== 'promote_eval');
        form.find('.js-fb-guidance-fields').prop('hidden', decision !== 'promote_guidance');
        form.find('.js-fb-guard-fields').prop('hidden', decision !== 'promote_guard');
    });

    $(document).on('submit', '.js-fb-review-form', function (e) {
        e.preventDefault();
        const form = $(this);
        const id = form.data('feedback-id');
        if (!id || !cfg.reviewFeedbackBase) return;
        const payload = {
            decision: form.find('.js-fb-decision').val(),
            review_notes: form.find('[name="review_notes"]').val() || null,
            expected_skill: form.find('[name="expected_skill"]').val() || null,
            message: form.find('[name="message"]').val() || null,
            skill_id: form.find('[name="skill_id"]').val() || null,
            guidance: form.find('[name="guidance"]').val() || null,
            title: form.find('[name="title"]').val() || null,
        };
        const btn = form.find('button[type="submit"]').prop('disabled', true);
        $.ajax({
            url: cfg.reviewFeedbackBase + '/' + encodeURIComponent(id) + '/review',
            method: 'POST',
            headers: headers,
            contentType: 'application/json',
            data: JSON.stringify(payload),
            success: function () {
                setBanner('success', 'Feedback decision saved. Reloading…');
                window.setTimeout(function () { window.location.reload(); }, 600);
            },
            error: function (xhr) {
                const msg = (xhr.responseJSON && (xhr.responseJSON.error_message || xhr.responseJSON.message)) || 'Could not save review.';
                setBanner('danger', msg);
                btn.prop('disabled', false);
            }
        });
    });

    $(document).on('click', '.js-revoke-rule', function () {
        const id = $(this).data('rule-id');
        if (!id || !cfg.revokeRuleBase) return;
        const btn = $(this).prop('disabled', true);
        $.ajax({
            url: cfg.revokeRuleBase + '/' + encodeURIComponent(id) + '/revoke',
            method: 'POST',
            headers: headers,
            success: function () {
                setBanner('success', 'Feedback-loop rule revoked. Reloading…');
                window.setTimeout(function () { window.location.reload(); }, 600);
            },
            error: function (xhr) {
                const msg = (xhr.responseJSON && xhr.responseJSON.error_message) || 'Could not revoke rule.';
                setBanner('danger', msg);
                btn.prop('disabled', false);
            }
        });
    });
})(jQuery);
