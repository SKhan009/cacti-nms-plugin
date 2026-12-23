const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const script = fs.readFileSync(__dirname+'/../../inventory/discovery/js/discovery-protocol.js','utf8');
for (const network of [false,true]) {
    const field = () => ({container:{},closest(){return this.container;}});
    const port = field(), snmp = field(), extra = field();
    port.value = '2229';
    const form = { elements:{ssh_port:port,snmp_id:snmp,add_to_cacti:network ? field() : null},
        querySelectorAll:selector=>selector.includes('scan_methods') ? [extra] : [] };
    let update;
    const mode = {value:'snmp',form,addEventListener:(_,fn)=>{update=fn;}};
    vm.runInNewContext(script,{document:{getElementById:()=>mode}});
    assert.ok(port.disabled && snmp.required);
    mode.value='ssh'; update();
    assert.ok(snmp.disabled && port.required && extra.disabled);
    if (network) assert.ok(form.elements.add_to_cacti.disabled);
    mode.value='both'; update();
    assert.ok(!port.disabled && !snmp.disabled && !extra.disabled);
    assert.equal(port.value,'2229');
}
console.log('PASS: manual and network protocol selection, field isolation and port retention.');
