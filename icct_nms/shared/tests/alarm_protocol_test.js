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
const context = {catalogue,protocolPicker,templateLinks:null,queryGraphIds:[]};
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
const labelStart=source.indexOf('    function measurementLabel(');
const labelEnd=source.indexOf('    function associated()',labelStart);
vm.runInContext(source.slice(labelStart,labelEnd),context);
assert.equal(context.measurementLabel({data_source_name:'traffic_in'}),'Inbound traffic');
assert.equal(context.measurementLabel({data_source_name:'fan_state'}),'Fan status');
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
const defaults={saved:[{source:'ntp',parameter:'absolute_offset_ms'}],catalogue,associated:()=>new Set([2]),isHiddenFaultRule:rule=>['snmp','iperf3_udp'].includes(rule.source)};
vm.createContext(defaults);vm.runInContext(source.slice(preferStart,preferEnd)+';this.prefer=preferNtpGraphView;',defaults);
assert.equal(defaults.prefer(),true,'Existing NTP devices should open the graph/data-source route');
assert.equal(defaults.saved[0].source,'ntp','Opening the editor must not migrate existing alarm identities');
defaults.saved=[{source:'snmp'}];assert.equal(defaults.prefer(),false,'Retired direct SNMP rules must not open a hidden editor');
defaults.saved=[{source:'rrd'}];assert.equal(defaults.prefer(),false,'Saved graph alarm opening behavior must remain unchanged');
defaults.saved=[{source:'ntp'}];defaults.associated=()=>new Set([1]);assert.equal(defaults.prefer(),false,'Do not route to graph templates absent from this device');
console.log('PASS: NTP graph alarm default preserves existing rules and respects graph associations.');

// A single selector routes graph protocols and traps without direct OIDs/MIB or Syslog.
const routeStart=source.indexOf('    function alarmRoute(');
const routeEnd=source.indexOf('    function refreshGraphChoices()',routeStart);
const sourcePicker=new Select('rrd:ntp');
let allowedIds=new Set([1,2]);
const trapSetting={value:'1'};
const trapPanel={hidden:false,dataset:{enabled:'true'},querySelector:()=>trapSetting};
Object.assign(context,{sourcePicker,associated:()=>allowedIds,document:{querySelector:selector=>selector==='#protocol-snmp_notifications'?trapPanel:null}});
vm.runInContext(source.slice(routeStart,routeEnd)+';this.route=alarmRoute;this.choices=refreshAlarmChoices;this.syncPicker=syncAlarmPicker;',context);
context.choices();
assert.deepEqual(sourcePicker.options.map(o=>o.value),['rrd','rrd:snmp','trap','rrd:ssh','rrd:ntp']);
assert.equal(sourcePicker.value,'rrd:ntp');
for(const [value,expectedSource,expectedProtocol] of [['rrd:ntp','rrd','ntp'],['rrd:ssh','rrd','ssh'],['snmp','rrd',''],['trap','trap','snmp'],['rrd','rrd','']]) {
 const r=context.route(value);assert.equal(r.source,expectedSource);assert.equal(r.protocol,expectedProtocol);
}
protocolPicker.value='ntp';context.syncPicker('rrd');assert.equal(sourcePicker.value,'rrd:ntp','Rendering must not reset the protocol');
catalogue.push({template_id:3,metric_id:31,protocol:'syslog'},{template_id:5,metric_id:51,protocol:'other'});
allowedIds.add(3);allowedIds.add(5);
context.choices();assert.equal(sourcePicker.options.some(o=>o.value.includes('syslog') || o.value.includes('other')),false);
protocolPicker.value='';assert.equal(context.match(row('rrd',3,31)),false,'All graphs must exclude Syslog');
const templateMarkup=fs.readFileSync(path.join(__dirname,'../../fcaps/templates/fcaps.php'),'utf8');
assert.equal(templateMarkup.includes('id="fault-protocol"'),false,'Duplicate protocol dropdown must be absent');
assert.equal((templateMarkup.match(/<select /g)||[]).length,1,'Toolbar must contain one dropdown');
assert.equal(templateMarkup.includes('<option value="snmp">'),false,'Direct OID/MIB fallback option must be absent');
assert.equal(templateMarkup.includes('graph data source or SNMP OID'),false,'Empty state must not advertise the removed route');
sourcePicker.value='snmp';context.choices();assert.equal(sourcePicker.value,'rrd','A stale direct OID selection falls back to all graphs');
console.log('PASS: one alarm selector routes graph sources and traps; excludes direct OIDs/MIB and Syslog; preserves selections.');

const legacyStart=source.indexOf('    const isHiddenFaultRule');
const legacyEnd=source.indexOf('    let discardTrapDraft', legacyStart);
const legacyRule={source:'snmp',oid:'1.2.3.0',enabled:true,name:'Existing OID rule'};
const udpRule={source:'iperf3_udp',enabled:true};
const graphRule={source:'rrd',template_id:1,metric_id:11};
const legacyNtp={source:'ntp',parameter:'absolute_offset_ms',enabled:true};
const legacyContext={sourcePicker,saved:[legacyRule,udpRule,legacyNtp,graphRule]};
vm.runInNewContext(source.slice(legacyStart,legacyEnd)+';this.hidden=hiddenLegacyRules;this.selected=selectedSource;',legacyContext);
assert.equal(legacyContext.selected,'rrd','Existing OID rules never open retired editor');
assert.equal(legacyContext.hidden.length,3);
assert.equal(legacyContext.hidden[0],legacyRule,'Retired OID rule is retained unchanged');
assert.equal(legacyContext.hidden[1],udpRule);
assert.equal(legacyContext.hidden[2],legacyNtp);
assert.ok(source.includes('.concat(hiddenLegacyRules)'),'Saved hidden rules must be included in the submitted payload');
console.log('PASS: retired OID, direct NTP and UDP rules remain preserved when saving graph alarms.');

catalogue.push({template_id:4,metric_id:41,protocol:'netflow'});
assert.equal(sourcePicker.options.some(o=>o.value.includes('netflow')),false,'Unselected NetFlow is absent');
allowedIds.add(4);
vm.runInContext("alarmSourceCounts.set('rrd:netflow', 50); alarmSourceCounts.set('trap', 2);",context);
context.choices();
assert.equal(sourcePicker.options.some(o=>o.value==='netflow'),false);
assert.equal(sourcePicker.options.find(o=>o.value==='rrd:netflow').textContent,'NetFlow / IPFIX (50)');
assert.equal(sourcePicker.options.find(o=>o.value==='trap').textContent,'SNMP — Traps / Informs (2)');
assert.equal(sourcePicker.options.find(o=>o.value==='rrd:ntp').textContent,'NTP (0)');
sourcePicker.value='rrd:ntp';protocolPicker.value='ntp';
allowedIds=new Set([1]);trapPanel.hidden=true;context.choices();
assert.deepEqual(sourcePicker.options.map(o=>o.value),['rrd','rrd:snmp','rrd:ssh']);
assert.equal(sourcePicker.value,'rrd');assert.equal(protocolPicker.value,'','Removed active protocol resets the graph filter');
allowedIds=new Set();trapPanel.hidden=false;trapSetting.value='0';context.choices();
assert.deepEqual(sourcePicker.options.map(o=>o.value),['']);assert.equal(sourcePicker.disabled,true);
trapSetting.value='1';context.choices();assert.deepEqual(sourcePicker.options.map(o=>o.value),['trap']);assert.equal(sourcePicker.disabled,false);
trapPanel.dataset.enabled='false';context.choices();assert.equal(sourcePicker.disabled,true);
trapPanel.dataset.enabled='true';allowedIds=new Set([2]);context.choices();assert.deepEqual(sourcePicker.options.map(o=>o.value),['rrd','trap','rrd:ntp']);
console.log('PASS: only selected graph protocols appear; removed sources reset the filter; traps require explicit enablement; empty selections are disabled.');

const associationStart = source.indexOf('    function selectedAlarmTemplate()');
const associationEnd = source.indexOf('    const parameters =', associationStart);
const selectedGraphs = {ntp:['offset','jitter'],netflow:['bandwidth']};
const typeContext = {
    templateLinks:{graphs:{4:[1,2,5]},saved:4},
    protocolGraphIds:new Map([[2,'ntp'],[3,'ntp'],[4,'netflow'],[5,'netflow']]),
    protocolGraphHashes:new Map([['ntp|offset',2],['ntp|jitter',3],['netflow|bandwidth',4]]),
    document:{querySelector:()=>null},
    typeProtocolPanel:{querySelector(selector) {
        const protocol = selector.includes('#protocol-ntp') ? 'ntp' : 'netflow';
        return selectedGraphs[protocol] && {
            querySelector:()=>({value:JSON.stringify({graphs:selectedGraphs[protocol]})}),
        };
    }},
};
vm.createContext(typeContext);
vm.runInContext(source.slice(associationStart,associationEnd)+';this.associated=associated;',typeContext);
assert.deepEqual([...typeContext.associated()],[1,2,3,4],'Use the live NTP and NetFlow selections alongside ordinary Device Rule graphs');
selectedGraphs.ntp=['offset'];
assert.deepEqual([...typeContext.associated()],[1,2,4],'Removing jitter drops it from the allowed set immediately');
delete selectedGraphs.ntp;
assert.deepEqual([...typeContext.associated()],[1,4],'Removing NTP excludes its graph alarms even if its graph appeared in the Device Rule');
console.log('PASS: Device Type alarms follow the selected NTP and NetFlow graph templates.');
const deviceContext={templateLinks:null, basicGraphIds:null, queryGraphIds:[12,20,21], document:{querySelectorAll(selector){
    assert.ok(!selector.includes(':not([hidden])'),'Pagination and search visibility must not filter associated graphs');
    assert.ok(selector.includes(':not([data-graph-removed])'),'Explicit removals must be excluded');
    return [{dataset:{graphTemplateId:'11'},hidden:true},{dataset:{graphTemplateId:'12'},hidden:false}];
}}};
vm.runInNewContext(source.slice(associationStart,associationEnd)+';this.ids=associated;',deviceContext);
assert.deepEqual([...deviceContext.ids()],[11,12,20,21]);
deviceContext.queryGraphIds=[];
assert.deepEqual([...deviceContext.ids()],[11,12],'Unassociated data query graphs are not shown');
console.log('PASS: hidden pages retain graph associations while explicit removals are excluded.');

const countStart = source.indexOf('    function graphAlarmKey(');
const countEnd = source.indexOf('    function renderAlarmList(', countStart);
vm.runInContext(source.slice(countStart, countEnd) +
    ';this.graphKey=graphAlarmKey;this.countAlarm=countGraphAlarm;this.showAlarmCount=showGraphAlarmCount;', typeContext);
const graphCounts = new Map();
const bandwidth = typeContext.graphKey(4, 41);
const baseline = typeContext.graphKey(5, 41);
let highlighted = false;
const alarmBadge = {
    classList:{toggle:(name, value)=>{ assert.equal(name,'has-rules'); highlighted=value; }},
    setAttribute:(name,value)=>{ assert.equal(name,'aria-label'); assert.equal(value,alarmBadge.title); },
};
typeContext.countAlarm(graphCounts, bandwidth, false);
typeContext.countAlarm(graphCounts, bandwidth, false);
typeContext.countAlarm(graphCounts, baseline, true);
typeContext.showAlarmCount(alarmBadge,graphCounts.get(bandwidth));
assert.equal(alarmBadge.textContent,'2');
assert.equal(alarmBadge.title,'2 configured alarms; 0 enabled');
assert.equal(highlighted,false,'Disabled rules must leave the badge neutral');
graphCounts.delete(bandwidth);
typeContext.countAlarm(graphCounts, bandwidth, false);
typeContext.countAlarm(graphCounts, bandwidth, true);
typeContext.showAlarmCount(alarmBadge,graphCounts.get(bandwidth));
assert.equal(alarmBadge.textContent,'2');
assert.equal(alarmBadge.title,'2 configured alarms; 1 enabled');
assert.equal(highlighted,true);
typeContext.showAlarmCount(alarmBadge,graphCounts.get('missing'));
assert.equal(alarmBadge.textContent,'0');
assert.equal(highlighted,false);
console.log('PASS: data-source badges keep configured counts stable on activation and highlight enabled rules.');

const submitAlarmStart = source.indexOf("        editor.addEventListener('formdata'");
const submitAlarmEnd = source.indexOf('        return;', submitAlarmStart);
const submittedAlarms = new Map();
const visibleFields = new Map([
    ['[name="fault_rules"]', {value:'[{"source":"rrd","enabled":true}]'}],
    ['[name="passive_rules"]', {value:'[]'}],
]);
vm.runInNewContext(source.slice(submitAlarmStart, submitAlarmEnd), {
    editor:{addEventListener(name, handler) {
        assert.equal(name, 'formdata');
        handler({formData:submittedAlarms});
    }},
    panel:{querySelector:selector=>visibleFields.get(selector) ?? null},
    sync() {
        visibleFields.get('[name="fault_rules"]').value = '[{"source":"rrd","enabled":false}]';
    },
});
assert.deepEqual([...submittedAlarms], [
    ['type_alarms[fault_rules]', '[{"source":"rrd","enabled":false}]'],
    ['type_alarms[passive_rules]', '[]'],
]);
console.log('PASS: Device Type submits the latest switch state without requiring the removed custom NetFlow editor.');

context.queryGraphIds=[1];
allowedIds=new Set([1,2]);
trapPanel.hidden=true;
sourcePicker.value='rrd:query';context.choices();
assert.ok(sourcePicker.options.some(o=>o.value==='rrd:query'));
protocolPicker.value='query';
assert.equal(context.match(row('rrd',1,11)),true);
assert.equal(context.match(row('rrd',2,21)),false);
protocolPicker.value='snmp';
assert.equal(context.match(row('rrd',1,11)),false);
deviceContext.queryGraphIds=[12,20,21];deviceContext.basicGraphIds=[11,21];
assert.deepEqual([...deviceContext.ids()],[11,21]);
console.log('PASS: query alarms have a separate route and basic profile scopes the device graph list.');

// Separate graph and query categories even when both use SNMP.
context.queryGraphIds=[1];
allowedIds=new Set([1,2]);
sourcePicker.value='rrd';
protocolPicker.value='';
context.choices();
assert.equal(sourcePicker.options.find(o=>o.value==='rrd').dataset.label,'Graph alarms');
assert.equal(context.match(row('rrd',1,11)),false,'Standalone graph category excludes indexed SNMP');
assert.equal(context.match(row('rrd',1,12)),false,'Standalone graph category excludes all indexed protocols');
assert.equal(context.match(row('rrd',2,21)),true);
assert.equal(sourcePicker.options.some(o=>o.value==='rrd:ssh'),false,'Protocol choices exclude query-only measurements');
protocolPicker.value='query';
assert.equal(context.match(row('rrd',1,11)),true);
assert.equal(context.match(row('rrd',1,12)),true);
assert.equal(context.match(row('rrd',2,21)),false);
vm.runInContext(`this.totals={rrd:0,'rrd:query':0,'rrd:snmp':0,'rrd:ntp':0};
    countAlarmSource(totals,catalogue[0]);
    countAlarmSource(totals,catalogue[1]);
    countAlarmSource(totals,catalogue[2]);
    countAlarmSource(totals,null);
    countAlarmSource(totals,{template_id:3,protocol:'syslog'});`,context);
assert.equal(context.totals.rrd,1);
assert.equal(context.totals['rrd:query'],2);
assert.equal(context.totals['rrd:snmp'],0);
assert.equal(context.totals['rrd:ntp'],1);
allowedIds=new Set([1]);
sourcePicker.value='rrd';protocolPicker.value='';
context.choices();
assert.deepEqual(sourcePicker.options.map(o=>o.value),['rrd:query']);
assert.equal(protocolPicker.value,'query','Query-only device defaults to its indexed measurements');
assert.ok(!templateMarkup.includes('Graph Templates / Data Queries'));
console.log('PASS: standalone graph and indexed-query lists and totals are mutually exclusive; query-only devices default correctly.');
