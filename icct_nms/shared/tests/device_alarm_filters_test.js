'use strict';
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const root = path.join(__dirname, '../..');
const full = fs.readFileSync(path.join(root, 'shared/js/inventory.js'), 'utf8');
const start = full.indexOf("(() => {\n    const table = document.querySelector('[data-device-alarm-list]');");
const end = full.indexOf('\n})();', start) + '\n})();'.length;
assert(start >= 0 && end > start);
function mockControl(value = '') {
    return {value, hidden: true, disabled: false, options: [], listeners: {},
        addEventListener(event, fn) { this.listeners[event] = fn; },
        replaceChildren(...options) { this.options = options; },
        focus() {}, fire(event) { this.listeners[event](); }};
}
function run(configured) {
    const controls = Object.fromEntries(['search','severity','clear','page-size','page-number','previous','next','empty','result-count','page-count','filters','pagination','page-controls',
        ...(configured ? [] : ['status','source'])].map(name => [name, mockControl()]));
    controls['page-size'].value = 'all';
    controls.empty.cells = [{textContent:'No alarms'}];
    controls.empty.dataset = {noMatches:'No matches'};
    const rows = Array.from({length: 26}, (_, i) => ({
        dataset: {alarmSeverity: i % 2 ? 'Major' : 'Minor', alarmEnabled: configured ? '1' : (i % 2 ? '1':'0'),
            alarmState: i % 2 ? 'Active':'Resolved', alarmStatus: i % 2 ? 'Active':'Resolved', alarmSource: i < 20 ? 'Port':'SNMP'},
        cells: [{textContent: 'Port ' + (i+1)}],
    }));
    const context = {document:{querySelector:()=>({querySelectorAll:()=>rows}),getElementById:id=>controls[id.replace('device-alarm-','')]},
        Option: function(text,value) { this.text=text; this.value=String(value); }};
    vm.runInNewContext(full.slice(start,end), context);
    const visible = () => rows.filter(r => !r.hidden);
    assert.equal(visible().length,26);
    assert.equal(controls['result-count'].textContent,'1–26 of 26 items');
    assert.equal(controls['page-controls'].hidden,true);
    controls['page-size'].value='10'; controls['page-size'].fire('change');
    assert.equal(visible().length,10);
    controls.next.fire('click'); assert.equal(visible()[0],rows[10]);
    controls['page-size'].value='all'; controls['page-size'].fire('change');
    assert.equal(visible().length,26);
    controls.severity.value='Major'; controls.severity.fire('change');
    assert.equal(visible().length,13);
    if (!configured) {
        controls.status.value='Active'; controls.status.fire('change');
        controls.source.value='Port'; controls.source.fire('change');
        assert.equal(visible().length,10);
    }
    controls.search.value='no match'; controls.search.fire('input');
    assert.equal(visible().length,0); assert.equal(controls.empty.cells[0].textContent,'No matches');
    controls.clear.fire('click');
    assert.equal(visible().length,26);
    assert.equal(controls.empty.hidden,true);
}
run(false); run(true);
const template = fs.readFileSync(path.join(root,'inventory/templates/device_view.php'),'utf8');
assert(template.includes('<option value="all" selected>All</option>'));
const rowTemplate = fs.readFileSync(path.join(root,'inventory/templates/device_triggered_alarm_rows.php'),'utf8');
assert(rowTemplate.includes('data-alarm-status=') && rowTemplate.includes('data-alarm-source='));
assert(template.includes('data-alarm-refresh-ms=') && template.includes('fragment=triggered_alarms'));
assert(full.includes('setInterval(refresh, interval)'));
assert(template.includes('icct_nms_enabled_port_alarm_settings($portAlarmSettings)'));
assert(template.includes('icct_nms_enabled_alarm_settings(icct_nms_fault_rules($id))'));
assert(template.includes('icct_nms_enabled_alarm_settings(icct_nms_passive_fault_rules($id))'));
assert(template.includes('($viewRules || $portAlarmRules || $passiveViewRules || $netflowViewRules)'));
assert(!template.includes('<h3>Received event rules</h3>'));
assert(!template.includes('id="device-alarm-enabled"'));
const configuredMarkup = template.slice(template.indexOf('<?php if ($configuredAlarmList): ?>'), template.indexOf('device-triggered-alarms.css'));
assert.equal((configuredMarkup.match(/<table /g)||[]).length,1);
assert(configuredMarkup.includes('foreach ($passiveViewRules as $rule)'));
async function testRefresh() {
    const names = ['search','severity','clear','page-size','page-number','previous','next','empty','result-count','page-count','filters','pagination','page-controls','status','source','refresh-status'];
    const controls = Object.fromEntries(names.map(name => [name, mockControl()]));
    controls['page-size'].value = 'all';
    controls['refresh-status'].textContent = 'Updates every 60 seconds.';
    controls.empty.cells = [{textContent:'No alarms'}];
    controls.empty.dataset = {noMatches:'No matches'};
    let rows = [];
    const makeRow = (name, state, source) => ({
        dataset: {alarmSeverity:'Major', alarmStatus:state, alarmSource:source},
        cells:[{textContent:name}], remove() { rows=rows.filter(r=>r!==this); }
    });
    rows = [makeRow('Old alarm','Resolved','Port')];
    controls.empty.before = (...fresh) => rows.push(...fresh);
    const table = {dataset:{alarmRefreshUrl:'device.php?id=37&fragment=triggered_alarms',alarmRefreshMs:'60000'},
        querySelectorAll:()=>rows,closest:()=>null,contains:()=>false,getClientRects:()=>[1]};
    let tick, interval, fail=false;
    const context = {document:{querySelector:()=>table,getElementById:id=>controls[id.replace('device-alarm-','')],hidden:false},
        Option:function(text,value){this.text=text;this.value=String(value);},
        setInterval(fn,ms){tick=fn;interval=ms;},
        fetch:async()=>({ok:!fail,text:async()=>'<table></table>'}),
        DOMParser: function(){this.parseFromString=()=>({querySelector:()=>({querySelectorAll:()=>[
            makeRow('New port DOWN','Active','Port'),makeRow('New SNMP alarm','Active','SNMP')
        ]})});}};
    vm.runInNewContext(full.slice(start,end),context);
    assert.equal(interval,60000);
    controls.source.value='Port'; controls.source.fire('change');
    await tick();
    assert.equal(rows.length,2);
    assert.equal(rows.find(r=>!r.hidden).cells[0].textContent,'New port DOWN');
    assert.equal(controls.source.value,'Port');
    assert.equal(controls['page-size'].value,'all');
    fail=true; await tick();
    assert.equal(rows.length,2);
    assert.match(controls['refresh-status'].textContent,/last loaded list/);
}
testRefresh().then(()=>console.log('PASS: full list by default, pagination, severity, source, status, single enabled-only settings list, search, clear filters and poller-paced refresh.')).catch(error=>{console.error(error);process.exitCode=1;});

assert(configuredMarkup.includes('foreach ($netflowViewRules as $rule)'));
assert(!fs.readFileSync(path.join(root,'protocols/shared/templates/protocol.php'),'utf8').includes('aria-label="Network protocol defaults"'));
