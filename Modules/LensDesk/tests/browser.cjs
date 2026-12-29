const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const html = name => readFileSync(process.argv[2] + '/' + name + '.html','utf8');
const defaultUrl = 'http://lens.test/commercial/optical/order-sheet';
const simpleUrl = 'http://lens.test/lens-desk/orders/create';
const headings = readFileSync('resources/views/backend/optical/order_sheet.blade.php','utf8').match(/<thead>[\s\S]*?<\/thead>/)[0];
const defaultPage = '<meta charset=utf-8><meta name=csrf-token content=test><link rel="stylesheet" href="/bootstrap.css"><link rel="stylesheet" href="/sheet.css"><div class="oos-page"><div class="oos-command-actions"><button id="oos-btn-create">Create orders</button></div><input id="oos-warehouse" type="hidden" value="1"><span id="oos-summary-gst"></span><span id="oos-summary-total"></span><div class="oos-table-wrap"><table class="table table-sm oos-table" id="oos-table">'+headings+'<tbody id="oos-tbody"></tbody></table></div></div>' +
    html('switch') + '<script>window.OPTICAL_ORDER_SHEET={draftKey:"draft",storeUrl:"/sheet-save",productsUrl:"/catalog",customers:[],brands:[],productTypes:[]}</script>' +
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
            if (path === '/sheet.css') return route.fulfill({path:'public/css/pages/optical-order-sheet.css'});
            if (path === '/jquery.js') return route.fulfill({path:'public/vendor/jquery/jquery.min.js'});
            if (path === '/sales') return route.fulfill({contentType:'text/html; charset=utf-8',body:
                '<script src="/jquery.js"></script><form id="sale-entry-form"><select id="customer_id"><option>11</option><option>12</option></select>'+
                '<input id="hidden-is-non-gst" value="0"><input name="shipping_cost" value="0"><input id="hidden-note"><textarea id="drawer-note">Keep this</textarea>'+
                '<div id="seg-bill-mode"><button type="button" data-bill-mode="gst" id="pill-bill-gst">GST</button><button type="button" data-bill-mode="non_gst" id="pill-bill-non-gst">Non-GST</button></div></form>'+
                '<script>$(document).on("click","#seg-bill-mode button",function(){$("#hidden-is-non-gst").val(this.dataset.billMode==="gst"?0:1)})</script>'+
                '<script data-bill-scope="14-8">'+readFileSync("Modules/LensDesk/js/billing.js","utf8")+'</script>'});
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
        for (const width of [1024,1280,1366]) {
            await page.setViewportSize({width,height:680});
            await page.waitForSelector('.oos-row-le .oos-discount');
            assert.ok(await page.evaluate(()=> {
                const grid=document.querySelector('.oos-table-wrap');
                return grid.scrollWidth<=grid.clientWidth+1 && [...document.querySelectorAll('tbody td')].every(c=>c.offsetWidth>0);
            }));
        }
        assert.ok(await page.locator('.oos-page.ld-focus').count());
        await page.keyboard.press('Escape');
        assert.equal(await page.locator('.oos-page.ld-focus').count(),0);
        await page.getByRole('button',{name:'Focus',exact:true}).click();
        await page.locator('.oos-discount').first().fill('12');
        await page.getByText('Wide columns',{exact:true}).click();
        assert.equal(await page.locator('.oos-row-re .oos-discount').first().inputValue(),'12');
        await page.getByText('Compact',{exact:true}).click();
        await page.locator('.oos-discount').first().fill('');
        await page.getByRole('button',{name:'Costs & GST'}).click();
        await page.getByLabel('Tinting',{exact:true}).first().uncheck();
        assert.equal(await page.locator('.oos-tinting_cost').first().isVisible(),false);
        await page.locator('.oos-power').first().fill('1');
        await page.locator('.oos-rate').first().fill('450');
        await page.locator('.oos-fitting_charge').first().fill('15');
        await page.locator('.oos-shipping_cost').first().fill('10');
        await page.locator('.oos-gst_rate').first().fill('12');
        assert.equal(await page.innerText('#oos-summary-gst'),'₹30.00');
        assert.equal(await page.innerText('#oos-summary-total'),'₹280.00');
        await page.reload();
        await page.waitForSelector('.oos-row-le .oos-discount');
        assert.equal(await page.locator('.oos-tinting_cost').first().isVisible(),false);
        assert.equal(await page.locator('.oos-gst_rate').first().inputValue(),'12');
        assert.equal(await page.innerText('#oos-summary-total'),'₹280.00');
        await page.route('**/sheet-save', route => route.fulfill({status:422,json:{errors:{}}}));
        const submitted = page.waitForRequest('**/sheet-save');
        await page.click('#oos-btn-create');
        const rows = (await submitted).postDataJSON().orders;
        assert.equal(rows.length,1);
        assert.equal(rows[0].gst_rate,'12');
        assert.equal(rows[0].shipping_cost,'10');
        assert.equal(rows[0].fitting_charge,'15');
        await page.evaluate(()=>localStorage.removeItem('draft'));
        page.once('dialog', dialog => dialog.accept());
        await page.click('[data-lens-switch=simple]');
        await page.waitForURL(simpleUrl);
        assert.equal(await page.locator('#ld-page.ld-focus').count(),1);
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
        await page.evaluate(()=>localStorage.removeItem('draft'));
        await page.goto(defaultUrl);
        await page.waitForURL(simpleUrl);
        await page.setViewportSize({width:375,height:780});
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
        await page.evaluate(()=>localStorage.setItem('draft',JSON.stringify({rows:[{customer_id:'11'}]})));
        await page.goto(defaultUrl);
        assert.equal(page.url(),defaultUrl);
        await page.goto('http://lens.test/sales');
        await page.selectOption('#ld-tax','non_gst');
        await page.selectOption('#customer_id','12');
        assert.equal(await page.inputValue('#hidden-is-non-gst'),'0');
        await page.selectOption('#customer_id','11');
        assert.equal(await page.inputValue('#hidden-is-non-gst'),'1');
        await page.fill('#ld-shipping','12.50');
        await page.fill('#ld-extras','2.25');
        assert.equal(await page.inputValue('[name=shipping_cost]'),'14.75');
        assert.equal(await page.inputValue('#hidden-note'),'Keep this | Delivery [Shipping ₹12.50, extras ₹2.25]');
        await page.fill('#ld-extras','0');
        await page.fill('#ld-shipping','0');
        assert.equal(await page.inputValue('#hidden-note'),'Keep this');
        assert.deepEqual(errors,[]);
        console.log('Switching, draft protection, edit, order payload and mobile width passed.');
    } finally {
        await browser.close();
    }
})().catch(e=>{console.error(e);process.exitCode=1;});
