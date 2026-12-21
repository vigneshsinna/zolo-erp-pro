/* Fast Optical Order Sheet — keyboard-first intake grid with instant offline auto-save */
(function () {
    'use strict';

    var cfg = window.OPTICAL_ORDER_SHEET || {};
    var tbody = document.getElementById('oos-tbody');
    if (!tbody) return;

    var DRAFT_KEY = cfg.draftKey || ('zolo_optical_order_sheet_draft_v1_c' + (cfg.companyId || '0'));
    var PROD_CACHE_KEY = cfg.prodCacheKey || ('zolo_optical_order_sheet_products_v1_c' + (cfg.companyId || '0'));

    var productCache = loadProductCacheFromStorage();
    var productMetaById = {};
    var rowCounter = 0;
    var submitting = false;
    var restoring = false;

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
            html += '<option value="' + escapeHtml(c.id) + '">' + escapeHtml(label) + '</option>';
        });
        return html;
    }

    function buildBrandOptions() {
        var html = '<option value="">All Brands</option>';
        (cfg.brands || []).forEach(function (b) {
            html += '<option value="' + escapeHtml(b.id) + '">' + escapeHtml(b.title) + '</option>';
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
                    tax_rate: p.tax_rate
                };
            }
        });
    }

    function fetchProducts(brandId, q) {
        var key = String(brandId || 0) + '|' + String(q || '').toLowerCase();
        var cached = productCache[key];
        var url = cfg.productsUrl + '?brand_id=' + encodeURIComponent(brandId || '') + '&q=' + encodeURIComponent(q || '') + '&limit=60';

        // Serve cached immediately if offline or already fetched
        if (cached && (!navigator.onLine || cached.length > 0)) {
            indexProductItems(cached);
            return Promise.resolve(cached);
        }

        return fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                var items = (data && Array.isArray(data.items)) ? data.items : [];
                productCache[key] = items;
                indexProductItems(items);
                persistProductCacheToStorage();
                return items;
            })
            .catch(function () {
                var fallback = cached || [];
                indexProductItems(fallback);
                return fallback;
            });
    }

    function initSelect2(el, placeholder) {
        if (window.jQuery && window.jQuery.fn && window.jQuery.fn.select2) {
            window.jQuery(el).select2({
                width: '100%',
                placeholder: placeholder || 'Select...',
                allowClear: true
            });
        }
    }

    function ensureProductOption(selectEl, productId, label, price, brandId) {
        if (!productId) return;
        var pid = String(productId);
        var existing = selectEl.querySelector('option[value="' + pid.replace(/"/g, '') + '"]');
        if (!existing) {
            var opt = document.createElement('option');
            opt.value = pid;
            opt.textContent = label || ('Product #' + pid);
            if (price !== undefined && price !== null && price !== '') {
                opt.setAttribute('data-price', String(price));
            }
            if (brandId) {
                opt.setAttribute('data-brand-id', String(brandId));
            }
            selectEl.appendChild(opt);
        }
        selectEl.value = pid;
        if (window.jQuery && window.jQuery(selectEl).data('select2')) {
            window.jQuery(selectEl).trigger('change.select2');
        }
    }

    function initProductSelect(selectEl, brandId, presetProduct) {
        if (!selectEl) return;
        fetchProducts(brandId, '').then(function (items) {
            var currentVal = (presetProduct && presetProduct.id) ? String(presetProduct.id) : selectEl.value;
            var html = '<option value="">Select lens...</option>';
            items.forEach(function (p) {
                var text = p.name + (p.code ? ' [' + p.code + ']' : '') + (p.price ? ' — ₹' + Number(p.price).toFixed(2) : '');
                html += '<option value="' + escapeHtml(p.id) + '" data-price="' + escapeHtml(p.price) + '" data-brand-id="' + escapeHtml(p.brand_id || '') + '" data-tax="' + escapeHtml(p.tax_rate || 0) + '">' + escapeHtml(text) + '</option>';
            });
            selectEl.innerHTML = html;

            if (presetProduct && presetProduct.id) {
                ensureProductOption(selectEl, presetProduct.id, presetProduct.text, presetProduct.price, presetProduct.brand_id);
                productMetaById[String(presetProduct.id)] = presetProduct;
            } else if (currentVal) {
                var meta = productMetaById[String(currentVal)];
                ensureProductOption(selectEl, currentVal, meta ? meta.text : undefined, meta ? meta.price : undefined, meta ? meta.brand_id : undefined);
            }

            if (window.jQuery && window.jQuery.fn && window.jQuery.fn.select2) {
                var $sel = window.jQuery(selectEl);
                if ($sel.data('select2')) {
                    $sel.select2('destroy');
                }
                $sel.select2({
                    width: '100%',
                    placeholder: 'Search lens...',
                    allowClear: true,
                    ajax: {
                        url: cfg.productsUrl,
                        dataType: 'json',
                        delay: 160,
                        transport: function (params, success, failure) {
                            // Offline-safe search fallback using cached product list
                            if (!navigator.onLine) {
                                var bId = params.data.brand_id || '';
                                var term = String(params.data.q || '').toLowerCase();
                                var pool = [];
                                Object.keys(productCache).forEach(function (k) {
                                    if (!bId || k.indexOf(String(bId) + '|') === 0) {
                                        pool = pool.concat(productCache[k] || []);
                                    }
                                });
                                var seen = {};
                                var filtered = pool.filter(function (p) {
                                    if (!p || seen[p.id]) return false;
                                    seen[p.id] = true;
                                    if (!term) return true;
                                    return String(p.name || '').toLowerCase().indexOf(term) !== -1
                                        || String(p.code || '').toLowerCase().indexOf(term) !== -1;
                                });
                                success({ items: filtered.slice(0, 50) });
                                return null;
                            }
                            var request = window.jQuery.ajax(params);
                            request.then(success);
                            request.fail(failure);
                            return request;
                        },
                        data: function (params) {
                            var row = selectEl.closest('tr');
                            var bSel = row ? row.querySelector('.oos-brand') : null;
                            return {
                                q: params.term || '',
                                brand_id: bSel ? (bSel.value || '') : '',
                                limit: 50
                            };
                        },
                        processResults: function (data) {
                            var list = (data && Array.isArray(data.items)) ? data.items : [];
                            indexProductItems(list);
                            return {
                                results: list.map(function (p) {
                                    return {
                                        id: p.id,
                                        text: p.name + (p.code ? ' [' + p.code + ']' : '') + (p.price ? ' — ₹' + Number(p.price).toFixed(2) : ''),
                                        price: p.price,
                                        brand_id: p.brand_id,
                                        tax_rate: p.tax_rate
                                    };
                                })
                            };
                        }
                    }
                });

                $sel.off('select2:select.oos').on('select2:select.oos', function (e) {
                    var d = e.params && e.params.data ? e.params.data : {};
                    if (d.id) {
                        productMetaById[String(d.id)] = {
                            id: d.id,
                            text: d.text,
                            price: d.price,
                            brand_id: d.brand_id,
                            tax_rate: d.tax_rate
                        };
                    }
                    var bid = selectEl.getAttribute('data-block');
                    var rateInput = tbody.querySelector('input.oos-rate[data-block="' + bid + '"]');
                    if (rateInput && d.price !== undefined && d.price !== null) {
                        rateInput.value = Number(d.price).toFixed(2);
                    }
                    if (d.brand_id) {
                        var brandSel = tbody.querySelector('select.oos-brand[data-block="' + bid + '"]');
                        if (brandSel && !brandSel.value) {
                            brandSel.value = String(d.brand_id);
                            window.jQuery(brandSel).trigger('change.select2');
                        }
                    }
                    recalcBlock(bid);
                    saveDraftInstant();
                });

                $sel.off('select2:clear.oos').on('select2:clear.oos', function () {
                    saveDraftInstant();
                });
            }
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
                '<select class="oos-cell-input oos-customer" data-block="' + bid + '" aria-label="Customer">' + buildCustomerOptions() + '</select>' +
            '</td>' +
            '<td rowspan="2" class="oos-col-brand">' +
                '<select class="oos-cell-input oos-brand" data-block="' + bid + '" aria-label="Brand">' + buildBrandOptions() + '</select>' +
            '</td>' +
            '<td rowspan="2" class="oos-col-product">' +
                '<select class="oos-cell-input oos-product" data-block="' + bid + '" aria-label="Lens Type / Product"><option value="">Select lens...</option></select>' +
            '</td>' +
            '<td class="oos-col-eye"><span class="oos-eye-badge oos-eye-re">RE</span></td>' +
            '<td class="oos-col-rx"><input type="text" class="oos-cell-input oos-cell-rx oos-power" data-block="' + bid + '" data-eye="re" data-field="sph" placeholder="0.00" aria-label="RE SPH"></td>' +
            '<td class="oos-col-rx"><input type="text" class="oos-cell-input oos-cell-rx oos-power" data-block="' + bid + '" data-eye="re" data-field="cyl" placeholder="0.00" aria-label="RE CYL"></td>' +
            '<td class="oos-col-axis"><input type="text" class="oos-cell-input oos-cell-rx oos-axis" data-block="' + bid + '" data-eye="re" data-field="axis" placeholder="0-180" aria-label="RE AXIS"></td>' +
            '<td class="oos-col-rx"><input type="text" class="oos-cell-input oos-cell-rx oos-power" data-block="' + bid + '" data-eye="re" data-field="addition" placeholder="ADD" aria-label="RE ADD"></td>' +
            '<td rowspan="2" class="oos-col-qty">' +
                '<input type="number" step="0.5" min="0.5" class="oos-cell-input oos-cell-num oos-qty" data-block="' + bid + '" placeholder="auto" aria-label="Pair Qty">' +
                '<div class="oos-row-meta"><span class="oos-qty-hint" data-block="' + bid + '">0P</span></div>' +
            '</td>' +
            '<td rowspan="2" class="oos-col-spec">' +
                '<input type="text" class="oos-cell-input oos-src-unc" data-block="' + bid + '" placeholder="65 thin" aria-label="SRC/UNC">' +
                '<input type="text" class="oos-cell-input oos-dia mt-1" data-block="' + bid + '" placeholder="Dia" aria-label="Diameter">' +
            '</td>' +
            '<td rowspan="2" class="oos-col-rate">' +
                '<input type="number" step="0.01" min="0" class="oos-cell-input oos-cell-num oos-rate" data-block="' + bid + '" placeholder="0.00" aria-label="Pair Rate">' +
                '<div class="oos-row-meta"><span>Net</span><span class="oos-line-total" data-block="' + bid + '">₹0</span></div>' +
            '</td>' +
            '<td rowspan="2" class="oos-col-disc">' +
                '<input type="number" step="0.01" min="0" class="oos-cell-input oos-cell-num oos-discount" data-block="' + bid + '" placeholder="0.00" aria-label="Discount">' +
            '</td>' +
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
        var prodSel = trRe.querySelector('.oos-product');

        if (initialData) {
            if (initialData.customer_id) custSel.value = String(initialData.customer_id);
            if (initialData.brand_id) brandSel.value = String(initialData.brand_id);

            var setVal = function (sel, val) {
                var el = trRe.querySelector(sel);
                if (el && val !== undefined && val !== null) el.value = String(val);
            };
            setVal('.oos-qty', initialData.qty);
            setVal('.oos-src-unc', initialData.src_unc);
            setVal('.oos-dia', initialData.dia);
            setVal('.oos-rate', initialData.unit_rate);
            setVal('.oos-discount', initialData.discount);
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
        }

        initSelect2(custSel, 'Customer...');
        initSelect2(brandSel, 'All brands');

        var presetProduct = (initialData && initialData.product_id) ? {
            id: initialData.product_id,
            text: initialData.product_text || ('Product #' + initialData.product_id),
            price: initialData.unit_rate || 0,
            brand_id: initialData.brand_id || null
        } : null;

        initProductSelect(prodSel, initialData && initialData.brand_id ? initialData.brand_id : '', presetProduct);

        if (window.jQuery) {
            window.jQuery(custSel).on('change.oos select2:clear.oos', function () {
                recalcSummary();
                saveDraftInstant();
            });
            window.jQuery(brandSel).on('change.oos select2:clear.oos', function () {
                if (restoring) return;
                prodSel.value = '';
                initProductSelect(prodSel, brandSel.value || '', null);
                saveDraftInstant();
            });
            window.jQuery(prodSel).on('change.oos', function () {
                var opt = prodSel.options[prodSel.selectedIndex];
                if (opt && opt.dataset && opt.dataset.price) {
                    var rateInput = trRe.querySelector('.oos-rate');
                    if (rateInput && (!rateInput.value || Number(rateInput.value) === 0)) {
                        rateInput.value = Number(opt.dataset.price).toFixed(2);
                    }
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
                if (window.jQuery && window.jQuery(custSel).data('select2')) {
                    window.jQuery(custSel).select2('open');
                } else {
                    custSel.focus();
                }
            }, 30);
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
        var qtyInput = tbody.querySelector('input.oos-qty[data-block="' + bid + '"]');
        var manual = qtyInput && qtyInput.value.trim() !== '' ? parseFloat(qtyInput.value) : NaN;
        if (!isNaN(manual) && manual > 0) return manual;
        var re = blockHasEye(bid, 're');
        var le = blockHasEye(bid, 'le');
        if (re && le) return 1.0;
        if (re || le) return 0.5;
        return 0;
    }

    function recalcBlock(bid) {
        var q = blockQty(bid);
        var qtyHint = tbody.querySelector('.oos-qty-hint[data-block="' + bid + '"]');
        if (qtyHint) {
            qtyHint.textContent = q > 0 ? (q + 'P') : '0P';
        }
        var rateEl = tbody.querySelector('input.oos-rate[data-block="' + bid + '"]');
        var discEl = tbody.querySelector('input.oos-discount[data-block="' + bid + '"]');
        var rate = rateEl && rateEl.value !== '' ? Math.max(0, parseFloat(rateEl.value) || 0) : 0;
        var disc = discEl && discEl.value !== '' ? Math.max(0, parseFloat(discEl.value) || 0) : 0;
        var net = Math.max(0, rate * q - disc);
        var totalEl = tbody.querySelector('.oos-line-total[data-block="' + bid + '"]');
        if (totalEl) {
            totalEl.textContent = '₹' + net.toFixed(0);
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
        ids.forEach(function (bid) {
            var q = blockQty(bid);
            var custEl = tbody.querySelector('select.oos-customer[data-block="' + bid + '"]');
            if (q > 0 || (custEl && custEl.value)) {
                activeRows += 1;
            }
            totalPairs += q;
            var rateEl = tbody.querySelector('input.oos-rate[data-block="' + bid + '"]');
            var discEl = tbody.querySelector('input.oos-discount[data-block="' + bid + '"]');
            var rate = rateEl && rateEl.value !== '' ? Math.max(0, parseFloat(rateEl.value) || 0) : 0;
            var disc = discEl && discEl.value !== '' ? Math.max(0, parseFloat(discEl.value) || 0) : 0;
            totalNet += Math.max(0, rate * q - disc);
        });
        var elOrders = document.getElementById('oos-summary-orders');
        var elPairs = document.getElementById('oos-summary-pairs');
        var elTotal = document.getElementById('oos-summary-total');
        if (elOrders) elOrders.textContent = String(activeRows);
        if (elPairs) elPairs.textContent = String(totalPairs) + 'P';
        if (elTotal) elTotal.textContent = '₹' + totalNet.toFixed(2);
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

            return {
                sheet_ord_no: gv('input.oos-ord-input'),
                customer_id: custEl ? custEl.value : '',
                brand_id: brandEl ? brandEl.value : '',
                product_id: prodVal,
                product_text: prodText,
                qty: gv('input.oos-qty'),
                unit_rate: gv('input.oos-rate'),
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
            if (r.customer_id || r.brand_id || r.product_id || r.qty || r.unit_rate || r.discount || r.src_unc || r.dia || r.customer_order_no || r.remark) {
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

    function restoreDraftOrBoot() {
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
                    if (whEl && state.warehouse_id) whEl.value = String(state.warehouse_id);
                    if (groupEl && state.group_by) groupEl.value = state.group_by;
                    if (labEl && typeof state.auto_lab_no === 'boolean') labEl.checked = state.auto_lab_no;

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
            var prodEl = tbody.querySelector('select.oos-product[data-block="' + bid + '"]');
            var qtyEl = tbody.querySelector('input.oos-qty[data-block="' + bid + '"]');
            var rateEl = tbody.querySelector('input.oos-rate[data-block="' + bid + '"]');
            var discEl = tbody.querySelector('input.oos-discount[data-block="' + bid + '"]');
            var srcEl = tbody.querySelector('input.oos-src-unc[data-block="' + bid + '"]');
            var diaEl = tbody.querySelector('input.oos-dia[data-block="' + bid + '"]');
            var custOrdEl = tbody.querySelector('input.oos-cust-ord[data-block="' + bid + '"]');
            var remEl = tbody.querySelector('input.oos-remark[data-block="' + bid + '"]');
            var ordEl = tbody.querySelector('input.oos-ord-input[data-block="' + bid + '"]');

            var hasAny = (custEl && custEl.value) || (prodEl && prodEl.value) || blockHasEye(bid, 're') || blockHasEye(bid, 'le');
            if (!hasAny) return;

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
                product_id: prodEl && prodEl.value ? parseInt(prodEl.value, 10) : '',
                qty: qtyEl && qtyEl.value !== '' ? parseFloat(qtyEl.value) : null,
                unit_rate: rateEl && rateEl.value !== '' ? parseFloat(rateEl.value) : null,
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
                var keyEl = document.getElementById('oos-idempotency-key');
                if (keyEl) {
                    keyEl.value = 'oos-' + Date.now() + '-' + Math.random().toString(36).slice(2, 8);
                }
                restoring = true;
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
                '<span class="text-muted">₹' + Number(o.net_total || 0).toFixed(2) + '</span>' +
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
        if (bid && (t.classList.contains('oos-qty') || t.classList.contains('oos-rate') || t.classList.contains('oos-discount') || t.classList.contains('oos-power') || t.classList.contains('oos-axis'))) {
            recalcBlock(bid);
        }
        saveDraftInstant();
    });

    tbody.addEventListener('change', function () {
        saveDraftInstant();
    });

    // Save header changes instantly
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
            var inputs = Array.prototype.slice.call(tbody.querySelectorAll('input.oos-cell-input'));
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
            tbody.innerHTML = '';
            rowCounter = 0;
            for (var i = 0; i < 6; i++) {
                addOrderBlock(i === 0);
            }
            restoring = false;
            updateSavePill('Cleared · Auto-save ON', false);
        });
    }

    // Boot: restore any saved offline draft instantly, else load 6 ready order blocks
    restoreDraftOrBoot();
})();
