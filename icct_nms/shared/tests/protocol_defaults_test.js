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
context.forms.push({elements,closest:()=>ntpPanel,dispatchEvent(){}});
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

// Complete NTP type settings: arrays use checkbox names and address visibility refreshes once loaded.
context.editedProtocols.clear(); context.id=0; ntpPanel.dataset.saved='0';
context.basic.elements.device_type.value='Enabled';
const offset={name:'maximum_offset_ms',type:'number',value:'50',dispatchEvent(){}};
const sourceAddress={name:'server_address',type:'text',value:'',dispatchEvent(){}};
const retention={name:'retention_days',type:'number',value:'30',dispatchEvent(){}};
const boxes=['offset','quality','delay'].map(value=>({name:'graphs[]',type:'checkbox',value,checked:true,dispatchEvent(){}}));
elements.push(offset,sourceAddress,retention,...boxes);
let loaded=0;context.forms[0].dispatchEvent=()=>loaded++;
context.profiles[1].protocol_settings={ntp:{timeout:7,maximum_offset_ms:'125',server_address:'time.example.test',retention_days:90,graphs:['delay']}};
context.apply();
assert.equal(offset.value,'125');assert.equal(sourceAddress.value,'time.example.test');assert.equal(retention.value,'90');
assert.deepEqual(boxes.map(b=>b.checked),[false,false,true]);assert.equal(loaded,1);
console.log('PASS: complete NTP settings, graph checkbox arrays and address synchronization inherit from device types.');

const ntpMethod={name:'ntp_method',type:'select-one',value:'local',dispatchEvent(){}};
elements.push(ntpMethod);
context.profiles[1].protocol_settings.ntp.method='auto';
context.apply();
assert.equal(ntpMethod.value,'udp','Legacy Automatic type defaults must select Direct NTP, not a missing option');

const graphGroups = {name:'graphs', type:'hidden', value:'[]', dispatchEvent(){}};
elements.push(graphGroups);
const netflowFields = ['netflow_destination', 'netflow_destination_port', 'netflow_transport', 'netflow_version']
    .map(name => ({name, type:'text', value:'', dispatchEvent(){}}));
netflowFields.action = {value:'netflow'};
context.forms.push({elements:netflowFields, closest:() => ({id:'protocol-netflow',dataset:{saved:'0'}})});
context.profiles[1].protocol_settings.netflow = {
    collector:'192.0.2.10', port:22777, transport:'tcp', expected_version:10,
};
context.apply();
assert.equal(graphGroups.value,'["delay"]');
assert.deepEqual(netflowFields.map(field => field.value), ['192.0.2.10', '22777', 'tcp', '10']);
console.log('PASS: current NTP graph field and NetFlow connection fields follow the selected Device Type.');
