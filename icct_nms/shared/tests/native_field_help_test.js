'use strict';
const fs = require('fs');
const vm = require('vm');
const assert = require('assert/strict');
const source = fs.readFileSync(__dirname + '/../js/help-tooltip.js', 'utf8');
const start = source.indexOf('    function nativeFieldHelp(');
const end = source.indexOf('    const helpNodes', start);
const context = {
    nativeHelp: {
        data_source: { active: 'Native collection switch' },
        network: { name: 'Network name', total_ips: 'Address count' },
        site: { name: 'Site name' },
        device: { snmp_timeout: 'SNMP wait', hostname: 'Device address' },
        device_rule: { host_template_id: 'Rule template' },
        graph_rule: { name: 'Graph rule name' },
    },
};
vm.createContext(context);
vm.runInContext(source.slice(start, end), context);
const get = (scope, field) => context.nativeFieldHelp({ closest: selector => selector === scope }, { dataset: {}, ...field });
assert.equal(get('#networkEditor', { name: 'name' }), 'Network name');
assert.equal(get('#site-editor', { name: 'name' }), 'Site name');
assert.equal(get('#networkEditor', { id: 'network_total_ips' }), 'Address count');
assert.equal(get('', { name: 'snmp_timeout' }), 'SNMP wait');
assert.equal(get('', { name: 'device_rule[host_template_id]' }), 'Rule template');
assert.equal(get('', { dataset: { graphField: 'name' } }), 'Graph rule name');
assert.equal(get('', { name: 'name' }), '');
assert.equal(get('#networkEditor', { name: 'hostname' }), '');
assert.equal(context.nativeFieldHelp({}, null), '');
console.log('Native help field matching tests passed');

assert.equal(get('', {dataset: {nativeHelpScope: 'data_source', nativeHelpKey: 'active'}}), 'Native collection switch');
assert.equal(context.nativeFieldHelp({dataset: {nativeHelpScope: 'data_source', nativeHelpKey: 'active'}}, null), 'Native collection switch');
// Exercise the real initializer: native metadata wins; authored addon help survives ranges.
const initStart = source.indexOf('    function initializeHelp(');
const initEnd = source.indexOf('    initializeHelp();', initStart);
let currentLabel, currentNative = '';
Object.assign(context, {
    document: {}, fieldHelp: { timeout: 'Fallback wait.' }, siteFieldHelp: {}, gnssFieldHelp: {}, connectionFieldHelp: {},
    helpControl: label => label.field,
    nativeFieldHelp: () => currentNative,
    helpNodes: (root, selector) => selector === '.field-label, .radio-group legend, label[for]' ? [currentLabel] : [],
    addFieldHelp: (label, text) => { label.icon.dataset.tooltip = text; },
});
vm.runInContext(source.slice(initStart, initEnd), context);
currentLabel = {
    dataset: {}, textContent: 'Timeout (ms)', closest: () => null,
    icon: {dataset: {tooltip: 'Addon-specific timing and validation details.'}},
    querySelector() { return this.icon; },
    field: {name: 'timeout', type: 'number', readOnly: false, getAttribute: key => ({min: '0', max: '99999'})[key], hasAttribute: () => true},
};
context.initializeHelp();
assert.equal(currentLabel.icon.dataset.tooltip, 'Addon-specific timing and validation details.');
currentNative = 'Installed Cacti timeout description.';
context.initializeHelp();
assert.equal(currentLabel.icon.dataset.tooltip, currentNative);
currentNative = '';
currentLabel.icon.dataset.tooltip = '';
context.initializeHelp();
assert.equal(currentLabel.icon.dataset.tooltip, 'Fallback wait. Range: 0–99999 ms.');
context.initializeHelp();
assert.equal(currentLabel.icon.dataset.tooltip, 'Fallback wait. Range: 0–99999 ms.');
console.log('Native priority, addon preservation and repeated initialization tests passed');
