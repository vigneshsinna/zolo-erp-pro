(() => {
    'use strict';
    const cfg = document.currentScript.dataset;
    const sheet = cfg.mode === 'default';
    const target = sheet ? 'simple' : 'default';
    const parent = document.querySelector(sheet ? '.oos-command-actions' : '#ld-mode');
    if (!parent) return;
    let touched = false;
    let switching = false;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-sm ' + (sheet ? 'btn-outline-light' : 'btn-outline-primary');
    button.textContent = sheet ? 'Switch to Simple' : 'Switch to Default';
    button.dataset.lensSwitch = target;
    parent.prepend(button);
    const page = document.querySelector(sheet ? '.oos-page' : '#ld-page');
    for (const event of ['input', 'change']) {
        page.addEventListener(event, e => { if (e.isTrusted) touched = true; }, true);
    }
    function draft() {
        if (!sheet) return window.lensDeskDirty?.() ?? touched;
        if (touched || !window.OPTICAL_ORDER_SHEET?.draftKey) return true;
        try {
            if (localStorage.getItem(window.OPTICAL_ORDER_SHEET.draftKey)) return true;
        } catch { return true; }
        return Array.from(page.querySelectorAll('tbody input[data-block]:not([type=checkbox]):not(.oos-ord-input), tbody select[data-block]'))
            .some(el => el.value !== '');
    }
    button.addEventListener('click', async () => {
        if (switching || window.lensDeskBusy || page.querySelector('.oos-submit-btn:disabled')) return;
        if (draft() && !confirm(sheet
            ? 'Leave Default? Your existing offline draft will stay in this browser. Unsaved changes may be lost.'
            : 'Switch to Default? Return in this tab to recover the Simple draft if browser storage is available.')) return;
        switching = true;
        button.disabled = true;
        page.inert = true;
        try {
            const response = await fetch(cfg.save, {
                method: 'PUT', headers: {'Content-Type':'application/json', 'Accept':'application/json',
                    'X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},
                body: JSON.stringify({mode:target})
            });
            if (!response.ok || (await response.json()).mode !== target) throw Error();
            window.lensDeskLeaving = true;
            location.replace(cfg[target]);
        } catch {
            switching = false;
            button.disabled = false;
            page.inert = false;
            if (confirm('Could not save the preference. Open the other view once anyway?')) {
                window.lensDeskLeaving = true;
                location.replace(cfg[target]);
            }
        }
    });
    window.addEventListener('pageshow', e => {
        if (sheet && new URLSearchParams(location.search).get('desk') === 'intake') {
            document.getElementById('oos-btn-ai-import')?.click();
            return;
        }
        if (!sheet || cfg.preferred !== 'simple' || location.search || location.hash || e.persisted ||
            performance.getEntriesByType('navigation')[0]?.type === 'back_forward') return;
        if (!switching && !draft()) location.replace(cfg.simple);
    });
})();
