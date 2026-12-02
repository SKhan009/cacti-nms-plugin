'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../ports/js/ports.js'), 'utf8');
const start = source.indexOf('    function presetRows(count)');
const end = source.indexOf('    function render()', start);
const context = {observation:{ports:[]}, settings:{ports:{}}, firstSlot:1, pageSize:64};
vm.createContext(context);
vm.runInContext(source.slice(start,end), context);
let rows = context.presetRows(12);
assert.equal(rows.length,12);
assert.equal(rows[0].key,'slot:1');
assert.equal(rows[11].key,'slot:12');
assert.equal(rows[0].displayName,'Awaiting discovery');
assert.equal(context.presetRows(0).length,0);
context.observation.ports=[{key:'101:Gi1/0/1',index:101,name:'Gi1/0/1',panel_port:1}];
rows=context.presetRows(12);
assert.equal(rows.length,12);
assert.equal(rows[0].displayName,'Gi1/0/1');
assert.equal(rows[0].key,'slot:1');
context.firstSlot=65;
assert.equal(context.presetRows(128)[0].key,'slot:65');
assert.equal(context.presetRows(12)[0].key,'slot:1');
// Exercise the refresh merge against a newly discovered port and an unsaved device edit.
const mergeStart=source.indexOf('            if (payload.settings &&');
const mergeEnd=source.indexOf("            document.querySelector('#port-error')",mergeStart);
Object.assign(context,{payload:{settings:{enabled:true,ports:{101:{oper_severity:'Critical'},102:{oper_severity:'Major'}}}},
    editedPorts:new Set(['101']),settings:{ports:{101:{oper_severity:'Minor'}}},
    enabled:{checked:false},monitoringEdited:true,sync(){}});
vm.runInContext(source.slice(mergeStart,mergeEnd),context);
assert.equal(context.settings.ports[101].oper_severity,'Minor');
assert.equal(context.settings.ports[102].oper_severity,'Major');
assert.equal(context.enabled.checked,false);
console.log('PASS: manual port rows, discovered names, pagination and severity refresh preserving edits.');
