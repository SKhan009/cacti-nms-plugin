'use strict';
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(path.join(__dirname, '../../presets/js/presets.js'), 'utf8');
const template = fs.readFileSync(path.join(__dirname, '../../presets/templates/device_types.php'), 'utf8');
const start = source.indexOf('function openTypeEditor(');
const end = source.indexOf('function navigateTypeEditor(', start);
const element = () => ({ value: '', hidden: false, textContent: '', focus() {}, removeAttribute() {},
    setCustomValidity() {} });
const elements = Object.fromEntries(['type_id', 'type_name', 'rack_id', 'cross_launch_url', 'notes',
    'category_id', 'physical_ports', 'icon', 'shape', 'display_network', 'display_rack',
    'remove_image', 'device_image'].map(name => [name, element()]));
const triggers = { category_id: 'None', rack_id: 'Unassigned' };
const options = { category_id: { 0: 'None', 4: 'Computer', 8: 'Network' },
    rack_id: { 0: 'Unassigned', 7: 'Rack A' } };
for (const name of Object.keys(triggers)) {
    elements[name].dispatchEvent = event => {
        assert.equal(event.type, 'change');
        assert.equal(event.bubbles, true);
        // inventory.js changes its visible searchable label on the native change event.
        triggers[name] = options[name][elements[name].value];
    };
}
const nodes = new Map();
const context = {
    typeEditor: { elements, reset() { for (const field of Object.values(elements)) field.value = ''; },
        querySelector() { return element(); } },
    typeShell: {}, protocolSections: [], initialTypeStep: 0, clearTypeImagePreview() {},
    selectTypeProtocols() {}, updateTypeSaveState() {}, showTypeStep() {}, closeIconPicker() {},
    updateTypeIcon() {}, Event: class { constructor(type, options) { this.type = type; Object.assign(this, options); } },
    document: { querySelector(id) { if (!nodes.has(id)) nodes.set(id, element()); return nodes.get(id); } },
};
vm.runInNewContext(source.slice(start, end), context);
context.openTypeEditor({ type_id: 'camera', name: 'Camera', category_id: 4, rack_id: 7 });
assert.equal(elements.category_id.value, 4);
assert.equal(triggers.category_id, 'Computer');
assert.equal(triggers.rack_id, 'Rack A');
context.openTypeEditor({ type_id: 'switch', name: 'Switch', category_id: 8, rack_id: 0 });
assert.equal(triggers.category_id, 'Network');
assert.equal(triggers.rack_id, 'Unassigned');
context.openTypeEditor();
assert.equal(triggers.category_id, 'None');
assert.equal(triggers.rack_id, 'Unassigned');
assert.ok(template.includes("$typeValues['category_id'] ?? $editingType['category_id'] ?? 0"),
    'Server selects stored segment before the searchable control is initialized; posted 0 remains valid.');
assert.ok(template.includes("$typeValues['rack_id'] ?? $editingType['rack_id'] ?? 0"));
console.log('PASS: Edit Device Type synchronizes saved Segment/Rack labels and Add stays unassigned.');
