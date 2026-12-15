// Browser regression: actual Add form submission, with present/missing server draft markup.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');
const root = path.join(__dirname, '../..');
const markup = fs.readFileSync(path.join(root,'graphs/templates/graphs.php'),'utf8');
const wizardSource = fs.readFileSync(path.join(root,'inventory/js/wizard.js'),'utf8');
const template = markup.match(/<template id="graph-draft-row">[\s\S]*?<\/template>/)[0];
const stage = wizardSource.slice(wizardSource.indexOf('    const staged = new Map();'),wizardSource.indexOf('    const protocolChanges ='));
const submit = wizardSource.slice(wizardSource.indexOf("    document.addEventListener(\n        'submit',"),wizardSource.indexOf("    window.addEventListener('beforeunload'"));
function fixture(includeTemplate) {
    return `<main id="device-wizard"><section id="device-graphs">
    <div class="graph-add-control"><button type="button" class="add-graph-button" aria-expanded="true">+ Add Graph</button>
    <div id="graph-add-panel"><form class="graph-template-add" method="post">
    <input type="hidden" name="action" value="add_graph_template"><input type="hidden" name="__csrf_magic" value="test-token">
    <select name="graph_template_id" required><option value="">Select Graph Template</option><option value="477">Cisco Router - LNMS - Temperature Status</option><option value="478">Cisco Router - LNMS - Fan Status</option></select>
    <button type="submit">Add</button></form></div></div>
    <div class="graph-search-bar"><input id="graph-search"></div><div id="graph-accordion-list">
    <details class="graph-association" data-graph-template-id="1"><summary><span class="graph-association-number"></span><span data-graph-name>Device - Polling Time</span><span class="graph-badges"></span></summary></details>
    <details class="graph-association" data-graph-template-id="2"><summary><span class="graph-association-number"></span><span data-graph-name>Device - Uptime</span><span class="graph-badges"></span></summary></details></div>
    ${includeTemplate?template:''}<p id="graph-list-empty"></p><div class="graph-pagination"><select id="graph-page-size"><option>10</option></select>
    <select id="graph-page-number"></select><button id="graph-page-previous"></button><button id="graph-page-next"></button><span id="graph-result-count"></span><span id="graph-page-count"></span></div></section></main>`;
}
(async () => {
    const browser = await chromium.launch({headless:true,args:['--no-sandbox'],...(process.env.CHROMIUM_PATH?{executablePath:process.env.CHROMIUM_PATH}:{})});
    try {
        for (const includeTemplate of [true,false]) {
            const page=await browser.newPage();
            const errors=[];
            page.on('pageerror',e=>errors.push(e.message));
            await page.setContent(fixture(includeTemplate));
            await page.evaluate(stage+submit+`
                const wizard=document.querySelector('#device-wizard'), basic=null, id=0, busy=false;
                function icctShowMessage(e){window.stageError=e.text;}
                window.pendingData=id=>Object.fromEntries(staged.get('graph:'+id)||[]);
                window.openAdd=()=>{document.querySelector('#graph-add-panel').hidden=false;};
            `);
            const select=page.locator('select[name=graph_template_id]');
            await select.selectOption('477');
            await page.getByRole('button',{name:'Add',exact:true}).click();
            assert.equal(await page.locator('#graph-result-count').textContent(),'1–3 of 3 items');
            const row=page.locator('[data-graph-template-id="477"]');
            assert.equal(await row.count(),1);
            assert.equal(await row.locator('[data-graph-name]').textContent(),'Cisco Router - LNMS - Temperature Status');
            assert.equal(await row.locator('[data-graph-draft-badge]').textContent(),'Selected');
            assert.deepEqual(await page.evaluate(()=>window.pendingData('477')),{action:'add_graph_template',__csrf_magic:'test-token',graph_template_id:'477'});
            assert.equal(await page.locator('#graph-add-panel').isVisible(),false);
            await page.evaluate(()=>window.openAdd());
            await select.selectOption('477');
            await page.getByRole('button',{name:'Add',exact:true}).click();
            assert.equal(await row.count(),1);
            await row.locator('summary').click();
            assert.equal(await row.evaluate(r=>r.open),true);
            await row.locator('[data-cancel-graph-draft]').click();
            assert.equal(await row.count(),0);
            assert.deepEqual(await page.evaluate(()=>window.pendingData('477')),{});
            assert.equal(await page.locator('#graph-result-count').textContent(),'1–2 of 2 items');
            assert.equal(await page.evaluate(()=>window.stageError),undefined);
            assert.deepEqual(errors,[]);
            await page.close();
        }
        const page = await browser.newPage();
        await page.setContent(fixture(true) + '<input id="other" value="unsaved">');
        await page.evaluate(stage + submit + `
            const wizard=document.querySelector('#device-wizard'), basic={dataset:{}}, id=101;
            let busy=false;
            window.posts=[];
            function dirty(){return true;}
            function icctShowMessage(e){window.errorText=e.text;}
            function icctToast(e){window.toast=e.text;}
            async function post(data){
                window.posts.push(Object.fromEntries(data));
                if(window.posts.length===1) throw Error('Association failed');
                return {message:'Graph template associated.'};
            }
            async function fetch(url){
                if(url!=='inventory/controllers/device.php?id=101') throw Error(url);
                return new Response('<div id="graph-add-panel"><select name="graph_template_id"><option value="">Select</option></select></div>' +
                    '<div id="graph-accordion-list"><details data-graph-template-id="477"><summary><span class="graph-association-number"></span><span data-graph-name>Temperature</span></summary></details></div>');
            }
            window.stagedCount=()=>staged.size;
        `);
        const select = page.locator('select[name=graph_template_id]');
        await select.selectOption('477');
        await page.locator('button[type=submit]').click();
        assert.equal(await page.evaluate(()=>window.errorText),'Association failed');
        assert.equal(await select.inputValue(),'477');
        await page.locator('form').evaluate(f=>{ f.requestSubmit(); f.requestSubmit(); });
        await page.waitForFunction(()=>window.toast);
        assert.equal(await page.evaluate(()=>window.posts.length),2);
        assert.deepEqual(await page.evaluate(()=>window.posts[1]),{action:'add_graph_template',__csrf_magic:'test-token',graph_template_id:'477'});
        assert.equal(await page.evaluate(()=>window.stagedCount()),0);
        assert.equal(await page.locator('[data-graph-template-id="477"] [data-graph-name]').textContent(),'Temperature');
        assert.equal(await page.locator('[data-graph-draft]').count(),0);
        assert.equal(await page.locator('#other').inputValue(),'unsaved');
        assert.equal(await page.evaluate(()=>window.toast),'Graph template associated.');
        await page.close();
        console.log('PASS: saved device adds immediately, preserves edits and retries safely. New devices retain selections.');
    } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
