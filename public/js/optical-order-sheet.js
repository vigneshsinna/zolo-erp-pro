/* Fast Optical Order Sheet — keyboard-first intake grid with bootstrap-select live search & instant offline auto-save */
(function () {
    'use strict';

    var cfg = window.OPTICAL_ORDER_SHEET || {};
    var tbody = document.getElementById('oos-tbody');
    if (!tbody) return;

    var DRAFT_KEY = cfg.draftKey || ('zolo_optical_order_sheet_draft_v1_c' + (cfg.companyId || '0'));
    var PROD_CACHE_KEY = cfg.prodCacheKey || ('zolo_optical_order_sheet_products_v1_c' + (cfg.companyId || '0'));

    var costFields = {fitting_charge: 'Fitting', tinting_cost: 'Tinting', shipping_cost: 'Shipping', gst_rate: 'GST %'};
    var costKeys = Object.keys(costFields);
    var preference = DRAFT_KEY + '_hidden_costs';
    var hiddenCosts = [];
    try {
        var saved = JSON.parse(localStorage.getItem(preference));
        if (Array.isArray(saved)) hiddenCosts = costKeys.filter(key => saved.includes(key));
    } catch (e) { /* Storage may be disabled. */ }

    var toolbar = document.querySelector('.oos-command-actions');
    var options = document.createElement('div');
    options.id = 'oos-cost-options';
    options.hidden = true;
    options.className = 'desk-filter-card d-print-none';
    options.innerHTML = costKeys.map(key =>
        '<label class="mb-0 mr-3"><input type="checkbox" value="' + key + '"> ' + costFields[key] + '</label>'
    ).join('') + '<small>GST estimate covers discounted lenses and all charges. Final tax calculated at billing. Clear values before hiding fields.</small>';
    if (toolbar) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-outline-light';
        button.textContent = 'Costs & GST';
        button.setAttribute('aria-controls', options.id);
        button.setAttribute('aria-expanded', 'false');
        button.onclick = function () {
            options.hidden = !options.hidden;
            button.setAttribute('aria-expanded', String(!options.hidden));
        };
        toolbar.append(button);
        (toolbar.closest('.oos-command-bar') || toolbar).after(options);
    }

    function updateCostColumns() {
        var table = tbody.closest('table');
        var visible = costKeys.filter(key => !hiddenCosts.includes(key));
        table.dataset.costs = visible.length;
        var heading = table.querySelector('th.oos-col-costs');
        heading.innerHTML = '<div class="oos-cost-grid">' + visible.map(key =>
            '<span>' + costFields[key] + '</span>'
        ).join('') + '</div>';
        options.querySelectorAll('input').forEach(function (box) {
            box.checked = visible.includes(box.value);
            table.classList.toggle('oos-hide-' + box.value, !box.checked);
        });
    }
    options.onchange = function (event) {
        var box = event.target;
        var filled = Array.from(tbody.querySelectorAll('.oos-' + box.value)).find(input => input.value);
        if (!box.checked && filled) {
            box.checked = true;
            filled.focus();
            return;
        }
        hiddenCosts = costKeys.filter(key => !options.querySelector('input[value="' + key + '"]').checked);
        try { localStorage.setItem(preference, JSON.stringify(hiddenCosts)); } catch (e) { /* Session only. */ }
        updateCostColumns();
    };
    updateCostColumns();

    function costInputs(bid) {
        return costKeys.map(key =>
            '<input type="number" step="0.01" min="0" max="' + (key === 'gst_rate' ? 100 : 99999999) +
            '" class="oos-cell-input oos-cell-num oos-cost oos-' + key + '" data-block="' + bid +
            '" placeholder="' + costFields[key] + '" title="' + costFields[key] + '" aria-label="' + costFields[key] + '">'
        ).join('');
    }

    function readCosts(bid) {
        return Object.fromEntries(costKeys.map(key => [key,
            tbody.querySelector('.oos-' + key + '[data-block="' + bid + '"]').value
        ]));
    }

    function estimate(bid, qty) {
        var costs = readCosts(bid);
        var paise = value => Math.max(0, Math.round(Number(value) * 100) || 0);
        var rate = tbody.querySelector('.oos-rate[data-block="' + bid + '"]').value;
        var discount = tbody.querySelector('.oos-discount[data-block="' + bid + '"]').value;
        var lenses = Math.max(0, Math.round(Number(rate) * qty * 100 + 1e-8) - paise(discount));
        var base = lenses + paise(costs.fitting_charge) + paise(costs.tinting_cost) + paise(costs.shipping_cost);
        var gst = Math.round(base * paise(costs.gst_rate) / 10000);
        return {gst: gst, total: base + gst};
    }

    var productCache = loadProductCacheFromStorage();
    var productMetaById = {};
    var productSearchTimers = {};
    var inFlightProductRequests = {};
    var brandTypesCache = {};
    var rowCounter = 0;
    var submitting = false;
    var restoring = false;
    var activeIntakeId = null;

    function hasBootstrapSelect() {
        return !!(window.jQuery && window.jQuery.fn && window.jQuery.fn.selectpicker);
    }

    function loadProductCacheFromStorage() {
        try {
            var raw = localStorage.getItem(PROD_CACHE_KEY);
            if (!raw) return {};
            var parsed = JSON.parse(raw);
            return (parsed && typeof parsed === 'object') ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    function persistProductCacheToStorage() {
        try {
            var keys = Object.keys(productCache);
            if (keys.length > 25) {
                var trimmed = {};
                keys.slice(-25).forEach(function (k) { trimmed[k] = productCache[k]; });
                productCache = trimmed;
            }
            localStorage.setItem(PROD_CACHE_KEY, JSON.stringify(productCache));
        } catch (e) {
            // ignore quota errors
        }
    }

    function escapeHtml(val) {
        return String(val == null ? '' : val)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatClock(ts) {
        var d = ts ? new Date(ts) : new Date();
        return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }

    function updateSavePill(text, isRestored) {
        var pill = document.getElementById('oos-autosave-status');
        if (!pill) return;
        pill.textContent = text;
        if (isRestored) {
            pill.classList.add('is-restored');
        } else {
            pill.classList.remove('is-restored');
        }
    }

    function normalizePowerBlur(val) {
        var s = String(val == null ? '' : val).trim();
        if (s === '') return '';
        if (/^(pl|plano)$/i.test(s)) return '0.00';
        var mShort = s.match(/^([+-]?)(\d{3,4})$/);
        if (mShort) {
            var sign = mShort[1] === '-' ? '-' : '+';
            var cents = parseInt(mShort[2], 10);
            if (cents === 0) return '0.00';
            if (cents <= 5000) {
                return sign + Math.floor(cents / 100) + '.' + String(cents % 100).padStart(2, '0');
            }
        }
        var mDec = s.match(/^([+-]?)(\d{1,2})(?:\.(\d{1,2}))?$/);
        if (mDec) {
            var num = parseFloat((mDec[1] === '-' ? '-' : '') + mDec[2] + '.' + (mDec[3] || '0'));
            if (isFinite(num)) {
                if (num === 0) return '0.00';
                return (num > 0 ? '+' : '') + num.toFixed(2);
            }
        }
        return s;
    }

    function normalizeAxisBlur(val) {
        var s = String(val == null ? '' : val).trim();
        if (s === '') return '';
        var n = parseInt(s, 10);
        if (!isNaN(n) && /^\d{1,3}$/.test(s) && n >= 0 && n <= 180) {
            return String(n);
        }
        return s;
    }

    function buildCustomerOptions() {
        var html = '<option value="">Select customer...</option>';
        (cfg.customers || []).forEach(function (c) {
            var label = c.name + (c.city ? ' (' + c.city + ')' : '');
            html += '<option value="' + escapeHtml(c.id) + '" data-tokens="' + escapeHtml(label) + '">' + escapeHtml(label) + '</option>';
        });
        return html;
    }

    function buildBrandOptions() {
        var html = '<option value="">All Brands</option>';
        (cfg.brands || []).forEach(function (b) {
            html += '<option value="' + escapeHtml(b.id) + '" data-tokens="' + escapeHtml(b.title) + '">' + escapeHtml(b.title) + '</option>';
        });
        return html;
    }

    function buildTypeOptions() {
        var html = '<option value="">All Types</option>';
        (cfg.productTypes || []).forEach(function (t) {
            html += '<option value="' + escapeHtml(t.id) + '" data-tokens="' + escapeHtml(t.name) + '">' + escapeHtml(t.name) + '</option>';
        });
        return html;
    }

    function indexProductItems(items) {
        (items || []).forEach(function (p) {
            if (p && p.id) {
                productMetaById[String(p.id)] = {
                    id: p.id,
                    text: p.name + (p.code ? ' [' + p.code + ']' : '') + (p.price ? ' — ₹' + Number(p.price).toFixed(2) : ''),
                    price: p.price,
                    brand_id: p.brand_id,
                    product_type_id: p.product_type_id,
                    tax_rate: p.tax_rate
                };
            }
        });
    }

    function searchOfflineProducts(brandId, typeId, term) {
        var bId = String(brandId || '');
        var tId = String(typeId || '');
        var q = String(term || '').trim().toLowerCase();
        var pool = [];
        Object.keys(productCache).forEach(function (k) {
            var parts = k.split('|');
            if (bId && parts[0] !== bId) return;
            if (tId && parts[1] !== tId) return;
            pool = pool.concat(productCache[k] || []);
        });
        var seen = {};
        return pool.filter(function (p) {
            if (!p || seen[p.id]) return false;
            seen[p.id] = true;
            if (bId && String(p.brand_id || '') !== bId) return false;
            if (tId && String(p.product_type_id || '') !== tId) return false;
            if (!q) return true;
            return String(p.name || '').toLowerCase().indexOf(q) !== -1
                || String(p.code || '').toLowerCase().indexOf(q) !== -1;
        }).slice(0, 60);
    }

    function fetchProducts(brandId, typeId, q, includeTypes) {
        var bKey = String(brandId || 0);
        var key = bKey + '|' + String(typeId || 0) + '|' + String(q || '').trim().toLowerCase();
        var cached = productCache[key];

        if (!navigator.onLine) {
            var offlineItems = cached || searchOfflineProducts(brandId, typeId, q);
            indexProductItems(offlineItems);
            return Promise.resolve({ items: offlineItems, available_types: brandTypesCache[bKey] || null });
        }

        if (cached && cached.length > 0 && (!includeTypes || brandTypesCache[bKey])) {
            indexProductItems(cached);
            return Promise.resolve({ items: cached, available_types: brandTypesCache[bKey] || null });
        }

        var reqKey = key + (includeTypes ? '|T' : '');
        if (inFlightProductRequests[reqKey]) {
            return inFlightProductRequests[reqKey];
        }

        var url = cfg.productsUrl
            + '?brand_id=' + encodeURIComponent(brandId || '')
            + '&product_type_id=' + encodeURIComponent(typeId || '')
            + '&q=' + encodeURIComponent(q || '')
            + (includeTypes ? '&include_types=1' : '')
            + '&limit=60';
        var promise = fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                var items = (data && Array.isArray(data.items)) ? data.items : [];
                productCache[key] = items;
                indexProductItems(items);
                if (data && Array.isArray(data.available_types)) {
                    brandTypesCache[bKey] = data.available_types;
                }
                persistProductCacheToStorage();
                return { items: items, available_types: (data && Array.isArray(data.available_types)) ? data.available_types : (brandTypesCache[bKey] || null) };
            })
            .catch(function () {
                var fallback = cached || searchOfflineProducts(brandId, typeId, q);
                indexProductItems(fallback);
                return { items: fallback, available_types: brandTypesCache[bKey] || null };
            })
            .finally(function () {
                delete inFlightProductRequests[reqKey];
            });

        inFlightProductRequests[reqKey] = promise;
        return promise;
    }

    function updateTypeOptions(typeSel, availableTypes, preserveVal) {
        if (!typeSel) return;
        var list = Array.isArray(availableTypes) ? availableTypes : (cfg.productTypes || []);
        var keep = preserveVal !== undefined ? String(preserveVal || '') : String(typeSel.value || '');
        var stillValid = false;
        var html = '<option value="">All Types</option>';
        list.forEach(function (t) {
            var tid = String(t.id);
            if (tid === keep) stillValid = true;
            html += '<option value="' + escapeHtml(tid) + '" data-tokens="' + escapeHtml(t.name) + '"' + (tid === keep ? ' selected' : '') + '>' + escapeHtml(t.name) + '</option>';
        });
        typeSel.innerHTML = html;
        typeSel.value = stillValid ? keep : '';
        refreshPicker(typeSel);
    }

    function refreshPicker(el) {
        if (!hasBootstrapSelect() || !el) return;
        var $el = window.jQuery(el);
        if ($el.data('selectpicker')) {
            $el.selectpicker('refresh');
        }
    }

    function initSearchablePicker(el, placeholder) {
        if (!hasBootstrapSelect() || !el) return;
        var $el = window.jQuery(el);
        if ($el.data('selectpicker')) {
            $el.selectpicker('destroy');
        }
        $el.selectpicker({
            liveSearch: true,
            liveSearchNormalize: true,
            liveSearchPlaceholder: 'Type to search...',
            noneResultsText: 'No match for {0}',
            container: 'body',
            size: 8,
            title: placeholder || 'Select...',
            width: '100%'
        });
    }

    function renderProductOptions(selectEl, items, preserveMeta) {
        var currentVal = preserveMeta && preserveMeta.id ? String(preserveMeta.id) : selectEl.value;
        var seen = {};
        var html = '<option value="">Select lens...</option>';

        // Keep currently selected option even if not in fresh search results
        if (currentVal) {
            var meta = preserveMeta || productMetaById[currentVal];
            var foundInItems = (items || []).some(function (p) { return String(p.id) === currentVal; });
            if (!foundInItems && meta) {
                seen[currentVal] = true;
                html += '<option value="' + escapeHtml(currentVal) + '" data-price="' + escapeHtml(meta.price || 0) + '" data-brand-id="' + escapeHtml(meta.brand_id || '') + '" data-tokens="' + escapeHtml(meta.text || '') + '" selected>' + escapeHtml(meta.text || ('Product #' + currentVal)) + '</option>';
            }
        }

        (items || []).forEach(function (p) {
            var pid = String(p.id);
            if (seen[pid]) return;
            seen[pid] = true;
            var text = p.name + (p.code ? ' [' + p.code + ']' : '') + (p.price ? ' — ₹' + Number(p.price).toFixed(2) : '');
            var sel = (pid === currentVal) ? ' selected' : '';
            html += '<option value="' + escapeHtml(pid) + '" data-price="' + escapeHtml(p.price) + '" data-brand-id="' + escapeHtml(p.brand_id || '') + '" data-type-id="' + escapeHtml(p.product_type_id || '') + '" data-tax="' + escapeHtml(p.tax_rate || 0) + '" data-tokens="' + escapeHtml(p.name + ' ' + (p.code || '')) + '"' + sel + '>' + escapeHtml(text) + '</option>';
        });

        selectEl.innerHTML = html;
        if (currentVal) {
            selectEl.value = currentVal;
        }
        refreshPicker(selectEl);
    }

    function bindProductLiveAjaxSearch(selectEl, bid) {
        if (!hasBootstrapSelect()) return;
        var $sel = window.jQuery(selectEl);

        $sel.off('shown.bs.select.oossearch').on('shown.bs.select.oossearch', function () {
            var sp = $sel.data('selectpicker');
            if (!sp || !sp.$searchbox) return;
            var $box = sp.$searchbox;
            $box.off('input.oossearch').on('input.oossearch', function () {
                var term = String($box.val() || '').trim();
                clearTimeout(productSearchTimers[bid]);
                productSearchTimers[bid] = setTimeout(function () {
                    var brandSel = tbody.querySelector('select.oos-brand[data-block="' + bid + '"]');
                    var typeSel = tbody.querySelector('select.oos-type[data-block="' + bid + '"]');
                    var brandId = brandSel ? (brandSel.value || '') : '';
                    var typeId = typeSel ? (typeSel.value || '') : '';
                    var keepVal = selectEl.value;
                    var keepMeta = keepVal ? productMetaById[keepVal] : null;
                    fetchProducts(brandId, typeId, term, false).then(function (res) {
                        var items = res.items || [];
                        var currentText = String($box.val() || '').trim();
                        if (currentText !== term) return;
                        renderProductOptions(selectEl, items, keepMeta);
                        if (sp.$searchbox) {
                            sp.$searchbox.val(currentText).trigger('propertychange').focus();
                        }
                    });
                }, 180);
            });
        });
    }

    function initProductSelect(selectEl, brandId, typeId, presetProduct, bid) {
        if (!selectEl) return;
        if (presetProduct && presetProduct.id) {
            productMetaById[String(presetProduct.id)] = presetProduct;
        }
        initSearchablePicker(selectEl, 'Search lens...');
        bindProductLiveAjaxSearch(selectEl, bid);

        fetchProducts(brandId, typeId, '', !!brandId).then(function (res) {
            if (brandId && Array.isArray(res.available_types)) {
                var typeSel = tbody.querySelector('select.oos-type[data-block="' + bid + '"]');
                updateTypeOptions(typeSel, res.available_types, typeId);
            }
            renderProductOptions(selectEl, res.items || [], presetProduct);
        });
    }

    function addOrderBlock(focusCustomer, initialData) {
        rowCounter += 1;
        var bid = String(rowCounter);
        var ordLabel = (initialData && initialData.sheet_ord_no !== undefined && initialData.sheet_ord_no !== '')
            ? String(initialData.sheet_ord_no)
            : String(rowCounter).padStart(2, '0');

        var trRe = document.createElement('tr');
        trRe.className = 'oos-row-re';
        trRe.setAttribute('data-block', bid);
        trRe.innerHTML =
            '<td rowspan="2" class="oos-col-ord oos-ord-num">' +
                '<input type="text" class="oos-cell-input oos-cell-rx oos-ord-input" data-block="' + bid + '" value="' + escapeHtml(ordLabel) + '" aria-label="Order No">' +
            '</td>' +
            '<td rowspan="2" class="oos-col-customer">' +
                '<select class="oos-customer" data-block="' + bid + '" aria-label="Customer">' + buildCustomerOptions() + '</select>' +
            '</td>' +
            '<td rowspan="2" class="oos-col-brand">' +
                '<select class="oos-brand" data-block="' + bid + '" aria-label="Brand">' + buildBrandOptions() + '</select>' +
            '</td>' +
            '<td rowspan="2" class="oos-col-type">' +
                '<select class="oos-type" data-block="' + bid + '" aria-label="Lens Type">' + buildTypeOptions() + '</select>' +
            '</td>' +
            '<td rowspan="2" class="oos-col-product">' +
                '<select class="oos-product" data-block="' + bid + '" aria-label="Lens Type / Product"><option value="">Select lens...</option></select>' +
            '</td>' +
            '<td class="oos-col-eye"><span class="oos-eye-badge oos-eye-re">RE</span></td>' +
            '<td class="oos-col-rx"><input type="text" class="oos-cell-input oos-cell-rx oos-power" data-block="' + bid + '" data-eye="re" data-field="sph" placeholder="0.00" aria-label="RE SPH"></td>' +
            '<td class="oos-col-rx"><input type="text" class="oos-cell-input oos-cell-rx oos-power" data-block="' + bid + '" data-eye="re" data-field="cyl" placeholder="0.00" aria-label="RE CYL"></td>' +
            '<td class="oos-col-axis"><input type="text" class="oos-cell-input oos-cell-rx oos-axis" data-block="' + bid + '" data-eye="re" data-field="axis" placeholder="0-180" aria-label="RE AXIS"></td>' +
            '<td class="oos-col-rx"><input type="text" class="oos-cell-input oos-cell-rx oos-power" data-block="' + bid + '" data-eye="re" data-field="addition" placeholder="ADD" aria-label="RE ADD"></td>' +
            '<td rowspan="2" class="oos-col-qty">' +
                '<label class="oos-pair-toggle" title="Checked = Pair (1P full rate), Unchecked = Single (0.5P half rate)">' +
                    '<input type="checkbox" class="oos-is-pair" data-block="' + bid + '" data-manual="0">' +
                    '<span class="oos-pair-label" data-block="' + bid + '">Single</span>' +
                '</label>' +
                '<div class="oos-row-meta justify-content-center"><span class="oos-qty-hint" data-block="' + bid + '">0P</span></div>' +
            '</td>' +
            '<td rowspan="2" class="oos-col-spec">' +
                '<input type="text" class="oos-cell-input oos-src-unc" data-block="' + bid + '" placeholder="65 thin" aria-label="SRC/UNC">' +
                '<input type="text" class="oos-cell-input oos-dia mt-1" data-block="' + bid + '" placeholder="Dia" aria-label="Diameter">' +
            '</td>' +
            '<td rowspan="2" class="oos-col-rate">' +
                '<input type="number" step="0.01" min="0" class="oos-cell-input oos-cell-num oos-rate" data-block="' + bid + '" placeholder="0.00" aria-label="Pair Rate">' +
                '<div class="oos-row-meta"><span>Est.</span><span title="Estimated total including costs and GST" class="oos-line-total" data-block="' + bid + '">₹0</span></div>' +
            '</td>' +
            '<td rowspan="2" class="oos-col-disc">' +
                '<input type="number" step="0.01" min="0" class="oos-cell-input oos-cell-num oos-discount" data-block="' + bid + '" placeholder="0.00" aria-label="Discount">' +
            '</td>' +
            '<td rowspan="2" class="oos-col-costs"><div class="oos-cost-grid">' + costInputs(bid) + '</div></td>' +
            '<td rowspan="2" class="oos-col-remark">' +
                '<input type="text" class="oos-cell-input oos-cust-ord" data-block="' + bid + '" placeholder="Ord #" aria-label="Party Order No">' +
                '<input type="text" class="oos-cell-input oos-remark mt-1" data-block="' + bid + '" placeholder="Remark" aria-label="Remark">' +
            '</td>' +
            '<td rowspan="2" class="oos-col-act">' +
                '<div class="oos-act-stack">' +
                    '<button type="button" class="btn btn-sm btn-outline-secondary oos-mini-btn oos-copy-re" data-block="' + bid + '" title="Copy RE power to LE (Ctrl+D)">R&rarr;L</button>' +
                    '<button type="button" class="btn btn-sm btn-outline-danger oos-mini-btn oos-remove-block" data-block="' + bid + '" title="Remove row">&times;</button>' +
                '</div>' +
            '</td>';

        var trLe = document.createElement('tr');
        trLe.className = 'oos-row-le';
        trLe.setAttribute('data-block', bid);
        trLe.innerHTML =
            '<td class="oos-col-eye"><span class="oos-eye-badge oos-eye-le">LE</span></td>' +
            '<td class="oos-col-rx"><input type="text" class="oos-cell-input oos-cell-rx oos-power" data-block="' + bid + '" data-eye="le" data-field="sph" placeholder="0.00" aria-label="LE SPH"></td>' +
            '<td class="oos-col-rx"><input type="text" class="oos-cell-input oos-cell-rx oos-power" data-block="' + bid + '" data-eye="le" data-field="cyl" placeholder="0.00" aria-label="LE CYL"></td>' +
            '<td class="oos-col-axis"><input type="text" class="oos-cell-input oos-cell-rx oos-axis" data-block="' + bid + '" data-eye="le" data-field="axis" placeholder="0-180" aria-label="LE AXIS"></td>' +
            '<td class="oos-col-rx"><input type="text" class="oos-cell-input oos-cell-rx oos-power" data-block="' + bid + '" data-eye="le" data-field="addition" placeholder="ADD" aria-label="LE ADD"></td>';

        tbody.appendChild(trRe);
        tbody.appendChild(trLe);

        var custSel = trRe.querySelector('.oos-customer');
        var brandSel = trRe.querySelector('.oos-brand');
        var typeSel = trRe.querySelector('.oos-type');
        var prodSel = trRe.querySelector('.oos-product');

        if (initialData) {
            if (initialData.customer_id) custSel.value = String(initialData.customer_id);
            if (initialData.brand_id) brandSel.value = String(initialData.brand_id);
            if (initialData.product_type_id && typeSel) typeSel.value = String(initialData.product_type_id);

            var setVal = function (sel, val) {
                var el = trRe.querySelector(sel);
                if (el && val !== undefined && val !== null) el.value = String(val);
            };
            var pairEl = trRe.querySelector('.oos-is-pair');
            if (pairEl && typeof initialData.is_pair === 'boolean') {
                pairEl.checked = initialData.is_pair;
                pairEl.setAttribute('data-manual', initialData.pair_manual ? '1' : '0');
            }
            setVal('.oos-src-unc', initialData.src_unc);
            setVal('.oos-dia', initialData.dia);
            setVal('.oos-rate', initialData.unit_rate);
            setVal('.oos-discount', initialData.discount);
            costKeys.forEach(key => setVal('.oos-' + key, initialData[key]));
            if (hiddenCosts.some(key => initialData[key])) {
                hiddenCosts = hiddenCosts.filter(key => !initialData[key]);
                updateCostColumns();
            }
            setVal('.oos-cust-ord', initialData.customer_order_no);
            setVal('.oos-remark', initialData.remark);

            ['re', 'le'].forEach(function (eye) {
                var eyeData = (initialData.eyes && initialData.eyes[eye]) ? initialData.eyes[eye] : {};
                ['sph', 'cyl', 'axis', 'addition'].forEach(function (f) {
                    var el = tbody.querySelector('input[data-block="' + bid + '"][data-eye="' + eye + '"][data-field="' + f + '"]');
                    if (el && eyeData[f] !== undefined && eyeData[f] !== null) {
                        el.value = String(eyeData[f]);
                    }
                });
            });

            // Flag AI-uncertain fields in amber so operator verifies them in seconds
            if (Array.isArray(initialData.uncertain_fields) && initialData.uncertain_fields.length > 0) {
                initialData.uncertain_fields.forEach(function (uf) {
                    if (uf === 'customer_id' || uf === 'brand_id' || uf === 'product_type_id') {
                        var map = { customer_id: custSel, brand_id: brandSel, product_type_id: typeSel };
                        if (map[uf]) {
                            map[uf].classList.add('oos-cell-uncertain');
                        }
                    } else if (uf === 'dia') {
                        var dEl = trRe.querySelector('.oos-dia');
                        if (dEl) dEl.classList.add('oos-cell-uncertain');
                    } else if (/^(re|le)\.(sph|cyl|axis|addition)$/.test(uf)) {
                        var parts = uf.split('.');
                        var rxEl = tbody.querySelector('input[data-block="' + bid + '"][data-eye="' + parts[0] + '"][data-field="' + parts[1] + '"]');
                        if (rxEl) rxEl.classList.add('oos-cell-uncertain');
                    }
                });
            }
        }

        initSearchablePicker(custSel, 'Search customer...');
        initSearchablePicker(brandSel, 'All Brands');
        initSearchablePicker(typeSel, 'All Types');

        var presetProduct = (initialData && initialData.product_id) ? {
            id: initialData.product_id,
            text: initialData.product_text || ('Product #' + initialData.product_id),
            price: initialData.unit_rate || 0,
            brand_id: initialData.brand_id || null,
            product_type_id: initialData.product_type_id || null
        } : null;

        initProductSelect(
            prodSel,
            initialData && initialData.brand_id ? initialData.brand_id : '',
            initialData && initialData.product_type_id ? initialData.product_type_id : '',
            presetProduct,
            bid
        );

        if (window.jQuery) {
            window.jQuery(custSel).off('changed.bs.select.oos change.oos').on('changed.bs.select.oos change.oos', function () {
                recalcSummary();
                saveDraftInstant();
            });
            window.jQuery(brandSel).off('changed.bs.select.oos change.oos').on('changed.bs.select.oos change.oos', function () {
                if (restoring) return;
                prodSel.value = '';
                var prevType = typeSel ? (typeSel.value || '') : '';
                fetchProducts(brandSel.value || '', '', '', true).then(function (res) {
                    if (typeSel) {
                        updateTypeOptions(typeSel, brandSel.value ? res.available_types : cfg.productTypes, prevType);
                    }
                    var effectiveType = typeSel ? (typeSel.value || '') : '';
                    if (effectiveType) {
                        fetchProducts(brandSel.value || '', effectiveType, '', false).then(function (filtered) {
                            renderProductOptions(prodSel, filtered.items || [], null);
                        });
                    } else {
                        renderProductOptions(prodSel, res.items || [], null);
                    }
                });
                saveDraftInstant();
            });
            if (typeSel) {
                window.jQuery(typeSel).off('changed.bs.select.oos change.oos').on('changed.bs.select.oos change.oos', function () {
                    if (restoring) return;
                    prodSel.value = '';
                    fetchProducts(brandSel.value || '', typeSel.value || '', '', false).then(function (res) {
                        renderProductOptions(prodSel, res.items || [], null);
                    });
                    saveDraftInstant();
                });
            }
            window.jQuery(prodSel).off('changed.bs.select.oos change.oos').on('changed.bs.select.oos change.oos', function () {
                var opt = prodSel.options[prodSel.selectedIndex];
                var pid = prodSel.value;
                var rateInput = trRe.querySelector('.oos-rate');
                if (opt && opt.dataset && opt.dataset.price !== undefined && opt.dataset.price !== '') {
                    if (rateInput) {
                        rateInput.value = Number(opt.dataset.price).toFixed(2);
                    }
                } else if (pid && productMetaById[pid] && rateInput) {
                    rateInput.value = Number(productMetaById[pid].price || 0).toFixed(2);
                }
                if (opt && opt.dataset && opt.dataset.brandId && !brandSel.value) {
                    brandSel.value = String(opt.dataset.brandId);
                    refreshPicker(brandSel);
                }
                if (opt && opt.dataset && opt.dataset.typeId && typeSel && !typeSel.value) {
                    typeSel.value = String(opt.dataset.typeId);
                    refreshPicker(typeSel);
                }
                recalcBlock(bid);
                saveDraftInstant();
            });
        }

        recalcBlock(bid);
        if (!restoring) {
            saveDraftInstant();
        }
        if (focusCustomer) {
            setTimeout(function () {
                if (hasBootstrapSelect() && window.jQuery(custSel).data('selectpicker')) {
                    window.jQuery(custSel).selectpicker('toggle');
                } else {
                    custSel.focus();
                }
            }, 40);
        }
    }

    function copyReToLe(bid) {
        ['sph', 'cyl', 'axis', 'addition'].forEach(function (field) {
            var reEl = tbody.querySelector('input[data-block="' + bid + '"][data-eye="re"][data-field="' + field + '"]');
            var leEl = tbody.querySelector('input[data-block="' + bid + '"][data-eye="le"][data-field="' + field + '"]');
            if (reEl && leEl) {
                leEl.value = reEl.value;
            }
        });
        recalcBlock(bid);
        saveDraftInstant();
    }

    function blockHasEye(bid, eye) {
        var fields = ['sph', 'cyl', 'axis', 'addition'];
        for (var i = 0; i < fields.length; i++) {
            var el = tbody.querySelector('input[data-block="' + bid + '"][data-eye="' + eye + '"][data-field="' + fields[i] + '"]');
            if (el && el.value.trim() !== '') return true;
        }
        return false;
    }

    function blockQty(bid) {
        var re = blockHasEye(bid, 're');
        var le = blockHasEye(bid, 'le');
        var pairEl = tbody.querySelector('input.oos-is-pair[data-block="' + bid + '"]');

        if (pairEl && pairEl.getAttribute('data-manual') !== '1') {
            pairEl.checked = (re && le);
        }

        if (!re && !le && (!pairEl || pairEl.getAttribute('data-manual') !== '1')) {
            return 0;
        }
        return (pairEl && pairEl.checked) ? 1.0 : 0.5;
    }

    function recalcBlock(bid) {
        var q = blockQty(bid);
        var pairEl = tbody.querySelector('input.oos-is-pair[data-block="' + bid + '"]');
        var pairLabel = tbody.querySelector('.oos-pair-label[data-block="' + bid + '"]');
        if (pairLabel) {
            pairLabel.textContent = (pairEl && pairEl.checked) ? 'Pair' : 'Single';
        }
        var qtyHint = tbody.querySelector('.oos-qty-hint[data-block="' + bid + '"]');
        if (qtyHint) {
            qtyHint.textContent = q > 0 ? (q + 'P') : '0P';
        }
        var net = estimate(bid, q).total / 100;
        var totalEl = tbody.querySelector('.oos-line-total[data-block="' + bid + '"]');
        if (totalEl) {
            totalEl.textContent = '₹' + net.toFixed(2);
        }
        recalcSummary();
    }

    function getBlockIds() {
        var seen = [];
        var rows = tbody.querySelectorAll('tr.oos-row-re');
        for (var i = 0; i < rows.length; i++) {
            seen.push(rows[i].getAttribute('data-block'));
        }
        return seen;
    }

    function recalcSummary() {
        var ids = getBlockIds();
        var activeRows = 0;
        var totalPairs = 0;
        var totalNet = 0;
        var totalGst = 0;
        ids.forEach(function (bid) {
            var q = blockQty(bid);
            var custEl = tbody.querySelector('select.oos-customer[data-block="' + bid + '"]');
            if (q > 0 || (custEl && custEl.value)) {
                activeRows += 1;
            }
            totalPairs += q;
            var amounts = estimate(bid, q);
            totalNet += amounts.total;
            totalGst += amounts.gst;
        });
        var elGst = document.getElementById('oos-summary-gst');
        if (elGst) elGst.textContent = '₹' + (totalGst / 100).toFixed(2);
        var elOrders = document.getElementById('oos-summary-orders');
        var elPairs = document.getElementById('oos-summary-pairs');
        var elTotal = document.getElementById('oos-summary-total');
        if (elOrders) elOrders.textContent = String(activeRows);
        if (elPairs) elPairs.textContent = String(totalPairs) + 'P';
        if (elTotal) elTotal.textContent = '₹' + (totalNet / 100).toFixed(2);
    }

    /* Instant per-keystroke offline draft persistence */
    function serializeSheetState() {
        var dateEl = document.getElementById('oos-date');
        var whEl = document.getElementById('oos-warehouse');
        var groupEl = document.getElementById('oos-group-by');
        var labEl = document.getElementById('oos-auto-lab');

        var rows = getBlockIds().map(function (bid) {
            var custEl = tbody.querySelector('select.oos-customer[data-block="' + bid + '"]');
            var brandEl = tbody.querySelector('select.oos-brand[data-block="' + bid + '"]');
            var typeEl = tbody.querySelector('select.oos-type[data-block="' + bid + '"]');
            var prodEl = tbody.querySelector('select.oos-product[data-block="' + bid + '"]');
            var prodVal = prodEl ? prodEl.value : '';
            var prodOpt = (prodEl && prodEl.selectedIndex >= 0) ? prodEl.options[prodEl.selectedIndex] : null;
            var prodText = prodVal
                ? ((prodOpt && prodOpt.textContent) || (productMetaById[prodVal] && productMetaById[prodVal].text) || '')
                : '';

            var eyeObj = function (eye) {
                var o = {};
                ['sph', 'cyl', 'axis', 'addition'].forEach(function (f) {
                    var el = tbody.querySelector('input[data-block="' + bid + '"][data-eye="' + eye + '"][data-field="' + f + '"]');
                    o[f] = el ? el.value : '';
                });
                return o;
            };

            var gv = function (sel) {
                var el = tbody.querySelector(sel + '[data-block="' + bid + '"]');
                return el ? el.value : '';
            };

            var pairEl = tbody.querySelector('input.oos-is-pair[data-block="' + bid + '"]');
            return {
                sheet_ord_no: gv('input.oos-ord-input'),
                customer_id: custEl ? custEl.value : '',
                brand_id: brandEl ? brandEl.value : '',
                product_type_id: typeEl ? typeEl.value : '',
                product_id: prodVal,
                product_text: prodText,
                is_pair: pairEl ? !!pairEl.checked : false,
                pair_manual: pairEl ? pairEl.getAttribute('data-manual') === '1' : false,
                unit_rate: gv('input.oos-rate'),
                ...readCosts(bid),
                discount: gv('input.oos-discount'),
                src_unc: gv('input.oos-src-unc'),
                dia: gv('input.oos-dia'),
                customer_order_no: gv('input.oos-cust-ord'),
                remark: gv('input.oos-remark'),
                eyes: { re: eyeObj('re'), le: eyeObj('le') }
            };
        });

        return {
            saved_at: Date.now(),
            business_date: dateEl ? dateEl.value : '',
            warehouse_id: whEl ? whEl.value : '',
            group_by: groupEl ? groupEl.value : 'order',
            auto_lab_no: labEl ? !!labEl.checked : false,
            rows: rows
        };
    }

    function hasMeaningfulDraftData(state) {
        if (!state || !Array.isArray(state.rows)) return false;
        return state.rows.some(function (r) {
            if (r.customer_id || r.brand_id || r.product_type_id || r.product_id || r.pair_manual || r.unit_rate || r.discount || costKeys.some(key => r[key]) || r.src_unc || r.dia || r.customer_order_no || r.remark) {
                return true;
            }
            var eyes = r.eyes || {};
            return ['re', 'le'].some(function (e) {
                var ed = eyes[e] || {};
                return !!(ed.sph || ed.cyl || ed.axis || ed.addition);
            });
        });
    }

    function saveDraftInstant() {
        if (restoring) return;
        try {
            var state = serializeSheetState();
            localStorage.setItem(DRAFT_KEY, JSON.stringify(state));
            var label = navigator.onLine
                ? ('Saved offline · ' + formatClock(state.saved_at))
                : ('OFFLINE · Saved · ' + formatClock(state.saved_at));
            updateSavePill(label, !navigator.onLine);
        } catch (e) {
            updateSavePill('Auto-save unavailable', true);
        }
    }

    function clearDraftStorage() {
        try {
            localStorage.removeItem(DRAFT_KEY);
        } catch (e) {
            // ignore
        }
    }

    function destroyBlockPickers(bid) {
        if (!hasBootstrapSelect()) return;
        tbody.querySelectorAll('select[data-block="' + bid + '"]').forEach(function (sel) {
            var $sel = window.jQuery(sel);
            if ($sel.data('selectpicker')) {
                $sel.selectpicker('destroy');
            }
        });
    }

    function destroyAllPickers() {
        if (!hasBootstrapSelect()) return;
        tbody.querySelectorAll('select').forEach(function (sel) {
            var $sel = window.jQuery(sel);
            if ($sel.data('selectpicker')) {
                $sel.selectpicker('destroy');
            }
        });
    }

    function restoreDraftOrBoot() {
        // Make header dropdowns searchable too
        initSearchablePicker(document.getElementById('oos-warehouse'), 'Select warehouse...');
        initSearchablePicker(document.getElementById('oos-group-by'), 'Creation mode');

        var restored = false;
        try {
            var raw = localStorage.getItem(DRAFT_KEY);
            if (raw) {
                var state = JSON.parse(raw);
                if (state && Array.isArray(state.rows) && state.rows.length > 0 && hasMeaningfulDraftData(state)) {
                    restoring = true;
                    var dateEl = document.getElementById('oos-date');
                    var whEl = document.getElementById('oos-warehouse');
                    var groupEl = document.getElementById('oos-group-by');
                    var labEl = document.getElementById('oos-auto-lab');

                    if (dateEl && state.business_date) dateEl.value = state.business_date;
                    if (whEl && state.warehouse_id) { whEl.value = String(state.warehouse_id); refreshPicker(whEl); }
                    if (groupEl && state.group_by) { groupEl.value = state.group_by; refreshPicker(groupEl); }
                    if (labEl && typeof state.auto_lab_no === 'boolean') labEl.checked = state.auto_lab_no;

                    destroyAllPickers();
                    tbody.innerHTML = '';
                    rowCounter = 0;
                    state.rows.forEach(function (r) {
                        addOrderBlock(false, r);
                    });
                    restoring = false;
                    restored = true;
                    updateSavePill('Restored draft · ' + formatClock(state.saved_at), true);
                }
            }
        } catch (e) {
            restoring = false;
        }

        if (!restored) {
            restoring = true;
            destroyAllPickers();
            tbody.innerHTML = '';
            rowCounter = 0;
            for (var i = 0; i < 6; i++) {
                addOrderBlock(false);
            }
            restoring = false;
            updateSavePill(navigator.onLine ? 'Auto-save ON' : 'OFFLINE · Auto-save ON', !navigator.onLine);
        }
    }

    function clearErrors() {
        tbody.querySelectorAll('.oos-cell-invalid').forEach(function (el) { el.classList.remove('oos-cell-invalid'); });
        tbody.querySelectorAll('.oos-row-error').forEach(function (el) { el.classList.remove('oos-row-error'); });
        var alertBox = document.getElementById('oos-alert-box');
        if (alertBox) {
            alertBox.classList.add('d-none');
            alertBox.innerHTML = '';
        }
    }

    function showError(messages) {
        var alertBox = document.getElementById('oos-alert-box');
        if (!alertBox) return;
        var html = '<div class="alert alert-danger mb-0 py-2 px-3"><strong>Check order rows:</strong><ul class="mb-0 mt-1 pl-3">';
        messages.forEach(function (m) {
            html += '<li>' + escapeHtml(m) + '</li>';
        });
        html += '</ul></div>';
        alertBox.innerHTML = html;
        alertBox.classList.remove('d-none');
    }

    function collectPayload() {
        var ids = getBlockIds();
        var orders = [];
        ids.forEach(function (bid) {
            var custEl = tbody.querySelector('select.oos-customer[data-block="' + bid + '"]');
            var brandEl = tbody.querySelector('select.oos-brand[data-block="' + bid + '"]');
            var typeEl = tbody.querySelector('select.oos-type[data-block="' + bid + '"]');
            var prodEl = tbody.querySelector('select.oos-product[data-block="' + bid + '"]');
            var pairEl = tbody.querySelector('input.oos-is-pair[data-block="' + bid + '"]');
            var rateEl = tbody.querySelector('input.oos-rate[data-block="' + bid + '"]');
            var discEl = tbody.querySelector('input.oos-discount[data-block="' + bid + '"]');
            var srcEl = tbody.querySelector('input.oos-src-unc[data-block="' + bid + '"]');
            var diaEl = tbody.querySelector('input.oos-dia[data-block="' + bid + '"]');
            var custOrdEl = tbody.querySelector('input.oos-cust-ord[data-block="' + bid + '"]');
            var remEl = tbody.querySelector('input.oos-remark[data-block="' + bid + '"]');
            var ordEl = tbody.querySelector('input.oos-ord-input[data-block="' + bid + '"]');

            var hasAny = (custEl && custEl.value) || (prodEl && prodEl.value) || blockHasEye(bid, 're') || blockHasEye(bid, 'le');
            var costs = readCosts(bid);
            if (!hasAny && !costKeys.some(key => costs[key])) return;

            var eyeObj = function (eye) {
                var o = {};
                ['sph', 'cyl', 'axis', 'addition'].forEach(function (f) {
                    var el = tbody.querySelector('input[data-block="' + bid + '"][data-eye="' + eye + '"][data-field="' + f + '"]');
                    o[f] = el ? el.value.trim() : '';
                });
                return o;
            };

            orders.push({
                _blockId: bid,
                sheet_ord_no: ordEl ? ordEl.value.trim() : '',
                customer_id: custEl && custEl.value ? parseInt(custEl.value, 10) : '',
                brand_id: brandEl && brandEl.value ? parseInt(brandEl.value, 10) : null,
                product_type_id: typeEl && typeEl.value ? parseInt(typeEl.value, 10) : null,
                product_id: prodEl && prodEl.value ? parseInt(prodEl.value, 10) : '',
                is_pair: pairEl ? !!pairEl.checked : null,
                qty: null,
                unit_rate: rateEl && rateEl.value !== '' ? parseFloat(rateEl.value) : null,
                ...costs,
                discount: discEl && discEl.value !== '' ? parseFloat(discEl.value) : 0,
                src_unc: srcEl ? srcEl.value.trim() : '',
                dia: diaEl ? diaEl.value.trim() : '',
                customer_order_no: custOrdEl ? custOrdEl.value.trim() : '',
                remark: remEl ? remEl.value.trim() : '',
                eyes: { re: eyeObj('re'), le: eyeObj('le') }
            });
        });

        var dateEl = document.getElementById('oos-date');
        var whEl = document.getElementById('oos-warehouse');
        var groupEl = document.getElementById('oos-group-by');
        var labEl = document.getElementById('oos-auto-lab');
        var keyEl = document.getElementById('oos-idempotency-key');

        return {
            business_date: dateEl ? dateEl.value : '',
            warehouse_id: whEl && whEl.value ? parseInt(whEl.value, 10) : '',
            group_by: groupEl ? groupEl.value : 'order',
            auto_lab_no: labEl ? !!labEl.checked : false,
            idempotency_key: keyEl ? keyEl.value : ('oos-' + Date.now()),
            orders: orders
        };
    }

    function submitOrders(printLab) {
        if (submitting) return;
        clearErrors();

        if (!navigator.onLine) {
            saveDraftInstant();
            showError(['You are offline. All entries are safely saved in this browser. Click Create Order(s) once back online.']);
            return;
        }

        var invalid = tbody.querySelector('.oos-cost:invalid');
        if (invalid) {
            invalid.reportValidity();
            return;
        }
        var payload = collectPayload();
        if (!payload.warehouse_id) {
            showError(['Select a warehouse in the current branch.']);
            return;
        }
        if (payload.orders.length === 0) {
            showError(['Fill at least one order row before creating orders.']);
            return;
        }

        var blockMap = payload.orders.map(function (o) { return o._blockId; });
        payload.orders = payload.orders.map(function (o) {
            var copy = Object.assign({}, o);
            delete copy._blockId;
            return copy;
        });

        submitting = true;
        var btns = document.querySelectorAll('.oos-submit-btn');
        btns.forEach(function (b) { b.disabled = true; });

        var csrf = document.querySelector('meta[name="csrf-token"]');
        fetch(cfg.storeUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf ? csrf.getAttribute('content') : ''
            },
            body: JSON.stringify(payload)
        })
        .then(function (res) {
            return res.json().then(function (body) { return { status: res.status, body: body }; });
        })
        .then(function (resp) {
            if (resp.status >= 200 && resp.status < 300 && resp.body && resp.body.success) {
                var created = resp.body.orders || [];
                renderCreatedBanner(created, resp.body.bulk_lab_url);

                clearDraftStorage();
                if (activeIntakeId && cfg.intakeConvertedUrl) {
                    var convUrl = cfg.intakeConvertedUrl.replace('__ID__', encodeURIComponent(activeIntakeId));
                    var convIds = created.map(function (o) { return o.id; });
                    fetch(convUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrf ? csrf.getAttribute('content') : ''
                        },
                        body: JSON.stringify({ sales_order_ids: convIds })
                    }).then(function () { loadIntakeQueue(true); }).catch(function () {});
                    activeIntakeId = null;
                    hideSourceStrip();
                }
                var keyEl = document.getElementById('oos-idempotency-key');
                if (keyEl) {
                    keyEl.value = 'oos-' + Date.now() + '-' + Math.random().toString(36).slice(2, 8);
                }
                restoring = true;
                destroyAllPickers();
                tbody.innerHTML = '';
                rowCounter = 0;
                for (var i = 0; i < 6; i++) {
                    addOrderBlock(i === 0);
                }
                restoring = false;
                updateSavePill('Submitted & cleared · ' + formatClock(), false);

                if (printLab) {
                    if (resp.body.bulk_lab_url) {
                        window.open(resp.body.bulk_lab_url, '_blank');
                    } else if (created.length === 1 && created[0].lab_receipt_url) {
                        window.open(created[0].lab_receipt_url, '_blank');
                    }
                }
                return;
            }

            var msgs = [];
            if (resp.body && resp.body.errors) {
                Object.keys(resp.body.errors).forEach(function (k) {
                    var arr = resp.body.errors[k];
                    if (Array.isArray(arr) && arr.length > 0) {
                        msgs.push(arr[0]);
                    }
                    var mRow = k.match(/^orders\.(\d+)/);
                    if (mRow) {
                        var idx = parseInt(mRow[1], 10);
                        var bid = blockMap[idx];
                        if (bid) {
                            tbody.querySelectorAll('tr[data-block="' + bid + '"]').forEach(function (tr) {
                                tr.classList.add('oos-row-error');
                            });
                        }
                    }
                });
            }
            if (msgs.length === 0) {
                msgs.push((resp.body && resp.body.message) ? resp.body.message : 'Unable to create orders. Please verify inputs.');
            }
            showError(msgs);
        })
        .catch(function () {
            saveDraftInstant();
            showError(['Network error while creating orders. Every typed letter is safely saved offline.']);
        })
        .finally(function () {
            submitting = false;
            btns.forEach(function (b) { b.disabled = false; });
        });
    }

    function renderCreatedBanner(orders, bulkLabUrl) {
        var box = document.getElementById('oos-result-banner');
        if (!box) return;
        var html = '<div class="alert alert-success mb-0 py-2 px-3">' +
            '<div class="d-flex flex-wrap align-items-center justify-content-between">' +
            '<strong><i class="dripicons-checkmark mr-1"></i>Created ' + orders.length + ' Sales Order(s)!</strong>';
        if (bulkLabUrl) {
            html += '<a href="' + escapeHtml(bulkLabUrl) + '" target="_blank" class="btn btn-sm btn-primary ml-2"><i class="dripicons-print mr-1"></i>Print All Lab Stickers</a>';
        }
        html += '</div><div class="oos-result-list">';
        orders.forEach(function (o) {
            html += '<div class="oos-result-chip">' +
                '<span class="badge badge-primary">' + escapeHtml(o.reference_no) + '</span>' +
                (o.lab_no ? '<span class="badge badge-warning">' + escapeHtml((cfg.labLabel || 'Lab') + ' ' + o.lab_no) + '</span>' : '') +
                '<span>' + escapeHtml(o.customer_name) + '</span>' +
                '<span class="text-muted">₹' + Number(o.estimated_total ?? o.net_total ?? 0).toFixed(2) + '</span>' +
                '<a href="' + escapeHtml(o.lab_receipt_url) + '" target="_blank" class="btn btn-sm btn-outline-secondary oos-mini-btn"><i class="dripicons-print"></i> Lab</a>' +
                '</div>';
        });
        html += '</div></div>';
        box.innerHTML = html;
        box.classList.remove('d-none');
    }

    // Delegated instant save + calculations
    tbody.addEventListener('blur', function (e) {
        var t = e.target;
        if (t.classList.contains('oos-power')) {
            t.value = normalizePowerBlur(t.value);
            recalcBlock(t.getAttribute('data-block'));
            saveDraftInstant();
        } else if (t.classList.contains('oos-axis')) {
            t.value = normalizeAxisBlur(t.value);
            recalcBlock(t.getAttribute('data-block'));
            saveDraftInstant();
        }
    }, true);

    tbody.addEventListener('input', function (e) {
        var t = e.target;
        var bid = t.getAttribute('data-block');
        if (bid && (t.classList.contains('oos-qty') || t.classList.contains('oos-rate') || t.classList.contains('oos-cost') || t.classList.contains('oos-discount') || t.classList.contains('oos-power') || t.classList.contains('oos-axis'))) {
            recalcBlock(bid);
        }
        saveDraftInstant();
    });

    tbody.addEventListener('change', function (e) {
        var t = e.target;
        if (t.classList.contains('oos-is-pair')) {
            t.setAttribute('data-manual', '1');
            recalcBlock(t.getAttribute('data-block'));
        }
        saveDraftInstant();
    });

    ['oos-date', 'oos-warehouse', 'oos-group-by', 'oos-auto-lab'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) {
            el.addEventListener('input', saveDraftInstant);
            el.addEventListener('change', saveDraftInstant);
        }
    });

    window.addEventListener('online', function () {
        saveDraftInstant();
    });
    window.addEventListener('offline', function () {
        updateSavePill('OFFLINE · All edits saved locally', true);
    });

    tbody.addEventListener('click', function (e) {
        var copyBtn = e.target.closest('.oos-copy-re');
        if (copyBtn) {
            copyReToLe(copyBtn.getAttribute('data-block'));
            return;
        }
        var rmBtn = e.target.closest('.oos-remove-block');
        if (rmBtn) {
            var bid = rmBtn.getAttribute('data-block');
            if (getBlockIds().length <= 1) {
                tbody.querySelectorAll('tr[data-block="' + bid + '"] input').forEach(function (i) { i.value = ''; });
                recalcBlock(bid);
                saveDraftInstant();
                return;
            }
            destroyBlockPickers(bid);
            tbody.querySelectorAll('tr[data-block="' + bid + '"]').forEach(function (tr) { tr.remove(); });
            recalcSummary();
            saveDraftInstant();
        }
    });

    tbody.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'd') {
            var bid = e.target.getAttribute('data-block');
            if (bid) {
                e.preventDefault();
                copyReToLe(bid);
            }
            return;
        }
        if (e.key === 'Enter' && e.target.tagName === 'INPUT') {
            e.preventDefault();
            var bidEnter = e.target.getAttribute('data-block');
            var inputs = Array.from(tbody.querySelectorAll('input.oos-cell-input')).filter(input => input.getClientRects().length);
            var idx = inputs.indexOf(e.target);
            if (e.target.classList.contains('oos-remark') && bidEnter === getBlockIds()[getBlockIds().length - 1]) {
                addOrderBlock(true);
                return;
            }
            if (idx >= 0 && idx < inputs.length - 1) {
                inputs[idx + 1].focus();
                inputs[idx + 1].select();
            } else {
                addOrderBlock(true);
            }
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.altKey && e.key.toLowerCase() === 'n') {
            e.preventDefault();
            addOrderBlock(true);
        } else if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
            e.preventDefault();
            submitOrders(false);
        }
    });

    var addBtn = document.getElementById('oos-add-row');
    if (addBtn) {
        addBtn.addEventListener('click', function () { addOrderBlock(true); });
    }
    var createBtn = document.getElementById('oos-btn-create');
    if (createBtn) {
        createBtn.addEventListener('click', function () { submitOrders(false); });
    }
    var createPrintBtn = document.getElementById('oos-btn-create-print');
    if (createPrintBtn) {
        createPrintBtn.addEventListener('click', function () { submitOrders(true); });
    }
    var clearBtn = document.getElementById('oos-btn-clear');
    if (clearBtn) {
        clearBtn.addEventListener('click', function () {
            if (hasMeaningfulDraftData(serializeSheetState()) && !window.confirm('Clear all typed order rows and delete saved offline draft?')) {
                return;
            }
            clearErrors();
            clearDraftStorage();
            restoring = true;
            destroyAllPickers();
            tbody.innerHTML = '';
            rowCounter = 0;
            for (var i = 0; i < 6; i++) {
                addOrderBlock(i === 0);
            }
            restoring = false;
            updateSavePill('Cleared · Auto-save ON', false);
        });
    }

    // Clear amber uncertain highlight once operator edits a cell
    tbody.addEventListener('input', function (e) {
        if (e.target && e.target.classList) {
            e.target.classList.remove('oos-cell-uncertain');
        }
    });

    /* AI Optical Intake & WhatsApp Queue Drawer */
    function showSourceStrip(item) {
        var strip = document.getElementById('oos-source-strip');
        var mediaBox = document.getElementById('oos-source-media');
        var labelEl = document.getElementById('oos-source-label');
        var metaEl = document.getElementById('oos-source-meta');
        var trEl = document.getElementById('oos-source-transcript');
        if (!strip || !mediaBox || !item) return;

        mediaBox.innerHTML = '';
        if (item.media_kind === 'audio') {
            mediaBox.innerHTML = '<audio controls src="' + escapeHtml(item.media_url) + '"></audio>';
        } else if (item.media_kind === 'pdf') {
            mediaBox.innerHTML = '<a href="' + escapeHtml(item.media_url) + '" target="_blank" class="btn btn-sm btn-outline-primary"><i class="dripicons-document mr-1"></i>Open PDF</a>';
        } else {
            mediaBox.innerHTML = '<a href="' + escapeHtml(item.media_url) + '" target="_blank" title="Open full size"><img src="' + escapeHtml(item.media_url) + '" alt="Order Sheet"></a>';
        }

        if (labelEl) {
            labelEl.textContent = (item.source === 'whatsapp' ? 'WhatsApp Intake' : 'Uploaded Sheet')
                + (item.matched_customer_name ? ' · ' + item.matched_customer_name : '');
        }
        if (metaEl) {
            var confPct = item.confidence !== null && item.confidence !== undefined ? Math.round(item.confidence * 100) + '% conf' : '';
            metaEl.textContent = [item.provider, item.row_count + ' row(s)', confPct].filter(Boolean).join(' · ');
        }
        if (trEl) {
            if (item.transcript) {
                trEl.textContent = item.transcript;
                trEl.classList.remove('d-none');
            } else {
                trEl.textContent = '';
                trEl.classList.add('d-none');
            }
        }
        strip.classList.remove('d-none');
    }

    function hideSourceStrip() {
        var strip = document.getElementById('oos-source-strip');
        if (strip) strip.classList.add('d-none');
    }

    function loadIntakeRowsIntoSheet(item) {
        if (!item || !Array.isArray(item.rows) || item.rows.length === 0) {
            showError(['This intake item has no extracted order rows.']);
            return;
        }
        activeIntakeId = item.id;
        restoring = true;
        destroyAllPickers();
        tbody.innerHTML = '';
        rowCounter = 0;
        item.rows.forEach(function (r) {
            addOrderBlock(false, r);
        });
        restoring = false;
        saveDraftInstant();
        showSourceStrip(item);
        if (window.jQuery && window.jQuery('#oos-intake-modal').length) {
            window.jQuery('#oos-intake-modal').modal('hide');
        }
    }

    var cachedQueueItems = [];
    function loadIntakeQueue(silent) {
        var listBox = document.getElementById('oos-queue-list');
        var badge = document.getElementById('oos-queue-badge');
        if (!cfg.intakeQueueUrl) return;
        if (listBox && !silent) {
            listBox.innerHTML = '<div class="text-muted text-center py-3">Loading queue...</div>';
        }
        fetch(cfg.intakeQueueUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                var items = (data && Array.isArray(data.items)) ? data.items : [];
                cachedQueueItems = items;
                var pending = items.filter(function (i) { return i.status === 'extracted'; }).length;
                if (badge) {
                    badge.textContent = String(pending);
                    if (pending > 0) badge.classList.remove('d-none');
                    else badge.classList.add('d-none');
                }
                if (!listBox) return;
                if (items.length === 0) {
                    listBox.innerHTML = '<div class="text-muted text-center py-3">No pending WhatsApp or uploaded sheets.</div>';
                    return;
                }
                var html = '';
                items.forEach(function (it, idx) {
                    var srcBadge = it.source === 'whatsapp'
                        ? '<span class="badge badge-success">WhatsApp</span>'
                        : '<span class="badge badge-primary">Upload</span>';
                    var stBadge = it.status === 'failed'
                        ? '<span class="badge badge-danger">Failed</span>'
                        : '<span class="badge badge-light">' + escapeHtml(it.row_count + ' row(s)') + '</span>';
                    var sub = [it.sender_phone, it.matched_customer_name, it.original_filename, it.created_at].filter(Boolean).join(' · ');
                    html += '<div class="oos-queue-item">' +
                        '<div class="oos-queue-meta">' +
                            '<div>' + srcBadge + ' ' + stBadge + ' <strong>' + escapeHtml(it.media_kind.toUpperCase()) + '</strong>' + (it.confidence !== null ? ' <span class="text-muted">(' + Math.round(it.confidence * 100) + '%)</span>' : '') + '</div>' +
                            '<div class="text-muted">' + escapeHtml(sub || it.id) + '</div>' +
                            (it.error_message ? '<div class="text-danger">' + escapeHtml(it.error_message) + '</div>' : '') +
                        '</div>' +
                        '<div class="oos-queue-actions">' +
                            '<a href="' + escapeHtml(it.media_url) + '" target="_blank" class="btn btn-sm btn-outline-secondary oos-mini-btn">Preview</a>' +
                            (it.status === 'extracted' ? '<button type="button" class="btn btn-sm btn-primary oos-mini-btn oos-load-queue" data-idx="' + idx + '">Load into Sheet</button>' : '') +
                            '<button type="button" class="btn btn-sm btn-outline-danger oos-mini-btn oos-dismiss-queue" data-id="' + escapeHtml(it.id) + '">&times;</button>' +
                        '</div>' +
                    '</div>';
                });
                listBox.innerHTML = html;
            })
            .catch(function () {
                if (listBox && !silent) {
                    listBox.innerHTML = '<div class="text-danger text-center py-3">Could not load intake queue.</div>';
                }
            });
    }

    var extractBtn = document.getElementById('oos-btn-extract');
    if (extractBtn) {
        extractBtn.addEventListener('click', function () {
            var fileEl = document.getElementById('oos-intake-file');
            var provEl = document.getElementById('oos-intake-provider');
            var stEl = document.getElementById('oos-intake-status');
            if (!fileEl || !fileEl.files || !fileEl.files[0]) {
                if (stEl) {
                    stEl.textContent = 'Select a photo, PDF, or voice note first.';
                    stEl.className = 'oos-intake-status mt-2 text-danger';
                }
                return;
            }
            var fd = new FormData();
            fd.append('file', fileEl.files[0]);
            fd.append('provider', provEl ? provEl.value : 'auto');

            extractBtn.disabled = true;
            if (stEl) {
                stEl.textContent = 'Extracting optical order rows with AI... please wait.';
                stEl.className = 'oos-intake-status mt-2 text-primary';
            }

            var csrf = document.querySelector('meta[name="csrf-token"]');
            fetch(cfg.intakeExtractUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf ? csrf.getAttribute('content') : ''
                },
                body: fd
            })
            .then(function (res) { return res.json().then(function (b) { return { ok: res.ok, body: b }; }); })
            .then(function (resp) {
                if (resp.ok && resp.body && resp.body.success && resp.body.item) {
                    if (stEl) {
                        stEl.textContent = 'Extracted ' + resp.body.item.row_count + ' row(s)! Loading into sheet...';
                        stEl.className = 'oos-intake-status mt-2 text-success';
                    }
                    fileEl.value = '';
                    loadIntakeRowsIntoSheet(resp.body.item);
                    loadIntakeQueue(true);
                } else {
                    var msg = (resp.body && resp.body.message) ? resp.body.message : 'Extraction failed.';
                    if (resp.body && resp.body.errors) {
                        var firstKey = Object.keys(resp.body.errors)[0];
                        if (firstKey && Array.isArray(resp.body.errors[firstKey])) {
                            msg = resp.body.errors[firstKey][0];
                        }
                    }
                    if (stEl) {
                        stEl.textContent = msg;
                        stEl.className = 'oos-intake-status mt-2 text-danger';
                    }
                    loadIntakeQueue(true);
                }
            })
            .catch(function () {
                if (stEl) {
                    stEl.textContent = 'Network error while extracting file.';
                    stEl.className = 'oos-intake-status mt-2 text-danger';
                }
            })
            .finally(function () { extractBtn.disabled = false; });
        });
    }

    var queueList = document.getElementById('oos-queue-list');
    if (queueList) {
        queueList.addEventListener('click', function (e) {
            var loadBtn = e.target.closest('.oos-load-queue');
            if (loadBtn) {
                var idx = parseInt(loadBtn.getAttribute('data-idx'), 10);
                if (cachedQueueItems[idx]) loadIntakeRowsIntoSheet(cachedQueueItems[idx]);
                return;
            }
            var disBtn = e.target.closest('.oos-dismiss-queue');
            if (disBtn && cfg.intakeDismissUrl) {
                var id = disBtn.getAttribute('data-id');
                var csrf = document.querySelector('meta[name="csrf-token"]');
                fetch(cfg.intakeDismissUrl.replace('__ID__', encodeURIComponent(id)), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf ? csrf.getAttribute('content') : '' }
                }).then(function () { loadIntakeQueue(false); });
            }
        });
    }

    var refreshQueueBtn = document.getElementById('oos-btn-refresh-queue');
    if (refreshQueueBtn) {
        refreshQueueBtn.addEventListener('click', function () { loadIntakeQueue(false); });
    }
    var closeSourceBtn = document.getElementById('oos-source-close');
    if (closeSourceBtn) {
        closeSourceBtn.addEventListener('click', hideSourceStrip);
    }
    if (window.jQuery && window.jQuery('#oos-intake-modal').length) {
        window.jQuery('#oos-intake-modal').on('show.bs.modal', function () { loadIntakeQueue(false); });
    }

    // Boot after jQuery/bootstrap-select are ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', restoreDraftOrBoot);
    } else {
        restoreDraftOrBoot();
    }
})();
