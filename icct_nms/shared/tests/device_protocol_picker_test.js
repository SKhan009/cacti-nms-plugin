'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright');
const source = fs.readFileSync(__dirname + '/../js/inventory.js', 'utf8');
const picker = source.slice(source.indexOf('const picker = document.querySelector(\'#protocol-picker\')'),
    source.indexOf('// Switch credential controls'));
const wizard = fs.readFileSync(__dirname + '/../../inventory/js/wizard.js', 'utf8');
const start = wizard.indexOf('const visible = [...panels.querySelectorAll');
assert(start > 0);
const serialize = wizard.slice(start, wizard.indexOf('\n                }', start));
(async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        page.setDefaultTimeout(3000);
        const keys = ['snmp', 'ssh', 'syslog'];
        for (const editing of [false, true]) {
            await page.setContent(`<div id="device-wizard" data-device-id="${editing ? 2 : 0}">
                <button id="add-protocol">Add</button>
                <dialog id="protocol-picker" data-replace-selection><div id="protocol-options">
                ${keys.map(k => `<input type="checkbox" data-protocol-target="${k}">`).join('')}
                </div><button id="confirm-protocols">Apply</button></dialog>
                ${keys.map(k => `<details class="protocol-item" id="protocol-${k}" ${k === 'snmp' ? '' : 'hidden'}>
                    <summary class="protocol-enable"><input type="checkbox" ${k === 'snmp' ? 'checked' : ''}></summary>
                </details>`).join('')}</div>`);
            await page.addScriptTag({content: `(() => { ${picker} })();
                window.selection = () => {
                    const panels = document.querySelector('#device-wizard'), data = new FormData();
                    ${serialize}
                    return [...data.values()].map(value => JSON.parse(value));
                };`});
            for (const selected of [['ssh'], ['ssh', 'syslog'], ['snmp', 'ssh', 'syslog'], ['snmp']]) {
                await page.click('#add-protocol');
                for (const key of keys) await page.locator('[data-protocol-target="' + key + '"]').setChecked(selected.includes(key));
                await page.click('#confirm-protocols');
                assert.deepEqual(await page.evaluate(() => window.selection()), [selected, selected]);
            }
        }
        console.log('PASS single and multiple protocol selections in the add/edit picker');
    } finally { await browser.close(); }
})().catch(e => {console.error(e); process.exitCode = 1;});
