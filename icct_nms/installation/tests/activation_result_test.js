'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const script = fs.readFileSync(path.join(__dirname, '../js/activation_result.js'), 'utf8');
const id = 'a'.repeat(32);
async function test(status, expected, full = true, verified = true) {
    const message = {dataset: {}, textContent: 'pending'};
    const panel = {dataset: {icctActivation: id, endpoint: 'local'}, isConnected: true,
        querySelector: () => message};
    const state = {available:true, media_available:true, https_activation: full, job: {id, verified_setup:verified, action: 'activate', status, steps: ['specific error']}};
    let timer;
    vm.runInNewContext(script, {document: {querySelector: () => panel},
        fetch: async () => ({ok: true, json: async () => state}),
        window: {setTimeout: fn => { timer = fn; }}});
    await new Promise(resolve => setImmediate(resolve));
    assert.match(message.textContent, expected);
    if (status === 'running') {
        assert.equal(typeof timer, 'function');
        state.job.status = 'complete';
        await timer();
        assert.match(message.textContent, /^Installation successful/);
    }
}
(async () => {
    await test('complete', /^Installation successful. All done/);
    await test('complete', /Installation failed.*not verified/, true, false);
    await test('failed', /Installation failed.*specific error/);
    await test('complete', /Installation failed.*not verified/, false);
    await test('running', /^pending$/);
    console.log('Activation result checks passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
