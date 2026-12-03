const fs = require('fs');
const vm = require('vm');
const assert = require('assert');
const source = fs.readFileSync(__dirname + '/../../dashboard/topology/js/topology-configuration.js', 'utf8');
function choice(hidden = false, disabled = false) {
    const row = {hidden};
    return {checked: false, disabled, row, closest: () => row, addEventListener(event, fn) { this[event] = fn; }};
}
const native = choice(); native.name = 'automation_devices[]';
const choices = [choice(), choice(), choice(true), choice(false, true), native];
const add = {};
const document = {querySelector: () => add, querySelectorAll: () => choices};
vm.runInNewContext(source.slice(source.indexOf('    const addDevice ='), source.indexOf('    let page = 1,', source.indexOf('    const addDevice ='))) + '\nupdateSelection();', {document});
assert.equal(add.disabled, true);
native.checked = true; native.change();
assert.equal(add.disabled, false);
assert.equal(add.textContent, 'Add Device');
choices[0].checked = true; choices[0].change();
assert.equal(add.textContent, 'Review Devices (2)');
choices[2].checked = true;
choices[3].checked = true;
native.checked = false; native.change();
assert.equal(add.textContent, 'Add Device', 'Hidden and disabled selections are excluded');
choices[0].checked = false; choices[0].change();
assert.equal(add.disabled, true);
console.log('PASS: single and mixed manual selections with hidden and disabled rows excluded.');
