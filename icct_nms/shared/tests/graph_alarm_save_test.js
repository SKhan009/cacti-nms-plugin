const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname,'../../fcaps/js/fcaps.js'),'utf8');
const wizard = fs.readFileSync(path.join(__dirname,'../../inventory/js/wizard.js'),'utf8');
const service = fs.readFileSync(path.join(__dirname,'../../fcaps/services/fcaps_service.php'),'utf8');
const row = (source, template, metric, saved) => ({
    dataset:{alarmSaved:saved ? '1' : '',presetKey:''},
    querySelector(key){return {value: ({'[data-source]':source,'[data-template]':template,'[data-metric]':metric})[key]};}
});
const old = row('rrd','11','21',true);
const invalidMetric = row('rrd','10','999',true);
const current = row('rrd','10','20',true);
const newDraft = row('rrd','12','22',false);
const ntp = row('ntp','','',true);
const hidden = {};
const ctx = {associated:()=>new Set([10]), hidden, templateLinks:null, typeGraphPresetKeys:new Set(),
    list:{children:[old,invalidMetric,current,newDraft,ntp]}, catalogue:[{template_id:10,metric_id:20}],
    hiddenLegacyRules:[{source:'snmp',name:'legacy'}], serializeRule:r=>({source:r.querySelector('[data-source]').value,
        template:r.querySelector('[data-template]').value,metric:r.querySelector('[data-metric]').value})};
vm.createContext(ctx);
vm.runInContext(source.slice(source.indexOf('    function sync() {\n        const allowed = associated();'),source.indexOf('    function option(select, value, label)'))+'\nsync();',ctx);
assert.deepEqual(JSON.parse(hidden.value),[{source:'ntp',template:'',metric:''},{source:'rrd',template:'10',metric:'20'},{source:'rrd',template:'12',metric:'22'},{source:'snmp',name:'legacy'}]);
const staging = wizard.slice(wizard.indexOf('            const graphAlarmSave ='),wizard.indexOf('            for (const [k, data] of pendingAssociations)'));
function stages(onlyForm,scopedFaultSave,faultSource){
    return vm.runInNewContext(staging+'\npendingAssociations.map(([k])=>k).join(",")',
        {onlyForm,scopedFaultSave,faultSource,staged:new Map([['graph:12',{}],['query:5',{}]])});
}
assert.equal(stages({},true,'rrd'),'query:5,graph:12');
assert.equal(stages({},true,'ntp'),'');
assert.equal(stages(null,false,''),'query:5,graph:12');
assert.match(service,/icct_nms_fault_current_graph_rules\(\$rules, icct_nms_fault_catalogue\(\), icct_nms_fault_associated_graph_ids\(\$id\)\)/);
assert.match(service,/\$associated = icct_nms_fault_associated_graph_ids\(\$id\);\s*\$rules = icct_nms_fault_validate/);
console.log('PASS: obsolete graph/metric IDs excluded; valid and new draft rules retained; graph alarm Save persists query then graph; non-graph saves stay scoped.');
