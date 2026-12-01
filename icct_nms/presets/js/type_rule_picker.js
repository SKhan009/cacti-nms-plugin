/* Rule selectors retain the native editors and draft serializers inside accordion rows. */
(() => {
    'use strict';
    const form = document.querySelector('#device-type-editor');
    if (!form) return;
    for (const editor of document.querySelectorAll('select[data-multi-key]:not([data-multi-key="snmp_ids"])')) {
        const key = editor.dataset.multiKey;
        const graph = key === 'graph_rule_ids';
        const kind = graph ? 'Graph' : 'Device';
        const panel = editor.closest('[data-type-panel]');
        const selected = new Set(JSON.parse(editor.dataset.multiSelected).map(String));
        const originalCreate = panel.querySelector('[data-create-rule]');
        const originalActions = originalCreate.closest('.type-create-actions');
        const body = document.createElement('div');
        body.className = 'type-rule-body';
        const parking = document.createElement('div');
        parking.hidden = true;
        editor.closest('label').hidden = true;
        // Move, rather than clone, so field IDs, draft state and event handlers remain intact.
        for (const child of [...panel.children]) {
            if (child !== originalActions && child.tagName !== 'SCRIPT') body.append(child);
        }
        parking.append(body);
        originalActions.remove();
        const trigger = document.createElement('button');
        trigger.type = 'button'; trigger.className = 'type-rule-add';
        trigger.textContent = '+ Add ' + kind + ' Rule';
        trigger.setAttribute('aria-haspopup', 'dialog');
        trigger.setAttribute('aria-expanded', 'false');
        const list = document.createElement('div');
        list.className = 'type-rule-list';
        const empty = document.createElement('p');
        empty.className = 'type-rule-empty'; empty.textContent = 'No ' + kind.toLowerCase() + ' rules selected.';
        const dialog = document.createElement('dialog');
        dialog.className = 'protocol-picker type-rule-dialog';
        dialog.id = key + '-picker';
        dialog.setAttribute('aria-label', 'Select ' + kind.toLowerCase() + ' rules');
        trigger.setAttribute('aria-controls', dialog.id);
        const title = document.createElement('h3'); title.textContent = 'Select ' + kind.toLowerCase() + ' rules';
        const search = document.createElement('input');
        search.type = 'search'; search.placeholder = 'Search rules'; search.setAttribute('aria-label', 'Search ' + kind.toLowerCase() + ' rules');
        const toolbar = document.createElement('div'); toolbar.className = 'type-multi-toolbar';
        function button(text, className = '') {
            const b = document.createElement('button'); b.type = 'button'; b.textContent = text; b.className = className; return b;
        }
        const all = button('Select all'); const clear = button('Clear'); toolbar.append(all, clear);
        const options = document.createElement('div'); options.className = 'type-multi-options';
        const footer = document.createElement('div'); footer.className = 'type-rule-dialog-actions';
        const cancel = button('Cancel', 'button'); const apply = button('Apply', 'button primary');
        originalCreate.textContent = '+ Create new ' + kind.toLowerCase() + ' rule';
        originalCreate.className = 'type-rule-create';
        footer.append(originalCreate, cancel, apply);
        dialog.append(title, search, toolbar, options, footer);
        panel.append(trigger, list, empty, parking, dialog);
        let pending = new Set(); let expanded = null; let internal = false;
        const rows = new Map();
        const catalogue = () => [...editor.options].filter(option => /^[1-9]\d*$/.test(option.value));
        const caption = id => [...editor.options].find(option => option.value === id)?.textContent.trim() || 'Rule #' + id;
        function choose(id) {
            if (editor.value === id) return;
            internal = true;
            editor.value = id;
            editor.dispatchEvent(new Event('change', {bubbles:true}));
            internal = false;
        }
        function openRow(id) {
            expanded = id;
            choose(id);
            for (const [rowId, row] of rows) {
                const open = rowId === id;
                row.toggle.setAttribute('aria-expanded', String(open));
                row.content.hidden = !open;
                if (open) row.content.append(body);
            }
        }
        function render() {
            parking.append(body);
            rows.clear(); list.replaceChildren();
            const ids = [...selected];
            if (editor.value === 'new') ids.push('new');
            if (!ids.includes(expanded)) expanded = null;
            for (const [index, id] of ids.entries()) {
                const row = document.createElement('section'); row.className = 'type-rule-row';
                const header = document.createElement('div'); header.className = 'type-rule-row-heading';
                const toggle = button('', 'type-rule-toggle');
                toggle.id = key + '-rule-' + id;
                const chevron = document.createElement('span'); chevron.className = 'accordion-chevron'; chevron.setAttribute('aria-hidden','true');
                const number = document.createElement('span'); number.textContent = (index + 1) + ')'; number.setAttribute('aria-hidden','true');
                const name = document.createElement('span'); name.textContent = id === 'new' ? 'New ' + kind.toLowerCase() + ' rule' : caption(id);
                toggle.append(chevron, number, name);
                const badge = document.createElement('span'); badge.className = 'type-rule-badge'; badge.textContent = id === 'new' ? 'New rule' : 'Rule #' + id;
                const remove = button('', 'type-rule-remove');
                remove.setAttribute('aria-label', 'Remove ' + (id === 'new' ? 'new rule' : caption(id)));
                remove.title = 'Remove from device type';
                const svg = document.createElementNS('http://www.w3.org/2000/svg','svg');
                svg.setAttribute('viewBox','0 0 24 24'); svg.setAttribute('aria-hidden','true');
                const path = document.createElementNS('http://www.w3.org/2000/svg','path');
                path.setAttribute('d','M5 6h14M9 6V3h6v3M7 6l1 15h8l1-15M10 10v7M14 10v7'); svg.append(path); remove.append(svg);
                const content = document.createElement('div'); content.id = toggle.id + '-details'; content.hidden = true;
                content.setAttribute('role','region'); content.setAttribute('aria-labelledby',toggle.id);
                toggle.setAttribute('aria-controls',content.id); toggle.setAttribute('aria-expanded','false');
                header.append(toggle,badge,remove); row.append(header,content); list.append(row);
                rows.set(id,{toggle,content});
                toggle.addEventListener('click', () => {
                    if (expanded === id) {
                        expanded = null; content.hidden = true; toggle.setAttribute('aria-expanded','false'); parking.append(body);
                    } else openRow(id);
                });
                remove.addEventListener('click', () => {
                    selected.delete(id);
                    if (editor.value === id) choose([...selected][0] || '');
                    render();
                    (rows.get([...selected][Math.min(index,selected.size-1)])?.toggle || trigger).focus();
                });
            }
            empty.hidden = ids.length > 0;
            if (expanded !== null) openRow(expanded);
        }
        function drawOptions() {
            options.replaceChildren();
            const term = search.value.trim().toLowerCase();
            for (const option of catalogue()) {
                const row = document.createElement('label'); row.hidden = !option.textContent.toLowerCase().includes(term);
                const checkbox = document.createElement('input'); checkbox.type = 'checkbox'; checkbox.value = option.value; checkbox.checked = pending.has(option.value);
                const text = document.createElement('span'); text.textContent = option.textContent.trim(); row.append(checkbox,text); options.append(row);
                checkbox.addEventListener('change', () => checkbox.checked ? pending.add(option.value) : pending.delete(option.value));
            }
        }
        trigger.addEventListener('click', () => {
            pending = new Set(selected); search.value = ''; drawOptions(); dialog.showModal(); trigger.setAttribute('aria-expanded','true'); search.focus();
        });
        dialog.addEventListener('close', () => { trigger.setAttribute('aria-expanded','false'); trigger.focus(); });
        cancel.addEventListener('click', () => dialog.close());
        search.addEventListener('input', drawOptions);
        all.addEventListener('click', () => { for (const option of catalogue()) if (option.textContent.toLowerCase().includes(search.value.trim().toLowerCase())) pending.add(option.value); drawOptions(); });
        clear.addEventListener('click', () => { pending.clear(); drawOptions(); });
        apply.addEventListener('click', () => {
            selected.clear(); for (const id of pending) selected.add(id);
            if (editor.value !== 'new' && !selected.has(editor.value)) choose([...selected][0] || '');
            render(); dialog.close();
        });
        originalCreate.addEventListener('click', () => { dialog.close(); rows.get('new')?.toggle.focus(); });
        editor.addEventListener('change', () => {
            if (internal) return;
            if (/^[1-9]\d*$/.test(editor.value)) selected.add(editor.value);
            expanded = editor.value || null;
            render();
        });
        new MutationObserver(() => { if (dialog.open) drawOptions(); }).observe(editor,{childList:true});
        form.addEventListener('formdata', event => {
            event.formData.set(key + '_present','1'); event.formData.delete(key+'[]');
            for (const id of selected) event.formData.append(key+'[]',id);
        });
        if (editor.value === 'new') expanded = 'new';
        else if (!selected.has(editor.value)) choose([...selected][0] || '');
        render();
    }
})();
