'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const file = fs.readFileSync(path.join(__dirname, '../../alarms/js/alarms.js'), 'utf8');
const body = file.slice(file.indexOf('    function eventSources()'), file.indexOf('    function filterDeviceOptions()'));
const all = { value: '' };
const select = { value: '', options: [all], replaceChildren(...options) { this.options = options; } };
const ctx = vm.createContext({
    controls: { source: select }, selectedDevices: new Set(),
    rows: [{host_id: 1, source: 'CDP'}, {host_id: 1, source: 'CDP'},
        {host_id: 2, source: 'LLDP'}, {host_id: 2, source: 'Syslog'},
        {host_id: 2, source: 'Vendor-defined protocol'}, {host_id: 2, source: ''}],
    Option: function(text, value) { this.text = text; this.value = value; }
});
vm.runInContext(body, ctx);
const values = () => select.options.map(o => o.value);
ctx.eventSources();
assert.deepEqual(Array.from(values()), ['', 'CDP', 'LLDP', 'Syslog', 'Vendor-defined protocol']);
select.value = 'Syslog';
ctx.eventSources();
assert.equal(select.value, 'Syslog');
ctx.selectedDevices.add('1');
ctx.eventSources();
assert.deepEqual(Array.from(values()), ['', 'CDP']);
assert.equal(select.value, '');
ctx.rows = [];
ctx.eventSources();
assert.deepEqual(Array.from(values()), ['']);
console.log('PASS: actual alarm sources, deduplication, device scope, refresh and stale selection.');
