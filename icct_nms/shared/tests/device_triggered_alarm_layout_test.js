// Static layout regression plus optional browser checks.
// For geometry checks: CHROMIUM_PATH=/path/to/chromium node shared/tests/device_triggered_alarm_layout_test.js
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const css = fs.readFileSync(path.join(__dirname,'../css/inventory.css'),'utf8');
const layout = fs.readFileSync(path.join(__dirname,'../../inventory/css/device-triggered-alarms.css'),'utf8');
const template = fs.readFileSync(path.join(__dirname,'../../inventory/templates/device_view.php'),'utf8');
assert.match(template, /device-triggered-alarms\.css/);
assert.match(template, /class="site-table-wrap device-triggered-alarm-table"/);
assert.match(layout, /#view-fcaps:not\(\[hidden\]\)/);
assert.match(layout, /height: 100dvh;/);
assert.match(layout, /\.device-alarm-pagination \{\s*margin: 0;\s*flex-shrink: 0;/);
assert.match(layout, /flex: 1 1 0;\s*min-height: 0;\s*overflow: auto !important;/);
assert.match(layout, /thead th \{\s*position: sticky;/);
console.log('PASS: scoped full-height alarm layout CSS and template.');
if (!process.env.CHROMIUM_PATH) {
    console.log('SKIP: browser geometry checks (set CHROMIUM_PATH to a working Chromium binary).');
    process.exit(0);
}
const { chromium } = require('playwright');
const sharedTablesCss = fs.readFileSync(path.join(__dirname,'../css/tables.css'),'utf8');
const row = i => '<tr><td>GigabitEthernet1/0/'+i+' link status</td><td>Minor</td><td>Port</td><td>Active</td><td>18-12-2026 11:56:10</td><td>18-12-2026 11:56:15</td><td>1</td></tr>';
const html = n => `<!doctype html><html><head><style>${css}\n${sharedTablesCss}\n${layout}</style></head>
<body class="icct-inventory" style="--app-header-height:48px"><header class="topbar">Header</header>
<main class="workspace"><section class="device-panel"><div class="device-view">
<header class="device-view-header"><div class="device-view-identity"><h1>Cisco Switch</h1><span>172.16.1.1</span></div><div>Packet Loss · Cacti Response Time · System Uptime</div></header>
<nav class="device-view-tabs"><a>Device Details</a><a>Graphs</a><a>Diagnostic readings</a><a>Interfaces/Ports</a><a class="current">Alarms</a><a>Syslog</a></nav>
<section id="view-details" data-device-view-panel hidden><h2>Device details</h2></section>
<section id="view-fcaps" data-device-view-panel><h2>Alarms</h2><nav class="device-view-tabs"><a>Alarm Settings</a><a class="current">Triggered Alarms</a><a>Current Readings</a></nav>
<h3>Triggered alarms for this device</h3><p class="device-alarm-refresh-status">Updates every 60 seconds while this tab is open.</p>
<div class="device-alarm-filters">${['Severity','Status','Event source'].map(x=>'<label class="field"><span class="field-label">'+x+'</span><select><option>All</option></select></label>').join('')}<label class="field device-alarm-search-field"><span class="field-label">Search</span><input placeholder="Search triggered alarms"></label><button class="button" disabled>Clear filters</button></div>
<div class="site-table-wrap device-triggered-alarm-table"><table class="site-table" id="device-triggered-alarms" data-device-alarm-list><thead><tr>${['Alarm','Severity','Event source','Status','First occurred','Last observed','Count'].map(x=>'<th>'+x+'</th>').join('')}</tr></thead><tbody>${Array.from({length:n},(_,i)=>row(i+1)).join('')}</tbody></table></div>
<div class="inventory-pagination device-alarm-pagination"><label>Items per page: <select><option>All</option></select></label><span>${n} items</span></div></section>
</div></section></main></body></html>`;
(async()=>{
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH || '/usr/bin/chromium',args:['--no-sandbox']});
    try {
        const page=await browser.newPage({viewport:{width:1920,height:1000}});
        const measure=()=>page.evaluate(()=>{
            const panel=document.querySelector('.device-panel'), view=document.querySelector('#view-fcaps'), tableWrap=document.querySelector('.device-triggered-alarm-table'), pager=document.querySelector('.device-alarm-pagination');
            const rect=el=>el.getBoundingClientRect().toJSON();
            return {panel:rect(panel),view:rect(view),wrap:rect(tableWrap),pager:rect(pager),scrollHeight:tableWrap.scrollHeight,clientHeight:tableWrap.clientHeight,docHeight:document.documentElement.scrollHeight,viewDisplay:getComputedStyle(view).display};
        });
        for (const viewport of [{width:1920,height:1000},{width:1366,height:768}]) {
            await page.setViewportSize(viewport);
            await page.setContent(html(6));
            let m=await measure();
            assert.ok(Math.abs(m.panel.bottom-m.pager.bottom-24)<=2, JSON.stringify(m));
            assert.ok(Math.abs(viewport.height-m.panel.bottom-12)<=2, JSON.stringify(m));
            assert.ok(m.wrap.bottom<=m.pager.top+1);
            await page.setContent(html(100));
            m=await measure();
            assert.ok(m.scrollHeight>m.clientHeight);
            assert.ok(Math.abs(m.panel.bottom-m.pager.bottom-24)<=2, JSON.stringify(m));
            await page.locator('.device-triggered-alarm-table').evaluate(el=>el.scrollTop=el.scrollHeight);
            assert.ok(await page.locator('.device-triggered-alarm-table').evaluate(el=>el.scrollTop)>0);
            assert.equal(await page.locator('#device-triggered-alarms th').first().evaluate(el=>getComputedStyle(el).position),'sticky');
            await page.locator('#view-fcaps').evaluate(el=>el.hidden=true);
            await page.locator('#view-details').evaluate(el=>el.hidden=false);
            assert.equal((await measure()).viewDisplay,'none');
        }
        await page.setViewportSize({width:700,height:600});
        await page.setContent(html(100));
        const m=await measure();
        assert.ok(m.docHeight>600);
        assert.ok(m.pager.top>=m.wrap.bottom-1);
        assert.ok(m.scrollHeight<=m.clientHeight+1);
        console.log('PASS: full-height pager, scrolling rows, compact layout and hidden-tab isolation.');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
