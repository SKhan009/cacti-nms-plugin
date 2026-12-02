'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../inventory/js/wizard.js'), 'utf8');
const start = source.indexOf('        const applyTypeProtocols =');
const end = source.indexOf("        basic.elements.device_type.addEventListener('change', applyTypeProtocols);", start);
assert(start > 0 && end > start);
const panels = new Map(['snmp', 'ssh', 'ntp'].map(key => {
    const toggle = { checked: true, changes: 0, dispatchEvent() { this.changes++; } };
    return ['protocol-' + key, { id:'protocol-'+key, hidden:true, toggle, querySelector:()=>toggle }];
}));
const context = {
    profiles:[{name:'Disabled',category_id:1, protocols:['ssh'],configured_protocols:['snmp','ssh','ntp']},
        {name:'Enabled',category_id:1,protocols:['snmp'],configured_protocols:['snmp']}],
    basic:{elements:{device_type:{value:'Disabled'},category_id:{value:'1'}}},
    basicDefaults:[], template:null, id:0, suggested:new Set(), startingPanels:new Set(),
    protocolInitial:new Map([...panels].map(([id])=>[id,{hidden:true,enabled:true}])),
    suggestedStates:new Map(), previousFields:new Map(), editedProtocols:new Set(), networkProtocols:['ntp'], forms:[],
    document:{getElementById:id=>panels.get(id)}, Event:class Event {},
};
vm.createContext(context);
vm.runInContext(source.slice(start,end)+'\n globalThis.apply = applyTypeProtocols;', context);
context.apply();
assert.equal(panels.get('protocol-snmp').hidden,false);
assert.equal(panels.get('protocol-snmp').toggle.checked,false, 'Disabled preset stays visible and off');
assert.equal(panels.get('protocol-ssh').toggle.checked,true);
assert.equal(panels.get('protocol-ntp').toggle.checked,true, 'Network extra explicitly overrides disabled default');
context.basic.elements.device_type.value = 'Enabled';
context.apply();
assert.equal(panels.get('protocol-snmp').toggle.checked,true, 'Changing type restores enabled state');
assert.equal(panels.get('protocol-ssh').hidden,true, 'Prior type-only panel removed');
assert.equal(panels.get('protocol-ntp').hidden,false, 'Network extra survives type changes');
console.log('PASS: preset switches, configured disabled panels, type changes and network overrides.');

// A disabled device with no assignment should load type settings without changing its switch.
const ntpPanel = panels.get('protocol-ntp');
ntpPanel.dataset = { saved:'0', enabled:'0' };
ntpPanel.toggle.checked = false;
const timeout = {name:'timeout',type:'number',value:'3',dispatchEvent(){}};
const elements = [timeout]; elements.action = {value:'ntp'};
context.forms.push({elements,closest:()=>ntpPanel});
context.profiles[1].protocol_settings = {ntp:{timeout:5}};
context.id = 7;
context.apply(false, true);
assert.equal(timeout.value,'5');
assert.equal(ntpPanel.toggle.checked,false, 'Reload must preserve the saved disabled state');
ntpPanel.dataset.saved = '1'; timeout.value = '9';
context.apply(false, true);
assert.equal(timeout.value,'9', 'Saved device settings must remain independent of type defaults');
console.log('PASS: reload of disabled defaults preserves per-device state and saved assignments.');

// Opening an existing device fills missing protocols without resetting its saved switch.
context.protocolInitial.set('protocol-snmp', {hidden:false, enabled:false});
panels.get('protocol-snmp').hidden = false;
panels.get('protocol-snmp').toggle.checked = false;
context.profiles[1].protocols = ['snmp', 'ntp'];
context.profiles[1].configured_protocols = ['snmp', 'ntp'];
ntpPanel.hidden = true;
context.apply(false);
assert.equal(panels.get('protocol-snmp').toggle.checked, false, 'Device-specific disabled state wins');
assert.equal(ntpPanel.hidden, false, 'Missing type protocol appears automatically');
assert.equal(timeout.value, '9', 'Existing device settings are preserved during automatic application');

// A manual edit in the current draft also wins over a subsequent type selection.
ntpPanel.dataset.saved = '0';
ntpPanel.toggle.checked = false;
timeout.value = '12';
context.editedProtocols.add('protocol-ntp');
context.basic.elements.device_type.value = 'Disabled';
context.apply();
assert.equal(ntpPanel.hidden, false, 'Manually configured protocol remains present');
assert.equal(ntpPanel.toggle.checked, false, 'Manual disable is retained across type changes');
assert.equal(timeout.value, '12', 'Manual settings are retained across type changes');
console.log('PASS: automatic missing defaults, saved switches and manual protocol overrides.');
