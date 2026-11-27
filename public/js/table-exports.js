/**
 * Global Report Export Engine (PDF, Excel .xlsx, CSV) for every DataTable & workspace register.
 *
 * Matches public/js/erp-print.js and public/css/erp-print.css so printed reports, PDFs, and
 * Excel workbooks share one authoritative letterhead, title, filter strip, numeric formatting,
 * automatic A4 portrait/landscape column fitting (zero right-edge clipping), and clean filenames.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory(root.jQuery || null);
    } else {
        factory(root.jQuery || null);
    }
}(typeof window !== 'undefined' ? window : globalThis, function ($) {
    'use strict';

    var source = typeof document !== 'undefined' ? document.currentScript : null;
    var base = source && source.dataset ? (source.dataset.base || '') : '';
    var arabic = source && source.dataset ? source.dataset.arabic === '1' : false;
    var loads = {};
    var SKIP_HEADER = /^(action|actions|option|options)?$/i;
    var NUMBER = /^[-+(]?\s*(₹|Rs\.?|INR)?\s*[-+]?[\d,]*\.?\d+\s*(%|Dr|Cr)?\)?$/i;
    var IDENTIFIER = /phone|mobile|code|\bno\b|number|\bid\b|year|pin|gst|hsn|sac|ref|serial/i;

    function load(file) {
        if (!base || typeof document === 'undefined') {
            return Promise.resolve();
        }
        if (!loads[file]) {
            loads[file] = new Promise(function (resolve, reject) {
                var script = document.createElement('script');
                script.src = base + '/' + file;
                script.onload = resolve;
                script.onerror = function () {
                    delete loads[file];
                    script.remove();
                    reject(new Error('Could not load export tools. Please try again.'));
                };
                document.head.appendChild(script);
            });
        }
        return loads[file];
    }

    function ensurePdfTools() {
        if (typeof window !== 'undefined' && window.pdfMake && window.pdfMake.vfs) {
            return Promise.resolve();
        }
        return load(arabic ? 'pdfmake_arabic.min.js' : 'pdfmake.min.js')
            .then(function () { return load(arabic ? 'vfs_fonts_arabic.js' : 'vfs_fonts.js'); });
    }

    function ensureExcelTools() {
        if (typeof window !== 'undefined' && window.JSZip) {
            return Promise.resolve();
        }
        return load('jszip.min.js');
    }

    function clean(value) {
        return String(value == null ? '' : value).replace(/\s+/g, ' ').trim();
    }

    function text(html) {
        if (typeof document === 'undefined') {
            return clean(String(html == null ? '' : html).replace(/<[^>]+>/g, ' '));
        }
        var holder = document.createElement('template');
        holder.innerHTML = String(html == null ? '' : html).replace(/<br\s*\/?>|<\/(div|p|li)>/gi, ' · ');
        return clean(holder.content.textContent).replace(/^(·\s*)+|(\s*·)+$/g, '').replace(/·(\s*·)+/g, '·');
    }

    function slugify(value) {
        return clean(value).replace(/[^a-zA-Z0-9]+/g, '_').replace(/^_+|_+$/g, '') || 'Report';
    }

    function isoDate() {
        var d = new Date();
        var mm = String(d.getMonth() + 1).padStart(2, '0');
        var dd = String(d.getDate()).padStart(2, '0');
        return d.getFullYear() + '-' + mm + '-' + dd;
    }

    function resolveTitle(dt, config, customTitle) {
        if (customTitle) return clean(customTitle);
        if (config && config.erpTitle) return clean(config.erpTitle);
        if (typeof document === 'undefined') return 'Report';

        // Prefer active workspace register/nav pill before falling back to document title
        var activeCenterNav = document.querySelector('#content .command-center-nav a[aria-current="page"], .commercial-workspace-view .command-center-nav a[aria-current="page"]');
        var titleBadge = document.querySelector('.comm-navbar-title-group .comm-title-badge');
        if (titleBadge && activeCenterNav) {
            var prefix = clean(titleBadge.textContent).replace(/\s*command\s*cent(er|re)\s*/i, '').trim();
            var tab = clean(activeCenterNav.textContent);
            if (prefix && tab) return prefix + ' — ' + tab;
        }

        var currentPill = document.querySelector('#content .comm-nav-pills [aria-current="page"]');
        if (currentPill && clean(currentPill.textContent)) return clean(currentPill.textContent);

        var heading = document.querySelector('#content .comm-title-group h1, #content h1, #content .card-header h4, #content .page-title');
        if (heading && clean(heading.textContent)) {
            return clean(heading.textContent).replace(/\s*command\s*cent(er|re)\s*/i, ' ').trim();
        }
        if (titleBadge && clean(titleBadge.textContent)) {
            return clean(titleBadge.textContent).replace(/\s*command\s*cent(er|re)\s*/i, '').trim();
        }
        return clean(document.title).replace(/\s*\|\s*.*$/, '') || 'Report';
    }

    function resolveFilters(dt, config) {
        if (config && Array.isArray(config.erpFilters)) return config.erpFilters.slice();
        if (typeof document === 'undefined' || !$) return [];
        var seen = {}, out = [];
        $('#content .desk-filter-card, #content .report-filter-card, #fullwidth-register-view').find('select, input').each(function () {
            if (/^(hidden|submit|button|checkbox|radio|search)$/i.test(this.type) || $(this).closest('.bootstrap-select .dropdown-menu').length) return;
            var label = $(this).closest('.form-group, [class*="col-"]').find('label').first().clone();
            label.find('i, svg, button, [class*="help"]').remove();
            label = clean(label.text() || $(this).attr('placeholder') || '').replace(/^choose\s+(your\s+)?/i, '');
            if (!label) return;
            label = label.charAt(0).toUpperCase() + label.slice(1).replace(/[:*]+$/, '');
            var value = this.tagName === 'SELECT'
                ? Array.from(this.selectedOptions || []).map(function (o) { return clean(o.textContent); }).join(', ')
                : clean(this.value);
            if (!value || /^all\s+/i.test(value) || seen[label]) return;
            seen[label] = true;
            out.push(label + ': ' + value);
        });
        var search = dt && typeof dt.search === 'function' ? clean(dt.search()) : '';
        if (search) out.push('Search: ' + search);
        return out;
    }

    function resolveMeta(dt, config, customTitle) {
        var meta = {
            companyName: '',
            companyLines: [],
            stampLines: [],
            logoDataUri: '',
            reportTitle: resolveTitle(dt, config, customTitle),
            filters: resolveFilters(dt, config),
        };

        if (typeof document !== 'undefined') {
            var head = document.querySelector('.page .erp-print-header');
            if (head) {
                var cName = head.querySelector('.erp-print-company-name');
                if (cName) meta.companyName = clean(cName.textContent);
                head.querySelectorAll('.erp-print-company-line').forEach(function (el) {
                    var line = clean(el.textContent);
                    if (line) meta.companyLines.push(line);
                });
                head.querySelectorAll('.erp-print-stamp > div').forEach(function (el) {
                    var line = clean(el.textContent);
                    if (line) meta.stampLines.push(line);
                });
            }
            if (!meta.companyName) {
                var navComp = document.querySelector('.top-navbar-company-name');
                meta.companyName = clean(navComp ? navComp.textContent : document.title) || 'Company';
            }
        }
        if (!meta.companyName) meta.companyName = 'Company';
        if (!meta.stampLines.length) {
            meta.stampLines.push('Printed ' + new Date().toLocaleString('en-IN', {
                day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'
            }));
        }

        meta.filename = slugify(meta.companyName) + '_' + slugify(meta.reportTitle) + '_' + isoDate();
        return meta;
    }

    function parseNumericValue(raw) {
        var s = String(raw == null ? '' : raw).replace(/[,₹\s]/g, '').replace(/^(Rs\.?|INR)\s*/i, '');
        if (!/^-?\d+(\.\d+)?$/.test(s)) return null;
        return Number(s);
    }

    function cleanMatrix(head, body, footer) {
        var safeHead = Array.isArray(head) ? head : [];
        var cols = [];
        for (var i = 0; i < safeHead.length; i++) {
            if (!SKIP_HEADER.test(clean(safeHead[i]))) {
                cols.push(i);
            }
        }
        if (!cols.length && safeHead.length) {
            for (var j = 0; j < safeHead.length; j++) cols.push(j);
        }

        var numeric = cols.map(function (colIdx) {
            var nonEmpty = [];
            for (var r = 0; r < body.length; r++) {
                var v = clean(body[r][colIdx]);
                if (v && v !== '—' && v !== '-') nonEmpty.push(v);
            }
            return nonEmpty.length > 0 && nonEmpty.every(function (v) { return NUMBER.test(v); });
        });

        var grouped = cols.map(function (colIdx, pos) {
            return numeric[pos] && !IDENTIFIER.test(String(safeHead[colIdx] || ''));
        });

        var cleanHead = cols.map(function (colIdx) { return clean(safeHead[colIdx]); });
        var cleanBody = body.map(function (row) {
            return cols.map(function (colIdx) { return clean(row[colIdx]); });
        });
        var cleanFooter = (footer && footer.some && footer.some(Boolean))
            ? cols.map(function (colIdx) { return clean(footer[colIdx]); })
            : null;

        return {
            cols: cols,
            head: cleanHead,
            body: cleanBody,
            footer: cleanFooter,
            numeric: numeric,
            grouped: grouped,
        };
    }

    function formatDisplayCell(val, isGrouped) {
        if (!isGrouped) return val;
        var num = parseNumericValue(val);
        if (num === null || !/^-?[\d,]*\.?\d+$/.test(val.replace(/[₹\s]/g, ''))) return val;
        var rawClean = String(val).replace(/[,₹\s]/g, '');
        var decimals = rawClean.indexOf('.') >= 0 ? Math.min(4, rawClean.split('.')[1].length) : 0;
        return num.toLocaleString('en-IN', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
    }

    function buildPdfDefinition(rawHead, rawBody, rawFooter, meta) {
        var m = cleanMatrix(rawHead, rawBody, rawFooter);
        var colCount = Math.max(1, m.head.length);
        var landscape = colCount > 7;
        var printableWidth = (landscape ? 841.89 : 595.28) - 48; // A4 pt minus 24pt left/right margins
        var fontSize = colCount > 11 ? 6.5 : (colCount > 7 ? 7.5 : 8.5);
        var headerFontSize = Math.max(6.5, fontSize - 0.5);

        // Compute natural character weight per column and normalize to 100% printable page width
        var weights = m.head.map(function (h, pos) {
            var w = Math.max(6, Math.min(24, h.length + 2));
            var sampleLimit = Math.min(m.body.length, 60);
            for (var r = 0; r < sampleLimit; r++) {
                var len = String(m.body[r][pos] || '').length;
                if (len > w) w = Math.min(34, len + 1);
            }
            if (m.numeric[pos]) {
                w = Math.max(7, Math.min(w, 15));
            }
            return w;
        });
        var totalWeight = weights.reduce(function (a, b) { return a + b; }, 0) || colCount;
        var widths = weights.map(function (w) {
            return Math.max(26, Math.floor((w / totalWeight) * printableWidth * 100) / 100);
        });
        // Adjust last column for rounding remainder so sum equals exact printableWidth
        var sumW = widths.reduce(function (a, b) { return a + b; }, 0);
        widths[widths.length - 1] = Math.round((widths[widths.length - 1] + (printableWidth - sumW)) * 100) / 100;

        var tableRows = [];
        tableRows.push(m.head.map(function (h, pos) {
            return {
                text: h.toUpperCase(),
                style: 'tableHeader',
                fontSize: headerFontSize,
                alignment: m.numeric[pos] ? 'right' : 'left',
            };
        }));

        if (m.body.length) {
            m.body.forEach(function (row, rIdx) {
                var fill = (rIdx % 2) === 1 ? '#f8fafc' : '#ffffff';
                tableRows.push(row.map(function (val, pos) {
                    return {
                        text: formatDisplayCell(val, m.grouped[pos]),
                        fontSize: fontSize,
                        color: '#0f172a',
                        fillColor: fill,
                        alignment: m.numeric[pos] ? 'right' : 'left',
                    };
                }));
            });
        } else {
            tableRows.push(m.head.map(function (_h, pos) {
                return pos === 0
                    ? { text: 'No records matched the selected filters.', colSpan: colCount, alignment: 'center', color: '#64748b', margin: [0, 10, 0, 10] }
                    : {};
            }));
        }

        if (m.footer) {
            tableRows.push(m.footer.map(function (val, pos) {
                return {
                    text: formatDisplayCell(val, m.grouped[pos]),
                    style: 'tableFooter',
                    fontSize: fontSize,
                    alignment: m.numeric[pos] ? 'right' : 'left',
                };
            }));
        }

        var content = [
            {
                columns: [
                    {
                        width: '*',
                        stack: [
                            { text: meta.companyName, fontSize: 13, bold: true, color: '#0f172a' },
                        ].concat(meta.companyLines.map(function (line) {
                            return { text: line, fontSize: 8, color: '#475569', margin: [0, 1, 0, 0] };
                        })),
                    },
                    {
                        width: 'auto',
                        alignment: 'right',
                        stack: meta.stampLines.map(function (line) {
                            return { text: line, fontSize: 7.5, color: '#64748b', margin: [0, 1, 0, 0] };
                        }),
                    },
                ],
                margin: [0, 0, 0, 6],
            },
            {
                canvas: [{ type: 'line', x1: 0, y1: 0, x2: printableWidth, y2: 0, lineWidth: 1.5, lineColor: '#0f172a' }],
                margin: [0, 0, 0, 8],
            },
            {
                text: String(meta.reportTitle || 'Report').toUpperCase(),
                fontSize: 11,
                bold: true,
                color: '#0f172a',
                alignment: 'center',
                margin: [0, 0, 0, meta.filters && meta.filters.length ? 3 : 8],
            },
        ];

        if (meta.filters && meta.filters.length) {
            content.push({
                text: meta.filters.join('   ·   '),
                fontSize: 8,
                color: '#475569',
                alignment: 'center',
                margin: [0, 0, 0, 8],
            });
        }

        content.push({
            table: {
                headerRows: 1,
                dontBreakRows: true,
                widths: widths,
                body: tableRows,
            },
            layout: {
                hLineWidth: function (i, node) {
                    if (i === 0 || i === 1) return 0.8;
                    if (m.footer && i === node.table.body.length - 1) return 1.2;
                    return 0.5;
                },
                vLineWidth: function () { return 0.5; },
                hLineColor: function (i, node) {
                    if (i === 0 || i === 1 || (m.footer && i === node.table.body.length - 1)) return '#0f172a';
                    return '#cbd5e1';
                },
                vLineColor: function () { return '#cbd5e1'; },
                paddingLeft: function () { return 4; },
                paddingRight: function () { return 4; },
                paddingTop: function () { return 3.5; },
                paddingBottom: function () { return 3.5; },
            },
        });

        return {
            pageSize: 'A4',
            pageOrientation: landscape ? 'landscape' : 'portrait',
            pageMargins: [24, 24, 24, 30],
            defaultStyle: { fontSize: fontSize, color: '#0f172a' },
            styles: {
                tableHeader: { bold: true, fillColor: '#f1f5f9', color: '#0f172a' },
                tableFooter: { bold: true, fillColor: '#f1f5f9', color: '#0f172a' },
            },
            footer: function (currentPage, pageCount) {
                return {
                    columns: [
                        { text: meta.companyName + '  ·  ' + m.body.length + ' record' + (m.body.length === 1 ? '' : 's'), fontSize: 7.5, color: '#64748b' },
                        { text: 'Page ' + currentPage + ' of ' + pageCount, fontSize: 7.5, color: '#64748b', alignment: 'right' },
                    ],
                    margin: [24, 6, 24, 0],
                };
            },
            content: content,
        };
    }

    function xmlEsc(v) {
        return String(v == null ? '' : v)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function colRef(idx) {
        var s = '', n = idx + 1;
        while (n > 0) {
            var r = (n - 1) % 26;
            s = String.fromCharCode(65 + r) + s;
            n = Math.floor((n - 1) / 26);
        }
        return s;
    }

    /**
     * Build clean OpenXML parts for a styled .xlsx workbook (merged letterhead, frozen header, typed numeric cells).
     */
    function buildXlsxFiles(rawHead, rawBody, rawFooter, meta) {
        var m = cleanMatrix(rawHead, rawBody, rawFooter);
        var colCount = Math.max(1, m.head.length);
        var lastCol = colRef(colCount - 1);

        // Style indices matching xl/styles.xml xf table below:
        // 0: default text, 1: company title (14pt bold center), 2: company sub (9pt center),
        // 3: report title (11pt bold center), 4: filters/meta (9pt italic center bottom border),
        // 5: table header text, 6: table header num,
        // 7: body text (white), 8: body text (zebra),
        // 9: body num 2dec (white), 10: body num 2dec (zebra),
        // 11: body int (white), 12: body int (zebra),
        // 13: total text, 14: total num 2dec, 15: total int
        var stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            + '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            + '<numFmts count="2">'
            + '<numFmt numFmtId="164" formatCode="#,##0.00"/>'
            + '<numFmt numFmtId="165" formatCode="#,##0"/>'
            + '</numFmts>'
            + '<fonts count="6">'
            + '<font><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            + '<font><b/><sz val="14"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            + '<font><sz val="9"/><color rgb="FF475569"/><name val="Calibri"/></font>'
            + '<font><b/><sz val="11"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            + '<font><i/><sz val="9"/><color rgb="FF64748B"/><name val="Calibri"/></font>'
            + '<font><b/><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            + '</fonts>'
            + '<fills count="4">'
            + '<fill><patternFill patternType="none"/></fill>'
            + '<fill><patternFill patternType="gray125"/></fill>'
            + '<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/></patternFill></fill>'
            + '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>'
            + '</fills>'
            + '<borders count="5">'
            + '<border><left/><right/><top/><bottom/><diagonal/></border>'
            + '<border><left/><right/><top/><bottom style="medium"><color rgb="FF0F172A"/></bottom><diagonal/></border>'
            + '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FF94A3B8"/></bottom><diagonal/></border>'
            + '<border><left style="thin"><color rgb="FFE2E8F0"/></left><right style="thin"><color rgb="FFE2E8F0"/></right><top style="thin"><color rgb="FFE2E8F0"/></top><bottom style="thin"><color rgb="FFE2E8F0"/></bottom><diagonal/></border>'
            + '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="medium"><color rgb="FF0F172A"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom><diagonal/></border>'
            + '</borders>'
            + '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            + '<cellXfs count="16">'
            + '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            + '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            + '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            + '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            + '<xf numFmtId="0" fontId="4" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            + '<xf numFmtId="0" fontId="5" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            + '<xf numFmtId="0" fontId="5" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            + '<xf numFmtId="0" fontId="0" fillId="0" borderId="3" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            + '<xf numFmtId="0" fontId="0" fillId="3" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            + '<xf numFmtId="164" fontId="0" fillId="0" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            + '<xf numFmtId="164" fontId="0" fillId="3" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            + '<xf numFmtId="165" fontId="0" fillId="0" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            + '<xf numFmtId="165" fontId="0" fillId="3" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            + '<xf numFmtId="0" fontId="5" fillId="2" borderId="4" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            + '<xf numFmtId="164" fontId="5" fillId="2" borderId="4" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            + '<xf numFmtId="165" fontId="5" fillId="2" borderId="4" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            + '</cellXfs></styleSheet>';

        var colWidths = m.head.map(function (h) { return h.length + 4; });
        var rowsXml = '';

        function inlineCell(c, r, styleIdx, val) {
            var safe = /^[=+@\-\t\r]/.test(String(val || '')) ? "'" + val : String(val || '');
            return '<c r="' + colRef(c) + r + '" s="' + styleIdx + '" t="inlineStr"><is><t>' + xmlEsc(safe) + '</t></is></c>';
        }

        function valueCell(c, r, styleIdx, rawVal, isGrouped, numStyleDec, numStyleInt) {
            var s = String(rawVal == null ? '' : rawVal);
            if (isGrouped && s !== '' && s !== '—' && s !== '-') {
                var num = parseNumericValue(s);
                if (num !== null && /^-?[\d,]*\.?\d+$/.test(s.replace(/[₹\s]/g, ''))) {
                    var hasDec = s.indexOf('.') >= 0;
                    return '<c r="' + colRef(c) + r + '" s="' + (hasDec ? numStyleDec : numStyleInt) + '"><v>' + num + '</v></c>';
                }
            }
            return inlineCell(c, r, styleIdx, s);
        }

        function mergedRow(r, styleIdx, ht, val) {
            var cells = inlineCell(0, r, styleIdx, val);
            for (var c = 1; c < colCount; c++) {
                cells += '<c r="' + colRef(c) + r + '" s="' + styleIdx + '"/>';
            }
            return '<row r="' + r + '" ht="' + ht + '" customHeight="1">' + cells + '</row>';
        }

        var metaParts = (meta.filters || []).concat(meta.stampLines || []);
        rowsXml += mergedRow(1, 1, 24, meta.companyName);
        rowsXml += mergedRow(2, 2, 17, (meta.companyLines || []).join('  ·  '));
        rowsXml += mergedRow(3, 3, 20, String(meta.reportTitle || 'Report').toUpperCase());
        rowsXml += mergedRow(4, 4, 18, metaParts.join('   |   '));
        rowsXml += '<row r="5" ht="8" customHeight="1"/>';

        // Row 6: Header row
        var hCells = '';
        for (var c = 0; c < colCount; c++) {
            hCells += inlineCell(c, 6, m.numeric[c] ? 6 : 5, m.head[c]);
        }
        rowsXml += '<row r="6" ht="21" customHeight="1">' + hCells + '</row>';

        var rowIdx = 7;
        m.body.forEach(function (row, rOffset) {
            var zebra = (rOffset % 2) === 1;
            var cells = '';
            for (var c = 0; c < colCount; c++) {
                var rawVal = row[c] || '';
                colWidths[c] = Math.max(colWidths[c], rawVal.length + 3);
                cells += valueCell(c, rowIdx, zebra ? 8 : 7, rawVal, m.grouped[c], zebra ? 10 : 9, zebra ? 12 : 11);
            }
            rowsXml += '<row r="' + rowIdx + '" ht="18" customHeight="1">' + cells + '</row>';
            rowIdx++;
        });

        if (m.footer) {
            var fCells = '';
            for (var c = 0; c < colCount; c++) {
                var fVal = m.footer[c] || '';
                colWidths[c] = Math.max(colWidths[c], fVal.length + 3);
                fCells += valueCell(c, rowIdx, 13, fVal, m.grouped[c], 14, 15);
            }
            rowsXml += '<row r="' + rowIdx + '" ht="20" customHeight="1">' + fCells + '</row>';
        }

        var colsXml = '<cols>' + colWidths.map(function (w, idx) {
            var width = Math.min(44, Math.max(10, w));
            return '<col min="' + (idx + 1) + '" max="' + (idx + 1) + '" width="' + width + '" customWidth="1"/>';
        }).join('') + '</cols>';

        var orientation = colCount > 7 ? 'landscape' : 'portrait';
        var sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            + '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            + '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            + '<sheetViews><sheetView tabSelected="1" workbookViewId="0">'
            + '<pane ySplit="6" topLeftCell="A7" activePane="bottomLeft" state="frozen"/>'
            + '</sheetView></sheetViews>'
            + '<sheetFormatPr defaultRowHeight="18"/>'
            + colsXml
            + '<sheetData>' + rowsXml + '</sheetData>'
            + '<mergeCells count="4">'
            + '<mergeCell ref="A1:' + lastCol + '1"/>'
            + '<mergeCell ref="A2:' + lastCol + '2"/>'
            + '<mergeCell ref="A3:' + lastCol + '3"/>'
            + '<mergeCell ref="A4:' + lastCol + '4"/>'
            + '</mergeCells>'
            + '<pageMargins left="0.35" right="0.35" top="0.4" bottom="0.4" header="0.2" footer="0.2"/>'
            + '<pageSetup paperSize="9" orientation="' + orientation + '" fitToWidth="1" fitToHeight="0"/>'
            + '</worksheet>';

        var sheetTitle = clean(meta.reportTitle).replace(/[:\\/?*\[\]]/g, ' ').slice(0, 31) || 'Report';

        return {
            '[Content_Types].xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                + '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                + '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                + '<Default Extension="xml" ContentType="application/xml"/>'
                + '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                + '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                + '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                + '</Types>',
            '_rels/.rels': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                + '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                + '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                + '</Relationships>',
            'xl/_rels/workbook.xml.rels': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                + '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                + '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                + '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                + '</Relationships>',
            'xl/workbook.xml': '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                + '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                + '<sheets><sheet name="' + xmlEsc(sheetTitle) + '" sheetId="1" r:id="rId1"/></sheets>'
                + '</workbook>',
            'xl/styles.xml': stylesXml,
            'xl/worksheets/sheet1.xml': sheetXml,
        };
    }

    function triggerDownload(blob, filename) {
        var url = URL.createObjectURL(blob);
        var link = document.createElement('a');
        link.href = url;
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
    }

    function pdf(head, body, footer, customTitle, options) {
        var meta = resolveMeta(null, options || {}, customTitle);
        return ensurePdfTools().then(function () {
            var docDef = buildPdfDefinition(head, body, footer, meta);
            window.pdfMake.createPdf(docDef).download(meta.filename + '.pdf');
        });
    }

    function excel(head, body, footer, customTitle, options) {
        var meta = resolveMeta(null, options || {}, customTitle);
        return ensureExcelTools().then(function () {
            var zip = new window.JSZip();
            var files = buildXlsxFiles(head, body, footer, meta);
            Object.keys(files).forEach(function (path) { zip.file(path, files[path]); });
            return zip.generateAsync({ type: 'blob', mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
        }).then(function (blob) {
            triggerDownload(blob, meta.filename + '.xlsx');
        });
    }

    function csv(head, body, footer, customTitle, options) {
        var meta = resolveMeta(null, options || {}, customTitle);
        var m = cleanMatrix(head, body, footer);
        var lines = [];
        lines.push(m.head);
        m.body.forEach(function (r) { lines.push(r); });
        if (m.footer) lines.push(m.footer);
        var content = lines.map(function (row) {
            return row.map(function (v) {
                var safe = /^[=+@\-\t\r]/.test(String(v || '')) ? "'" + v : String(v || '');
                return '"' + safe.replaceAll('"', '""') + '"';
            }).join(',');
        }).join('\r\n');
        var blob = new Blob(['\ufeff' + content], { type: 'text/csv;charset=utf-8;' });
        triggerDownload(blob, meta.filename + '.csv');
    }

    function snapshotDataTable(dt, config) {
        var exportOptions = $.extend({ columns: ':visible:not(.not-exported):not(.not-exported-col)' }, (config && config.exportOptions) || {}, { stripHtml: false, decodeEntities: false });
        if (exportOptions.rows === ':visible') exportOptions.rows = null;
        var data = dt.buttons.exportData(exportOptions);
        var toPlain = function (list) { return list.map(function (value) { return text(value); }); };
        var head = toPlain(data.header || []);
        var body = (data.body || []).map(toPlain);
        var footer = config && config.footer !== false && data.footer ? toPlain(data.footer) : null;
        return { head: head, body: body, footer: footer };
    }

    function runDataTableExport(kind, api, dt, config) {
        var meta = resolveMeta(dt, config, config && config.erpTitle);
        var info = dt.page.info();
        var modifier = config && config.exportOptions && config.exportOptions.modifier;
        var selected = dt.select && typeof dt.select.info === 'function'
            && (modifier == null || modifier.selected !== null) && dt.rows({ selected: true }).any();

        // Capture matrix synchronously when all matching rows are already loaded so pre-action datatable_sum() totals stick.
        if (!info.serverSide || selected || info.recordsDisplay <= dt.rows().count()) {
            var snap = snapshotDataTable(dt, config);
            api.processing(true);
            api.disable();
            var task = kind === 'pdfHtml5'
                ? ensurePdfTools().then(function () { window.pdfMake.createPdf(buildPdfDefinition(snap.head, snap.body, snap.footer, meta)).download(meta.filename + '.pdf'); })
                : (kind === 'excelHtml5'
                    ? excel(snap.head, snap.body, snap.footer, meta.reportTitle, config)
                    : Promise.resolve().then(function () { csv(snap.head, snap.body, snap.footer, meta.reportTitle, config); }));
            return task.catch(function (error) {
                window.alert(error && error.message ? error.message : 'Export failed. Please try again.');
            }).finally(function () {
                api.processing(false);
                api.enable();
            });
        }

        // Server-side table with paginated rows: fetch all matching records cleanly, export, then restore current page.
        var preDrawFooter = config && config.footer !== false ? snapshotDataTable(dt, config).footer : null;
        api.processing(true);
        api.disable();
        function restore() {
            dt.off('.erpExport');
            dt.page.len(info.length).page(info.page).draw('page');
            api.processing(false);
            api.enable();
        }
        dt.one('xhr.dt.erpExport', function (_e, _s, json) {
            if (json && (json.error || json.sError)) {
                setTimeout(restore, 0);
                window.alert('Could not load all rows for export. Please try again.');
                return true;
            }
        });
        dt.one('draw.dt.erpExport', function () {
            var fullSnap = snapshotDataTable(dt, config);
            if ((!fullSnap.footer || !fullSnap.footer.some(Boolean)) && preDrawFooter && preDrawFooter.some(Boolean)) {
                fullSnap.footer = preDrawFooter;
            }
            var op = kind === 'pdfHtml5'
                ? ensurePdfTools().then(function () { window.pdfMake.createPdf(buildPdfDefinition(fullSnap.head, fullSnap.body, fullSnap.footer, meta)).download(meta.filename + '.pdf'); })
                : (kind === 'excelHtml5'
                    ? excel(fullSnap.head, fullSnap.body, fullSnap.footer, meta.reportTitle, config)
                    : Promise.resolve().then(function () { csv(fullSnap.head, fullSnap.body, fullSnap.footer, meta.reportTitle, config); }));
            op.catch(function (error) {
                window.alert(error && error.message ? error.message : 'Export failed. Please try again.');
            }).finally(function () {
                setTimeout(restore, 0);
            });
        });
        dt.page.len(-1).draw('page');
    }

    if ($ && $.fn && $.fn.dataTable && $.fn.dataTable.ext && $.fn.dataTable.ext.buttons) {
        var buttons = $.fn.dataTable.ext.buttons;
        ['excelHtml5', 'pdfHtml5', 'csvHtml5'].forEach(function (name) {
            var button = buttons[name];
            if (!button) return;
            button.available = function () {
                if (name === 'csvHtml5') return typeof Blob !== 'undefined';
                if (!window.FileReader) return false;
                if (name === 'pdfHtml5') return true;
                var safari = /Safari/.test(navigator.userAgent) && !/Chrome|Opera/.test(navigator.userAgent);
                var webkit = navigator.userAgent.match(/AppleWebKit\/(\d+\.\d+)/);
                return !!window.XMLSerializer && !(safari && webkit && Number(webkit[1]) < 603.1);
            };
            button.action = function (e, dt, _node, config) {
                return runDataTableExport(name, this, dt, config || {});
            };
        });
    }

    var exported = {
        pdf: pdf,
        excel: excel,
        csv: csv,
        buildPdfDefinition: buildPdfDefinition,
        buildXlsxFiles: buildXlsxFiles,
        cleanMatrix: cleanMatrix,
        resolveMeta: resolveMeta,
    };

    if (typeof window !== 'undefined') {
        window.ErpTableExport = exported;
    }
    return exported;
}));
