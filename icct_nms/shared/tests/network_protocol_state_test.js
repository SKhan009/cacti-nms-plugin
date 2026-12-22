'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../dashboard/topology/js/topology-configuration.js'), 'utf8');
const start = source.indexOf("        const type = editor.querySelector('#network-onboard-type');");
const end = source.indexOf('        function visibility()', start);
assert(start > 0 && end > start);
const options = [{value:'',dataset:{}}, {value:'server',dataset:{protocols:'["snmp","ssh"]',configuredProtocols:'["snmp","ssh"]'}}];
const type = {options, selectedOptions:[options[1]], addEventListener(){}};
const status = {hidden:true};
const choices = ['snmp','ssh','ntp'].map(value => {
    const origin = {style:{}}, row = {hidden:false, querySelector:()=>origin};
    return {value, disabled:true, dataset:{extra:value === 'ntp' ? '1' : '0'}, row, origin,
        addEventListener(name, fn){this.change=fn;}, setAttribute(){},
        closest(){return row;}};
});
let latest = {server:{protocols:['snmp'],configured:['snmp','ssh']}};
let fail = false;
const context = {editor:{querySelector:s=>s === '#network-onboard-type' ? type : status,querySelectorAll:()=>choices},
    document:{hidden:false,addEventListener(){}}, window:{addEventListener(){}},
    location:{href:'http://localhost/network?network_edit=34'}, URL, AbortController, setTimeout, clearTimeout,
    fetch:async()=>{if(fail)throw new Error('offline');return {ok:true,json:async()=>({types:latest})};}};
vm.createContext(context);
vm.runInContext(source.slice(start,end)+'\nglobalThis.refresh=refreshTypeProtocols;globalThis.select=selectTypeProtocols;', context);
(async()=>{
    await new Promise(resolve=>setImmediate(resolve));
    assert.equal(choices[0].checked,true);
    assert.equal(choices[0].disabled,false);
    choices[0].checked=false; choices[0].change();
    await context.refresh();
    assert.equal(choices[0].checked,false,'A refresh must preserve the network selection');
    choices[0].checked=true; choices[0].change();
    assert.equal(choices[1].checked,false,'Fresh saved disabled state replaces stale enabled snapshot');
    assert.equal(choices[1].origin.textContent,'Disabled in device type');
    assert.equal(choices[2].checked,false,'Legacy extras do not override the preset');
    assert.equal(choices[2].row.hidden,true,'Unconfigured protocols are hidden');
    assert.equal(choices[1].row.hidden,false,'Configured disabled protocols remain visible');
    assert.equal(choices[1].disabled,true,'Disabled protocols cannot be overridden');
    latest.server.protocols=['ssh']; await context.refresh();
    assert.equal(choices[0].checked,false,'Disabling SNMP propagates without reloading the form');
    assert.equal(choices[1].checked,true,'Re-enabling SSH propagates');
    latest.server.configured=['ssh']; await context.refresh();
    assert.equal(choices[0].row.hidden,true,'Removed protocols disappear');
    type.selectedOptions=[options[0]];context.select();
    assert(choices.every(choice=>choice.row.hidden && !choice.checked),'Unassigned shows no protocol options');
    fail=true;await context.refresh();assert.equal(status.hidden,false,'Refresh failure is visible');
    console.log('PASS: live protocol states, disabled labels, type removal, network selection and refresh failures.');
})().catch(error=>{console.error(error);process.exitCode=1;});
