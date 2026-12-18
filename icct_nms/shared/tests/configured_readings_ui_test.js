// Minimal DOM fixture; execute with Node, without a running Cacti server.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
class Element {
    constructor(tag) { this.tagName=tag; this.children=[]; this.dataset={}; this.events={}; this.value=''; this._text=''; }
    set textContent(v) { this._text=String(v); this.children=[]; }
    get textContent() { return this._text+this.children.map(c=>c.textContent || '').join(''); }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this._text=''; this.children=[]; for(const c of children) this.append(...(c.tagName==='fragment'?c.children:[c])); }
    setAttribute() {}
    addEventListener(k,fn) { this.events[k]=fn; }
    querySelector() {return null;}
    scrollIntoView() {}
}
const panel = new Element('panel');
panel.dataset.pollSeconds='60';
const table = new Element('tbody');
const detail = new Element('section');
const search = new Element('input'), category = new Element('select'), filter = new Element('select'), oid=new Element('input'), status=new Element('p');
const counts=['oids','fresh','alarms','missing'].map(k=>{const e=new Element('span');e.dataset.readingCount=k;return e;});
const lookup={'#device-reading-search':search,'#device-reading-category':category,'#device-reading-status-filter':filter,'#device-reading-oid':oid,'#device-reading-detail':detail};
panel.querySelector=k=>lookup[k];
panel.querySelectorAll=()=>counts;
const data=new Element('script');
data.textContent=JSON.stringify({poller_seconds:60,rows:[
    {key:'.1.3.6.1.1',oid:'.1.3.6.1.1',name:'Battery charge',category:'UPS',source:'Cacti',reading:'86',status:'Fresh',rules:[{name:'Low',enabled:true,state:'Normal'}],configurations:[]},
    {key:'.1.3.6.1.2',oid:'.1.3.6.1.2',name:'Port counter',category:'Interfaces',source:'Cacti',reading:'—',status:'No data',rules:[],configurations:[]}
]});
const doc={'#device-live-readings':table,'#device-readings-panel':panel,'#device-reading-data':data,'#device-live-readings-status':status,'#view-fcaps':new Element('section')};
let timers=[];
const context={document:{querySelector:k=>doc[k] || null,createElement:t=>new Element(t),createDocumentFragment:()=>new Element('fragment'),createTextNode:t=>({textContent:t}),addEventListener(){}},
    window:{addEventListener(){},icctRefreshMs:30000},location:{search:'?id=39'},URLSearchParams,Date,Option:function(label,value){return Object.assign(new Element('option'),{textContent:label,value});},
    setInterval:(_fn,ms)=>timers.push(ms)};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../inventory/js/device-live-readings.js'),'utf8'),context);
assert.equal(table.children.length,2);
assert.equal(counts[0].textContent,'2');
assert.match(status.textContent,/60 seconds/);
oid.checked=true;oid.events.change();
assert.match(table.children[0].textContent,/\.1\.3\.6\.1\.1/);
search.value='Battery';search.events.input();
assert.equal(table.children.length,1);
table.children[0].children[5].children[0].events.click();
assert.equal(detail.hidden,false);
assert.match(detail.textContent,/Associated alarm rules/);
search.value='';search.events.input();
filter.value='No data';filter.events.change();
assert.equal(table.children.length,1);
assert.match(table.textContent,/Port counter/);
assert.deepEqual(timers,[30000,1000]);
console.log('Configured readings UI fixture passed');
