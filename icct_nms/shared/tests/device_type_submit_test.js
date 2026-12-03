'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../presets/js/presets.js'), 'utf8');
const fn = name => source.match(new RegExp('function ' + name + '\\([^)]*\\) \\{[\\s\\S]*?\\n\\}'))[0];
function field(value, step, valid = true) {
    return { value, willValidate: true, validity: { valid },
        setCustomValidity(message) { this.validity.valid = !message; this.message = message; },
        closest() { return { id: 'type-panel-' + step }; },
        reportValidity() { this.reported = true; }, focus() { this.focused = true; } };
}
const name = field('', 0);
const port = field('bad', 4, false);
const elements = [name, port]; elements.type_name = name; elements.type_id = { value: '' };
let selectedStep = 5;
const button = {};
const context = { typeEditor: { elements }, typeSaveButton: button,
    showTypeStep: step => { selectedStep = step; } };
vm.createContext(context); vm.runInContext(fn('updateTypeSaveState') + '\n' + fn('validateTypeSubmission'), context);
let prevented = false;
const event = { preventDefault() { prevented = true; } };
context.updateTypeSaveState(); assert.equal(button.disabled, false); assert.equal(button.textContent, 'Add');
context.validateTypeSubmission(event);
assert.equal(prevented, true); assert.equal(selectedStep, 0); assert.equal(name.focused, true);
name.value = '   '; context.validateTypeSubmission(event); assert.equal(name.validity.valid, false);
name.value = 'Switch'; prevented = false; context.validateTypeSubmission(event);
assert.equal(selectedStep, 4); assert.equal(port.focused, true); assert.equal(prevented, true);
port.validity.valid = true; prevented = false; context.validateTypeSubmission(event);
assert.equal(prevented, false, 'Valid configuration submits to the existing save handler');
elements.type_id.value = '12'; context.updateTypeSaveState(); assert.equal(button.textContent, 'Save'); assert.equal(button.disabled, false);
console.log('PASS: Add/Save stay enabled; validation focuses the first incomplete step and valid forms submit.');
