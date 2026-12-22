const fs = require('node:fs');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = fs.readFileSync(__dirname + '/../../protocols/ssh/js/terminal.js','utf8');
const calls = [];
let hostId = '2', redirect = false;
const context = {
    window:{location:{href:'https://example.test/terminal'}}, root:{dataset:{hostId:'2'}},
    URLSearchParams, endpoint:'https://example.test/console',
    DOMParser:class { parseFromString(){return {
        querySelector:()=>({value:'fresh'}),getElementById:()=>({dataset:{hostId}})
    };}},
    async fetch(url, options) {
        calls.push(options);
        assert.equal(options.redirect,'manual');
        assert.equal(options.credentials,'same-origin');
        return {ok:!redirect, headers:{get:()=>options.method==='GET'?'text/html':'application/json'},
            text:async()=>'',json:async()=>({ok:true,result:{}})};
    }
};
vm.runInNewContext("let token='old';"+source.slice(source.indexOf('    function body('),
    source.indexOf('    function closeAuthorization(')),context);
(async()=>{
    for (const action of ['test','open']) {
        assert.match(source,new RegExp("await refreshToken\\(\\);[^{}]*?await request\\('"+action+"'"));
        await context.refreshToken();
        await context.request(action);
        assert.equal(calls.at(-1).body.get('__csrf_magic'),'fresh');
    }
    hostId='9';
    await assert.rejects(context.refreshToken(),/expired/);
    redirect=true;
    await assert.rejects(context.refreshToken(),/expired/);
    assert.deepEqual(calls.map(c=>c.method),['GET','POST','GET','POST','GET','GET']);
    console.log('PASS: refresh before test/open, reject wrong device and redirect without replay.');
})().catch(e=>{console.error(e);process.exitCode=1;});
