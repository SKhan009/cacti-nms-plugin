const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require('node:path').join(__dirname, '../../shared/js/inventory.js'), 'utf8');
const state = {figure:{}, version:0, endpoint:new URL('https://cacti.test/?local_graph_id=1'), status:{}, image:{}};
const active = new Map([[state.figure, state]]);
const timers = new Set();
const context = {
    active, AbortController, URLSearchParams, window:{icctRefreshMs:17000},
    document:{querySelector:()=>null}, interval:{value:'10'}, windowSelect:{value:'60'},
    setTimeout(fn, ms) {
        const timer = {fn,ms};
        timers.add(timer);
        return timer;
    },
    clearTimeout: timer => timers.delete(timer),
    fetch: async () => { throw new Error('Connection failed'); },
};
vm.runInNewContext(source.slice(source.indexOf('    function cancel(state)'), source.indexOf('    function stop(figure)')) +
    source.slice(source.indexOf('    async function refresh(state)'), source.indexOf('    stopButton.addEventListener')), context);
(async () => {
    await context.refresh(state);
    assert.match(state.status.textContent, /Retrying/);
    assert.equal(timers.size, 1);
    assert.equal(state.timer.ms, 10000);
    context.fetch = async () => ({ok:true,json:async()=>({image_format:'png',data:'AAAA'})});
    await state.timer.fn();
    assert.equal(state.image.src, 'data:image/png;base64,AAAA');
    assert.equal(timers.size, 1);
    context.fetch = (_, options) => new Promise((resolve, reject) =>
        options.signal.addEventListener('abort', () => reject(new Error('Aborted'))));
    const pending = state.timer.fn();
    assert.equal([...timers][0].ms, 17000);
    context.cancel(state);
    active.delete(state.figure);
    await pending;
    assert.equal(timers.size, 0);
    console.log('PASS: real-time retry, recovery and cancellation during a pending request.');
})().catch(error => {console.error(error);process.exitCode=1;});
