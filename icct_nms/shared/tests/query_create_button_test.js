const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname,'../../inventory/js/wizard.js'),'utf8');
const update = source.slice(source.indexOf('    function updateQuerySelection('),source.indexOf("    wizard.addEventListener('click', async event => {", source.indexOf('    function updateQuerySelection(')));
const create = source.slice(source.indexOf('    async function createQueryGraphs('),source.indexOf('    async function post(data)'));
const button = {disabled:true}, all = {checked:false}, status = {};
const dropdown = {value:'10',selectedOptions:[{textContent:'Cisco - Fan Status'}]};
const fixedType = {value:'10',dataset:{graphTypeLabel:'Cisco - Fan Status'}};
let typeControl = dropdown;
const rows = ['1','2','3','4'].map(value => {
    const state = {};
    const row={dataset:{existing:'10',incomplete:''},querySelector:()=>state};
    return {value,checked:true,closest:()=>row,state,row};
});
const form={isConnected:true,querySelector(s){return ({'[name="query_graph_type_ids[]"]':typeControl,'[data-query-all]':all,'button[type="submit"]':button,'[role="status"]':status})[s];},querySelectorAll(){return rows;}};
let posted = [], postedTypes = [], notices = [], reloaded=false, confirmation=true;
const context={
    busy:false,id:38,basic:{dataset:{}},dirty:()=>false,wizard:{},leaving:false,
    FormData:function(){const values=[];return {typeId:typeControl.value,delete(){values.length=0;},append(k,v){values.push(v);},values};},
    icctShowMessage:async message=>{notices.push(message);return confirmation;},
    post:async data=>{posted.push([...data.values]);postedTypes.push(data.typeId);return {message:'Existing graph verified',graph_summary:{existing:4,failed:0}};},
    icctInlineMessage:message=>notices.push(message),
    queryFeedbackKey:()=> 'icct-query-graph-feedback:38',
    sessionStorage:{setItem(k,v){notices.push({key:k,...JSON.parse(v)});}},
    location:{reload(){reloaded=true;}}
};
vm.createContext(context);
vm.runInContext(update+create+';this.update=updateQuerySelection;this.create=createQueryGraphs;',context);
(async()=>{
    const selected=context.update(form,dropdown);
    assert.equal(button.disabled,false);
    assert.equal(selected.length,4);
    assert.match(status.textContent,/4 existing.*Click Create to verify/);
    assert.ok(rows.every(r=>r.state.textContent==='Created'));
    await context.create(form);
    assert.deepEqual(posted[0],['1','2','3','4']);
    assert.equal(postedTypes[0],'10');
    assert.equal(reloaded,true);
    assert.equal(notices.at(-1).key,'icct-query-graph-feedback:38');
    assert.equal(notices.at(-1).title,'Graph creation complete');
    reloaded=false;
    context.post=async()=>({message:'No graphs created',graph_summary:{created:0,existing:0,failed:4}});
    await context.create(form);
    assert.equal(reloaded,false);
    assert.equal(notices.at(-1).danger,true);
    assert.equal(notices.at(-1).context,form);
    assert.equal(notices.at(-1).text,'No graphs created');
    rows[0].row.dataset.existing='';
    rows[1].row.dataset.existing='';
    rows[1].row.dataset.incomplete='10';
    context.update(form,dropdown);
    assert.equal(rows[0].state.textContent,'Available');
    assert.equal(rows[1].state.textContent,'Incomplete');
    assert.match(status.textContent,/1 to create · 2 existing · 1 incomplete/);
    assert.equal(button.disabled,false);
    confirmation=false;
    await context.create(form);
    assert.equal(posted.length,1);
    dropdown.value='';
    context.update(form,dropdown);
    assert.equal(button.disabled,true);
    dropdown.value='10';
    rows.forEach(row=>row.checked=false);
    context.update(form);
    assert.equal(button.disabled,true);
    while(rows.length<101) rows.push({...rows[0],checked:true,value:String(rows.length+1)});
    rows.forEach(row=>row.checked=true);
    context.update(form);
    assert.equal(button.disabled,true);
    assert.match(status.textContent,/100 rows per request/);
    // A single native graph type is submitted by the hidden input: no dropdown.
    typeControl=fixedType;
    rows.splice(4);
    rows.forEach(row=>row.checked=false);
    rows[0].checked=true;
    context.update(form,fixedType);
    assert.equal(button.disabled,false);
    assert.equal(rows[0].state.textContent,'Available');
    confirmation=true;
    context.post=async data=>{posted.push([...data.values]);postedTypes.push(data.typeId);return {message:'Created',graph_summary:{created:1,failed:0}};};
    await context.create(form);
    assert.equal(postedTypes.at(-1),'10');
    assert.deepEqual(posted.at(-1),['1']);
    assert.ok(notices.some(message=>message.confirm && message.text.includes('Cisco - Fan Status')));
    assert.equal(reloaded,true);
    // Existing saved device with other unsaved wizard changes: one explicit
    // confirmation, save before posting, preserve selection and reload after success.
    let pending = true, saveSucceeds = true, saves = 0;
    const sequence = [];
    context.dirty=()=>pending;
    context.save=async()=>{saves++;sequence.push('save'); if (saveSucceeds) pending=false; return saveSucceeds;};
    context.post=async data=>{sequence.push('post');posted.push([...data.values]);postedTypes.push(data.typeId);return {message:'Created',graph_summary:{created:1,failed:0}};};
    confirmation=false;
    reloaded=false;
    const beforeCancel=posted.length;
    await context.create(form);
    assert.equal(notices.at(-1).accept,'Save and Create');
    assert.equal(saves,0);
    assert.equal(posted.length,beforeCancel);
    assert.equal(reloaded,false);
    confirmation=true;
    saveSucceeds=false;
    await context.create(form);
    assert.deepEqual(sequence,['save']);
    assert.equal(posted.length,beforeCancel);
    assert.equal(reloaded,false);
    saveSucceeds=true;
    sequence.length=0;
    await context.create(form);
    assert.deepEqual(sequence,['save','post']);
    assert.deepEqual(posted.at(-1),['1']);
    assert.equal(postedTypes.at(-1),'10');
    assert.equal(reloaded,true);
    // A draft that changes while the confirmation is open must not be
    // saved without a second explicit confirmation.
    const originalMessage=context.icctShowMessage;
    context.icctShowMessage=async message=>{
        notices.push(message);
        if (message.accept==='Create') {pending=true;return true;}
        return false;
    };
    sequence.length=0;
    await context.create(form);
    assert.deepEqual(sequence,[]);
    assert.equal(notices.at(-1).accept,'Save and Create');
    context.icctShowMessage=originalMessage;
    pending=false;
    // A new device or static preview still cannot post graph creation.
    context.id=0;
    const prior=posted.length;
    await context.create(form);
    assert.equal(posted.length,prior);
    context.id=38;
    context.basic.dataset.staticPreview='1';
    await context.create(form);
    assert.equal(posted.length,prior);
    delete context.basic.dataset.staticPreview;
    // No associated graph types must not allow submission.
    typeControl=null;
    assert.equal(context.update(form).length,0);
    const before=posted.length;
    await context.create(form);
    assert.equal(posted.length,before);
    const template = fs.readFileSync(path.join(__dirname,'../../graphs/templates/query_instances.php'),'utf8');
    assert.match(template,/count\(\$options\['types'\]\) === 1/);
    assert.ok(template.includes('type="hidden" name="query_graph_type_ids[]"'));
    assert.ok(template.includes('<select name="query_graph_type_ids[]" required>'));
    console.log('PASS: single automatic graph type, multiple graph types, zero types, existing/mixed/incomplete graphs, confirmation, save-before-create, cancel/failure, new-device guard and request limit.');
})().catch(error=>{console.error(error);process.exitCode=1;});
