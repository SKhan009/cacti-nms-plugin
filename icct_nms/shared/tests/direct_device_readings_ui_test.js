const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
class Element {
    constructor(tag='div'){this.tagName=tag;this.children=[];this.events={};this.value='';this.dataset={};this.text='';}
    set textContent(v){this.text=String(v);this.children=[];}
    get textContent(){return this.text+this.children.map(c=>c.textContent).join(' ');}
    append(...children){this.children.push(...children);}
    replaceChildren(...children){this.text='';this.children=[];for(const c of children)this.append(...(c.tagName==='fragment'?c.children:[c]));}
    addEventListener(k,fn){this.events[k]=fn;}
    focus(){}
    closest(){return null;}
}
const form=new Element('form'), panel=new Element(), ids=['oid-scope','category','priority','search','read','clear','status','rows','page-size','prev','next','more','count','page','page-count'];
const els=Object.fromEntries(ids.map(id=>[id,new Element()]));
els['oid-scope'].value='all';els['page-size'].value='50';
panel.querySelector=s=>s==='#device-direct-filters'?form:els[s.replace('#direct-','')];panel.dataset.url='device.php?id=3';panel.dataset.pollerSeconds='60';
const row=(name,index,value,oid,opts={})=>({name,index,value,oid,type:'Integer',category:'Hardware sensors',oid_type:'Standard / other',mib:'ENTITY-SENSOR-MIB',units:'',read_at:1700000000,...opts});
const meta=(col,name,index,value,opts)=>row('entPhySensor'+name,index,value,'1.3.6.1.2.1.99.1.1.1.'+col+'.'+index,opts);
const batch=[meta(1,'Type','7','8',{enum_label:'celsius'}),meta(2,'Scale','7','9'),meta(3,'Precision','7','1'),meta(4,'Value','7','421'),meta(5,'OperStatus','7','1'),
meta(1,'Type','8','10',{enum_label:'rpm',priority:'monitor'}),meta(2,'Scale','8','9'),meta(3,'Precision','8','0'),meta(4,'Value','8','3300'),meta(5,'OperStatus','8','1')];
let calls=0, now=1000, timer=null, delay=0, docEvents={};
const ctx={document:{hidden:false,querySelector:s=>s==='#device-direct-readings'?panel:null,createElement:t=>new Element(t),createDocumentFragment:()=>new Element('fragment'),addEventListener:(k,fn)=>docEvents[k]=fn},
    window:{addEventListener(){}},Date:class extends Date {static now(){return now;}},
    setTimeout:(fn,ms)=>{timer=fn;delay=ms;return 1;},clearTimeout:()=>{timer=null;},
    Option:function(t,v){return Object.assign(new Element('option'),{textContent:t,value:v});},
    FormData:function(){this.set=()=>{};},fetch:async()=>({ok:true,json:async()=>{calls++;return {rows:batch,next:calls===1?batch.at(-1).oid:null,complete:calls>1,error:'',poller_seconds:calls===1?60:300};}})};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../inventory/js/direct-device-readings.js'),'utf8'),ctx);
const flush=()=>new Promise(r=>setImmediate(r));
(async()=>{
    await flush();
    assert.equal(calls,1,'Automatically reads on entry, no button click');
    assert.equal(delay,60000,'Follows the current Cacti poller interval');
    assert.match(els.rows.textContent,/42\.1/);assert.match(els.rows.textContent,/Raw: 421/);assert.match(els.rows.textContent,/°C/);
    assert.match(els.rows.textContent,/3300/);assert.match(els.rows.textContent,/RPM/);
    assert.deepEqual(els.category.children.map(c=>c.value),['','Fan','Temperature']);
    assert.match(els.rows.textContent,/High priority/);
    assert.match(els.rows.textContent,/Not declared/);
    const priorityLine = els.rows.children[3].children[0].children.find(c=>c.className==='direct-monitor-priority-line');
    const priorityTag = priorityLine.children[0];
    assert.equal(priorityTag.className,'direct-monitor-priority');
    assert.match(fs.readFileSync(path.join(__dirname,'../../inventory/css/device-readings.css'),'utf8'), /inline-flex; align-items:center; justify-content:center/);
    assert.equal(priorityTag.dataset.priority,'high');
    assert.deepEqual(els.priority.children.map(c=>c.value),['','high','monitor','info','mib']);
    els.priority.value='high';els.priority.events.change();
    assert.match(els.rows.textContent,/High priority/);
    assert.doesNotMatch(els.rows.textContent,/Information|Monitor/);
    assert.equal(els.clear.disabled,false);
    els.priority.value='monitor';els.priority.events.change();
    assert.equal(els.rows.children.length,1);
    assert.match(els.rows.textContent,/Monitor/);
    els.category.value='Temperature';els.category.events.change();
    assert.match(els.rows.textContent,/No readings match/);
    els.clear.events.click();assert.equal(els.priority.value,'');
    els.category.value='Fan';els.category.events.change();assert.equal(els.rows.children.length,5);
    els.clear.events.click();assert.equal(els.rows.children.length,10);
    els['page-size'].value='4';els['page-size'].events.change();
    assert.equal(els['page-count'].textContent,'of 3 pages');
    assert.equal(els.prev.disabled,true);assert.equal(els.next.disabled,false);
    els.page.value='3';els.page.events.change();assert.equal(els.rows.children.length,2);
    assert.equal(els.next.disabled,true);els.prev.events.click();assert.equal(els.page.value,'2');
    els['page-size'].value='50';els['page-size'].events.change();
    now+=60000;timer();await flush();
    assert.equal(calls,2,'Continues the actual OID cursor at the next poll');
    assert.equal(els.rows.children.length,10);assert.equal(els.more.hidden,true);
    assert.equal(delay,300000,'Uses a changed server poller interval without reload');
    ctx.document.hidden=true;docEvents.visibilitychange();assert.equal(timer,null,'Hidden tab stops automatic reads');
    now+=300000;ctx.document.hidden=false;docEvents.visibilitychange();await flush();
    assert.equal(calls,3,'Visible tab resumes when due');
    console.log('Direct readings UI: automatic poller timing, visibility, actual sensor metadata, filters and deduplication passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
