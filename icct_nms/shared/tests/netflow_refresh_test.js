'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../protocols/netflow/js/netflow-view.js'), 'utf8');
const slice = (start, end) => source.slice(source.indexOf(start), source.indexOf(end, source.indexOf(start)));
(async () => {
    const statisticsContext = {};
    vm.runInNewContext(slice('    const numeric = ', '    const number = ') +
        slice('    function flowStatistics(', '    function renderFlowStatistics('), statisticsContext);
    const totals = {flows: '100', packets: '200', bytes: '3700'};
    const flow = {first_epoch: '1796741211', last_epoch: '1796741251', packets: '5', bytes: '925'};
    const statistics = statisticsContext.flowStatistics(flow, totals);
    assert.deepEqual({...statistics}, {
        duration: 40, packetsPerSecond: 0.125, bitsPerSecond: 185, bytesPerPacket: 185,
        flowShare: 1, packetShare: 2.5, byteShare: 25,
    });
    const instant = statisticsContext.flowStatistics({...flow, last_epoch: flow.first_epoch}, totals);
    assert.equal(instant.duration, 0);
    assert.equal(instant.packetsPerSecond, null);
    assert.equal(instant.bitsPerSecond, null);
    const unknown = statisticsContext.flowStatistics({...flow, first_epoch: '', bytes: '', packets: '0'}, {flows: 0});
    assert.equal(unknown.duration, null);
    assert.equal(unknown.bytesPerPacket, null);
    assert.equal(unknown.flowShare, null);
    assert.equal(unknown.byteShare, null);
    console.log('PASS: flow statistics use observed duration, exact counters, filtered totals and unavailable rate handling.');

    const queryContext = {URLSearchParams, forms:[{dataset:{deviceId:'7'}}]};
    vm.runInNewContext(slice('    function filterQuery(', '    async function load()'), queryContext);
    const selectedQuery = queryContext.filterQuery(new URLSearchParams('hours=24'));
    assert.equal(selectedQuery.toString(), 'hours=24&id=7');
    const links = {};
    const reportViews = ['hosts','protocols','applications','conversations','overuse'];
    const exportContext = {...queryContext, reportViews, applied:new Map(['records','anomalies',...reportViews].map(view=>[view,new URLSearchParams('hours=24')])),
        section:{querySelector:selector => links[selector] ||= {}}};
    vm.runInNewContext(slice('    function updateInterfaceExports()', '    updateInterfaceExports();\n    section.querySelectorAll'), exportContext);
    exportContext.updateInterfaceExports();
    for (const link of Object.values(links)) {
        const url = new URL(link.href, 'https://cacti.test');
        assert.equal(url.searchParams.get('hours'), '24');
        assert.equal(url.searchParams.has('interface_index'), false);
        assert.equal(url.searchParams.has('interface_direction'), false);
    }
    for (const activeView of ['overview', ...reportViews, 'records', 'anomalies']) {
        let result, requested;
        const status = {};
        const context = {refreshInterval:17000, AbortController, setTimeout, clearTimeout, activeView, page: 2, busy: false, pending: false, feedback: {},
            archivePages: new Map([['overview', 1], ['overuse', 1]]),
            reportPages: new Map([['hosts', {hosts: 2}], ['anomalies', {events: 2}]]),
            applied: new Map([[activeView, new URLSearchParams('hours=24')]]),
            document: {querySelector: () => ({value:'10'})}, section: {querySelector: () => ({querySelector: () => status})},
            filterQuery: q => new URLSearchParams(q), render: data => {result = data;},
            fetch: async url => {requested = new URL(url, 'https://cacti.test');return {ok:true, redirected:false, headers:{get:()=> 'application/json'}, json: async()=>({live_readings:{observed_epoch:123}})};}};
        vm.runInNewContext(slice('    async function load()', '    function applyFilters'), context);
        await context.load();
        assert.equal(requested.searchParams.get('live'), '1', activeView + ' requests current report');
        assert.equal(result.live_readings.observed_epoch, 123);
        if (activeView === 'hosts') {
            assert.equal(requested.searchParams.get('hosts_page'), '2');
            assert.equal(requested.searchParams.has('destinations_page'), false);
        }
        if (activeView === 'anomalies') assert.equal(requested.searchParams.get('events_page'), '2');
        result = undefined;
        context.fetch = async () => {
            context.applied.set(activeView, new URLSearchParams('hours=1'));
            return {ok:true, redirected:false, headers:{get:()=> 'application/json'}, json:async()=>({stale:true})};
        };
        await context.load();
        assert.equal(result, undefined, 'A response for the previous time range must not overwrite the current range');
        context.fetch = async () => {throw new Error('Connection lost');};
        await context.load();
        assert.equal(context.busy, false);
        assert.equal(context.feedback.textContent, 'Connection lost');
        if (activeView === 'overview') assert.match(status.textContent, /Unable to refresh/);
    }
    let calls = 0, timer;
    const listeners = {};
    const context = {section:{hidden:false}, graphPanel:{hidden:true}, document:{hidden:false, addEventListener:(name,fn)=>listeners[name]=fn},
        window:{addEventListener:(name,fn)=>listeners[name]=fn}, busy:false, refreshInterval:17000,
        location:{hash:'#view-netflow'}, load:()=>calls++, setInterval:(fn, ms)=>{assert.equal(ms,17000);timer=fn;}};
    vm.runInNewContext(source.slice(source.indexOf('    const refreshVisible ='), source.lastIndexOf('})();')),context);
    assert.equal(calls,1);timer();assert.equal(calls,2);
    context.section.hidden=true;timer();assert.equal(calls,2);
    context.graphPanel.hidden=false;timer();assert.equal(calls,3);
    context.document.hidden=true;timer();assert.equal(calls,3);
    context.document.hidden=false;listeners.visibilitychange();assert.equal(calls,4);
    context.busy=true;timer();assert.equal(calls,4);
    console.log('PASS: all NetFlow tabs request report timestamps; refresh errors recover; visible readings/graphs refresh at the configured interval and resume after visibility changes.');
})().catch(e=>{console.error(e);process.exitCode=1;});
