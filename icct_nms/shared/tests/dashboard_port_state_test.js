const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(path.join(__dirname, '../../dashboard/widgets/js/dashboard.js'), 'utf8');
const start = source.indexOf('    const portLinkColors');
const end = source.indexOf('    function portsOverview', start);
const context = vm.createContext({});
vm.runInContext(source.slice(start, end) + '; this.color=portLinkColor; this.available=portAvailability;', context);
for (const [tone, expected, label] of [
    ['up','#24a148','In use'], ['amber','#ffb000','Unoccupied (link down)'],
    ['down','#da1e28','Unoccupied (link down)'], ['unknown','#8d8d8d','Unknown'],
]) {
    for (const severity of ['Critical','Major','Minor','Warning','Information','Normal','Unmonitored']) {
        const port = {link_tone:tone, alarm_state:severity};
        assert.equal(context.color(port,true), expected);
        assert.equal(context.available(port,true), label);
        assert.equal(context.color(port,false), '#8d8d8d');
        assert.equal(context.available(port,false), 'Unknown');
    }
}
assert.equal(context.color({alarm_state:'Critical'},true),'#8d8d8d');
assert.equal(context.color({link_tone:'constructor'},true),'#8d8d8d');
assert.ok(source.includes('dot.style.background = portLinkColor(port, fresh);'));
assert.ok(!source.includes('colors[port.alarm_state]'));
assert.ok(!source.includes('ports-status-legend'), 'Keep the compact and expanded ports widget free of a legend');
assert.ok(source.includes("['Alarm state', port.alarm_state || 'Unmonitored']"));
console.log('PASS: dashboard uses link colours independently of alarm severity, including stale and unknown readings.');

assert.equal(context.color({display_state:{tone:'up',retained:['oper']},alarm_state:'Major'},false),'#24a148');
assert.equal(context.available({display_state:{tone:'up',retained:['oper']}},false),'In use');
assert.equal(context.color({display_state:{tone:'down',retained:['oper']}},false),'#da1e28');
assert.equal(context.color({display_state:{tone:'unknown',retained:[]}},true),'#8d8d8d');
console.log('PASS: explicitly last-reported state retains its colour during a missed poll.');
