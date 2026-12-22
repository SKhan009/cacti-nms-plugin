'use strict';
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(path.join(__dirname, '../../dashboard/widgets/js/dashboard.js'), 'utf8');
const start = source.indexOf('    function move(key, target, after)');
const end = source.indexOf('    const peerStorageKey', start);
function target() {
    const listeners = new Map(), classes = new Set();
    return {
        classList: { add(...values) { values.forEach(x => classes.add(x)); },
            remove(...values) { values.forEach(x => classes.delete(x)); }, contains(x) { return classes.has(x); } },
        addEventListener(name, callback) { listeners.set(name, callback); },
        emit(name, event) { listeners.get(name)?.(event); },
        style: {},
    };
}
function fixture() {
    const list = ['topology', 'alarms', 'ack', 'ports'];
    const side = {}, extra = {};
    const cards = list.slice(1).map((key, i) => {
        const node = target(), header = target(), grip = target();
        const x = i === 2 ? 0 : 200, y = i === 2 ? 200 : i * 100;
        Object.assign(node, { dataset: { widget: key }, header, grip, parentElement: i === 2 ? extra : side,
            getBoundingClientRect() { return { left: x, right: x + 180, top: y, bottom: y + 90, width: 180, height: 90 }; } });
        let capture;
        Object.assign(header, { closest: () => node, querySelector: () => grip,
            setPointerCapture(id) { capture = id; }, hasPointerCapture(id) { return capture === id; },
            releasePointerCapture(id) { capture = null; this.emit('lostpointercapture', { pointerId: id }); } });
        grip.focus = () => {};
        return node;
    });
    const document = target(), window = target(), body = target();
    body.append = () => {};
    Object.assign(document, { body, querySelectorAll: selector => selector === '.dashboard-card header'
        ? cards.map(card => card.header) : cards });
    const grid = { getBoundingClientRect: () => ({ left: 0, right: 400, top: 0, bottom: 300 }),
        querySelectorAll: () => cards };
    let saves = 0, layouts = 0;
    const context = { document, window, grid, side, names: {}, widgets: () => list,
        layout: () => layouts++, save: () => saves++, element: () => ({ style: {}, remove() {} }),
        requestAnimationFrame: () => 1, cancelAnimationFrame() {} };
    vm.runInNewContext(source.slice(start, end), context);
    return { list, document, window, cards, body, saves: () => saves, layouts: () => layouts };
}
function event(x, y, props = {}) {
    return { clientX: x, clientY: y, pointerType: 'mouse', pointerId: 1, isPrimary: true, button: 0,
        target: { closest: () => null }, preventDefault() {}, ...props };
}
for (const pointerType of ['mouse', 'touch', 'pen']) {
    const f = fixture(), card = f.cards[0];
    assert.equal(card.header.draggable, false);
    assert.equal(card.grip.draggable, false);
    card.header.emit('pointerdown', event(240, 30, { pointerType }));
    f.document.emit('pointermove', event(240, 170, { pointerType }));
    assert.ok(f.body.classList.contains('dashboard-dragging'));
    f.document.emit('pointerup', event(240, 170, { pointerType }));
    assert.deepEqual(f.list, ['topology', 'ack', 'alarms', 'ports']);
    assert.equal(f.saves(), 1);
    assert.equal(f.layouts(), 1);
    assert.equal(card.header.hasPointerCapture(1), false);
    assert.equal(f.body.classList.contains('dashboard-dragging'), false);
}
for (const cancel of ['pointercancel', 'escape', 'outside', 'lostpointercapture', 'blur']) {
    const f = fixture(), card = f.cards[0];
    card.header.emit('pointerdown', event(240, 30));
    f.document.emit('pointermove', event(240, 170));
    if (cancel === 'escape') f.document.emit('keydown', { key: 'Escape' });
    else if (cancel === 'outside') f.document.emit('pointerup', event(900, 900));
    else if (cancel === 'lostpointercapture') card.header.emit(cancel, { pointerId: 1 });
    else if (cancel === 'blur') f.window.emit('blur', {});
    else f.document.emit(cancel, event(240, 170));
    assert.deepEqual(f.list, ['topology', 'alarms', 'ack', 'ports']);
    assert.equal(f.saves(), 0);
    assert.equal(f.body.classList.contains('dashboard-dragging'), false);
}
// Controls are not drag handles, and a click/sub-threshold movement does not save.
for (const mode of ['button', 'click', 'expanded', 'secondary']) {
    const f = fixture(), card = f.cards[0];
    if (mode === 'expanded') card.classList.add('widget-expanded');
    card.header.emit('pointerdown', event(240, 30, mode === 'button' ?
        { target: { closest: () => ({}) } } : mode === 'secondary' ? { isPrimary: false } : {}));
    f.document.emit('pointermove', event(240, mode === 'click' ? 32 : 170));
    f.document.emit('pointerup', event(240, mode === 'click' ? 32 : 170));
    assert.equal(f.saves(), 0);
}
const f = fixture();
f.cards[0].grip.emit('keydown', { key: 'ArrowDown', preventDefault() {} });
assert.deepEqual(f.list, ['topology', 'ack', 'alarms', 'ports']);
assert.equal(f.saves(), 1);
console.log('PASS: mouse/touch/pen reorder and save, cancelled drags do not save, buttons and keyboard retain behavior.');
