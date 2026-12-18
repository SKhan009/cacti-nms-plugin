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
const search = new Element('input'), category = new Element('select'), filter = new Element('select'), status=new Element('p');
const lookup={'#device-reading-search':search,'#device-reading-category':category,'#device-reading-status-filter':filter};
panel.querySelector=k=>lookup[k];
const data=new Element('script');
data.textContent=JSON.stringify({poller_seconds:60,rows:[
    {key:'.1.3.6.1.1',oid:'.1.3.6.1.1',name:'Battery charge',category:'UPS',source:'Cacti',reading:'86',units:'%',status:'Fresh',rules:[{name:'Low',enabled:true,state:'Normal'}],configurations:[]},
    {key:'.1.3.6.1.2',oid:'.1.3.6.1.2',name:'Port counter',category:'Interfaces',source:'Cacti',reading:'—',status:'No data',rules:[],configurations:[]},
    {source:'Cacti',key:'ds:20:polling_time',oid:'',name:'Polling time',reading:'0.008',status:'Fresh'},
    {source:'Diagnostics',name:'Latency',reading:'1'},
    {source:'NTP',name:'Offset',reading:'2'},
    {source:'Cacti',name:'Unresolved metric',oid:'ifOperStatus.1'},
    {source:'Cacti',name:'Invalid OID',oid:'ds:1'}
]});
const doc={'#device-live-readings':table,'#device-readings-panel':panel,'#device-reading-data':data,'#device-live-readings-status':status,'#view-fcaps':new Element('section')};
let timers=[];
const context={document:{querySelector:k=>doc[k] || null,createElement:t=>new Element(t),createDocumentFragment:()=>new Element('fragment'),createTextNode:t=>({textContent:t}),addEventListener(){}},
    window:{addEventListener(){},icctRefreshMs:30000},location:{search:'?id=39'},URLSearchParams,Date,Option:function(label,value){return Object.assign(new Element('option'),{textContent:label,value});},
    setInterval:(_fn,ms)=>timers.push(ms)};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../inventory/js/device-live-readings.js'),'utf8'),context);
assert.equal(table.children.length,2);
assert.match(status.textContent,/60 seconds/);
assert.equal(table.children[0].children.length,7);
assert.equal(table.children[0].children[0].textContent,'.1.3.6.1.1');
assert.equal(table.children[0].children[3].textContent,'%');
assert.doesNotMatch(table.textContent,/Polling time|Latency|Offset|Unresolved|Invalid/);
assert.deepEqual(category.children.map(c=>c.value),['','Interfaces','UPS']);
search.value='Battery';search.events.input();
assert.equal(table.children.length,1);
assert.equal(table.children[0].children[5].tagName,'td');
search.value='.1.3.6.1.2';search.events.input();
assert.equal(table.children.length,1);
assert.match(table.textContent,/Port counter/);
search.value='';search.events.input();
filter.value='No data';filter.events.change();
assert.equal(table.children.length,1);
assert.match(table.textContent,/Port counter/);
filter.value='';filter.events.change();
category.value='Interfaces';category.events.change();
assert.equal(table.children.length,1);
assert.match(table.textContent,/Port counter/);
search.value='not present';search.events.input();
assert.equal(table.children[0].children[0].colSpan,7);
assert.match(table.textContent,/No OIDs match/);
assert.deepEqual(timers,[30000,1000]);
const template=fs.readFileSync(path.join(__dirname,'../../inventory/templates/device_readings_panel.php'),'utf8');
assert.doesNotMatch(template,/reading-summary|reading-detail|Show numeric OIDs/);
assert.match(template,/<th>OID<\/th>/);
console.log('Configured readings UI fixture passed');
