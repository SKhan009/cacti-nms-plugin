'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../installation/js/installation.js'), 'utf8');
function element() {
    return { dataset: {}, hidden: false, disabled: false, textContent: '',
        addEventListener(name, fn) { this[name] = fn; },
        removeAttribute(name) { delete this[name]; }, setAttribute(name, value) { this[name] = value; },
        replaceChildren() {}, append() {}, querySelector() { return element(); } };
}
(async () => {
    const timers = [];
    const actions = ['verify', 'install', 'uninstall'].map(action => Object.assign(element(), {
        dataset: { packageAction: action, target: action === 'verify' ? 'media' : 'rpm:iperf3' },
        getAttribute: () => action,
    }));
    const dialog = element();
    dialog.showModal = () => { dialog.open = true; };
    dialog.close = () => { dialog.open = false; };
    const fields = new Map();
    dialog.querySelector = selector => {
        if (!fields.has(selector)) fields.set(selector, element());
        return fields.get(selector);
    };
    const page = element(); page.dataset.endpoint = '/jobs';
    const notification = element();
    const availability = element();
    page.querySelector = selector => selector === 'dialog' ? dialog
        : selector === '[data-package-notification]' ? notification
        : selector === '[data-package-availability]' ? availability
        : selector === '[data-package-action="verify"]' ? actions[0] : element();
    page.querySelectorAll = selector => selector === '[data-package-action]' ? actions : [];
    let state = { available: false, message: 'Missing media' };
    let failure = false;
    let posts = 0;
    const context = { document: { querySelector: s => s === '[data-package-page]' ? page : null, createElement: element },
        window: { setTimeout: fn => timers.push(fn) }, URLSearchParams,
        fetch: async (_, options) => {
            if (failure) throw Error('offline');
            if (options?.method === 'POST') { posts++; return { ok: true, json: async () => ({ id: 'job1' }) }; }
            return { ok: true, json: async () => state };
        } };
    vm.runInNewContext(source, context);
    const settle = () => new Promise(setImmediate);
    const refresh = async () => { await timers.shift()(); await settle(); };
    await settle();
    assert.ok(actions.every(b => !b.disabled), 'Unavailable runner must leave actions clickable');
    failure = true; await refresh();
    assert.ok(actions.every(b => !b.disabled), 'Status errors must not lock actions');
    failure = false;
    const event = button => ({ target: { closest: selector => selector === '[data-package-action]' ? button : null } });
    page.click(event(actions[1]));
    fields.get('[data-package-confirm]').click(); await settle();
    state = { available: true, job: { id: 'job1', action: 'install', status: 'running', steps: [], completed: 0, total: 4 } };
    await refresh();
    page.click(event(actions[2])); await settle();
    assert.equal(posts, 1, 'Click during an operation must not submit a duplicate');
    dialog.close();
    state.job = { ...state.job, action: 'uninstall', status: 'complete', steps: ['Removed iperf3'], completed: 4 };
    await refresh();
    assert.equal(notification.textContent, 'Uninstall complete.');
    assert.equal(notification.hidden, false, 'Completion remains visible after closing the dialog');
    console.log('PASS: Package actions remain clickable, duplicate jobs are prevented, and uninstall completion is announced.');
})().catch(error => { console.error(error); process.exitCode = 1; });
