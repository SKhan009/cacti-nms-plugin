const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname,'../../fcaps/js/fcaps.js'),'utf8');
const start = source.indexOf('    const protocolLabels =');
const end = source.indexOf('    function alarmRoute(',start);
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
class Option { constructor(text,value) { this.text=text; this.value=String(value); this.dataset={}; } }
class Select {
    constructor(value) { this.value=value; this.options=[]; }
    replaceChildren(...options) { this.options=options; this.value=options[0]?.value || ''; }
    add(option) { this.options.push(option); }
}
const template = new Select('1'), metric = new Select('11');
template.closest=()=>({querySelector:()=>metric});
Object.assign(context,{Option,refreshAlarmChoices:()=>{},list:{querySelectorAll:()=>[template]},associated:()=>new Set([1,2])});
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

const preferStart=source.indexOf('    function preferNtpGraphView()');
const preferEnd=source.indexOf('    refreshGraphChoices();',preferStart);
const defaults={saved:[{source:'ntp',parameter:'absolute_offset_ms'}],catalogue,associated:()=>new Set([2])};
vm.createContext(defaults);vm.runInContext(source.slice(preferStart,preferEnd)+';this.prefer=preferNtpGraphView;',defaults);
assert.equal(defaults.prefer(),true,'Existing NTP devices should open the graph/data-source route');
assert.equal(defaults.saved[0].source,'ntp','Opening the editor must not migrate existing alarm identities');
defaults.saved=[{source:'snmp'}];assert.equal(defaults.prefer(),false,'SNMP opening behavior must remain unchanged');
defaults.saved=[{source:'rrd'}];assert.equal(defaults.prefer(),false,'Saved graph alarm opening behavior must remain unchanged');
defaults.saved=[{source:'ntp'}];defaults.associated=()=>new Set([1]);assert.equal(defaults.prefer(),false,'Do not route to graph templates absent from this device');
console.log('PASS: NTP graph alarm default preserves existing rules and respects graph associations.');

// A single selector routes graph protocols, OIDs/MIB and traps without Syslog.
const routeStart=source.indexOf('    function alarmRoute(');
const routeEnd=source.indexOf('    function refreshGraphChoices()',routeStart);
const sourcePicker=new Select('rrd:ntp');
Object.assign(context,{sourcePicker,document:{querySelector:()=>null}});
vm.runInContext(source.slice(routeStart,routeEnd)+';this.route=alarmRoute;this.choices=refreshAlarmChoices;this.syncPicker=syncAlarmPicker;',context);
context.choices();
assert.deepEqual(sourcePicker.options.map(o=>o.value),['rrd','rrd:snmp','snmp','trap','rrd:ssh','rrd:ntp']);
assert.equal(sourcePicker.value,'rrd:ntp');
for(const [value,expectedSource,expectedProtocol] of [['rrd:ntp','rrd','ntp'],['rrd:ssh','rrd','ssh'],['snmp','snmp','snmp'],['trap','trap','snmp'],['rrd','rrd','']]) {
 const r=context.route(value);assert.equal(r.source,expectedSource);assert.equal(r.protocol,expectedProtocol);
}
protocolPicker.value='ntp';context.syncPicker('rrd');assert.equal(sourcePicker.value,'rrd:ntp','Rendering must not reset the protocol');
catalogue.push({template_id:3,metric_id:31,protocol:'syslog'});
context.choices();assert.equal(sourcePicker.options.some(o=>o.value.includes('syslog')),false);
protocolPicker.value='';assert.equal(context.match(row('rrd',3,31)),false,'All graphs must exclude Syslog');
const templateMarkup=fs.readFileSync(path.join(__dirname,'../../fcaps/templates/fcaps.php'),'utf8');
assert.equal(templateMarkup.includes('id="fault-protocol"'),false,'Duplicate protocol dropdown must be absent');
assert.equal((templateMarkup.match(/<select /g)||[]).length,1,'Toolbar must contain one dropdown');
console.log('PASS: one alarm selector routes graph sources, OIDs/MIB and traps; excludes Syslog; preserves selections.');

catalogue.push({template_id:4,metric_id:41,protocol:'netflow'});
vm.runInContext("alarmSourceCounts.set('rrd:netflow', 50); alarmSourceCounts.set('trap', 2);",context);
context.choices();
assert.equal(sourcePicker.options.some(o=>o.value==='netflow'),false);
assert.equal(sourcePicker.options.find(o=>o.value==='rrd:netflow').textContent,'NetFlow / IPFIX (50)');
assert.equal(sourcePicker.options.find(o=>o.value==='trap').textContent,'SNMP — Traps / Informs (2)');
assert.equal(sourcePicker.options.find(o=>o.value==='rrd:ntp').textContent,'NTP (0)');
