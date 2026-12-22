const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
let timer, requestCount = 0, attempt = 100, graphRefreshes = 0;
const reading = {dataset:{ntpLive:'authenticated'},hasAttribute:name=>name==='data-ntp-numeric',textContent:''};
const panel = {hidden:true,
 querySelector:selector=>selector==='#ntp-history-results'?{}:null,
 querySelectorAll:selector=>selector==='[data-ntp-live]'?[reading]:[]};
const graphs = {hidden:false,querySelector:()=>({})};
const document = {hidden:false,querySelector:selector=>({'#view-ntp':panel,'#view-graphs':graphs}[selector] || null),addEventListener(){},dispatchEvent(event){
 assert.equal(event.type,'icct-ntp-graphs-updated');graphRefreshes++;
}};
const context = {document,window:{addEventListener(){}},location:{href:'https://cacti.test/cacti/plugins/icct_nms/inventory/controllers/device.php?id=2&view=1#view-graphs',search:'?id=2&view=1'},URL,URLSearchParams,Date,Math,CustomEvent:class {constructor(type){this.type=type;}},
 setInterval:fn=>{timer=fn;},fetch:async url=>{requestCount++;assert.equal(new URL(url,'https://cacti.test').searchParams.get('scope'),'ntp');return {ok:true,redirected:false,headers:{get:()=> 'application/json'},json:async()=>({ntp:{attempted_epoch:attempt,sample:{},readings:{authenticated:0}}})};}};
vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname,'../../inventory/js/device-live-readings.js'),'utf8'),context);
// The interval starts refresh() without returning its promise. Drain the mocked fetch and JSON microtasks.
async function tick() {
 timer();
 await new Promise(resolve=>setImmediate(resolve));
}
(async()=>{
 await tick();
 assert.equal(requestCount,1,'Main Graphs tab must poll when it contains NTP graphs');
 assert.equal(reading.textContent,'0.000','Actual false/zero reading must display');
 assert.equal(graphRefreshes,1,'Refresh must delegate to shared graph controls');
 await tick();assert.equal(graphRefreshes,1,'Same observation should not reload graphs');
 attempt++;await tick();assert.equal(graphRefreshes,2);
 graphs.hidden=true;await tick();assert.equal(requestCount,3,'Hidden graphs must not poll');
 panel.hidden=false;await tick();assert.equal(requestCount,4,'NTP readings still refresh');
 assert.equal(graphRefreshes,2,'Readings refresh must not reload hidden graphs');
 document.hidden=true;await tick();assert.equal(requestCount,4,'Background page must not poll');
 console.log('PASS: main Graphs refresh delegates to shared controls; unchanged observations, hidden graphs and background pages do not reload graphs.');
})().catch(error=>{console.error(error);process.exit(1);});
