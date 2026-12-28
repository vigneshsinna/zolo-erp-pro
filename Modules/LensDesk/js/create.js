(() => {
    'use strict';
    const byId = id => document.getElementById('ld-' + id);
    const page = byId('page'), form = byId('form'), editor = byId('editor');
    const field = name => form.elements.namedItem(name);
    const val = name => field(name).value;
    function refreshPicker(el) {
        if (el.tagName === 'SELECT' && window.jQuery?.(el).data('selectpicker')) {
            window.jQuery(el).selectpicker('refresh');
        }
    }
    const set = (name, value) => {
        const el = field(name);
        el.value = value ?? '';
        refreshPicker(el);
    };
    const listen = (name, fn, event = 'change') => field(name).addEventListener(event, fn);
    const money = n => '₹' + (n / 100).toFixed(2);
    const cents = (price, eyes) => Math.round(Math.round(Number(price) * 10000) * eyes / 200);
    const rxKeys = ['sph','cyl','axis','addition','blank'];
    const sides = ['re','le'];
    const blanks = {re:new Map(),le:new Map()};
    for (const s of sides) {
        const list = byId(s + '-options');
        if (!list) continue;
        let timer;
        listen(s+'_blank', () => {
            clearTimeout(timer);
            const q = val(s+'_blank'), warehouse = val('warehouse');
            if (blanks[s].has(q)) return;
            timer = setTimeout(async () => {
                try {
                    const params = new URLSearchParams({q,warehouse,eye:s[0].toUpperCase()});
                    const response = await fetch(page.dataset.blanks+'?'+params,{headers:{Accept:'application/json'}});
                    if (!response.ok) throw Error();
                    const rows = await response.json();
                    if (q !== val(s+'_blank') || warehouse !== val('warehouse')) return;
                    list.replaceChildren(...rows.map(row => {
                        blanks[s].set(row.label,row.id);
                        return new Option(row.label,row.label);
                    }));
                } catch { error('Unable to look up blank lenses.'); }
            },250);
        },'input');
    }
    let lines = [], editing = -1, products = [], dirty = false, pending = false, sequence = 0;
    let token = page.dataset.token, previousSide = 'pair', debounce;
    const context = () => ['customer','date','warehouse'].map(val);
    let lastContext = context();
    const draftKey = page.dataset.draft && 'lensdesk-draft-'+page.dataset.draft;
    function remember() {
        if (!draftKey) return;
        try {
            if (!dirty && !lines.length && !pending) return sessionStorage.removeItem(draftKey);
            const fields = Object.fromEntries([...form.elements].filter(el=>el.name && el.type!=='hidden').map(el=>[el.name,el.value]));
            sessionStorage.setItem(draftKey,JSON.stringify({fields,lines,editing,token,pending,product:current(),
                blanks:sides.map(side=>[...blanks[side]])}));
        } catch {
            byId('error').textContent='Tab backup unavailable. Keep this form open until saved.';
            byId('error').classList.remove('d-none');
        }
    }
    window.addEventListener('pagehide',remember);
    form.addEventListener('input',()=>queueMicrotask(remember));
    form.addEventListener('change',()=>queueMicrotask(remember));
    form.addEventListener('click',()=>queueMicrotask(remember));
    window.lensDeskDirty = () => dirty || lines.length > 0 || pending;
    window.addEventListener('beforeunload', e => {
        if (window.lensDeskDirty() && !window.lensDeskLeaving) {
            e.preventDefault();
            e.returnValue = true;
        }
    });
    const error = (message = '', input) => {
        const box = byId('error');
        box.classList.toggle('d-none', !message);
        box.textContent = message;
        if (message) {
            (input ? field(input) : box).focus();
            const recovery = window.lensDeskRecovery;
            if (/GST|HSN|SAC code|tax category|place of supply/i.test(message) && recovery?.gst) {
                recovery.gst(message, lines.map(l=>l.data.product), val('customer'));
            } else if (/insufficient stock|out of stock/i.test(message)) {
                recovery?.shortage(message,{warehouse:val('warehouse'),code:current()?.code});
            } else {
                const row = message.match(/(?:lines\.|orders\.)(\d+)|Row (\d+)/i);
                const index = row ? Number(row[1] ?? (Number(row[2])-1)) : -1;
                recovery?.fix(message,input ? field(input) : null,lines[index] ? ()=>edit(index) : input ? ()=>error() : null);
            }
        }
    };
    const track = e => {
        dirty = true;
        if (editor.contains(e.target)) pending = true;
    };
    form.addEventListener('input', track);
    form.addEventListener('change', track);
    const current = () => products.find(p => String(p.id) === val('product'));
    function price() {
        const p = current();
        const manual = p && Number(val('rate')) !== Number(p.rate);
        field('reason').parentElement.hidden = !manual;
        byId('price').textContent = !p ? '' :
            (p.special ? 'Customer price' : 'Catalog price') + ' · List ' + money(cents(p.price,2)) +
            (p.available === undefined ? '' : ' · Available (base units) ' + p.available);
        byId('line').textContent = money(cents(val('rate'), val('side') === 'pair' ? 2 : 1));
    }
    function selectProduct() {
        set('rate', current()?.rate);
        set('reason', '');
        price();
    }
    function renderProducts(selected = '') {
        field('product').replaceChildren(new Option('Select lens',''),
            ...products.map(p => new Option(p.name + ' · ' + p.code, p.id)));
        set('product', selected);
        selectProduct();
    }
    document.addEventListener('lensdesk:received', async () => {
        const product = current();
        const warehouse = val('warehouse');
        if (!product) return;
        const query = new URLSearchParams({q:product.code,warehouse,customer:val('customer'),date:val('date'),include_types:'1'});
        try {
            const response = await fetch(page.dataset.catalog + '?' + query, {headers:{Accept:'application/json'}});
            const fresh = (await response.json()).items.find(item => item.id === product.id);
            if (!fresh) throw Error();
            if (current() === product && warehouse === val('warehouse')) {
                product.available = fresh.available;
                price();
            }
        } catch {
            byId('price').textContent = 'Select the lens again to refresh stock.';
        }
    });
    let typesForBrand, catalogRequest;
    async function catalog() {
        const ticket = ++sequence;
        catalogRequest?.abort();
        catalogRequest = new AbortController();
        products = [];
        renderProducts();
        if (!val('warehouse') || !val('date')) return;
        const query = new URLSearchParams({q:val('search'),brand_id:val('brand'),product_type_id:val('kind'),
            customer:val('customer'), date:val('date'),warehouse:val('warehouse'),
            include_types:typesForBrand === val('brand') ? '0' : '1',limit:'80'});
        try {
            const response = await fetch(page.dataset.catalog + '?' + query, {headers:{Accept:'application/json'},signal:catalogRequest.signal});
            if (!response.ok) throw Error();
            const data = await response.json();
            if (ticket !== sequence) return;
            products = data.items;
            if (data.available_types) {
                typesForBrand = val('brand');
                const kind = val('kind');
                field('kind').replaceChildren(new Option('All types',''),
                    ...data.available_types.map(t => new Option(t.name,t.id)));
                set('kind',kind);
            }
            const exact = products.filter(p => p.code && p.code.toLowerCase() === val('search').trim().toLowerCase());
            renderProducts(exact.length === 1 ? exact[0].id : '');
        } catch {
            if (ticket === sequence) error('Lens search unavailable. Check the warehouse and try again.');
        }
    }
    listen('search', () => {
        clearTimeout(debounce);
        ++sequence;
        products = [];
        renderProducts();
        debounce = setTimeout(catalog, 250);
    }, 'input');
    listen('brand', () => { set('kind',''); catalog(); });
    listen('kind', catalog);
    listen('product', selectProduct);
    listen('rate', price, 'input');
    function showEyes() {
        const outside = val('source') === 'third-party';
        field('supplier').closest('label').hidden = !outside;
        for (const s of sides) {
            byId(s).hidden = val('side') !== 'pair' && val('side') !== s;
            field(s + '_blank').parentElement.hidden = outside;
        }
        price();
    }
    listen('source', showEyes);
    listen('side', () => {
        const omitted = sides.filter(s => val('side') !== 'pair' && val('side') !== s);
        if (omitted.some(s => rxKeys.some(k => val(s+'_'+k))) && !confirm('Discard the omitted eye values?')) {
            set('side',previousSide);
            return;
        }
        omitted.forEach(s => rxKeys.forEach(k => set(s+'_'+k,'')));
        previousSide = val('side');
        showEyes();
    });
    function resetLine(reload = true) {
        clearTimeout(debounce);
        ++sequence;
        for (const el of editor.querySelectorAll('input,select')) {
            if (el.tagName === 'SELECT') {
                el.selectedIndex = 0;
                refreshPicker(el);
            }
            else el.value = '';
        }
        editing = -1;
        previousSide = 'pair';
        byId('add').textContent = 'Add lens';
        editor.querySelector('details').open = false;
        pending = false;
        showEyes();
        if (reload) catalog();
    }
    function edit(i) {
        if (pending && !confirm('Replace unsaved lens details?')) return;
        resetLine(false);
        editing = i;
        const {data,product} = lines[i];
        products = [product];
        renderProducts(product.id);
        for (const k of ['source','supplier','rate','reason','coating','dia']) set(k,data[k]);
        previousSide = Object.keys(data.eyes).length === 2 ? 'pair' : Object.keys(data.eyes)[0];
        set('side',previousSide);
        for (const [s,eye] of Object.entries(data.eyes)) {
            rxKeys.forEach(k => set(s+'_'+k,k === 'blank' ? lines[i].blankLabels[s] : eye[k]));
        }
        showEyes();
        editor.querySelector('details').open = Boolean(data.dia || data.coating);
        byId('add').textContent = 'Update lens';
        pending = true;
        field('product').focus();
    }
    function render() {
        const body = byId('lines');
        body.replaceChildren();
        let total = 0, list = 0;
        lines.forEach(({data,product},i) => {
            const row = body.insertRow();
            const eyes = Object.entries(data.eyes);
            const rx = eyes.map(([s,e]) => s.toUpperCase() + ' ' + e.sph +
                (e.cyl ? ' / ' + e.cyl : '') + (e.axis ? ' × ' + e.axis + '°' : '') + (e.addition ? ' ADD ' + e.addition : '')).join(' · ');
            const net = cents(data.rate,eyes.length);
            total += net;
            list += cents(product.price,eyes.length);
            for (const value of [product.name + ' · ' + rx,data.supplier ? 'Third-party · Awaiting receipt' : 'In-house',
                eyes.length/2, money(cents(data.rate,2)), money(net)]) row.insertCell().textContent = value;
            const actions = row.insertCell();
            for (const label of ['Edit','Remove']) {
                const b = document.createElement('button');
                b.className = 'btn btn-sm btn-link';
                b.type = 'button';
                b.textContent = label;
                b.onclick = () => {
                    if (label === 'Edit') return edit(i);
                    if (!confirm('Remove this lens?')) return;
                    lines.splice(i,1);
                    if (editing === i) resetLine();
                    else if (editing > i) editing--;
                    render();
                };
                actions.append(b);
            }
        });
        byId('subtotal').textContent = 'List ' + money(list) + (list >= total ? ' · Discount ' : ' · Extra ') + money(Math.abs(list-total));
        byId('total').textContent = 'Order total ' + money(total);
    }
    for (const name of ['customer','warehouse','date']) listen(name, async () => {
        if (context().join('|') === lastContext.join('|')) return;
        const restore = () => {
            ['customer','date','warehouse'].forEach((n,i) => set(n,lastContext[i]));
            window.jQuery?.(field('customer')).selectpicker?.('refresh');
        };
        if (lines.length || pending) {
            if (pending || !val(name)) {
                restore();
                return error('Add or reset the current lens and choose a valid customer, date and warehouse.');
            }
            if (!confirm('Reprice all lenses? This removes manual overrides. A warehouse change also clears blank selections.')) return restore();
            form.inert = window.lensDeskBusy = true;
            try {
                const response = await fetch(page.dataset.quote, {method:'POST',
                    headers:{'Content-Type':'application/json', Accept:'application/json',
                        'X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},
                    body:JSON.stringify({customer:val('customer'),date:val('date'),products:lines.map(l=>l.product.id)})});
                if (!response.ok) throw Error();
                const rates = await response.json();
                if (lines.some(l => !rates[l.product.id])) throw Error();
                for (const l of lines) {
                    Object.assign(l.product,rates[l.product.id]);
                    l.data.rate = String(l.product.rate);
                    l.data.reason = '';
                    if (name === 'warehouse') {
                        l.blankLabels = {};
                        delete l.product.available;
                        for (const eye of Object.values(l.data.eyes)) delete eye.blank;
                    }
                }
            } catch {
                restore();
                return error('Repricing failed. Original order retained.');
            } finally { form.inert = window.lensDeskBusy = false; }
        }
        if (name === 'warehouse') for (const s of sides) {
            blanks[s].clear();
            byId(s+'-options')?.replaceChildren();
        }
        lastContext = context();
        resetLine();
        render();
    });
    byId('add').onclick = () => {
        error();
        if (!val('customer')) return error('Select a customer first.','customer');
        const p = current();
        if (!p) return error('Choose a lens.','product');
        const outside = val('source') === 'third-party';
        if (outside && !val('supplier')) return error('Choose a supplier.','supplier');
        if (!val('rate') || !field('rate').checkValidity()) return error('Enter a valid pair rate.','rate');
        if (Number(p.rate) !== Number(val('rate')) && !val('reason').trim()) return error('Enter the reason for changing the rate.','reason');
        const eyes = {}, blankLabels = {};
        for (const s of sides) {
            if (byId(s).hidden) continue;
            const eye = {};
            for (const key of rxKeys) {
                const name = s+'_'+key, value = val(name).trim();
                if (key === 'blank' && outside) continue;
                if (key === 'blank' && value) {
                    if (!blanks[s].has(value)) return error('Choose a matching blank from the suggestions.',name);
                    blankLabels[s] = value;
                    eye.blank = blanks[s].get(value);
                    continue;
                }
                if (key === 'sph' && !value) return error('Enter SPH or PL for ' + s.toUpperCase(), name);
                if (key === 'axis' && ((!value && Number(eye.cyl || 0)) || (value && (!/^\d+$/.test(value) || +value > 180)))) {
                    return error('Enter AXIS from 0 to 180 for ' + s.toUpperCase(), name);
                }
                if (value) eye[key] = value;
            }
            eyes[s] = eye;
        }
        const data = {product:p.id, eyes, source:val('source'), supplier:outside ? val('supplier') : null,
            rate:val('rate'),reason:val('reason'),dia:val('dia'),coating:val('coating')};
        const add = () => {
            lines[editing < 0 ? lines.length : editing] = {product:p,data,blankLabels};
            resetLine();
            render();
            field('search').focus();
        };
        if (!outside && Number(p.available) <= 0 && window.lensDeskRecovery) {
            return window.lensDeskRecovery.shortage('No stock available for '+p.name+'. Receive stock now or keep this as an order for later fulfilment.',
                {warehouse:val('warehouse'),code:p.code,canReceive:page.dataset.receive==='1'},add);
        }
        add();
    };
    byId('reset').onclick = () => { if (!pending || confirm('Discard this line edit?')) resetLine(); };
    function clear() {
        form.reset();
        form.querySelectorAll('select').forEach(refreshPicker);
        lines = [];
        lastContext = context();
        resetLine();
        render();
        dirty = false;
        remember();
        error();
    }
    byId('clear').onclick = () => { if (confirm('Clear the whole order?')) clear(); };
    form.addEventListener('keydown', e => {
        if (e.key !== 'Enter' || e.target.tagName !== 'INPUT' || !e.target.name) return;
        e.preventDefault();
        const fields = [...form.querySelectorAll('input,select,button')].filter(el => el.offsetWidth && !el.readOnly && el.type !== 'submit');
        fields[fields.indexOf(e.target)+1]?.focus();
    });
    form.onsubmit = async e => {
        e.preventDefault();
        if (window.lensDeskBusy) return;
        if (pending || !lines.length) return error('Add or reset the current lens before creating the order.');
        window.lensDeskBusy = true;
        form.inert = true;
        error();
        try {
            const response = await fetch(page.dataset.store, {method:'POST',
                headers:{'Content-Type':'application/json', Accept:'application/json',
                    'X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},
                body:JSON.stringify({token,customer:val('customer'),date:val('date'),warehouse:val('warehouse'),
                    party:val('party'),remarks:val('remarks'),lines:lines.map(l => l.data)})});
            const result = await response.json();
            if (!response.ok) {
                const messages = Object.entries(result.errors || {}).map(([k,v]) => k + ' — ' + v[0]);
                return error(messages.join(' · ') || result.message || 'Could not create order.');
            }
            if (!result.reference) throw Error();
            const saved = byId('saved');
            saved.textContent = 'Saved ' + result.reference + ' · ' + money(cents(result.total,2)) + ' ';
            saved.classList.remove('d-none');
            if (result.id) window.lensDeskRecovery?.billLink(saved,result.id);
            if (page.dataset.receive==='1' && lines.some(line=>line.data.supplier) && window.lensDeskRecovery) {
                const receive = document.createElement('button');
                const warehouse = val('warehouse');
                receive.type = 'button';
                receive.className = 'btn btn-sm btn-outline-primary mx-2';
                receive.textContent = 'Receive lenses';
                receive.onclick = ()=>window.lensDeskRecovery.receipt({order:result.id},warehouse);
                saved.append(receive);
            }
            if (form.querySelector('[value=print]')) {
                const link = document.createElement('a');
                link.href = result.print;
                link.target = '_blank';
                link.rel = 'noopener';
                link.textContent = 'Print lab receipt';
                saved.append(link);
                if (e.submitter?.value === 'print') link.click();
            }
            token = result.next_token;
            clear();
            saved.scrollIntoView();
        } catch {
            error('Order status unknown. Check Orders or retry without changing the order.');
        } finally {
            form.inert = false;
            window.lensDeskBusy = false;
        }
    };
    let restored = false;
    try {
        const draft = draftKey && JSON.parse(sessionStorage.getItem(draftKey));
        if (draft?.fields && Array.isArray(draft.lines)) {
            if (draft.product) { products=[draft.product]; renderProducts(draft.product.id); }
            for (const [key,value] of Object.entries(draft.fields)) if (field(key)) set(key,value);
            lines=draft.lines;
            editing=draft.editing;
            pending=draft.pending;
            token=draft.token;
            dirty=true;
            lastContext=context();
            previousSide=val('side');
            sides.forEach((side,i)=>{blanks[side]=new Map(draft.blanks[i])});
            if (editing>=0) byId('add').textContent='Update lens';
            restored=Boolean(draft.product);
            byId('saved').textContent='Restored unsaved draft in this tab. Check Order history before retrying.';
            byId('saved').classList.remove('d-none');
        }
    } catch { error('Draft could not be restored. Check Order history before retrying.'); }
    showEyes();
    render();
    if(!restored) catalog();
})();
