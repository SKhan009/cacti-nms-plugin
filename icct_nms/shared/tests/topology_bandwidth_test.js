'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright');
const source = fs.readFileSync(__dirname + '/../../dashboard/topology/js/topology-view.js', 'utf8');

(async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({ locale: 'en-US' });
        await page.setContent('<button id="anchor"></button><div id="surface"></div>');
        await page.addScriptTag({ content: `
            const editing = false, devices = [{id: 83, name: 'Core'}, {id: 47, name: 'Edge'}];
            window.icctRefreshMs = 30000;
            ${source.slice(source.indexOf('    function el('), source.indexOf('    function updateDeviceStatus'))}
            ${source.slice(source.indexOf('    const linkTip ='), source.indexOf('    // Place preset symbols'))}
        ` });
        const result = await page.evaluate(async () => {
            const now = Date.UTC(2026, 0, 1);
            const source = { available: true, port: 'xe-0/0/4', in_bps: 0, out_bps: 1200000,
                interval_seconds: 60, sample_ended: now / 1000 - 10 };
            const target = { available: true, port: 'bond7', in_bps: 8300, out_bps: 9400,
                interval_seconds: 300, sample_ended: now / 1000 - 15 };
            const delays = [], requests = [];
            let next;
            const snapshot = (refresh) => new Promise(resolve => {
                window.setTimeout = (fn, delay) => {
                    delays.push(delay);
                    next = fn;
                    resolve(linkTip.innerText);
                };
                refresh();
            });
            let readings = [source, target];
            window.fetch = async url => {
                requests.push(url);
                return new Response(JSON.stringify({ readings }), {headers: {Date: new Date(now).toUTCString()}});
            };
            const both = await snapshot(() => showLink({source:83, target:47, id:'link'}, document.getElementById('anchor')));
            readings = [{available:false}, target];
            const one = await snapshot(next);
            readings = [{...source, measurement_state:'previous'}];
            const previous = await snapshot(next);
            readings = [{available:false}, {device_only:true}];
            const empty = await snapshot(next);
            return { both, one, previous, empty, delays, requests };
        });
        assert.match(result.both, /Core · xe-0\/0\/4 total\s+In 0 bps · Out 1.2 Mbps/);
        assert.match(result.one, /Edge · bond7 total\s+In 8.3 Kbps · Out 9.4 Kbps/);
        assert.doesNotMatch(result.one, /Core/);
        assert.match(result.previous, /Last complete interval/);
        assert.equal(result.empty, 'Bandwidth unavailable');
        assert.deepEqual(result.delays, [50000, 285000, 30000, 30000]);
        assert(result.requests.every(url => url.endsWith('link_source=83&link_target=47&link_id=link')));
        console.log('PASS dynamic topology endpoints, mixed polling intervals, rollover and unmapped ports');
    } finally { await browser.close(); }
})().catch(error => {console.error(error);process.exitCode=1;});
