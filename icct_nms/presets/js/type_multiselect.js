(() => {
    'use strict';
    const form = document.querySelector('#device-type-editor');
    const editor = document.querySelector('#type-core-snmp-preset[data-multi-key="snmp_ids"]');
    if (!form || !editor) return;
    const selected = new Set(JSON.parse(editor.dataset.multiSelected).map(String));
    const section = editor.closest('.protocol-content');
    const label = editor.closest('label');
    const layout = label.parentElement;
    layout.hidden = true;
    const createButton = (text, className = '') => {
        const button = document.createElement('button'); button.type = 'button'; button.textContent = text; button.className = className; return button;
    };
    const trigger = createButton('+ Add SNMP Preset','type-rule-add');
    trigger.setAttribute('aria-haspopup','dialog'); trigger.setAttribute('aria-expanded','false'); trigger.setAttribute('aria-controls','type-snmp-picker');
    const list = document.createElement('div'); list.className = 'type-rule-list';
    const empty = document.createElement('p'); empty.className = 'type-rule-empty'; empty.textContent = 'No SNMP presets selected.';
    const parking = document.createElement('div'); parking.hidden = true;
    layout.after(trigger,list,empty,parking);
    const dialog = document.createElement('dialog'); dialog.id = 'type-snmp-picker'; dialog.className = 'protocol-picker type-rule-dialog'; dialog.setAttribute('aria-label','Select SNMP presets');
    const title = document.createElement('h3'); title.textContent = 'Select SNMP presets';
    const search = document.createElement('input'); search.type = 'search'; search.placeholder = 'Search SNMP presets'; search.setAttribute('aria-label','Search SNMP presets');
    const toolbar = document.createElement('div'); toolbar.className = 'type-multi-toolbar';
    const all = createButton('Select all'), clear = createButton('Clear'); toolbar.append(all,clear);
    const options = document.createElement('div'); options.className = 'type-multi-options';
    const noMatches = document.createElement('p'); noMatches.textContent = 'No matching SNMP presets.'; noMatches.setAttribute('role','status'); noMatches.hidden = true;
    const actions = document.createElement('div'); actions.className = 'type-rule-dialog-actions';
    const cancel = createButton('Cancel','button'), apply = createButton('Apply','button primary'); actions.append(cancel,apply);
    dialog.append(title,search,toolbar,options,noMatches,actions); section.append(dialog);
    let pending = new Set(), expanded = null, internal = false;
    const rows = new Map();
    const catalogue = () => [...editor.options].filter(option => /^[1-9]\d*$/.test(option.value));
    function choose(id) {
        if (editor.value === id) return;
        internal = true; editor.value = id; editor.dispatchEvent(new Event('change',{bubbles:true})); internal = false;
    }
    function open(id) {
        expanded = id; choose(id);
        for (const [key,row] of rows) { row.content.hidden = key !== id; row.toggle.setAttribute('aria-expanded',String(key === id)); }
    }
    function render() {
        // Preserve existing controls and unsaved edits while rebuilding row headings.
        const fields = [...section.querySelectorAll('[data-preset-versions], [data-snmp-preset]')]
            .filter(node => Number(node.dataset.presetVersions ?? node.dataset.snmpPreset) >= 0);
        fields.forEach(node => parking.append(node));
        rows.clear(); list.replaceChildren();
        if (!selected.has(expanded)) expanded = null;
        let index = 0;
        for (const id of selected) {
            const option = catalogue().find(option => option.value === id); if (!option) continue;
            const row = document.createElement('section'); row.className = 'type-rule-row';
            const heading = document.createElement('div'); heading.className = 'type-rule-row-heading';
            const toggle = createButton('','type-rule-toggle'); toggle.id = 'snmp-preset-row-' + id;
            const chevron = document.createElement('span'); chevron.className = 'accordion-chevron'; chevron.setAttribute('aria-hidden','true');
            const number = document.createElement('span'); number.textContent = (++index) + ')'; number.setAttribute('aria-hidden','true');
            const name = document.createElement('span'); name.textContent = option.textContent.trim(); toggle.append(chevron,number,name);
            const badge = document.createElement('span'); badge.className = 'type-rule-badge'; badge.textContent = 'SNMP preset';
            const remove = createButton('','type-rule-remove'); remove.setAttribute('aria-label','Remove SNMP preset ' + name.textContent); remove.title = 'Remove from device type';
            const svg = document.createElementNS('http://www.w3.org/2000/svg','svg'); svg.setAttribute('viewBox','0 0 24 24'); svg.setAttribute('aria-hidden','true');
            const path = document.createElementNS('http://www.w3.org/2000/svg','path'); path.setAttribute('d','M5 6h14M9 6V3h6v3M7 6l1 15h8l1-15M10 10v7M14 10v7'); svg.append(path); remove.append(svg);
            const content = document.createElement('div'); content.className = 'type-rule-body'; content.hidden = true; content.id = toggle.id + '-details'; content.setAttribute('role','region'); content.setAttribute('aria-labelledby',toggle.id);
            toggle.setAttribute('aria-controls',content.id); toggle.setAttribute('aria-expanded','false');
            for (const field of fields) if ((field.dataset.presetVersions ?? field.dataset.snmpPreset) === id) content.append(field);
            heading.append(toggle,badge,remove); row.append(heading,content); list.append(row); rows.set(id,{toggle,content});
            toggle.addEventListener('click',() => {
                if (expanded === id) { expanded = null; content.hidden = true; toggle.setAttribute('aria-expanded','false'); }
                else open(id);
            });
            remove.addEventListener('click',() => { selected.delete(id); if (editor.value === id) choose([...selected][0] || '0'); render(); trigger.focus(); });
        }
        empty.hidden = selected.size > 0;
        if (expanded) open(expanded);
    }
    function drawOptions() {
        options.replaceChildren(); const term = search.value.trim().toLowerCase(); let count = 0;
        for (const option of catalogue()) {
            if (!option.textContent.toLowerCase().includes(term)) continue;
            count++;
            const row = document.createElement('label'), checkbox = document.createElement('input'), caption = document.createElement('span');
            checkbox.type = 'checkbox'; checkbox.checked = pending.has(option.value); caption.textContent = option.textContent.trim(); row.append(checkbox,caption); options.append(row);
            checkbox.addEventListener('change',() => checkbox.checked ? pending.add(option.value) : pending.delete(option.value));
        }
        noMatches.hidden = count > 0;
    }
    trigger.addEventListener('click',() => { pending = new Set(selected); search.value = ''; drawOptions(); dialog.showModal(); trigger.setAttribute('aria-expanded','true'); search.focus(); });
    dialog.addEventListener('close',() => { trigger.setAttribute('aria-expanded','false'); trigger.focus(); });
    search.addEventListener('input',drawOptions);
    all.addEventListener('click',() => { for (const option of catalogue()) if (option.textContent.toLowerCase().includes(search.value.trim().toLowerCase())) pending.add(option.value); drawOptions(); });
    clear.addEventListener('click',() => { pending.clear(); drawOptions(); });
    cancel.addEventListener('click',() => dialog.close());
    apply.addEventListener('click',() => {
        selected.clear(); for (const id of pending) selected.add(id);
        if (!selected.has(editor.value)) choose([...selected][0] || '0');
        render(); dialog.close();
    });
    editor.addEventListener('change',() => {
        if (internal) return;
        if (/^[1-9]\d*$/.test(editor.value)) { selected.add(editor.value); expanded = editor.value; }
        render();
    });
    // Native new-option saving adds its preset, version selectors and fields before change fires.
    new MutationObserver(() => { if (dialog.open) drawOptions(); }).observe(editor,{childList:true});
    form.addEventListener('formdata',event => {
        event.formData.set('snmp_ids_present','1'); event.formData.delete('snmp_ids[]');
        for (const id of selected) event.formData.append('snmp_ids[]',id);
    });
    if (!selected.has(editor.value)) choose([...selected][0] || '0');
    render();
})();
