const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const html = name => readFileSync(process.argv[2] + '/' + name + '.html','utf8');
const defaultUrl = 'http://lens.test/commercial/optical/order-sheet';
const simpleUrl = 'http://lens.test/lens-desk/orders/create';
const defaultPage = '<meta name=csrf-token content=test><div class="oos-page"><div class="oos-command-actions"></div><table><tbody id="oos-tbody"></tbody></table></div>' +
    html('switch') + '<script>window.OPTICAL_ORDER_SHEET={draftKey:"draft",productsUrl:"/catalog",customers:[],brands:[],productTypes:[]}</script>' +
    '<script src="/sheet.js"></script>';
(async () => {
    const browser = await chromium.launch({channel:process.env.BROWSER_CHANNEL || 'msedge'});
    try {
        const page = await browser.newPage();
        page.setDefaultTimeout(5000);
        const errors = [], preferences = [], orders = [];
        page.on('pageerror',e=>errors.push(e.message));
        await page.route('**/*', async route => {
            const path = new URL(route.request().url()).pathname;
            const reply = json => route.fulfill({json});
            if (path === '/sheet.js') return route.fulfill({path:'public/js/optical-order-sheet.js'});
            if (path === '/bootstrap.css') return route.fulfill({path:'public/vendor/bootstrap/css/bootstrap.min.css'});
            if (path.endsWith('/catalog')) return reply({items:[{id:101,name:'Lens',code:'ABC',price:450,rate:420,special:true}]});
            if (path.endsWith('/quote')) return reply({101:{price:450,rate:450,special:false}});
            if (path.endsWith('/blanks')) return reply([{id:5,label:'Blank A · R'}]);
            if (path.endsWith('/order-view')) {
                const body = route.request().postDataJSON();
                preferences.push(body.mode);
                return reply(body);
            }
            if (path.endsWith('/orders')) {
                orders.push(route.request().postDataJSON());
                return reply({reference:'SO-1',total:420,print:'/print',next_token:'test2'});
            }
            if (path.endsWith('/order-sheet') || path.endsWith('/create')) {
                return route.fulfill({contentType:'text/html',body:path.endsWith('/create') ? html('create') : defaultPage});
            }
            return route.abort();
        });
        await page.goto(defaultUrl + '?desk=default');
        await page.click('[data-lens-switch=simple]');
        await page.waitForURL(simpleUrl);
        await page.selectOption('[name=customer]','11');
        await page.selectOption('[name=product]','101');
        await page.fill('[name=re_sph]','-2');
        await page.fill('[name=le_sph]','PL');
        await page.fill('[name=re_blank]','Blank');
        await page.waitForSelector('#ld-re-options option',{state:'attached'});
        await page.fill('[name=re_blank]','Blank A · R');
        await page.click('#ld-add');
        assert.match(await page.innerText('#ld-total'),/420.00/);
        page.once('dialog',d=>d.accept());
        await page.selectOption('[name=customer]','12');
        await page.waitForFunction(()=>document.querySelector('#ld-total').textContent.includes('450.00'));
        page.once('dialog',d=>d.dismiss());
        await page.click('[data-lens-switch=default]');
        assert.equal(page.url(),simpleUrl);
        await page.getByText('Edit',{exact:true}).click();
        await page.fill('[name=re_sph]','-3');
        await page.click('#ld-add');
        await page.click('button[type=submit]:last-child');
        await page.waitForSelector('#ld-saved:not(.d-none)');
        assert.equal(orders.length,1);
        assert.equal(orders[0].lines[0].eyes.re.sph,'-3');
        assert.equal(orders[0].lines[0].eyes.re.blank,5);
        assert.equal(orders[0].customer,'12');
        assert.equal(orders[0].lines[0].rate,'450');
        await page.click('[data-lens-switch=default]');
        await page.waitForURL(defaultUrl + '?desk=default');
        assert.deepEqual(preferences,['simple','default']);
        await page.goto(defaultUrl);
        await page.waitForURL(simpleUrl);
        await page.setViewportSize({width:375,height:780});
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
        await page.evaluate(()=>localStorage.setItem('draft',JSON.stringify({rows:[{customer_id:'11'}]})));
        await page.goto(defaultUrl);
        assert.equal(page.url(),defaultUrl);
        assert.deepEqual(errors,[]);
        console.log('Switching, draft protection, edit, order payload and mobile width passed.');
    } finally {
        await browser.close();
    }
})().catch(e=>{console.error(e);process.exitCode=1;});
