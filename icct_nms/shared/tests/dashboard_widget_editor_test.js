'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const read = file => fs.readFileSync(path.join(__dirname, '../../dashboard', file), 'utf8');
const template = read('map/templates/map.php');
const controls = template.slice(template.indexOf('<div class="dashboard-toolbar"'), template.indexOf('<div class="dashboard-grid"'))
    .replace(/<\?=.*?\?>/g, '');
const source = read('widgets/js/dashboard.js');
// Isolate the dashboard editor from the map and polling subsystems.
const editor = source.slice(0, source.indexOf('    function move(')) + 'layout(); })();';

(async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        page.setDefaultTimeout(3000);
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        let stored = { selected: 0, dashboards: [
            { name: 'Original', widgets: ['topology', 'birds'] },
            { name: 'Operations', widgets: ['topology', 'ports'] },
        ] };
        let reject = false;
        await page.route('**/*', async route => {
            const request = route.request();
            if (request.method() === 'POST') {
                if (reject) return route.fulfill({ status: 403 });
                const form = await new Response(request.postDataBuffer(), { headers: request.headers() }).formData();
                stored = JSON.parse(form.get('dashboard_preferences'));
                return route.fulfill({ json: stored });
            }
            if (!request.isNavigationRequest()) return route.abort();
            return route.fulfill({ contentType: 'text/html', body: `
                <base href="/cacti/plugins/icct_nms/">
                ${controls}<form id="dashboardToken"></form>
                <div class="dashboard-grid"><div id="dashboardWidgets"></div><div id="dashboardExtraWidgets"></div>
                <div data-widget="birds">Birds</div><div data-widget="ports">Ports</div></div>
                <script id="dashboardData" type="application/json">${JSON.stringify({preferences: stored, site_id: 0})}</script>
                <script>const icctSeverityColors = {}; ${editor}</script>` });
        });
        await page.goto('http://vm.test/cacti/plugins/icct_nms/dashboard/controllers/topology.php');
        const choice = key => page.locator('.dashboard-widget-choice > input[value="' + key + '"]');
        const save = async () => {
            await page.click('#dashboardWidgetSave');
            await page.waitForSelector('#dashboardWidgetEditor', {state: 'hidden'});
        };
        await page.selectOption('#dashboardSelect', '1');
        await page.click('#dashboardAddWidget');
        assert.equal(await choice('ports').isChecked(), true, 'must edit the selected dashboard');
        await choice('ports').uncheck();
        await choice('birds').check();
        reject = true;
        await page.click('#dashboardWidgetSave');
        await page.waitForSelector('#dashboardWidgetError');
        assert.deepEqual(stored.dashboards[1].widgets, ['topology', 'ports']);
        reject = false;
        await save();
        await page.reload();
        assert.equal(await page.locator('[data-widget="ports"]').isHidden(), true);
        assert.equal(await page.locator('[data-widget="birds"]').isHidden(), false);
        await page.click('#dashboardAdd');
        await page.fill('#dashboardWidgetName', 'New');
        await save();
        await page.click('#dashboardAddWidget');
        await choice('birds').uncheck();
        await choice('ports').check();
        await save();
        assert.deepEqual(stored.dashboards.map(d => d.widgets), [
            ['topology', 'birds'], ['topology', 'birds'], ['topology', 'alarms', 'ports'],
        ]);
        // The first-run dashboard returned by PHP has no name or views yet.
        stored = { selected: 0, dashboards: [{ widgets: ['topology', 'birds'] }] };
        await page.reload();
        await page.click('#dashboardAddWidget');
        await choice('birds').uncheck();
        await choice('ports').check();
        await save();
        assert.equal(stored.dashboards[0].name, 'Untitled dashboard');
        assert.deepEqual(stored.dashboards[0].widgets, ['topology', 'ports']);
        assert.deepEqual(errors, []);
        console.log('PASS dashboard widget switch, rejection, retry, reload and create');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
