/**
 * Global Document Header Field Visibility Customizer
 *
 * Works across all ERP document entry & transaction screens:
 *  - Command Centers (Sales Bills/Orders, Purchase Bills/Orders, Returns / Credit & Debit Notes)
 *  - Material Documents (Delivery Challan, Goods Received Note)
 *  - Classic Document Workspaces (Quotation, Transfer, Quantity Adjustment, Classic Edits)
 *
 * Persists selections per company and document scope in localStorage, collapses empty rows with
 * zero vertical gap, and integrates cleanly with gst-entry.js (#gst-entry-field) without marking
 * draft tabs dirty.
 */
(function ($) {
    'use strict';
    if (!$) return;

    var scriptEl = document.currentScript;
    var defaultCompanyId = scriptEl && scriptEl.getAttribute('data-company-id');

    function resolveCompanyId(cardEl) {
        var cid = cardEl && cardEl.getAttribute('data-company-id');
        if (cid && cid !== '0') return cid;
        if (defaultCompanyId && defaultCompanyId !== '0') return defaultCompanyId;
        return document.body.getAttribute('data-company-id') || 'default';
    }

    function labelFromElement(el) {
        var explicit = el.getAttribute('data-bill-field-label');
        if (explicit) return explicit;
        var lbl = el.querySelector('label');
        if (lbl) {
            var clone = lbl.cloneNode(true);
            clone.querySelectorAll('i, svg, button, .badge').forEach(function (n) { n.remove(); });
            var txt = (clone.textContent || '').replace(/\*/g, '').replace(/\s+/g, ' ').trim();
            if (txt) return txt;
        }
        return el.getAttribute('data-bill-field') || 'Field';
    }

    function slugKey(raw, index) {
        var clean = String(raw || '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
        return clean || ('field_' + index);
    }

    function attachCustomizer(container, card, options) {
        options = options || {};
        if (!container || !card || card.dataset.billFieldsBound === '1') return null;
        card.dataset.billFieldsBound = '1';

        var grid = card.querySelector('[data-bill-fields-grid]');
        if (!grid) return null;

        var scope = options.scope || card.getAttribute('data-bill-fields-card') || 'doc';
        var companyId = resolveCompanyId(card);
        var STORAGE_KEY = 'zolo_bill_fields_v1_c' + companyId + '_' + scope;
        var items = Array.from(container.querySelectorAll('[data-bill-field]'));
        if (!items.length) return null;

        function readPrefs() {
            try {
                var raw = localStorage.getItem(STORAGE_KEY);
                return raw ? JSON.parse(raw) : {};
            } catch (e) {
                return {};
            }
        }

        function writePrefs(next) {
            try {
                localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
            } catch (e) {}
        }

        var prefs = readPrefs();

        function isRequired(el) {
            return el.getAttribute('data-bill-required') === '1';
        }

        function isFieldVisible(el) {
            if (isRequired(el)) return true;
            var key = el.getAttribute('data-bill-field');
            return prefs[key] !== false;
        }

        function targetNodeForItem(el) {
            if (el.getAttribute('data-bill-field') === 'tax_or_pos') {
                var sibling = el.nextElementSibling;
                if (sibling && sibling.id === 'gst-entry-field') return sibling;
                var gstField = container.querySelector('#gst-entry-field');
                if (gstField) return gstField;
            }
            return el;
        }

        function stats() {
            var visible = 0;
            items.forEach(function (el) {
                if (isFieldVisible(el)) visible++;
            });
            return { visible: visible, total: items.length };
        }

        function syncBadge() {
            var s = stats();
            if (options.countBadge) {
                options.countBadge.textContent = s.visible + '/' + s.total;
            }
            if (options.onStats) options.onStats(s, !card.hidden);
        }

        function applyVisibility() {
            items.forEach(function (el) {
                var visible = isFieldVisible(el);
                var target = targetNodeForItem(el);
                target.classList.toggle('is-bill-field-hidden', !visible);
                if (target !== el && target.id === 'gst-entry-field') {
                    // Keep the underlying Tax Classification slot hidden as gst-entry.js expects
                    el.style.display = 'none';
                }
            });

            var rows = container.querySelectorAll('.fields-compact-row, .row');
            rows.forEach(function (rowEl) {
                var rowItems = Array.from(rowEl.querySelectorAll('[data-bill-field]'));
                if (!rowItems.length) return;
                var anyVisible = rowItems.some(function (el) {
                    return !targetNodeForItem(el).classList.contains('is-bill-field-hidden');
                });
                rowEl.classList.toggle('is-bill-row-hidden', !anyVisible);
            });

            var anyContainerVisible = items.some(function (el) {
                return !targetNodeForItem(el).classList.contains('is-bill-field-hidden');
            });
            container.classList.toggle('is-bill-header-hidden', !anyContainerVisible);

            grid.querySelectorAll('.bill-field-check-pill input[type="checkbox"]').forEach(function (cb) {
                var key = cb.getAttribute('data-target-field');
                var req = cb.getAttribute('data-required') === '1';
                var checked = req ? true : (prefs[key] !== false);
                cb.checked = checked;
                var pill = cb.closest('.bill-field-check-pill');
                if (pill) pill.classList.toggle('is-checked', checked);
            });

            syncBadge();
        }

        function renderChecklist() {
            grid.replaceChildren();
            var groups = new Map();
            items.forEach(function (el) {
                var grp = el.getAttribute('data-bill-group') || 'Header Fields';
                if (!groups.has(grp)) groups.set(grp, []);
                groups.get(grp).push(el);
            });

            groups.forEach(function (groupItems, groupName) {
                var groupEl = document.createElement('div');
                groupEl.className = 'bill-fields-group';

                var titleEl = document.createElement('div');
                titleEl.className = 'bill-fields-group-title';
                titleEl.textContent = groupName;

                var pillsEl = document.createElement('div');
                pillsEl.className = 'bill-fields-pills';

                groupItems.forEach(function (el) {
                    var key = el.getAttribute('data-bill-field');
                    var label = labelFromElement(el);
                    var req = isRequired(el);
                    var checked = isFieldVisible(el);

                    var pill = document.createElement('label');
                    pill.className = 'bill-field-check-pill' + (checked ? ' is-checked' : '') + (req ? ' is-required' : '');

                    var cb = document.createElement('input');
                    cb.type = 'checkbox';
                    cb.setAttribute('data-target-field', key);
                    cb.setAttribute('data-required', req ? '1' : '0');
                    cb.checked = checked;
                    cb.disabled = req;

                    var txt = document.createElement('span');
                    txt.textContent = label;

                    pill.append(cb, txt);
                    if (req) {
                        var tag = document.createElement('span');
                        tag.className = 'bill-field-req-tag';
                        tag.textContent = 'Required';
                        pill.appendChild(tag);
                    }
                    pillsEl.appendChild(pill);
                });

                groupEl.append(titleEl, pillsEl);
                grid.appendChild(groupEl);
            });
        }

        function setExpanded(open) {
            card.hidden = !open;
            if (options.triggers) {
                options.triggers.forEach(function (btn) {
                    if (!btn) return;
                    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
                    btn.classList.toggle('is-active', open);
                });
            }
            if (open && typeof options.beforeOpen === 'function') {
                options.beforeOpen();
            }
            syncBadge();
        }

        grid.addEventListener('change', function (event) {
            var cb = event.target;
            if (!cb || cb.type !== 'checkbox') return;
            var key = cb.getAttribute('data-target-field');
            if (!key || cb.getAttribute('data-required') === '1') return;
            prefs[key] = !!cb.checked;
            writePrefs(prefs);
            applyVisibility();
        });

        card.addEventListener('click', function (event) {
            var actionBtn = event.target.closest('[data-bill-fields-action]');
            if (!actionBtn) return;
            var act = actionBtn.getAttribute('data-bill-fields-action');
            if (act === 'close') {
                setExpanded(false);
            } else if (act === 'all') {
                items.forEach(function (el) { prefs[el.getAttribute('data-bill-field')] = true; });
                writePrefs(prefs);
                applyVisibility();
            } else if (act === 'reset') {
                prefs = {};
                try { localStorage.removeItem(STORAGE_KEY); } catch (e) {}
                applyVisibility();
            }
        });

        renderChecklist();
        applyVisibility();
        // gst-entry.js may inject #gst-entry-field right after page script; re-apply on next tick.
        setTimeout(applyVisibility, 0);

        return {
            scope: scope,
            toggle: function () { setExpanded(card.hidden); },
            setExpanded: setExpanded,
            isOpen: function () { return !card.hidden; },
            applyVisibility: applyVisibility,
            syncBadge: syncBadge,
        };
    }

    function initCommandCenters() {
        var workspace = document.querySelector('.commercial-workspace-view');
        if (!workspace || workspace.classList.contains('material-document-workspace')) return;

        var cards = Array.from(workspace.querySelectorAll('[data-bill-fields-card]'));
        if (!cards.length) return;

        var navBtn = document.getElementById('btn-toggle-bill-fields');
        var topBtn = document.getElementById('btn-navbar-bill-fields');
        var badge = document.getElementById('bill-fields-visible-count');
        var instances = {};

        function activeScope() {
            var gridEl = document.getElementById('comm-split-grid');
            if (gridEl && gridEl.classList.contains('is-returns')) {
                var retWrap = document.getElementById('return-workspace');
                if (retWrap) {
                    var retContainer = retWrap.querySelector('[data-bill-fields-container]');
                    if (retContainer) return retContainer.getAttribute('data-bill-fields-container');
                }
            }
            var mainContainer = workspace.querySelector('#comm-entry-workspace [data-bill-fields-container]');
            return mainContainer ? mainContainer.getAttribute('data-bill-fields-container') : Object.keys(instances)[0];
        }

        function refreshTriggerUi() {
            var inst = instances[activeScope()];
            if (!inst) return;
            inst.syncBadge();
            var open = inst.isOpen();
            [navBtn, topBtn].forEach(function (btn) {
                if (!btn) return;
                btn.setAttribute('aria-expanded', open ? 'true' : 'false');
                btn.classList.toggle('is-active', open);
            });
        }

        cards.forEach(function (card) {
            var scope = card.getAttribute('data-bill-fields-card');
            var container = workspace.querySelector('[data-bill-fields-container="' + scope + '"]');
            if (!container) return;
            var instance = attachCustomizer(container, card, {
                scope: scope,
                countBadge: badge,
                onStats: function (s) {
                    if (scope === activeScope() && badge) {
                        badge.textContent = s.visible + '/' + s.total;
                    }
                },
                beforeOpen: function () {
                    var fullwidth = document.getElementById('fullwidth-register-view');
                    if (fullwidth && $(fullwidth).is(':visible') && window.commandCenterGrid && window.commandCenterGrid.switchWorkspaceMode) {
                        window.commandCenterGrid.switchWorkspaceMode('voucher');
                    }
                },
            });
            if (instance) instances[scope] = instance;
        });

        [navBtn, topBtn].forEach(function (btn) {
            if (!btn) return;
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                var targetScope = activeScope();
                Object.keys(instances).forEach(function (sc) {
                    if (sc === targetScope) instances[sc].toggle();
                    else instances[sc].setExpanded(false);
                });
                refreshTriggerUi();
            });
        });

        document.addEventListener('click', function (event) {
            if (event.target.closest('[data-bill-fields-action="close"]')) {
                setTimeout(refreshTriggerUi, 0);
            }
        });

        var splitGrid = document.getElementById('comm-split-grid');
        if (splitGrid && window.MutationObserver) {
            new MutationObserver(refreshTriggerUi).observe(splitGrid, { attributes: true, attributeFilter: ['class'] });
        }

        refreshTriggerUi();
    }

    function initMaterialDocuments() {
        document.querySelectorAll('.material-document-workspace').forEach(function (workspace) {
            workspace.querySelectorAll('[data-bill-fields-card]').forEach(function (card) {
                var scope = card.getAttribute('data-bill-fields-card');
                var container = workspace.querySelector('[data-bill-fields-container="' + scope + '"]');
                var triggers = Array.from(workspace.querySelectorAll('[data-bill-fields-trigger="' + scope + '"]'));
                if (!container) return;
                var instance = attachCustomizer(container, card, {
                    scope: scope,
                    triggers: triggers,
                    countBadge: triggers[0] ? triggers[0].querySelector('[data-bill-fields-count]') : null,
                });
                if (!instance) return;
                triggers.forEach(function (btn) {
                    btn.addEventListener('click', function (e) {
                        e.preventDefault();
                        instance.toggle();
                    });
                });
            });
        });
    }

    function initClassicWorkspaces() {
        document.querySelectorAll('.classic-document-workspace .card').forEach(function (cardBox, idx) {
            if (cardBox.querySelector('[data-bill-fields-card]')) return;
            var headerGroups = Array.from(cardBox.querySelectorAll('.document-header-fields'));
            if (!headerGroups.length) return;

            var cardHeader = cardBox.querySelector('.card-header');
            var cardBody = cardBox.querySelector('.card-body');
            var form = cardBox.querySelector('form') || cardBody;
            if (!cardHeader || !cardBody || !form) return;

            var items = [];
            headerGroups.forEach(function (group) {
                Array.from(group.children).forEach(function (col) {
                    if (col.querySelector('#lims_productcodeSearch')) return;
                    var labelEl = col.querySelector('label');
                    if (!labelEl) return;
                    var clone = labelEl.cloneNode(true);
                    clone.querySelectorAll('i, svg, button').forEach(function (n) { n.remove(); });
                    var labelText = (clone.textContent || '').replace(/\*/g, '').replace(/\s+/g, ' ').trim();
                    if (!labelText) return;

                    var input = col.querySelector('input[name], select[name], textarea[name]');
                    var key = col.getAttribute('data-bill-field') || slugKey((input && input.name) || labelText, items.length);
                    col.setAttribute('data-bill-field', key);
                    col.setAttribute('data-bill-field-label', labelText);
                    col.setAttribute('data-bill-group', 'Header Fields');
                    if (input && input.hasAttribute('required') && !String(input.value || '').trim()) {
                        col.setAttribute('data-bill-required', '1');
                    }
                    items.push(col);
                });
            });
            if (!items.length) return;

            var formId = form.id || ('classic_' + idx);
            var scope = formId.replace(/-form$/, '');

            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'cc-fields-toggle-btn u-ml-auto';
            btn.setAttribute('data-bill-fields-trigger', scope);
            btn.setAttribute('aria-expanded', 'false');
            btn.innerHTML = '<i class="dripicons-toggles" aria-hidden="true"></i> <span>Fields</span> <span class="badge badge-light cc-fields-count-badge" data-bill-fields-count></span>';
            cardHeader.appendChild(btn);

            var panel = document.createElement('div');
            panel.className = 'desk-filter-card bill-fields-toggle-card d-print-none';
            panel.setAttribute('data-bill-fields-card', scope);
            panel.setAttribute('data-company-id', resolveCompanyId(null));
            panel.hidden = true;
            panel.innerHTML = ''
                + '<div class="bill-fields-card-head">'
                + '  <div class="bill-fields-card-title-group">'
                + '    <span class="z-icon-tile z-tone-primary bill-fields-icon-tile"><i class="dripicons-toggles" aria-hidden="true"></i></span>'
                + '    <div><div class="bill-fields-card-title">Customize Header Fields</div>'
                + '    <div class="bill-fields-card-sub">Only selected fields stay visible in this form across visits.</div></div>'
                + '  </div>'
                + '  <div class="bill-fields-card-actions">'
                + '    <button type="button" class="btn btn-sm btn-outline-secondary" data-bill-fields-action="all">Select All</button>'
                + '    <button type="button" class="btn btn-sm btn-outline-secondary" data-bill-fields-action="reset">Reset Default</button>'
                + '    <button type="button" class="btn btn-sm btn-primary" data-bill-fields-action="close">Done</button>'
                + '  </div>'
                + '</div>'
                + '<div class="bill-fields-groups" data-bill-fields-grid></div>';

            var firstRow = form.querySelector('.row');
            if (firstRow) form.insertBefore(panel, firstRow);
            else form.prepend(panel);

            headerGroups.forEach(function (g) { g.classList.add('has-field-customization'); });

            var instance = attachCustomizer(form, panel, {
                scope: scope,
                triggers: [btn],
                countBadge: btn.querySelector('[data-bill-fields-count]'),
            });
            if (instance) {
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    instance.toggle();
                });
            }
        });
    }

    function boot() {
        initCommandCenters();
        initMaterialDocuments();
        initClassicWorkspaces();
    }

    window.ZoloBillFieldsCustomizer = {
        boot: boot,
        attach: attachCustomizer,
    };

    $(boot);
})(window.jQuery);
