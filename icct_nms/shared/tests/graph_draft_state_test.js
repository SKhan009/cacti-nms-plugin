const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname,'../../inventory/js/wizard.js'),'utf8');
const markup = fs.readFileSync(path.join(__dirname,'../../graphs/templates/graphs.php'),'utf8');
const start = source.indexOf('    function createGraphDraftRow()');
const end = source.indexOf('    function resetGraphPage()',start);
const previewController = fs.readFileSync(path.join(__dirname,'../../inventory/controllers/wizard_templates.php'),'utf8');
assert.ok(previewController.includes("$template['draft_inherited'] = true;"));
assert.ok(markup.includes("!empty($template['draft_inherited']) ||"));
assert.ok(markup.includes('name="delete_inherited" value="1"'));
const template = markup.match(/<template id="graph-draft-row">([\s\S]*?)<\/template>/)[1];
for (const token of ['<details class="graph-association"', '<summary>', 'graph-association-number', 'graph-badge', 'data-cancel-graph-draft', 'graph-association-content']) assert.ok(template.includes(token), token);
function makeRow(id, name, draft=false) {
    const attrs = new Set(draft ? ['data-graph-draft'] : []);
    const row = {
        dataset:{graphTemplateId:id}, hidden:false,
        attrs, parts:{},
        hasAttribute:a=>attrs.has(a),
        setAttribute:a=>attrs.add(a),
        removeAttribute:a=>attrs.delete(a),
        querySelector(s){return this.parts[s] || null;},
        querySelectorAll(){return [this.parts['[data-graph-name]']];},
        remove(){rows.splice(rows.indexOf(this),1);},
    };
    const node = (key, text='') => ({
        textContent:text, hidden:false,
        setAttribute(){},
        remove(){delete row.parts[key];},
    });
    row.parts['[data-graph-name]']=node('[data-graph-name]',name);
    row.parts['.graph-association-number']=node('.graph-association-number');
    if (draft) {
        for(const key of ['[data-graph-draft-badge]','[data-graph-draft-action]','[data-cancel-graph-draft]','[data-graph-draft-message]'])row.parts[key]=node(key);
    } else row.parts['summary > form[data-remove-graph-template]']=node('summary > form[data-remove-graph-template]');
    row.parts['.graph-badges']={append(el){row.parts['[data-graph-draft-badge]']={...el,remove(){delete row.parts['[data-graph-draft-badge]'];}};}};
    row.parts.summary={append(el){row.parts['[data-graph-draft-action]']={...el,remove(){delete row.parts['[data-graph-draft-action]'];}};}};
    return row;
}
const rows=[makeRow('1','Polling Time'),makeRow('2','Uptime')],staged=new Map();
const graphList={querySelectorAll:()=>rows, append:r=>rows.push(r),addEventListener(type,cb){this.click=cb;},contains:()=>true};
const draftRowTemplate={content:{firstElementChild:{querySelector:()=>true,cloneNode:()=>makeRow('','',true)}}};
let useTemplate=true;
let addPanel={hidden:false}, addButton={setAttribute(){}};
const form={elements:{action:{value:'add_graph_template'},namedItem:()=>selection},hasAttribute:()=>false};
const selection={value:'',disabled:false,selectedOptions:[{textContent:'Cisco Router - LNMS - Temperature Status'}],dispatchEvent(){}};
const dom={querySelector(selector){if(selector==='#graph-draft-row')return useTemplate?draftRowTemplate:null;
    if(selector==='#graph-add-panel')return addPanel;if(selector==='.add-graph-button')return addButton;return null;},
    createElement(tag){assert.equal(tag,'template');return {set innerHTML(value){assert.ok(value.includes('data-cancel-graph-draft'));this.content={firstElementChild:makeRow('','',true)};}};},
    addEventListener(type,listener){if(type==='submit')this.submit=listener;}
};
const graphSearch={value:''}, graphPageSize={value:'10'}, graphPageNumber={options:[],replaceChildren(...args){this.options=args;}};
const context={staged,graphList,graphSearch,graphPageSize,graphPageNumber,graphPrevious:{},graphNext:{},graphResultCount:{},graphPageCount:{},graphEmpty:{},Option:function(value){this.value=value;},document:dom,wizard:{contains:()=>true},basic:null,id:0,busy:false,FormData:function(f){assert.equal(f,form);return new Map([['action','add_graph_template'],['graph_template_id',selection.value],['__csrf_magic','token']]);},Event:function(){},icctShowMessage:e=>{throw Error(e.text)}};
vm.createContext(context);
vm.runInContext(source.slice(start,end)+';this.add=showGraphDraft;this.clear=clearGraphDraft;this.render=renderGraphs;this.page=n=>graphPage=n;',context);
const add=(id,name)=>{staged.set('graph:'+id,new Map([['action','add_graph_template']]));context.add(id,name);context.render();};
add('3','Voltage Status');add('4','Fan Status');add('4','Fan Status');
assert.equal(rows.length,4);
assert.deepEqual(rows.map(r=>r.parts['.graph-association-number'].textContent),['1)','2)','3)','4)']);
assert.equal(context.graphResultCount.textContent,'1–4 of 4 items');
const clickCancel=(row)=>graphList.click({target:{closest:()=>({closest:()=>row})},preventDefault(){},stopPropagation(){}});
clickCancel(rows[3]);assert.equal(rows.length,3);assert.equal(staged.has('graph:4'),false);
add('1','Polling Time');assert.equal(rows.length,3);assert.equal(rows[0].hasAttribute('data-graph-draft-update'),true);
assert.equal(rows[0].parts['summary > form[data-remove-graph-template]'].hidden,true);
clickCancel(rows[0]);assert.equal(rows[0].parts['summary > form[data-remove-graph-template]'].hidden,false);
rows[0].setAttribute('data-graph-removed','');add('1','Polling Time');assert.equal(staged.has('graph:1'),false);assert.equal(rows[0].hasAttribute('data-graph-removed'),false);
graphSearch.value='Voltage';context.render();assert.equal(context.graphResultCount.textContent,'1–1 of 1 items');
graphSearch.value='';graphPageSize.value='2';context.page(2);context.render();assert.equal(context.graphResultCount.textContent,'3–3 of 3 items');
context.clear('3',true);assert.equal(rows[2].hasAttribute('data-graph-draft'),false);assert.equal(rows[2].parts['[data-graph-draft-badge]'].textContent,'Saved');
console.log('PASS: draft markup shares saved row layout; staged graph state, cancellation, numbering, duplicates, search and pagination verified.');

const listener = source.slice(source.indexOf("    document.addEventListener(\n        'submit',"),source.indexOf("    window.addEventListener('beforeunload'"));
vm.runInContext(listener,context);
for (const [id,present] of [['5',true],['6',false]]) {
    useTemplate=present;
    graphPageSize.value='10';
    addPanel.hidden=false;
    selection.value=id;
    dom.submit({target:form,preventDefault(){},stopImmediatePropagation(){}});
    assert.equal(staged.get('graph:'+id).get('graph_template_id'),id);
    assert.equal(rows.find(r=>r.dataset.graphTemplateId===id).parts['[data-graph-name]'].textContent,'Cisco Router - LNMS - Temperature Status');
    assert.equal(selection.value,'');
    assert.equal(addPanel.hidden,true);
    assert.equal(rows.filter(r=>r.dataset.graphTemplateId===id).length,1);
    clickCancel(rows.find(r=>r.dataset.graphTemplateId===id));
    assert.equal(staged.has('graph:'+id),false);
}
console.log('PASS: submit handler stages Add with both current and missing draft template; no invisible draft.');

(async () => {
    const row = rows[0];
    const removeForm = {elements:{action:{value:'remove_graph_template'}},
        hasAttribute:()=>false, dataset:{templateName:'Cisco - Temperature'},
        closest:()=>row, isConnected:true};
    // FormData must be constructible in the submit handler.
    context.FormData = function(f) {
        assert.equal(f,removeForm);
        return new Map([['action','remove_graph_template'],['graph_template_id','1'],['delete_indexed','1']]);
    };
    const submit = () => dom.submit({target:removeForm,preventDefault(){},stopImmediatePropagation(){}});
    let confirmed = false;
    context.icctShowMessage = async e => { assert.ok(e.confirm && e.danger); return confirmed; };
    await submit();
    assert.equal(staged.has('graph:1'),false);
    assert.equal(row.hasAttribute('data-graph-removed'),false);
    confirmed = true;
    await submit();
    assert.equal(staged.get('graph:1').get('delete_indexed'),'1');
    assert.ok(row.hasAttribute('data-graph-removed'));
    console.log('PASS: indexed graph delete requires confirmation and stages device-scoped removal.');
    // A template-supplied Add Device row uses the same icon and stages an exclusion,
    // without requesting the saved indexed graph confirmation.
    staged.clear();
    row.removeAttribute('data-graph-removed');
    context.id=0;
    context.FormData = function(f) {
        assert.equal(f,removeForm);
        return new Map([['action','remove_graph_template'],['graph_template_id','1'],['delete_inherited','1']]);
    };
    context.icctShowMessage = () => {throw Error('Unsaved selection unexpectedly requested confirmation');};
    await submit();
    assert.equal(staged.get('graph:1').get('delete_inherited'),'1');
    assert.equal(row.hidden,true);
    add('1','Polling Time');
    assert.equal(staged.has('graph:1'),false);
    assert.equal(row.hasAttribute('data-graph-removed'),false);
    console.log('PASS: inherited Add Device graph removal and undo use the same row and staged action.');
    const fan1=makeRow('90','Cisco - Fan Status — Fan 1 (Index 1)');
    const fan2=makeRow('90','Cisco - Fan Status — Fan 2 (Index 2)');
    fan1.dataset.graphInstanceId='901'; fan2.dataset.graphInstanceId='902';
    rows.push(fan1,fan2);
    let target=fan1;
    const instanceForm={...removeForm,closest:()=>target,dataset:{templateName:'Fan 1'}};
    context.FormData = function() {return new Map([['action','remove_graph_template'],['graph_template_id','90'],['graph_instance_id',target.dataset.graphInstanceId]]);};
    context.icctShowMessage = async e => {assert.ok(e.confirm && e.danger); return true;};
    await dom.submit({target:instanceForm,preventDefault(){},stopImmediatePropagation(){}});
    assert.ok(fan1.hidden && !fan2.hidden);
    assert.equal(staged.get('graph:instance:901').get('graph_instance_id'),'901');
    target=fan2;
    await dom.submit({target:instanceForm,preventDefault(){},stopImmediatePropagation(){}});
    assert.equal(staged.get('graph:instance:902').get('graph_instance_id'),'902');
    assert.equal(staged.size,2);
    console.log('PASS: individual indexed rows use independent removal keys.');
})().catch(error => { console.error(error); process.exitCode = 1; });
