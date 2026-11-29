/**
 * zoloERP Pro — AI Master Create Panel (R20 / R22)
 * Governed missing-master UI and resumption engine for natural-language & multimodal workflows.
 * Reuses DependentMasterOrchestrator spawn/preview/approve-and-execute APIs to safely
 * create missing warehouses, suppliers, customers, products, or units and return the canonical
 * resumed parent workflow task envelope cleanly.
 */
(function ($) {
    'use strict';

    const escapeHtml = function (str) {
        if (str == null) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    };

    function inferEntityType(field, explicitType) {
        if (explicitType) return explicitType;
        const f = String(field || '').toLowerCase();
        if (f.includes('warehouse')) return 'warehouse';
        if (f.includes('supplier')) return 'supplier';
        if (f.includes('customer')) return 'customer';
        if (f.includes('unit')) return 'unit';
        return 'product';
    }

    const AiMasterCreatePanel = {
        /**
         * Render the Governed Master Creation Panel into a container.
         *
         * @param {jQuery|string} container
         * @param {Object} options
         *   - taskId: string UUID of parent workflow task
         *   - field: string (e.g. 'warehouse_id', 'supplier_id', 'customer_id', 'items.line-0.product_id', 'items.line-0.unit_id')
         *   - entityType: 'warehouse' | 'supplier' | 'product' | 'customer' | 'unit'
         *   - initialName: string
         *   - expectedParentRevision: number|null
         *   - isOptical: boolean
         *   - isPurchase: boolean
         *   - isSales: boolean
         *   - aiBaseUrl: string (default '/ai')
         *   - baseHeaders: function(isJson)
         *   - onCompleted: function(resumedEnvelope)
         *   - onCancel: function()
         *   - onUseExisting: function(existingEntity)
         */
        render: function (container, options) {
            const $wrap = $(container);
            $wrap.empty();

            const taskId = options.taskId;
            const field = options.field || 'warehouse_id';
            const entityType = inferEntityType(field, options.entityType);
            const baseUrl = options.aiBaseUrl || (window.zoloAiMultimodalConfig && window.zoloAiMultimodalConfig.mediaBaseUrl) || '/ai';
            const headers = (typeof options.baseHeaders === 'function') ? options.baseHeaders(true) : {
                'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content'),
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            };

            const labels = {
                warehouse: 'Warehouse',
                supplier: 'Supplier',
                product: 'Product',
                customer: 'Customer',
                unit: 'Unit of Measure'
            };
            const labelText = labels[entityType] || 'Record';

            const $panel = $('<div class="ai-master-create-panel border rounded p-3 bg-white shadow-sm"></div>')
                .attr('data-entity-type', entityType)
                .attr('data-field', field);
            $wrap.append($panel);

            $panel.html('<div class="text-center text-muted py-4 small"><span class="spinner-border spinner-border-sm mr-2 text-primary"></span>Preparing ' + escapeHtml(labelText) + ' setup requirements...</div>');

            $.ajax({
                url: baseUrl + '/workflow-tasks/' + taskId + '/dependent-masters/spawn',
                method: 'POST',
                headers: headers,
                data: JSON.stringify({ field: field }),
                dataType: 'json'
            }).done(function (spawnData) {
                renderFormStep(spawnData);
            }).fail(function (xhr) {
                const err = (xhr.responseJSON && xhr.responseJSON.message) || 'Permission denied or failed to load setup requirements.';
                $panel.html(
                    '<div class="alert alert-danger py-2 px-3 small mb-2"><i class="dripicons-warning mr-1"></i>' + escapeHtml(err) + '</div>' +
                    '<div class="text-right"><button type="button" class="btn btn-sm btn-light ai-btn-cancel-spawn border">Cancel</button></div>'
                );
                $panel.find('.ai-btn-cancel-spawn').on('click', function () {
                    if (typeof options.onCancel === 'function') options.onCancel();
                });
            });

            function buildSelectOptions(items, selectedVal, labelFn, emptyLabel) {
                let html = '';
                if (emptyLabel !== null) {
                    html += '<option value="">' + escapeHtml(emptyLabel) + '</option>';
                }
                (Array.isArray(items) ? items : []).forEach(function (item) {
                    const idStr = String(item.id ?? item.code ?? '');
                    const isSel = selectedVal != null && String(selectedVal) === idStr ? ' selected' : '';
                    html += '<option value="' + escapeHtml(idStr) + '"' + isSel + '>' + escapeHtml(labelFn(item)) + '</option>';
                });
                return html;
            }

            function renderFormStep(spawnData) {
                $panel.empty();

                const prefilled = spawnData.prefilled || {};
                const defaults = spawnData.tenant_defaults || {};
                const initialName = options.initialName || prefilled.name || prefilled.unit_name || '';

                const $header = $('<div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2"></div>');
                $header.append('<h6 class="font-weight-bold mb-0 text-dark"><i class="dripicons-plus mr-1 text-primary"></i>Create New ' + escapeHtml(labelText) + '</h6>');
                const $closeBtn = $('<button type="button" class="btn btn-sm btn-link text-muted p-0" aria-label="Cancel">&times;</button>');
                $closeBtn.on('click', function () {
                    if (typeof options.onCancel === 'function') options.onCancel();
                });
                $header.append($closeBtn);
                $panel.append($header);

                const $dupAlert = $('<div class="ai-duplicate-alert mb-3 d-none"></div>');
                $panel.append($dupAlert);

                const $form = $('<form class="ai-master-form"></form>');
                const $grid = $('<div class="form-row"></div>');

                if (entityType === 'warehouse') {
                    $grid.append(
                        '<div class="form-group col-12 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Warehouse Name *</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-name" required value="' + escapeHtml(initialName) + '" placeholder="e.g. Main Optical Store">' +
                        '</div>' +
                        '<div class="form-group col-12 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Address / Location</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-address" value="' + escapeHtml(prefilled.address || '') + '" placeholder="Street, City, State">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Phone</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-phone" value="' + escapeHtml(prefilled.phone || '') + '">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Email</label>' +
                        '<input type="email" class="form-control form-control-sm ai-master-email" value="' + escapeHtml(prefilled.email || '') + '">' +
                        '</div>'
                    );
                } else if (entityType === 'supplier') {
                    $grid.append(
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Supplier Name *</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-name" required value="' + escapeHtml(initialName) + '">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Company Trade Name</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-company-name" value="' + escapeHtml(prefilled.company_name || initialName) + '">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">GSTIN / VAT Number</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-vat" value="' + escapeHtml(prefilled.vat_number || '') + '">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Phone Number</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-phone" value="' + escapeHtml(prefilled.phone_number || '') + '">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">City</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-city" value="' + escapeHtml(prefilled.city || '') + '">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">State</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-state" value="' + escapeHtml(prefilled.state || '') + '">' +
                        '</div>'
                    );
                } else if (entityType === 'customer') {
                    const groups = defaults.customer_groups || [];
                    const defaultGroupId = prefilled.customer_group_id || (groups[0] && groups[0].id) || '';
                    $grid.append(
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Customer Name *</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-name" required value="' + escapeHtml(initialName) + '" placeholder="e.g. Vision Care Clinic">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Company / Trade Name</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-company-name" value="' + escapeHtml(prefilled.company_name || initialName) + '">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Phone Number</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-phone" value="' + escapeHtml(prefilled.phone_number || '') + '">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">GSTIN / Tax No</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-tax-no" value="' + escapeHtml(prefilled.tax_no || '') + '" placeholder="22AAAAA0000A1Z5">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Customer Group</label>' +
                        '<select class="form-control form-control-sm ai-master-customer-group">' +
                        buildSelectOptions(groups, defaultGroupId, function (g) { return g.name; }, groups.length ? null : 'Default Group') +
                        '</select>' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">State</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-state" value="' + escapeHtml(prefilled.state || 'Tamil Nadu') + '">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">City</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-city" value="' + escapeHtml(prefilled.city || '') + '">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Address</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-address" value="' + escapeHtml(prefilled.address || '') + '">' +
                        '</div>'
                    );
                } else if (entityType === 'unit') {
                    const baseUnits = defaults.units || [];
                    $grid.append(
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Unit Code *</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-unit-code" required value="' + escapeHtml(prefilled.unit_code || '') + '" placeholder="e.g. PAIR">' +
                        '</div>' +
                        '<div class="form-group col-sm-6 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Unit Name *</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-name ai-master-unit-name" required value="' + escapeHtml(initialName) + '" placeholder="e.g. Pair">' +
                        '</div>' +
                        '<div class="form-group col-sm-4 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Base Unit</label>' +
                        '<select class="form-control form-control-sm ai-master-base-unit">' +
                        buildSelectOptions(baseUnits, prefilled.base_unit || '', function (u) { return u.unit_name + ' (' + u.unit_code + ')'; }, 'None (Base UOM)') +
                        '</select>' +
                        '</div>' +
                        '<div class="form-group col-sm-4 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Operator</label>' +
                        '<select class="form-control form-control-sm ai-master-operator">' +
                        '<option value="*"' + ((prefilled.operator || '*') === '*' ? ' selected' : '') + '>Multiply (*)</option>' +
                        '<option value="/"' + (prefilled.operator === '/' ? ' selected' : '') + '>Divide (/)</option>' +
                        '</select>' +
                        '</div>' +
                        '<div class="form-group col-sm-4 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Factor</label>' +
                        '<input type="number" step="any" min="0.0001" class="form-control form-control-sm ai-master-op-value" value="' + escapeHtml(prefilled.operation_value || '1') + '">' +
                        '</div>'
                    );
                } else {
                    // Product setup (never cross-copy cost <-> price)
                    const units = defaults.units || [];
                    const categories = defaults.categories || [];
                    const taxes = defaults.tax_categories || [];
                    const hsnList = defaults.hsn_codes || [];
                    const showOptical = Boolean(options.isOptical || prefilled.lr || prefilled.base || prefilled.addition || prefilled.dia);

                    $grid.append(
                        '<div class="form-group col-sm-7 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Product Name *</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-name" required value="' + escapeHtml(initialName) + '">' +
                        '</div>' +
                        '<div class="form-group col-sm-5 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Code / SKU</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-code" value="' + escapeHtml(prefilled.code || '') + '" placeholder="Auto if blank">' +
                        '</div>' +
                        '<div class="form-group col-sm-4 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Primary Unit *</label>' +
                        '<select class="form-control form-control-sm ai-master-unit">' +
                        buildSelectOptions(units, prefilled.unit_id || (units[0] && units[0].id) || '', function (u) { return (u.unit_code || '') + (u.unit_name ? ' — ' + u.unit_name : ''); }, units.length ? null : 'Select unit') +
                        '</select>' +
                        '</div>' +
                        '<div class="form-group col-sm-4 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Cost Price</label>' +
                        '<input type="number" step="any" min="0" class="form-control form-control-sm ai-master-cost" value="' + escapeHtml(prefilled.cost != null ? prefilled.cost : '') + '" placeholder="0.00">' +
                        '</div>' +
                        '<div class="form-group col-sm-4 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Selling Price</label>' +
                        '<input type="number" step="any" min="0" class="form-control form-control-sm ai-master-price" value="' + escapeHtml(prefilled.price != null ? prefilled.price : '') + '" placeholder="0.00">' +
                        '</div>'
                    );

                    if (categories.length > 0) {
                        $grid.append(
                            '<div class="form-group col-sm-4 mb-2">' +
                            '<label class="small font-weight-bold text-dark mb-1">Category</label>' +
                            '<select class="form-control form-control-sm ai-master-category">' +
                            buildSelectOptions(categories, prefilled.category_id || (categories[0] && categories[0].id) || '', function (c) { return c.name; }, 'Default') +
                            '</select>' +
                            '</div>'
                        );
                    }

                    $grid.append(
                        '<div class="form-group col-sm-4 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">Tax Category (GST)</label>' +
                        '<select class="form-control form-control-sm ai-master-tax-category">' +
                        buildSelectOptions(taxes, prefilled.tax_category_id || (taxes[0] && taxes[0].id) || '', function (t) { return t.name; }, 'Tenant Default') +
                        '</select>' +
                        '</div>' +
                        '<div class="form-group col-sm-4 mb-2">' +
                        '<label class="small font-weight-bold text-dark mb-1">HSN Code</label>' +
                        '<input type="text" class="form-control form-control-sm ai-master-hsn" value="' + escapeHtml(prefilled.hsn_code || (hsnList[0] && hsnList[0].code) || '') + '" placeholder="e.g. 9001">' +
                        '</div>'
                    );

                    if (hsnList.length > 0) {
                        const $hsnPills = $('<div class="col-12 mb-2 d-flex flex-wrap align-items-center ai-master-hsn-picks"></div>');
                        $hsnPills.append('<small class="text-muted mr-2">Suggested HSN:</small>');
                        hsnList.slice(0, 6).forEach(function (h) {
                            const $btn = $('<button type="button" class="btn btn-xs btn-outline-secondary mr-1 mb-1"></button>')
                                .text(h.code)
                                .attr('title', h.description || h.code);
                            $btn.on('click', function () {
                                $form.find('.ai-master-hsn').val(h.code);
                            });
                            $hsnPills.append($btn);
                        });
                        $grid.append($hsnPills);
                    }

                    if (showOptical) {
                        $grid.append(
                            '<div class="col-12 mb-1 mt-1"><small class="text-uppercase font-weight-bold text-muted">Optical Product Defaults</small></div>' +
                            '<div class="form-group col-3 mb-2">' +
                            '<label class="small text-muted mb-1">L/R</label>' +
                            '<input type="text" class="form-control form-control-sm ai-master-lr" value="' + escapeHtml(prefilled.lr || '') + '" placeholder="R/L/B">' +
                            '</div>' +
                            '<div class="form-group col-3 mb-2">' +
                            '<label class="small text-muted mb-1">Base</label>' +
                            '<input type="text" class="form-control form-control-sm ai-master-base" value="' + escapeHtml(prefilled.base || '') + '">' +
                            '</div>' +
                            '<div class="form-group col-3 mb-2">' +
                            '<label class="small text-muted mb-1">Add</label>' +
                            '<input type="text" class="form-control form-control-sm ai-master-addition" value="' + escapeHtml(prefilled.addition || '') + '">' +
                            '</div>' +
                            '<div class="form-group col-3 mb-2">' +
                            '<label class="small text-muted mb-1">Dia</label>' +
                            '<input type="text" class="form-control form-control-sm ai-master-dia" value="' + escapeHtml(prefilled.dia || '') + '">' +
                            '</div>'
                        );
                    }
                }

                $form.append($grid);

                const $feedback = $('<div class="small mb-2 ai-master-feedback"></div>');
                $form.append($feedback);

                const $footer = $('<div class="pt-2 border-top d-flex justify-content-between align-items-center"></div>');
                const $btnCancel = $('<button type="button" class="btn btn-sm btn-light border">Cancel</button>');
                const $btnPreview = $('<button type="button" class="btn btn-sm btn-primary px-3 font-weight-bold ai-btn-preview-master"><i class="dripicons-preview mr-1"></i>Preview Master Proposal</button>');

                $footer.append($btnCancel).append($btnPreview);
                $form.append($footer);
                $panel.append($form);

                let dupTimer = null;
                $form.find('.ai-master-name').on('input', function () {
                    const typed = $(this).val().trim();
                    clearTimeout(dupTimer);
                    if (typed.length < 3 || entityType === 'unit') {
                        $dupAlert.addClass('d-none').empty();
                        return;
                    }
                    dupTimer = setTimeout(function () {
                        $.ajax({
                            url: baseUrl + '/entity-options',
                            method: 'GET',
                            data: { type: entityType, q: typed, per_page: 5 },
                            dataType: 'json'
                        }).done(function (res) {
                            const items = Array.isArray(res && res.items) ? res.items : [];
                            const match = items.find(function (item) { return item.eligible !== false; });
                            if (match) {
                                $dupAlert.html(
                                    '<div class="alert alert-info py-2 px-3 small d-flex justify-content-between align-items-center">' +
                                    '<div><i class="dripicons-information mr-1"></i>Similar record found: <strong>' + escapeHtml(match.name || match.display) + '</strong></div>' +
                                    '<button type="button" class="btn btn-xs btn-outline-primary ml-2 ai-btn-use-match">Use Existing</button>' +
                                    '</div>'
                                ).removeClass('d-none');

                                $dupAlert.find('.ai-btn-use-match').on('click', function () {
                                    if (typeof options.onUseExisting === 'function') {
                                        options.onUseExisting(match);
                                    } else if (typeof options.onCompleted === 'function') {
                                        options.onCompleted({
                                            status: 'used_existing',
                                            newly_created: { resource_id: match.id, resource_type: entityType, name: match.name }
                                        });
                                    }
                                });
                            } else {
                                $dupAlert.addClass('d-none').empty();
                            }
                        });
                    }, 350);
                });

                $btnCancel.on('click', function () {
                    if (typeof options.onCancel === 'function') options.onCancel();
                });

                $btnPreview.on('click', function () {
                    const nameVal = ($form.find('.ai-master-name').val() || '').trim();
                    if (!nameVal) {
                        $feedback.html('<span class="text-danger">Please enter a valid ' + escapeHtml(labelText.toLowerCase()) + ' name.</span>');
                        return;
                    }

                    const masterData = { name: nameVal };

                    if (entityType === 'warehouse') {
                        const addr = ($form.find('.ai-master-address').val() || '').trim();
                        if (addr) masterData.address = addr;
                        masterData.phone = ($form.find('.ai-master-phone').val() || '').trim();
                        masterData.email = ($form.find('.ai-master-email').val() || '').trim();
                    } else if (entityType === 'supplier') {
                        masterData.company_name = ($form.find('.ai-master-company-name').val() || '').trim() || nameVal;
                        masterData.vat_number = ($form.find('.ai-master-vat').val() || '').trim();
                        masterData.phone_number = ($form.find('.ai-master-phone').val() || '').trim();
                        masterData.city = ($form.find('.ai-master-city').val() || '').trim();
                        masterData.state = ($form.find('.ai-master-state').val() || '').trim();
                    } else if (entityType === 'customer') {
                        masterData.company_name = ($form.find('.ai-master-company-name').val() || '').trim() || nameVal;
                        masterData.phone_number = ($form.find('.ai-master-phone').val() || '').trim();
                        masterData.tax_no = ($form.find('.ai-master-tax-no').val() || '').trim().toUpperCase();
                        const cgId = $form.find('.ai-master-customer-group').val();
                        if (cgId) masterData.customer_group_id = Number(cgId);
                        masterData.state = ($form.find('.ai-master-state').val() || '').trim();
                        masterData.city = ($form.find('.ai-master-city').val() || '').trim();
                        masterData.address = ($form.find('.ai-master-address').val() || '').trim();
                    } else if (entityType === 'unit') {
                        const unitCode = ($form.find('.ai-master-unit-code').val() || '').trim().toUpperCase();
                        if (!unitCode) {
                            $feedback.html('<span class="text-danger">Unit code is required.</span>');
                            return;
                        }
                        delete masterData.name;
                        masterData.unit_code = unitCode;
                        masterData.unit_name = nameVal;
                        const baseUnit = $form.find('.ai-master-base-unit').val();
                        if (baseUnit) masterData.base_unit = Number(baseUnit);
                        masterData.operator = $form.find('.ai-master-operator').val() || '*';
                        const opVal = ($form.find('.ai-master-op-value').val() || '').trim();
                        masterData.operation_value = opVal !== '' ? Number(opVal) : 1;
                    } else {
                        const codeVal = ($form.find('.ai-master-code').val() || '').trim();
                        if (codeVal) masterData.code = codeVal;
                        const unitVal = $form.find('.ai-master-unit').val();
                        if (unitVal) masterData.unit_id = Number(unitVal);
                        const catVal = $form.find('.ai-master-category').val();
                        if (catVal) masterData.category_id = Number(catVal);
                        const taxVal = $form.find('.ai-master-tax-category').val();
                        if (taxVal) masterData.tax_category_id = Number(taxVal);
                        const hsnVal = ($form.find('.ai-master-hsn').val() || '').trim();
                        if (hsnVal) masterData.hsn_code = hsnVal;

                        const costRaw = ($form.find('.ai-master-cost').val() || '').trim();
                        if (costRaw !== '') masterData.cost = Number(costRaw);
                        const priceRaw = ($form.find('.ai-master-price').val() || '').trim();
                        if (priceRaw !== '') masterData.price = Number(priceRaw);

                        ['lr', 'base', 'addition', 'dia'].forEach(function (attr) {
                            const val = ($form.find('.ai-master-' + attr).val() || '').trim();
                            if (val !== '') masterData[attr] = val;
                        });
                    }

                    $btnPreview.prop('disabled', true).html('<span class="spinner-border spinner-border-sm mr-1"></span>Generating Preview...');
                    $feedback.empty();

                    $.ajax({
                        url: baseUrl + '/workflow-tasks/' + taskId + '/dependent-masters/preview',
                        method: 'POST',
                        headers: headers,
                        data: JSON.stringify({
                            field: field,
                            data: masterData
                        }),
                        dataType: 'json'
                    }).done(function (previewRes) {
                        renderProposalStep(previewRes, masterData, spawnData);
                    }).fail(function (xhr) {
                        $btnPreview.prop('disabled', false).html('<i class="dripicons-preview mr-1"></i>Preview Master Proposal');
                        const err = (xhr.responseJSON && xhr.responseJSON.message) || 'Failed to generate proposal preview.';
                        $feedback.html('<span class="text-danger">' + escapeHtml(err) + '</span>');
                    });
                });
            }

            function renderProposalStep(previewRes, masterData, spawnData) {
                $panel.empty();

                const proposal = previewRes.proposal || {};
                const proposalId = proposal.id;
                const proposalVersion = proposal.version || 1;
                const displayName = masterData.name || masterData.unit_name || masterData.unit_code || 'New Master';

                const $header = $('<div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2"></div>');
                $header.append('<h6 class="font-weight-bold mb-0 text-dark"><i class="dripicons-document-edit mr-1 text-success"></i>Review Governed ' + escapeHtml(labelText) + ' Proposal</h6>');
                $panel.append($header);

                const $summaryBox = $('<div class="p-3 border rounded bg-light mb-3"></div>');
                $summaryBox.append('<div class="small text-muted mb-1">PROPOSED MASTER RECORD</div>');
                $summaryBox.append('<h5 class="font-weight-bold text-dark mb-2">' + escapeHtml(displayName) + '</h5>');

                if (masterData.unit_code) {
                    $summaryBox.append('<div class="small text-muted"><strong>Unit Code:</strong> ' + escapeHtml(masterData.unit_code) + '</div>');
                }
                if (masterData.code) {
                    $summaryBox.append('<div class="small text-muted"><strong>SKU / Code:</strong> ' + escapeHtml(masterData.code) + '</div>');
                }
                if (masterData.tax_no || masterData.vat_number) {
                    $summaryBox.append('<div class="small text-muted"><strong>GSTIN / Tax No:</strong> ' + escapeHtml(masterData.tax_no || masterData.vat_number) + '</div>');
                }
                if (masterData.address) {
                    $summaryBox.append('<div class="small text-muted"><strong>Address:</strong> ' + escapeHtml(masterData.address) + '</div>');
                }
                if (masterData.cost !== undefined) {
                    $summaryBox.append('<div class="small text-muted"><strong>Cost Price:</strong> ₹' + escapeHtml(Number(masterData.cost).toFixed(2)) + '</div>');
                }
                if (masterData.price !== undefined) {
                    $summaryBox.append('<div class="small text-muted"><strong>Selling Price:</strong> ₹' + escapeHtml(Number(masterData.price).toFixed(2)) + '</div>');
                }
                $summaryBox.append('<div class="small text-success mt-2"><i class="dripicons-shield mr-1"></i>Signed proposal ready for human authorization.</div>');
                $panel.append($summaryBox);

                const $feedback = $('<div class="small mb-2 ai-approve-feedback"></div>');
                $panel.append($feedback);

                const $footer = $('<div class="pt-2 border-top d-flex justify-content-between align-items-center"></div>');
                const $btnBack = $('<button type="button" class="btn btn-sm btn-light border">Edit Details</button>');
                const $btnApprove = $('<button type="button" class="btn btn-sm btn-success px-3 font-weight-bold ai-btn-approve-master"><i class="dripicons-checkmark mr-1"></i>Approve & Create ' + escapeHtml(labelText) + '</button>');

                $footer.append($btnBack).append($btnApprove);
                $panel.append($footer);

                $btnBack.on('click', function () {
                    renderFormStep({
                        prefilled: masterData,
                        tenant_defaults: (spawnData && spawnData.tenant_defaults) || {}
                    });
                });

                $btnApprove.on('click', function () {
                    $btnApprove.prop('disabled', true).html('<span class="spinner-border spinner-border-sm mr-1"></span>Creating ' + escapeHtml(labelText) + ' in ERP...');
                    $btnBack.prop('disabled', true);
                    $feedback.empty();

                    const approveBody = {
                        field: field,
                        master_proposal_id: proposalId,
                        expected_version: proposalVersion
                    };
                    if (options.expectedParentRevision !== undefined && options.expectedParentRevision !== null) {
                        approveBody.expected_parent_revision = Number(options.expectedParentRevision);
                    }

                    $.ajax({
                        url: baseUrl + '/workflow-tasks/' + taskId + '/dependent-masters/approve-and-execute',
                        method: 'POST',
                        headers: headers,
                        data: JSON.stringify(approveBody),
                        dataType: 'json'
                    }).done(function (execRes) {
                        const resourceId = (execRes.newly_created && execRes.newly_created.resource_id) || '';
                        $panel.html(
                            '<div class="alert alert-success py-2 px-3 mb-0">' +
                            '<h6 class="font-weight-bold mb-1"><i class="dripicons-checkmark mr-1"></i>' + escapeHtml(labelText) + ' Created Successfully</h6>' +
                            '<p class="small mb-0">Record ID #' + escapeHtml(resourceId) + ' bound to workflow task.</p>' +
                            '</div>'
                        );

                        if (typeof options.onCompleted === 'function') {
                            options.onCompleted(execRes);
                        }
                    }).fail(function (xhr) {
                        $btnApprove.prop('disabled', false).html('<i class="dripicons-checkmark mr-1"></i>Approve & Create ' + escapeHtml(labelText));
                        $btnBack.prop('disabled', false);
                        const err = (xhr.responseJSON && xhr.responseJSON.message) || 'Approval and execution failed.';
                        $feedback.html('<span class="text-danger">' + escapeHtml(err) + '</span>');
                    });
                });
            }
        }
    };

    window.AiMasterCreatePanel = AiMasterCreatePanel;
})(jQuery);
