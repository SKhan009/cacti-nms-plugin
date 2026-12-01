(() => {
    const panel = document.querySelector('#type-panel-3');
    const choice = panel?.querySelector('#type-graph-choice');
    if (!choice) return;
    const data = JSON.parse(panel.querySelector('#type-graph-data').textContent);
    const controls = Object.fromEntries([...panel.querySelectorAll('[data-graph-field]')]
        .map(el => [el.dataset.graphField, el]));
    const groups = [...panel.querySelectorAll('[data-graph-group]')];
    const drafts = new Map();
    let draft;

    function populate(select, options, value) {
        select.replaceChildren(...Object.entries(options).map(([key, label]) => new Option(label || 'None', key)));
        if (value != null && Object.hasOwn(options, value)) select.value = value;
    }

    function drawRows(section) {
        const key = section.dataset.graphGroup;
        const rows = draft[key];
        const container = section.querySelector('[data-criteria-rows]');
        container.replaceChildren();
        rows.forEach((item, index) => {
            const row = document.createElement('div');
            row.className = 'graph-criterion';
            const available = key === 'devices' ? data.devices : data.graphs[draft.snmp_query_id];
            const fields = {'': 'None', ...available};
            if (item.field && !Object.hasOwn(fields, item.field)) fields[item.field] = item.field;
            for (const [field, caption, options] of [
                ['operation','Operation',data.operations], ['field','Field',fields],
                ['operator','Operator',data.operators], ['pattern','Pattern',null],
            ]) {
                const label = document.createElement('label');
                label.className = 'field';
                const title = document.createElement('span');
                title.className = 'field-label';
                title.textContent = caption;
                const control = document.createElement(options ? 'select' : 'input');
                control.setAttribute('aria-label', caption);
                if (options) populate(control, options, item[field]);
                else { control.maxLength = 255; control.value = item[field]; }
                control.disabled = field !== 'operation' && Number(item.operation) === data.closeBracket;
                control.addEventListener(options ? 'change' : 'input', () => {
                    item[field] = control.value;
                    draft.edited = true;
                    if (field === 'operation') {
                        if (Number(item.operation) === data.closeBracket) Object.assign(item, {field:'', operator:0, pattern:''});
                        drawRows(section);
                    }
                });
                label.append(title, control);
                row.append(label);
            }
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'graph-criterion-remove';
            remove.textContent = '×';
            remove.setAttribute('aria-label', 'Remove criterion ' + (index + 1));
            remove.title = 'Remove criterion';
            remove.addEventListener('click', () => {
                rows.splice(index, 1);
                draft.edited = true;
                drawRows(section);
                const remaining = container.querySelectorAll('.graph-criterion-remove');
                (remaining[Math.min(index, remaining.length - 1)] || section.querySelector('[data-add-criterion]')).focus();
            });
            row.append(remove);
            container.append(row);
        });
    }

    function showTypes() {
        const types = data.types.filter(type => String(type.snmp_query_id) === String(draft.snmp_query_id));
        const options = Object.fromEntries(types.map(type => [type.id,type.name]));
        if (!types.length || String(draft.graph_type_id) === '0') options[0] = 'None';
        populate(controls.graph_type_id, options, draft.graph_type_id);
        draft.graph_type_id = controls.graph_type_id.value;
    }

    const options = panel.querySelector('#graph-preview-options');
    const toggles = [...options.querySelectorAll('[data-graph-toggle]')];
    const requests = new WeakMap();

    async function loadMatches(section, page = 1) {
        requests.get(section)?.abort();
        const request = new AbortController();
        requests.set(section, request);
        const output = section.querySelector('[data-match-results]');
        output.textContent = 'Loading…';
        const url = new URL(location.href);
        url.search = new URLSearchParams({graph_preview:section.dataset.matchPanel, rule_id:choice.value, page});
        try {
            const response = await fetch(url, {signal:request.signal});
            if (!response.ok) throw new Error();
            const result = await response.json();
            output.replaceChildren();
            if (!result.rows.length) {
                output.textContent = section.dataset.matchPanel === 'hosts' ? 'No Matching Devices' : 'There are no Objects that match this rule.';
            } else {
                const table = document.createElement('table');
                const head = table.createTHead().insertRow();
                for (const column of result.columns) {
                    const cell = document.createElement('th');
                    cell.scope = 'col';
                    cell.textContent = column;
                    head.append(cell);
                }
                const body = table.createTBody();
                for (const item of result.rows) {
                    const row = body.insertRow();
                    if (item.pending) row.className = 'graph-match-pending';
                    for (const value of item.cells) row.insertCell().textContent = value;
                }
                output.append(table);
            }
            for (const [caption, target] of [['Previous page', page-1], ['Next page', result.more ? page+1 : 0]]) {
                if (!target) continue;
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'button';
                button.textContent = caption;
                button.onclick = () => loadMatches(section, target);
                output.append(button);
            }
        } catch (error) {
            if (!request.signal.aborted) output.textContent = 'Unable to load the Cacti rule preview.';
        }
    }

    function updateToggle(toggle) {
        const key = toggle.dataset.graphToggle;
        const saved = data.rules[choice.value];
        const label = toggle.nextElementSibling;
        label.textContent = toggle.checked ? label.dataset.hide : label.dataset.show;
        if (key === 'rule') {
            const visible = choice.value && (!saved || toggle.checked);
            panel.querySelectorAll('[data-graph-detail], [data-graph-group]').forEach(el => el.hidden = !visible);
            return;
        }
        toggle.parentElement.hidden = key === 'graphs' && !Number(saved?.graph_type_id);
        const section = panel.querySelector('[data-match-panel="' + key + '"]');
        section.hidden = !saved || toggle.parentElement.hidden || !toggle.checked;
        if (section.hidden) requests.get(section)?.abort();
        else loadMatches(section);
    }
    toggles.forEach(toggle => toggle.addEventListener('change', () => updateToggle(toggle)));

    function display() {
        const key = choice.value;
        options.hidden = !data.rules[key];
        toggles.forEach(updateToggle);
        if (!key) { draft = null; return; }
        draft = drafts.get(key) || structuredClone(data.rules[key] || {
            name:'', snmp_query_id:controls.snmp_query_id.options[0]?.value || '',
            enabled:'', devices:[], graphs:[],
        });
        drafts.set(key, draft);
        controls.name.value = draft.name;
        controls.enabled.checked = draft.enabled === 'on';
        controls.snmp_query_id.value = draft.snmp_query_id;
        showTypes();
        groups.forEach(drawRows);
    }

    choice.addEventListener('change', display);
    for (const [field, control] of Object.entries(controls)) {
        control.addEventListener(field === 'name' ? 'input' : 'change', () => {
            draft[field] = field === 'enabled' ? (control.checked ? 'on' : '') : control.value;
            draft.edited = true;
            if (field === 'snmp_query_id') {
                delete draft.graph_type_id;
                showTypes();
                drawRows(groups.find(section => section.dataset.graphGroup === 'graphs'));
            }
        });
    }
    groups.forEach(section => section.querySelector('[data-add-criterion]').addEventListener('click', () => {
        const rows = draft[section.dataset.graphGroup];
        rows.push({id:0, operation:rows.length ? 1 : 0, field:'', operator:0, pattern:''});
        draft.edited = true;
        drawRows(section);
        const addedRow = section.querySelector('[data-criteria-rows]').lastElementChild;
        addedRow.scrollIntoView({block: 'center'});
        addedRow.querySelector('select').focus({preventScroll: true});
    }));
    document.querySelector('#device-type-editor').addEventListener('formdata', event => {
        event.formData.set('graph_rule', JSON.stringify({...draft, choice:choice.value}));
        event.formData.set('graph_rule_edits', JSON.stringify(Object.fromEntries([...drafts].filter(([id,value]) => id !== 'new' && value.edited).map(([id,value]) => [id,{...value,choice:id}]))));
    });
    if (data.draft?.choice) drafts.set(String(data.draft.choice), data.draft);
    choice.value = data.draft?.choice ?? data.selected;
    bindNewRuleActions(choice, 'graph', button => {
        const payload = new FormData();
        payload.set('graph_rule', JSON.stringify({...draft, choice:'new'}));
        saveTypeItem(button, payload, ({rule}) => {
            data.rules[rule.id] = rule;
            drafts.delete('new');
            choice.add(new Option(rule.name, rule.id));
            choice.value = String(rule.id);
            choice.dispatchEvent(new Event('change', {bubbles:true}));
        });
    });
    display();
})();
