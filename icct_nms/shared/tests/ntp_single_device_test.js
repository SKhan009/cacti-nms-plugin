'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../inventory/js/wizard.js'), 'utf8');
const start = source.indexOf('    if (!id) {\n        for (const [name, state] of protocolInitial)');
const end = source.indexOf('    const staged =', start);
const changeStart = source.indexOf('    const protocolChanges =', end);
const changeEnd = source.indexOf('    const dirtyForms =', changeStart);
assert(start > 0 && end > start && changeEnd > changeStart);
function scenario(id) {
    const panels = {
        'protocol-snmp': { hidden:true, dataset:{saved:'1'}, querySelector:()=>({checked:true}) },
        'protocol-ntp': { hidden:false, dataset:{saved:'0'}, querySelector:()=>({checked:true}) },
    };
    const context = {id, protocolInitial:new Map([
        ['protocol-snmp',{hidden:false,enabled:true}],
        ['protocol-ntp',{hidden:true,enabled:true}],
    ]),document:{getElementById:n=>panels[n]}};
    vm.createContext(context);
    vm.runInContext(source.slice(start,end)+source.slice(changeStart,changeEnd)+'\nthis.changes = protocolChanges();',context);
    return context.changes.map(([name,state])=>({name,previouslyHidden:state.hidden}));
}
assert.deepEqual(Array.from(scenario(0),x=>x.name),['protocol-ntp'],
    'An NTP-only draft must not send removal of the default SNMP panel after host creation');
assert.deepEqual(Array.from(scenario(98),x=>x.name),['protocol-snmp','protocol-ntp'],
    'Removing an actually saved protocol must still be persisted');
console.log('PASS: NTP-only creation skips suggested SNMP removal; existing protocol removal remains supported.');
