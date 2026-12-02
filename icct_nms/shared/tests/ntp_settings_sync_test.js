'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const field=(value='')=>({value,disabled:false,readOnly:false,events:{},addEventListener(n,fn){this.events[n]=fn;},setCustomValidity(){}});
const controls={ntp_method:field('udp'),server_address:field(''),server_port:field('123'),expected_source:field(''),maximum_offset_ms:field('100'),maximum_delay_ms:field('50'),alarm_unsynchronized:field('1'),retention_days:field('30'),ntp_source_addressing:field('dhcp')};
const form={elements:{namedItem:n=>controls[n]},events:{},querySelector:()=>null,addEventListener(n,fn){this.events[n]=fn;}};
controls.ntp_method.form=form;
const addressing={events:{},querySelector:()=>controls.ntp_source_addressing,addEventListener(n,fn){this.events[n]=fn;}};
const group=(methods,input,attrs=[])=>({dataset:{ntpMethods:methods},hidden:false,hasAttribute:n=>attrs.includes(n),querySelectorAll:()=>[input]});
const server=group('auto udp',controls.server_address,['data-ntp-static-source']);
const port=group('auto udp',controls.server_port);
const expected=group('local ssh',controls.expected_source,['data-ntp-static-source']);
const graphs=['offset','quality','delay'].map(value=>({value,checked:true}));
const picker=field();
const advanced={open:false,contains:target=>target===controls.retention_days};
const endpoint=field('192.0.2.5');
const detected=['udp','local','ssh'].map(method=>Object.assign(field(method==='local'?'192.0.2.123':method==='ssh'?'192.0.2.124':''),{dataset:{ntpDetected:method}}));
const detectedGroups=detected.map(input=>group(input.dataset.ntpDetected,input,['data-ntp-device-source']));
const settings={dataset:{cactiAddress:'10.0.2.15',deviceAddress:'192.0.2.5'},querySelector:s=>s==='[data-ntp-advanced]'?advanced:s==='[data-ntp-addressing]'?addressing:s==='[data-ntp-preset-picker]'?picker:controls[s.match(/name="([^"]+)"/)?.[1]],querySelectorAll:s=>s==='[data-ntp-methods]'?[server,port,expected,...detectedGroups]:s==='[data-ntp-detected]'?detected:graphs};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../protocols/ntp/js/settings.js'),'utf8'),{document:{querySelector:()=>endpoint,querySelectorAll:()=>[settings],getElementById:()=>null}});
assert.equal(server.hidden,true);assert.equal(port.hidden,false);assert.equal(controls.server_address.disabled,true,'Automatic device address must not post a stale explicit server');
controls.server_address.value='time.example.test';controls.retention_days.value='90';form.events['ntp-settings-loaded']();
assert.equal(controls.ntp_source_addressing.value,'static');assert.equal(controls.server_address.disabled,false,'Type source address must become editable and submitted');
controls.ntp_method.value='local';controls.ntp_method.events.change();
assert.equal(server.hidden,true,'Local chrony must hide unused UDP fields');assert.equal(port.hidden,true);assert.equal(controls.server_address.disabled,true);assert.equal(controls.server_port.disabled,true);
assert.equal(controls.ntp_source_addressing.value,'static','Changing method must retain the chosen addressing mode');
controls.ntp_method.value='udp';controls.server_address.value='';controls.ntp_method.events.change();
assert.equal(controls.server_address.value,'10.0.2.15','Static must prefill the Cacti server address');
controls.server_address.value='192.0.2.123';addressing.events.change();
assert.equal(controls.server_address.value,'192.0.2.123','Autofill must preserve an operator address');
controls.ntp_source_addressing.value='dhcp';addressing.events.change();
assert.equal(controls.server_address.disabled,true,'DHCP must not submit a static address');
controls.expected_source.value='192.0.2.10';controls.ntp_method.value='ssh';form.events['ntp-settings-loaded']();
assert.equal(expected.hidden,false,'Inherited chrony source must remain editable');
assert.equal(picker.events.change,undefined,'Removed preset picker must not have a handler');
controls.ntp_source_addressing.value='dhcp';
for (const method of ['udp','local','ssh']) {
 controls.ntp_method.value=method;controls.ntp_method.events.change();
 detectedGroups.forEach((g,i)=>assert.equal(g.hidden,detected[i].dataset.ntpDetected!==method));
 assert.ok(detected.every(input=>input.readOnly));
}
endpoint.value='192.0.2.6';endpoint.events.input();
assert.equal(detected[0].value,'192.0.2.6');
assert.equal(detected[2].value,'','Remote source must not follow a changed device endpoint');
assert.equal(detected[1].value,'192.0.2.123','Local collector source is independent of device endpoint');
console.log('PASS: DHCP method switching and endpoint updates.');
console.log('PASS: shared field visibility, Static server autofill, address preservation and inherited settings.');

// Exercise the old global copier against saved and inherited NTP values.
const inventory=fs.readFileSync(path.join(__dirname,'../js/inventory.js'),'utf8');
const start=inventory.indexOf('    const copyDefaults = (protocol, switching = false) => {');
const end=inventory.indexOf('    for (const protocol of Object.keys(defaults)) {',start);
const savedLimit={name:'maximum_offset_ms',type:'number',value:'100'};
const legacy={newDevice:false,defaults:{ntp:{maximum_offset_ms:50}},overrides:{ntp:[]},inheritance:{},dirty:new Map(),copied:new Set(),discoveryPresets:new Set(),previousVariants:new Map(),sectionFor:()=>({dataset:{saved:'1'}}),formFor:()=>({elements:[savedLimit],dataset:{},querySelector:()=>null}),controlsFor:()=>[savedLimit],controlValue:cs=>cs[0]?.value,matches:(a,b)=>String(a)===String(b)};
vm.createContext(legacy);vm.runInContext(inventory.slice(start,end)+'\nthis.copy=copyDefaults;',legacy);
legacy.copy('ntp');assert.equal(savedLimit.value,'100','Opening Edit Device must preserve the saved FCAPS limit');
legacy.newDevice=true;savedLimit.value='125';legacy.copy('ntp');assert.equal(savedLimit.value,'125','Global defaults must not replace inherited type settings');
console.log('PASS: legacy default loading cannot overwrite saved or inherited NTP controls.');

