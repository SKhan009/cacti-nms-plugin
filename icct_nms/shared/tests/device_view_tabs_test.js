const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');

const ports = fs.readFileSync(path.join(root, 'ports/templates/device_view_ports.php'), 'utf8');
const deviceView = fs.readFileSync(path.join(root, 'inventory/templates/device_view.php'), 'utf8');
const portInclude = deviceView.indexOf("'/../../ports/templates/device_view_ports.php'");
assert.ok(portInclude > 0);
assert.ok(deviceView.indexOf('$display = static function') < portInclude);
assert.ok(deviceView.indexOf('$display($rule[', portInclude) > portInclude);
// PHP's included files share the parent's scope: assigning this name would
// replace the formatter and abort subsequent panels before footer scripts load.
assert.doesNotMatch(ports, /\$display\s*=/);
assert.equal((ports.match(/\$portReading = \$portDisplay\(\$port\);/g) || []).length, 2);
console.log('PASS: port partial no longer overwrites the device-view display formatter.');

const source = fs.readFileSync(path.join(root, 'shared/js/inventory.js'), 'utf8');
const start = source.indexOf('// Read-only device tabs never submit configuration');
const end = source.indexOf('// Close the protocol picker', start);
assert.ok(start >= 0 && end > start);
const keys = ['details','graphs','diagnostics','ports','fcaps','syslog','traps','netflow','ntp','records'];
function harness(available, locationUrl) {
    const handlers = {};
    const location = new URL(locationUrl);
    const tabs = keys.map(key => ({
        dataset:{deviceViewTab:key},
        href:'device.php?id=34&view=1' + (key === 'ntp' ? '&ntp_tab=history' : '') + '#view-' + key,
        current:false, attrs:{},
        classList:{toggle(name,value){ assert.equal(name,'current'); tabs.find(t=>t.dataset.deviceViewTab===key).current=value; }},
        setAttribute(name,value){this.attrs[name]=value;},
        removeAttribute(name){delete this.attrs[name];},
    }));
    const panels = available.map(key=>({dataset:{deviceViewPanel:key},hidden:key!=='details'}));
    vm.runInNewContext(source.slice(start,end), {
        URL, location,
        document:{querySelectorAll(selector){return selector==='[data-device-view-tab]' ? tabs : panels;}},
        window:{addEventListener(name,handler){handlers[name]=handler;}},
    });
    function verify(key) {
        assert.equal(tabs.filter(t=>t.current).length,1);
        assert.equal(tabs.find(t=>t.current).dataset.deviceViewTab,key);
        assert.equal(tabs.find(t=>t.current).attrs['aria-current'],'page');
        assert.deepEqual(panels.filter(p=>!p.hidden).map(p=>p.dataset.deviceViewPanel),[key]);
    }
    function choose(key) {location.hash='view-'+key; handlers.hashchange(); verify(key);}
    return {tabs,panels,choose,verify};
}
const all = harness(keys,'https://example.test/device.php?id=34&view=1&tree=1#view-ports');
all.verify('ports');
for(const key of keys) all.choose(key);
all.choose('ports'); all.choose('graphs'); all.choose('ports');
assert.ok(all.tabs.find(t=>t.dataset.deviceViewTab==='graphs').href.includes('tree=1'));
assert.ok(all.tabs.find(t=>t.dataset.deviceViewTab==='ntp').href.includes('ntp_tab=history'));
const focused = harness(['ntp'],'https://example.test/device.php?id=34&view=1&ntp_tab=history#view-ntp');
focused.verify('ntp');
assert.ok(!focused.tabs.find(t=>t.dataset.deviceViewTab==='ports').href.includes('ntp_tab=history'));
assert.ok(focused.tabs.find(t=>t.dataset.deviceViewTab==='ports').href.endsWith('#view-ports'));
console.log('PASS: all ten device tabs, deep links, hash navigation and focused NTP routes select the correct panel.');
