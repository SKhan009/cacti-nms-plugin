'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../protocols/netflow/js/netflow-view.js'), 'utf8');
const slice = (start, end) => source.slice(source.indexOf(start), source.indexOf(end, source.indexOf(start)));
(async () => {
    for (const activeView of ['overview', 'breakdown', 'records', 'anomalies']) {
        let result, requested;
        const status = {};
        const context = {activeView, page: 2, busy: false, pending: false, feedback: {},
            applied: new Map([[activeView, new URLSearchParams('hours=24')]]),
            document: {querySelector: () => ({value:'10'})}, section: {querySelector: () => status},
            filterQuery: q => new URLSearchParams(q), render: data => {result = data;},
            fetch: async url => {requested = new URL(url, 'https://cacti.test');return {ok:true, redirected:false, headers:{get:()=> 'application/json'}, json: async()=>({live_readings:{observed_epoch:123}})};}};
        vm.runInNewContext(slice('    async function load()', '    function showCustomDates'), context);
        await context.load();
        assert.equal(requested.searchParams.get('live'), '1', activeView + ' requests current report');
        assert.equal(result.live_readings.observed_epoch, 123);
        context.fetch = async () => {throw new Error('Connection lost');};
        await context.load();
        assert.equal(context.busy, false);
        assert.equal(context.feedback.textContent, 'Connection lost');
        if (activeView === 'overview') assert.match(status.textContent, /Unable to refresh/);
    }
    let calls = 0, timer;
    const listeners = {};
    const context = {section:{hidden:false}, graphPanel:{hidden:true}, document:{hidden:false, addEventListener:(name,fn)=>listeners[name]=fn},
        window:{addEventListener:(name,fn)=>listeners[name]=fn}, busy:false, refreshInterval:30000,
        location:{hash:'#view-netflow'}, load:()=>calls++, setInterval:(fn, ms)=>{assert.equal(ms,30000);timer=fn;}};
    vm.runInNewContext(source.slice(source.indexOf('    const refreshVisible ='), source.lastIndexOf('})();')),context);
    assert.equal(calls,1);timer();assert.equal(calls,2);
    context.section.hidden=true;timer();assert.equal(calls,2);
    context.graphPanel.hidden=false;timer();assert.equal(calls,3);
    context.document.hidden=true;timer();assert.equal(calls,3);
    context.document.hidden=false;listeners.visibilitychange();assert.equal(calls,4);
    context.busy=true;timer();assert.equal(calls,4);
    console.log('PASS: all NetFlow tabs request report timestamps; refresh errors recover; visible readings/graphs refresh every 30 seconds and resume after visibility changes.');
})().catch(e=>{console.error(e);process.exitCode=1;});
