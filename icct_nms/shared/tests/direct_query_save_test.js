const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(path.join(__dirname,'../../inventory/js/wizard.js'),'utf8');
const start = source.indexOf('    async function saveQuery(');
const end = source.indexOf("    wizard.addEventListener('change'", start);
const posts = [], updates = [], alerts = [];
const ctx = vm.createContext({
    busy:false, id:101, basic:{dataset:{}}, wizard:{inert:false},
    FormData: class extends Map {constructor(form){super(Object.entries(form.values));}},
    post:async data=>{ posts.push(Object.fromEntries(data)); return {queries:'saved', message:'Saved'}; },
    refreshQueryTable:(...args)=>updates.push(args), icctInlineMessage:()=>{},
    icctShowMessage:opts=>{alerts.push(opts);return false;}
});
vm.runInContext(source.slice(start,end),ctx);
const form = {isConnected:true, closest:()=> 'queries', dataset:{queryName:'Partitions'},
    values:{action:'add_data_query',snmp_query_id:'46',reindex_method:'1'}};
(async()=>{
    assert(!source.includes('Added to draft'));
    await ctx.saveQuery(form);
    assert.deepEqual(posts,[form.values]);
    assert.deepEqual(updates,[['queries','saved','46']]);
    assert(!ctx.busy && !ctx.wizard.inert);
    ctx.id=0;
    await ctx.saveQuery(form);
    assert.equal(posts.length,1);
    ctx.id=101;
    form.values.action='remove_data_query';
    await ctx.saveQuery(form);
    assert.equal(posts.length,1);
    assert(alerts.at(-1).confirm);
    form.values.action='add_data_query';
    ctx.post=async()=>{throw Error('Failed');};
    await ctx.saveQuery(form);
    assert.equal(updates.length,1);
    assert.equal(alerts.at(-1).text,'Failed');
    assert(!ctx.busy && !ctx.wizard.inert);
    console.log('PASS: immediate query save, new device guard, removal confirmation and failure handling.');
})().catch(error=>{console.error(error); process.exitCode=1;});
