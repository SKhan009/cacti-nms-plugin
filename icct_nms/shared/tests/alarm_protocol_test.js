const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname,'../../fcaps/js/fcaps.js'),'utf8');
const start = source.indexOf('    const protocolLabels =');
const end = source.indexOf('    if (protocolPicker)',start);
const catalogue = [
    {template_id:1,metric_id:11,protocol:'snmp'},
    {template_id:1,metric_id:12,protocol:'ssh'},
    {template_id:2,metric_id:21,protocol:'ntp'},
];
const protocolPicker = {value:''};
const context = {catalogue,protocolPicker};
vm.createContext(context);
vm.runInContext(source.slice(start,end)+';globalThis.match=rowMatchesProtocol;',context);
const row = (source,template,metric) => ({querySelector(selector) {
    return {value:({'[data-source]':source,'[data-template]':String(template),'[data-metric]':String(metric)})[selector]};
}});
const rules=[row('rrd',1,11),row('rrd',1,12),row('rrd',2,21),row('ntp',0,0),row('rrd',99,99)];
const selected = () => rules.map(context.match);
assert.deepEqual(selected(),[true,true,true,true,true]);
protocolPicker.value='ssh'; assert.deepEqual(selected(),[false,true,false,false,false]);
protocolPicker.value='snmp'; assert.deepEqual(selected(),[true,false,false,false,false]);
protocolPicker.value='ntp'; assert.deepEqual(selected(),[false,false,true,true,false]);
protocolPicker.value='other'; assert.deepEqual(selected(),[false,false,false,false,true]);
protocolPicker.value=''; assert.deepEqual(selected(),[true,true,true,true,true]);
console.log('PASS: protocol filters distinguish metrics on the same graph and retain legacy/missing-source rules.');

// Refreshing the selector must never clear a saved rule that is outside the filter.
class Option { constructor(text,value) { this.text=text; this.value=String(value); } }
class Select {
    constructor(value) { this.value=value; this.options=[]; }
    replaceChildren(...options) { this.options=options; this.value=options[0]?.value || ''; }
    add(option) { this.options.push(option); }
}
const template = new Select('1'), metric = new Select('11');
template.closest=()=>({querySelector:()=>metric});
Object.assign(context,{Option,list:{querySelectorAll:()=>[template]},associated:()=>new Set([1,2])});
const refreshStart=source.indexOf('    function refreshGraphChoices()');
const refreshEnd=source.indexOf('    const search',refreshStart);
vm.runInContext(source.slice(refreshStart,refreshEnd)+';globalThis.refresh=refreshGraphChoices;',context);
protocolPicker.value='ntp'; context.refresh();
assert.equal(template.value,'1'); assert.equal(metric.value,'11');
assert.deepEqual(template.options.map(o=>o.value),['','2','1']);
protocolPicker.value='ssh'; context.refresh();
assert.equal(metric.value,'11');
assert.deepEqual(metric.options.map(o=>o.value),['','11','12']);
protocolPicker.value=''; context.refresh();
assert.equal(metric.value,'11');
console.log('PASS: changing protocol preserves saved graph/metric selections, including mixed-protocol graphs.');
