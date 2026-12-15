// Optional browser regression test: npm install playwright; set CHROMIUM_PATH if needed.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');
const markup = fs.readFileSync(path.join(__dirname, '../../graphs/templates/graphs.php'), 'utf8');
const wizard = fs.readFileSync(path.join(__dirname, '../../inventory/js/wizard.js'), 'utf8');
const template = markup.match(/<template id="graph-draft-row">[\s\S]*?<\/template>/)[0];
const start = wizard.indexOf('    const staged = new Map();');
const end = wizard.indexOf('    const protocolChanges =', start);
const source = wizard.slice(start, end);
function saved(id, name) {
    return `<details class="graph-association" data-graph-template-id="${id}"><summary>
        <span class="graph-association-name"><span class="graph-association-number"></span><span data-graph-name>${name}</span></span>
        <span class="graph-badges"><span class="graph-badge">System Defined</span></span>
        <form data-remove-graph-template><button type="button">Remove</button></form>
        </summary><div class="graph-association-content"><h3>${name}</h3></div></details>`;
}
(async () => {
    const browser = await chromium.launch({
        headless:true, ...(process.env.CHROMIUM_PATH ? {executablePath:process.env.CHROMIUM_PATH} : {}),
        args:['--no-sandbox'],
    });
    try {
        const page = await browser.newPage();
        await page.setContent(`<div class="graph-search-bar"><input id="graph-search"></div>
            <div id="graph-accordion-list">${saved(1,'Device - Uptime')}${saved(2,'Device - Polling Time')}</div>
            ${template}<p id="graph-list-empty"></p><div class="graph-pagination">
            <select id="graph-page-size"><option>10</option><option>2</option></select>
            <select id="graph-page-number"></select><button id="graph-page-previous"></button><button id="graph-page-next"></button>
            <span id="graph-result-count"></span><span id="graph-page-count"></span></div>`);
        await page.evaluate(source + `
            window.addDraft = (id,name) => {const d=new FormData();d.set('action','add_graph_template');staged.set('graph:'+id,d);showGraphDraft(id,name);renderGraphs();};
            window.hasDraft = id => staged.has('graph:'+id);
            window.saveDraft = id => {clearGraphDraft(id,true);staged.delete('graph:'+id);renderGraphs();};
        `);
        await page.evaluate(() => {
            window.addDraft('3','Cisco Router - Voltage Status');
            window.addDraft('4','Cisco Router - Fan Status');
            window.addDraft('4','Cisco Router - Fan Status');
        });
        assert.equal(await page.locator('#graph-accordion-list > details.graph-association').count(),4);
        assert.deepEqual(await page.locator('.graph-association-number').allTextContents(),['1)','2)','3)','4)']);
        assert.equal(await page.locator('#graph-result-count').textContent(),'1–4 of 4 items');
        const fan=page.locator('[data-graph-template-id="4"]');
        await fan.locator('summary').click();
        assert.equal(await fan.evaluate(row=>row.open),true);
        assert.ok((await fan.textContent()).includes('when you create the device'));
        await fan.locator('[data-cancel-graph-draft]').click();
        assert.equal(await fan.count(),0);
        assert.equal(await page.evaluate(()=>window.hasDraft('4')),false);
        // Adding missing instances to a previously saved template does not create a second row.
        await page.evaluate(()=>window.addDraft('1','Device - Uptime'));
        assert.equal(await page.locator('[data-graph-template-id="1"]').count(),1);
        assert.equal(await page.locator('[data-graph-template-id="1"] [data-remove-graph-template]').isVisible(),false);
        await page.locator('[data-graph-template-id="1"] [data-cancel-graph-draft]').click();
        assert.equal(await page.locator('[data-graph-template-id="1"] [data-remove-graph-template]').isVisible(),true);
        // Search and pagination continue to work with pending rows.
        await page.locator('#graph-search').fill('Voltage');
        assert.equal(await page.locator('#graph-result-count').textContent(),'1–1 of 1 items');
        await page.locator('#graph-search').fill('');
        await page.locator('#graph-page-size').selectOption('2');
        await page.locator('#graph-page-next').click();
        assert.equal(await page.locator('#graph-result-count').textContent(),'3–3 of 3 items');
        await page.evaluate(()=>window.saveDraft('3'));
        assert.equal(await page.locator('[data-graph-template-id="3"] [data-graph-draft-badge]').textContent(),'Saved');
        assert.equal(await page.locator('[data-graph-template-id="3"] [data-cancel-graph-draft]').count(),0);
        console.log('PASS: uniform draft accordion, numbering, expand, cancel, duplicate prevention, search, pagination and saved state.');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
