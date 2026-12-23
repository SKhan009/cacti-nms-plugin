'use strict';
// Drafts stay in this page, including credentials; navigation does not submit forms.
(() => {
    const wizard = document.querySelector('#device-wizard');
    if (!wizard) return;
    const basic = document.querySelector('#device-form');
    const panels = document.querySelector('#wizard-panels');
    const steps = ['basic', 'protocol', 'diagnostics', 'graphs', 'data-query', 'ports', 'fcaps'];
    const nav = [...basic.querySelectorAll('.steps li')].slice(0, 7);
    const dialog = document.querySelector('#unsaved-dialog');
    const previous = document.querySelector('#wizard-previous');
    const next = document.querySelector('#wizard-next');
    let id = Number(wizard.dataset.deviceId),
        leaving = false,
        busy = false;
    const forms = [...panels.querySelectorAll('form')].filter((f) =>
        [
            'snmp',
            'ssh',
            'serial',
            'syslog',
            'netflow',
            'ntp',
            'discovery',
            'diagnostics',
            'ports',
            'faults',
            'passive_faults',
            'netflow_faults',
            'trap_sender',
        ].includes(f.elements.action?.value),
    );

    const snapshot = (f) =>
        JSON.stringify(
            [...new FormData(f)]
                .filter(([n]) => n !== '__csrf_magic')
                .map(([n, v]) => [
                    n,
                    v instanceof File ? (v.name ? `${v.name}:${v.size}:${v.lastModified}` : '') : v,
                ]),
        );
    const baseline = new Map([basic, ...forms].map((f) => [f, snapshot(f)]));
    const diagnosticForm = forms.find(form => form.elements.action?.value === 'diagnostics');
    const typeProfiles = document.getElementById('device-type-profiles');
    if (!id && diagnosticForm && typeProfiles) {
        const profiles = JSON.parse(typeProfiles.textContent);
        const settings = diagnosticForm.querySelector('.diagnostics-settings');
        const applyDiagnostics = () => {
            if (id) return;
            const profile = profiles.find(item => item.name === basic.elements.device_type.value &&
                String(item.category_id) === basic.elements.category_id.value);
            const defaults = profile?.diagnostics || {};
            const tools = (defaults.tools || '').split(',');
            for (const input of settings.querySelectorAll('[name="diagnostic_tools[]"]')) {
                input.checked = tools.includes(input.value);
            }
            for (const input of settings.querySelectorAll('input[type="number"]')) {
                input.value = defaults[input.name] ?? input.defaultValue;
            }
            settings.dispatchEvent(new Event('change'));
            baseline.set(diagnosticForm, snapshot(diagnosticForm));
        };
        basic.elements.device_type.addEventListener('change', applyDiagnostics);
        basic.elements.category_id.addEventListener('change', applyDiagnostics);
        applyDiagnostics();
    }
    const protocolInitial = new Map(
        [...document.querySelectorAll('.protocol-item')].map((p) => [
            p.id,
            { hidden: p.hidden, enabled: p.querySelector('.protocol-enable input')?.checked },
        ]),
    );
    const snmp = forms.find(form => form.elements.action?.value === 'snmp');
    const snmpPanel = snmp?.closest('.protocol-item');
    const neighbours = forms.filter(form => form.elements.discovery_protocol);
    const snmpEnabled = () => !snmpPanel?.hidden && snmpPanel?.querySelector('.protocol-enable input')?.checked;
    const selectedVersion = () => snmpEnabled() ? snmp.elements.snmp_version.value : '';
    const hasVersion = () => ['1', '2', '3'].includes(selectedVersion());
    const versionNotice = document.getElementById('neighbour-version-notice');
    function updateNeighbourNotice() {
        if (!versionNotice) return;
        versionNotice.hidden = hasVersion() || !neighbours.some(form => {
            const panel = form.closest('.protocol-item');
            return !panel.hidden && panel.querySelector('.protocol-enable input')?.checked;
        });
    }
    panels.addEventListener('change', updateNeighbourNotice);
    const visibility = new MutationObserver(updateNeighbourNotice);
    for (const form of [snmp, ...neighbours]) {
        const panel = form?.closest('.protocol-item');
        if (panel) visibility.observe(panel, { attributes: true, attributeFilter: ['hidden'] });
    }
    updateNeighbourNotice();
    // The network draft and observed assignments are the starting point for type defaults.
    if (typeProfiles) {
        const profiles = JSON.parse(typeProfiles.textContent);
        const startingPanels = new Set([...protocolInitial].filter(([, state]) => !state.hidden).map(([name]) => name));
        const previousFields = new Map();
        let suggested = new Set();
        const template = basic.elements.host_template_id;
        const originalTemplate = template?.value;
        let lastTemplate = originalTemplate;
        const basicDefaults = ['notes', 'cross_launch_url', 'rack_id'].map(name => {
            const field = basic.elements[name];
            const empty = name === 'rack_id' ? '0' : '';
            let edited = field.value !== empty;
            field.addEventListener('input', event => { if (event.isTrusted) edited = true; });
            return profile => {
                if (id || edited) return;
                const value = String(profile?.[name] || empty);
                if (value === field.value || (field.options && ![...field.options].some(option => option.value === value))) return;
                field.value = value;
                field.dispatchEvent(new Event('input', { bubbles: true }));
                field.dispatchEvent(new Event('change', { bubbles: true }));
            };
        });
        // A device's own protocol edits remain independent of later type selections.
        const editedProtocols = new Set();
        const preserveProtocolEdit = event => {
            if (!event.isTrusted) return;
            const section = event.target.closest('.protocol-item');
            if (section) editedProtocols.add(section.id);
            const key = event.target.dataset.protocolTarget;
            if (key) editedProtocols.add('protocol-' + key);
        };
        panels.addEventListener('input', preserveProtocolEdit);
        panels.addEventListener('change', preserveProtocolEdit);
        panels.addEventListener('click', event => {
            if (event.target.closest('.delete-protocol')) preserveProtocolEdit(event);
        });
        const networkProtocols = JSON.parse(document.getElementById('protocol-workspace')?.dataset.networkProtocols || '[]');
        const suggestedStates = new Map();
        const applyTypeProtocols = (applyTemplate = true, unconfiguredOnly = false) => {
            const profile = profiles.find(item => item.name === basic.elements.device_type.value &&
                String(item.category_id) === basic.elements.category_id.value);
            basicDefaults.forEach(apply => apply(profile));
            if (applyTemplate && template && template.value === lastTemplate &&
                (!id || basic.elements.device_type.value)) {
                const next = String(profile?.host_template_id || originalTemplate);
                if (next !== template.value && [...template.options].some(option => option.value === next)) {
                    template.value = lastTemplate = next;
                    template.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
            if (!unconfiguredOnly) {
                for (const name of suggested) {
                    if (!editedProtocols.has(name) && !startingPanels.has(name) && protocolInitial.get(name)?.hidden) document.getElementById(name).hidden = true;
                }
                for (const [toggle, prior] of suggestedStates) {
                    if (!editedProtocols.has(prior.panel) && toggle.checked === prior.applied) {
                        toggle.checked = prior.original;
                        toggle.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                }
                suggestedStates.clear();
                suggested = new Set();
                const enabledProtocols = new Set([...(profile?.protocols || []), ...networkProtocols]);
                for (const key of new Set([...(profile?.configured_protocols || profile?.protocols || []), ...networkProtocols])) {
                    const panel = document.getElementById('protocol-' + key);
                    if (!panel || editedProtocols.has(panel.id) || (id && protocolInitial.get(panel.id)?.hidden === false)) continue;
                    if (panel.hidden) {
                        panel.hidden = false;
                        suggested.add(panel.id);
                    }
                    const toggle = panel?.querySelector('.protocol-enable input');
                    if (toggle) {
                        const original = toggle.checked;
                        toggle.checked = enabledProtocols.has(key);
                        suggestedStates.set(toggle, { original, applied: toggle.checked, panel: panel.id });
                        toggle.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                }
                for (const [field, prior] of previousFields) {
                    if (!editedProtocols.has(prior.panel) && field[prior.property] === prior.applied) {
                        field[prior.property] = prior.original;
                        field.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                }
                previousFields.clear();
            }
            for (const [section, values] of Object.entries(profile?.protocol_settings || {})) {
                const action = section === 'snmp_notifications' ? 'trap_sender' : section;
                const form = forms.find(item => {
                    if (section === 'snmp_discovery') return !!item.elements.discovery_policy;
                    if (section === 'cdp' || section === 'lldp') return item.elements.discovery_protocol?.value === section;
                    return item.elements.action?.value === action;
                });
                if (unconfiguredOnly && (!form || form.closest('.protocol-item')?.hidden ||
                    form.closest('.protocol-item')?.dataset.enabled !== '0')) continue;
                if (!form || editedProtocols.has(form.closest('.protocol-item')?.id) || ((id || basic.elements.discovery_result) &&
                    form.closest('.protocol-item')?.dataset.saved === '1')) continue;
                for (const [key, savedValue] of Object.entries(values)) {
                    const value = section === 'ntp' && key === 'method' && savedValue === 'auto' ? 'udp' : savedValue;
                    const fields = section === 'ntp' ? {method: 'ntp_method'} : section === 'netflow' ? {
                        expected_version: 'netflow_version',
                        transport: 'netflow_transport',
                        collector: 'netflow_destination',
                        port: 'netflow_destination_port',
                    } : {};
                    const name = fields[key] || key;
                    for (const field of [...form.elements].filter(input =>
                        input.name === name || (section === 'ntp' && key === 'graphs' && input.name === 'graphs[]')
                    )) {
                        const choice = ['radio', 'checkbox'].includes(field.type);
                        const property = choice ? 'checked' : 'value';
                        const original = field[property];
                        const applied = section === 'snmp_discovery' && name === 'methods[]'
                            ? original || value.includes(field.value)
                            : choice ? (Array.isArray(value) ? value.map(String).includes(field.value) : String(value) === field.value) :
                            (Array.isArray(value) ? JSON.stringify(value) : String(value));
                        field[property] = applied;
                        previousFields.set(field, { property, original, applied: field[property], panel: form.closest('.protocol-item')?.id });
                        field.dispatchEvent(new Event('input', { bubbles: true }));
                        field.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                }
                if (section === 'ntp') form.dispatchEvent(new Event('ntp-settings-loaded'));
            }
        };
        basic.elements.device_type.addEventListener('change', applyTypeProtocols);

        if (!id) applyTypeProtocols();
        else {
            // Fill missing defaults automatically; saved assignments and device switches win.
            applyTypeProtocols(false);
            for (const form of forms) baseline.set(form, snapshot(form));
        }
    }
    if (!id) {
        for (const [name, state] of protocolInitial) {
            // New-device defaults (including SNMP) are not persisted assignments.
            // Removing a suggested panel must not send a removal after Basic creates the host.
            state.hidden = true;
        }
    }
    const staged = new Map();
    const graphList = document.querySelector('#graph-accordion-list');
    const graphSearch = document.querySelector('#graph-search');
    const graphPageSize = document.querySelector('#graph-page-size');
    const graphPageNumber = document.querySelector('#graph-page-number');
    const graphPrevious = document.querySelector('#graph-page-previous');
    const graphNext = document.querySelector('#graph-page-next');
    const graphEmpty = document.querySelector('#graph-list-empty');
    const graphResultCount = document.querySelector('#graph-result-count');
    const graphPageCount = document.querySelector('#graph-page-count');
    // A graph staged for addition uses the same accordion row as a persisted graph.
    // Older changes-only updates can leave the server-rendered graph markup behind.
    // Keep the exact accordion structure available even when the template is missing.
    function createGraphDraftRow() {
        const source = document.querySelector('#graph-draft-row')?.content?.firstElementChild;
        if (source && source.querySelector('[data-cancel-graph-draft]') &&
            source.querySelector('[data-graph-draft-action]') &&
            source.querySelector('[data-graph-name]') &&
            source.querySelector('[data-graph-draft-badge]') &&
            source.querySelector('[data-graph-draft-message]')) return source.cloneNode(true);
        const fallback = document.createElement('template');
        fallback.innerHTML = `<details class="graph-association" data-graph-template-id="" data-graph-draft>
            <summary>
                <span class="graph-association-name"><span class="graph-association-number"></span><span data-graph-name></span></span>
                <span class="graph-badges"><span class="graph-badge" data-graph-draft-badge>Selected</span></span>
                <form data-graph-draft-action><button type="button" class="icon-button" data-cancel-graph-draft
                    aria-label="Remove unsaved graph" data-tooltip="Remove this selection">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 6h14M9 6V3h6v3M7 6l1 15h8l1-15M10 10v7M14 10v7" /></svg>
                </button></form>
            </summary>
            <div class="graph-association-content"><p data-graph-draft-message>This graph will be added when you create the device.</p></div>
        </details>`;
        return fallback.content.firstElementChild;
    }
    function graphRows(itemId) {
        return [...graphList.querySelectorAll('[data-graph-template-id]')]
            .filter(row => row.dataset.graphTemplateId === String(itemId));
    }
    function graphRow(itemId) {
        const rows = graphRows(itemId);
        return rows.find(row => !row.dataset.graphInstanceId) || rows[0];
    }
    function graphStageKey(row) {
        return row.dataset.graphInstanceId ? 'graph:instance:' + row.dataset.graphInstanceId
            : 'graph:' + row.dataset.graphTemplateId;
    }
    function showGraphDraft(itemId, label) {
        const row = graphRow(itemId);
        if (row?.hasAttribute('data-graph-removed')) {
            // Re-adding a graph removed only in this draft cancels that removal.
            row.removeAttribute('data-graph-removed');
            staged.delete('graph:' + itemId);
            return;
        }
        if (row?.hasAttribute('data-graph-draft') || row?.hasAttribute('data-graph-draft-update')) return;
        const draft = createGraphDraftRow();
        draft.dataset.graphTemplateId = String(itemId);
        draft.querySelector('[data-graph-name]').textContent = label;
        draft.querySelector('[data-cancel-graph-draft]').setAttribute('aria-label', 'Remove unsaved ' + label);
        if (row) {
            // A partially generated native indexed template can already have a row.
            // Show one row, preserve its real settings, and add a reversible pending badge.
            row.setAttribute('data-graph-draft-update', '');
            row.querySelector('.graph-badges').append(draft.querySelector('[data-graph-draft-badge]'));
            const remove = row.querySelector('summary > form[data-remove-graph-template]');
            if (remove) remove.hidden = true;
            row.querySelector('summary').append(draft.querySelector('[data-graph-draft-action]'));
        } else {
            graphList.append(draft);
        }
    }
    function clearGraphDraft(itemId, saved = false) {
        const row = graphRow(itemId);
        if (!row) return;
        if (row.hasAttribute('data-graph-draft-update')) {
            row.removeAttribute('data-graph-draft-update');
            row.querySelector('[data-graph-draft-badge]')?.remove();
            row.querySelector('[data-graph-draft-action]')?.remove();
            const remove = row.querySelector('summary > form[data-remove-graph-template]');
            if (remove) remove.hidden = false;
        } else if (row.hasAttribute('data-graph-draft')) {
            if (!saved) {
                row.remove();
                return;
            }
            // A later save error can leave the wizard open after this graph was created.
            // Never present an already-saved graph as a cancellable draft.
            row.removeAttribute('data-graph-draft');
            row.querySelector('[data-graph-draft-badge]').textContent = 'Saved';
            row.querySelector('[data-graph-draft-action]')?.remove();
            row.querySelector('[data-graph-draft-message]').textContent = 'Graph saved. Reopen the device to view its current data source configuration.';
        }
    }
    graphList.addEventListener('click', event => {
        const button = event.target.closest('[data-cancel-graph-draft]');
        if (!button || !graphList.contains(button)) return;
        event.preventDefault();
        event.stopPropagation();
        const row = button.closest('[data-graph-template-id]');
        const key = 'graph:' + row.dataset.graphTemplateId;
        if (staged.get(key)?.get('action') !== 'add_graph_template') return;
        staged.delete(key);
        clearGraphDraft(row.dataset.graphTemplateId);
        renderGraphs();
    });
    let graphPage = 1;
    function renderGraphs() {
        const rows = [...graphList.querySelectorAll('[data-graph-template-id]')];
        const query = graphSearch.value.trim().toLocaleLowerCase();
        const matches = rows.filter((row) => {
            row.hidden = true;
            const action = staged.get(graphStageKey(row))?.get('action');
            if (row.hasAttribute('data-graph-removed') || action === 'remove_graph_template') return false;
            return [...row.querySelectorAll('[data-graph-name], .graph-association-content > h3')]
                .some((name) => name.textContent.toLocaleLowerCase().includes(query));
        });
        matches.forEach((row, index) => {
            const number = row.querySelector('.graph-association-number');
            if (number && number.textContent !== (index + 1) + ')') number.textContent = (index + 1) + ')';
        });
        const limit = Number(graphPageSize.value);
        const pages = Math.max(1, Math.ceil(matches.length / limit));
        graphPage = Math.min(pages, Math.max(1, graphPage));
        const start = (graphPage - 1) * limit;
        const end = Math.min(start + limit, matches.length);
        matches.slice(start, end).forEach((row) => (row.hidden = false));
        if (graphPageNumber.options.length !== pages) {
            graphPageNumber.replaceChildren(
                ...Array.from({ length: pages }, (_, index) => new Option(index + 1, index + 1)),
            );
        }
        graphPageNumber.value = String(graphPage);
        graphPageNumber.disabled = pages === 1;
        graphPrevious.disabled = graphPage === 1;
        graphNext.disabled = graphPage === pages;
        graphResultCount.textContent = matches.length
            ? `${start + 1}–${end} of ${matches.length} items`
            : '0 items';
        graphPageCount.textContent = `of ${pages} ${pages === 1 ? 'page' : 'pages'}`;
        graphEmpty.hidden = matches.length > 0;
        graphEmpty.textContent = query
            ? 'No graphs match your search.'
            : 'No associated graph templates.';
    }
    async function addGraph(form) {
        if (busy) return;
        const select = form.elements.namedItem('graph_template_id');
        const selected = select?.selectedOptions[0];
        if (!selected || !select.value || select.disabled) return;
        const data = new FormData(form);
        const itemId = select.value;
        const key = 'graph:' + itemId;
        // Add Graph restores any unsaved per-instance removals of this type.
        for (const row of graphRows(itemId)) {
            if (row.dataset.graphInstanceId && row.hasAttribute('data-graph-removed') &&
                staged.has(graphStageKey(row))) {
                staged.delete(graphStageKey(row));
                row.removeAttribute('data-graph-removed');
            }
        }
        const wasRemoved = graphRow(itemId)?.hasAttribute('data-graph-removed') &&
            !graphRow(itemId)?.dataset.graphInstanceId;
        if (!id || basic.dataset.staticPreview || wasRemoved) {
            showGraphDraft(itemId, selected.textContent);
            if (!wasRemoved) staged.set(key, data);
        } else {
            busy = true;
            wizard.inert = true;
            try {
                const result = await post(data);
                const notice = {title: 'Graph template', text: result.message};
                if (!dirty()) {
                    icctQueueToast(notice);
                    leaving = true;
                    location.reload();
                    return;
                }
                // Refresh only this association so other wizard edits survive.
                try {
                    const response = await fetch('inventory/controllers/device.php?id=' + id, {cache: 'no-store'});
                    if (!response.ok) throw new Error();
                    const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
                    const rows = [...doc.querySelectorAll('#graph-accordion-list [data-graph-template-id="' + itemId + '"]')];
                    const choices = doc.querySelector('#graph-add-panel select[name="graph_template_id"]');
                    if (!rows.length || !choices) throw new Error();
                    graphRows(itemId).forEach(row => row.remove());
                    for (const row of rows) {
                        if (staged.get(graphStageKey(row))?.get('action') === 'remove_graph_template')
                            row.setAttribute('data-graph-removed', '');
                        graphList.append(row);
                    }
                    select.replaceChildren(...choices.options);
                    select.disabled = choices.disabled;
                    form.querySelector('[type="submit"]').disabled = choices.disabled;
                } catch {
                    notice.text += ' Reopen the device to refresh the graph list.';
                }
                icctToast(notice);
            } finally {
                busy = false;
                wizard.inert = false;
            }
        }
        graphSearch.value = '';
        graphPage = Infinity;
        renderGraphs();
        document.querySelector('#graph-add-panel').hidden = true;
        document.querySelector('.add-graph-button').setAttribute('aria-expanded', 'false');
        select.value = '';
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }
    function resetGraphPage() {
        graphPage = 1;
        renderGraphs();
    }
    graphSearch.addEventListener('input', resetGraphPage);
    graphPageSize.addEventListener('change', resetGraphPage);
    graphPageNumber.addEventListener('change', () => {
        graphPage = Number(graphPageNumber.value);
        renderGraphs();
    });
    graphPrevious.addEventListener('click', () => {
        graphPage--;
        renderGraphs();
    });
    graphNext.addEventListener('click', () => {
        graphPage++;
        renderGraphs();
    });
    renderGraphs();
    graphSearch.closest('.graph-search-bar').hidden = false;
    graphPageSize.closest('.graph-pagination').hidden = false;
    const protocolChanges = () =>
        [...protocolInitial].filter(([name, state]) => {
            const p = document.getElementById(name);
            return (
                p.hidden !== state.hidden ||
                p.querySelector('.protocol-enable input')?.checked !== state.enabled
            );
        });
    const dirtyForms = () => {
        const source = forms.find((form) => form.dataset.discoveryTimingSource === '1');
        const withoutSharedTimings = (value) =>
            JSON.stringify(JSON.parse(value).filter(([name]) => !discoveryTimingNames.has(name)));
        return [basic, ...forms].filter((form) => {
            const current = snapshot(form);
            const saved = baseline.get(form);
            if (source && form !== source && form.elements.action?.value === 'discovery') {
                return withoutSharedTimings(current) !== withoutSharedTimings(saved);
            }
            return current !== saved;
        });
    };
    const dirty = () => dirtyForms().length > 0 || staged.size > 0 || protocolChanges().length > 0;
    const currentStep = () =>
        steps.includes(location.hash.slice(1))
            ? location.hash.slice(1)
            : steps.includes(wizard.dataset.initialStep) ? wizard.dataset.initialStep : 'basic';
    const headerSave = basic.querySelector('[data-wizard-save]');
    const faultPanel = document.querySelector('#fcaps-fault');
    const syncHeaderSave = () => {
        if (headerSave && faultPanel)
            headerSave.hidden = currentStep() === 'fcaps' && !faultPanel.hidden;
    };
    if (faultPanel) {
        new MutationObserver(syncHeaderSave).observe(faultPanel, {
            attributes: true,
            attributeFilter: ['hidden'],
        });
    }
    function showStep() {
        const step = currentStep(),
            index = Math.max(0, steps.indexOf(step));
        // Persist even a server-selected initial step in the URL for reloads.
        if (location.hash !== '#' + step) {
            const url = new URL(window.location.href);
            url.hash = step;
            history.replaceState(history.state, '', url.href);
        }
        basic.querySelector('.device-fields').hidden = index !== 0;
        basic.querySelector('.clone-instructions')?.toggleAttribute('hidden', index !== 0);
        panels.hidden = index === 0;
        document.querySelector('#protocol-workspace').hidden = step !== 'protocol';
        document.querySelector('#diagnostics').hidden = step !== 'diagnostics';
        document.querySelector('#device-graphs').hidden = step !== 'graphs';
        document.querySelector('#device-data-queries').hidden = step !== 'data-query';
        document.querySelector('#device-ports').hidden = step !== 'ports';
        document.querySelector('#device-fcaps').hidden = step !== 'fcaps';
        syncHeaderSave();
        nav.forEach((item, i) => {
            item.classList.toggle('current', i === index);
            item.classList.toggle('completed', i < index);
            item.removeAttribute('aria-disabled');
            const link = item.querySelector('a');
            const stepUrl = new URL(window.location.href);
            stepUrl.hash = steps[i];
            link.href = stepUrl.href;
            link.setAttribute(
                'aria-label',
                link.dataset.stepLabel +
                    ', step ' +
                    (i + 1) +
                    ' of 7, ' +
                    (i === index ? 'current step' : i < index ? 'previous step' : 'upcoming step'),
            );
            if (i === index) item.setAttribute('aria-current', 'step');
            else item.removeAttribute('aria-current');
        });
        previous.disabled = index === 0;
        next.textContent = index === 6 ? 'Done →' : 'Next →';
    }
    nav.forEach((item, i) => {
        const a = item.querySelector('a') || document.createElement('a');
        if (!a.parentNode) {
            a.innerHTML = item.innerHTML;
            item.replaceChildren(a);
        }
        a.querySelector('.step-marker')?.remove();
        a.dataset.stepLabel = a.textContent
            .replace(/\s+/g, ' ')
            .replace(/[1-7]\/7/, '')
            .trim();
        const icon = document.createElement('span');
        icon.className = 'step-marker';
        icon.setAttribute('aria-hidden', 'true');
        const label = document.createElement('span');
        label.className = 'wizard-step-label';
        label.append(...a.childNodes);
        a.replaceChildren(icon, label);
        // The document base points at the plugin root, not the device controller.
        // Resolve step links against the real address, including the current device ID.
        a.addEventListener('click', event => {
            if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            window.location.hash = steps[i];
        });
    });
    previous.addEventListener('click', () => {
        location.hash = steps[Math.max(0, steps.indexOf(currentStep()) - 1)];
    });
    next.addEventListener('click', () => {
        const index = steps.indexOf(currentStep());
        if (index === 6) {
            leave('inventory/controllers/inventory.php');
            return;
        }
        // Navigation keeps incomplete drafts; validation occurs only on explicit Save.
        location.hash = steps[index + 1];
    });
    window.addEventListener('hashchange', showStep);
    showStep();
    const queryFeedbackKey = () => 'icct-query-graph-feedback:' + id;
    try {
        const pendingFeedback = sessionStorage.getItem(queryFeedbackKey());
        if (pendingFeedback) {
            sessionStorage.removeItem(queryFeedbackKey());
            icctInlineMessage({...JSON.parse(pendingFeedback), context:document.querySelector('#device-data-queries')});
        }
    } catch (_) { /* Feedback storage is optional; the graph state is persisted on the server. */ }
    const savedTemplateId = basic.elements.host_template_id.value;
    let templateRequest = 0;
    let renderedTemplateId = null;
    async function updateTemplateAssociations() {
        if (basic.dataset.staticPreview) return;
        const request = ++templateRequest;
        const requestedTemplateId = basic.elements.host_template_id.value;
        if (id) {
            panels.querySelectorAll('[data-template-preview]').forEach(node => node.remove());
            if (requestedTemplateId === savedTemplateId || !Number(requestedTemplateId)) return;
        }
        try {
            const response = await fetch(
                'inventory/controllers/wizard_templates.php?template_id=' +
                    encodeURIComponent(requestedTemplateId),
                { credentials: 'same-origin' },
            );
            const payload = await response.json();
            if (!response.ok || !payload.ok)
                throw new Error(payload.error || 'Template associations could not load.');
            if (request !== templateRequest) return;
            const parsed = new DOMParser();
            const graphDoc = parsed.parseFromString(payload.graphs, 'text/html');
            const queryDoc = parsed.parseFromString(payload.queries, 'text/html');
            if (id) {
                // Preview the new selection without discarding saved rows or staging graph creation.
                for (const [target, doc, selector] of [
                    [graphList, graphDoc, '[data-graph-name]'],
                    [document.querySelector('#device-data-queries .table-scroll'), queryDoc, '[data-query-toggle]'],
                ]) {
                    const names = [...doc.querySelectorAll(selector)].map(node => {
                        node.querySelector('.query-number')?.remove();
                        return node.textContent.trim();
                    });
                    if (!target || !names.length) continue;
                    const preview = document.createElement('div');
                    preview.dataset.templatePreview = '1';
                    const caption = document.createElement('strong');
                    caption.textContent = 'Selected template presets · Save to apply';
                    const list = document.createElement('ul');
                    for (const name of names) {
                        const item = document.createElement('li');
                        item.textContent = name;
                        list.append(item);
                    }
                    preview.append(caption, list);
                    target.before(preview);
                }
                return;
            }
            const pendingGraphs = [...graphList.querySelectorAll('[data-graph-draft], [data-graph-draft-update]')]
                .map(row => ({id: row.dataset.graphTemplateId, name: row.querySelector('[data-graph-name]').textContent}));
            // Inherited removals belong to the template that supplied those rows.
            // Retain them for a refresh of that template, never carry them to an unrelated one.
            if (renderedTemplateId !== requestedTemplateId) {
                for (const [key, data] of staged) {
                    if (data.get('delete_inherited') === '1') staged.delete(key);
                }
            }
            renderedTemplateId = requestedTemplateId;
            graphList.replaceChildren(...graphDoc.querySelector('.graph-accordion-list').childNodes);
            for (const [key, data] of staged) {
                if (data.get('delete_inherited') !== '1') continue;
                const removed = graphRow(data.get('graph_template_id'));
                if (removed) removed.setAttribute('data-graph-removed', '');
                else staged.delete(key);
            }
            for (const pending of pendingGraphs) {
                if (graphRow(pending.id)) {
                    // The new device template already includes this graph.
                    staged.delete('graph:' + pending.id);
                } else {
                    showGraphDraft(pending.id, pending.name);
                }
            }
            resetGraphPage();
            document
                .querySelector('#device-data-queries tbody')
                .replaceChildren(...queryDoc.querySelector('tbody').childNodes);
        } catch (error) {
            if (request !== templateRequest) return;
            await icctShowMessage({
                title: 'Unable to load template',
                text: error.message,
                danger: true,
            });
        }
    }
    basic.elements.host_template_id.addEventListener('change', updateTemplateAssociations);
    updateTemplateAssociations();
    async function readSaveResponse(response) {
        const sessionError = 'Cacti blocked the save. Check your session before retrying.';
        if (
            response.type === 'opaqueredirect' ||
            response.redirected ||
            response.status === 401 ||
            response.status === 403
        ) {
            throw new Error(sessionError);
        }
        const payload = response.headers.get('content-type')?.includes('application/json')
            ? await response.json().catch(() => null)
            : null;
        if (!payload || typeof payload !== 'object') {
            throw new Error(
                `Cacti returned an unexpected response (HTTP ${response.status}). Check your session and retry.`,
            );
        }
        if (!response.ok || payload.ok !== true) {
            throw new Error(payload.error || payload.responseText || 'Changes could not be saved.');
        }
        return payload;
    }
    // Query rows are independent of the device drafts and load only when opened.
    function updateQuerySelection(form, source) {
        const typeControl = form.querySelector('[name="query_graph_type_ids[]"]');
        if (!typeControl) return [];
        const type = typeControl.value;
        const all = form.querySelector('[data-query-all]');
        const boxes = [...form.querySelectorAll('input[name="query_indexes[]"]')];
        const selected = [];
        let existing = 0, incomplete = 0;
        for (const box of boxes) {
            const row = box.closest('tr');
            const exists = !!type && (row.dataset.existing || '').split(',').includes(type);
            const needsRepair = !!type && !exists && (row.dataset.incomplete || '').split(',').includes(type);
            if (source === all) box.checked = all.checked;
            row.querySelector('[data-query-state]').textContent =
                !type ? '—' : exists ? 'Created' : needsRepair ? 'Incomplete' : 'Available';
            if (box.checked) {
                selected.push(box.value);
                if (exists) existing++;
                if (needsRepair) incomplete++;
            }
        }
        all.disabled = !boxes.length;
        all.checked = selected.length > 0 && selected.length === boxes.length;
        all.indeterminate = selected.length > 0 && selected.length < boxes.length;
        // Existing instances are valid submissions: the server verifies them without duplication.
        form.querySelector('button[type="submit"]').disabled = !type || !selected.length || selected.length > 100;
        let message = selected.length + ' selected';
        if (!type) message += ' · Choose a graph type';
        else if (selected.length > 100) message += ' · Select up to 100 rows per request';
        else if (selected.length) {
            const missing = selected.length - existing - incomplete;
            message += ' · ' + missing + ' to create · ' + existing + ' existing';
            if (incomplete) message += ' · ' + incomplete + ' incomplete';
            if (!missing && !incomplete) message += ' · Click Create to verify';
        }
        form.querySelector('[role="status"]').textContent = message;
        return type ? selected : [];
    }
    wizard.addEventListener('click', async event => {
        const toggle = event.target.closest('[data-query-toggle]');
        if (!toggle) return;
        const row = document.getElementById(toggle.getAttribute('aria-controls'));
        row.hidden = !row.hidden;
        toggle.setAttribute('aria-expanded', String(!row.hidden));
        const panel = row.cells[0];
        if (row.hidden || panel.children.length || panel.hasAttribute('aria-busy')) return;
        if (!id || basic.dataset.staticPreview) {
            panel.textContent = 'Save the device and query before creating graphs.';
            return;
        }
        panel.setAttribute('aria-busy', 'true');
        panel.textContent = 'Loading query rows…';
        try {
            const params = new URLSearchParams({host_id: id, query_id: toggle.dataset.queryToggle});
            const response = await fetch('inventory/controllers/wizard_templates.php?' + params,
                { credentials: 'same-origin', cache: 'no-store' });
            const result = await response.json();
            if (!response.ok || !result.ok) throw Error(result.error || 'Could not load query rows.');
            const doc = new DOMParser().parseFromString(result.html, 'text/html');
            panel.replaceChildren(...doc.body.children);
            const form = panel.querySelector('form');
            const typeControl = form?.querySelector('[name="query_graph_type_ids[]"]');
            if (typeControl) {
                form.querySelectorAll('input[type="checkbox"]').forEach(box => { box.disabled = false; });
                updateQuerySelection(form, typeControl);
                form.addEventListener('change', e => updateQuerySelection(form, e.target));
            }
        } catch (error) {
            panel.textContent = error.message + ' Close and reopen to retry.';
        } finally {
            panel.removeAttribute('aria-busy');
        }
    });
    async function createQueryGraphs(form) {
        if (busy) return;
        if (!id || basic.dataset.staticPreview) {
            icctInlineMessage({title: 'Save device first', text: 'Open a saved device to create query graphs.',
                context: form});
            return;
        }
        const selected = updateQuerySelection(form);
        const count = selected.length;
        if (!count || count > 100) return;
        const data = new FormData(form);
        data.delete('query_indexes[]');
        selected.forEach(index => data.append('query_indexes[]', index));
        const typeControl = form.querySelector('[name="query_graph_type_ids[]"]');
        const type = typeControl.selectedOptions?.[0]?.textContent || typeControl.dataset.graphTypeLabel;
        const pending = dirty();
        const confirmation = 'Create or verify ' + type + ' for ' + count + ' selected ' +
            (count === 1 ? 'row?' : 'rows?') + ' Existing graphs will not be duplicated.';
        if (!await icctShowMessage({title: 'Create Graphs', confirm: true,
            accept: pending ? 'Save and Create' : 'Create',
            text: (pending ? 'Save pending device changes, then create the selected graphs. ' : '') + confirmation})) return;
        if (busy || form.isConnected === false) return;
        // Do not discard unrelated edits on reload or block graph creation simply
        // because another step has unsaved settings. The operator explicitly
        // authorizes the existing wizard save flow before creating the graphs.
        if (pending) {
            if (!await save()) return; // Validation/persistence errors keep the draft open.
            if (busy || form.isConnected === false) return;
        } else if (dirty()) {
            // An asynchronous editor update may have changed the draft while the
            // confirmation was open. Do not save new edits without consent.
            if (!await icctShowMessage({title: 'Save and Create', confirm: true, accept: 'Save and Create',
                text: 'The device has pending changes. Save them before creating the selected graphs?'})) return;
            if (busy || form.isConnected === false || !await save()) return;
            if (busy || form.isConnected === false) return;
        }
        busy = true;
        wizard.inert = true;
        try {
            const result = await post(data);
            const summary = result.graph_summary || {};
            const feedback = {title: summary.failed || summary.hiddenGraphIds?.length ? 'Check graph creation' : 'Graph creation complete',
                text: result.message, danger: Boolean(summary.failed || summary.hiddenGraphIds?.length)};
            if (summary.failed && !summary.created && !summary.existing) {
                icctInlineMessage({...feedback, context:form});
                return;
            }
            // Refresh Step 4 and Step 7 from persisted graph records, then restore
            // the same inline feedback in Step 5 rather than queuing a blue toast.
            try {
                sessionStorage.setItem(queryFeedbackKey(), JSON.stringify(feedback));
            } catch (_) {
                icctInlineMessage({...feedback, text: feedback.text + ' Refreshing saved graphs and alarms.', context:form});
            }
            leaving = true;
            location.reload();
        } catch (error) {
            icctShowMessage({title: 'Unable to create graphs', text: error.message, danger: true, context: form});
        } finally {
            busy = false;
            wizard.inert = false;
        }
    }
    async function post(data) {
        if (basic.dataset.staticPreview)
            return {
                ok: true,
                id,
                message: 'Changes kept in this preview. Live configuration is unchanged.',
            };
        data.set('host_id', String(id));
        const token = basic.querySelector('input[name="__csrf_magic"]');
        if (token) data.set('__csrf_magic', token.value);
        const response = await fetch('inventory/controllers/wizard_save.php', {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            redirect: 'manual',
            headers: { Accept: 'application/json' },
        });
        const payload = await readSaveResponse(response);
        id = Number(payload.id);
        wizard.dataset.deviceId = String(id);
        return payload;
    }
    function valid(form) {
        if (form.checkValidity()) return true;
        const invalid = form.querySelector(':invalid');
        if (form === basic) location.hash = 'basic';
        else if (form.closest('#diagnostics')) location.hash = 'diagnostics';
        else if (form.closest('#device-ports')) location.hash = 'ports';
        else if (form.closest('#device-fcaps')) location.hash = 'fcaps';
        else location.hash = 'protocol';
        showStep();
        // The step can contain nested tabs; reveal the owning pane before focusing.
        const pane = invalid?.closest('[role="tabpanel"]');
        if (pane) document.querySelector('[role="tab"][aria-controls="' + pane.id + '"]')?.click();
        invalid?.focus();
        // Center the field so the fixed wizard footer cannot cover its inline error.
        invalid?.scrollIntoView({ block: 'center' });
        form.reportValidity();
        return false;
    }
    function validFaultSource(form, source) {
        const controls = [
            ...form.querySelectorAll('.fault-rule input, .fault-rule select, .fault-rule textarea'),
        ].filter(
            (field) =>
                !field.disabled &&
                field.closest('.fault-rule').querySelector('[data-source]').value !== source,
        );
        controls.forEach((field) => (field.disabled = true));
        try {
            return valid(form);
        } finally {
            controls.forEach((field) => (field.disabled = false));
        }
    }
    async function save(onlyForm = null) {
        if (busy) return false;
        wizard.querySelectorAll('.inline-feedback.error').forEach((node) => node.remove());
        wizard
            .querySelectorAll('[aria-invalid]')
            .forEach((node) => node.removeAttribute('aria-invalid'));
        const onlyPanel = onlyForm?.closest('.protocol-item');
        const faultSource =
            onlyForm?.elements.action?.value === 'faults' ? onlyForm.dataset.faultSource : '';
        const scopedFaultSave = Boolean(faultSource);
        const changed = (onlyForm ? [onlyForm] : dirtyForms()).filter(
            (f) => f === basic || !f.closest('.protocol-item')?.hidden,
        );
        for (const form of onlyForm ? [] : forms) {
            const panel = form.closest('.protocol-item');
            if (
                panel &&
                !panel.hidden &&
                (form.dataset.presetSyncPending === '1' ||
                    !id ||
                    protocolInitial.get(panel.id)?.hidden ||
                    (form.elements.discovery_protocol && panel.dataset.saved !== '1')) &&
                !changed.includes(form)
            )
                changed.push(form);
        }
        if (!id && !changed.includes(basic)) changed.unshift(basic);
        const active = changed.filter(
            (f) =>
                f === basic ||
                !f.closest('.protocol-item') ||
                f.closest('.protocol-item').querySelector('.protocol-enable input')?.checked,
        );
        if (onlyForm && !active.includes(onlyForm)) return false;
        const enablingSnmp = !onlyForm && snmpEnabled() && !protocolInitial.get(snmpPanel.id)?.enabled;
        if (enablingSnmp && !active.includes(snmp)) active.push(snmp);
        if (active.some((f) => !(scopedFaultSave ? validFaultSource(f, faultSource) : valid(f))))
            return false;
        busy = true;
        wizard.inert = true;
        document.querySelectorAll('[data-wizard-save]').forEach((b) => (b.disabled = true));
        let saved = 0,
            errorContext = basic;
        try {
            if (active.includes(basic)) {
                errorContext = basic;
                const data = new FormData(basic);
                data.set('action', 'basic');
                if (!id) {
                    const visible = [...panels.querySelectorAll('.protocol-item')].filter(panel => !panel.hidden);
                    const key = panel => panel.id.replace('protocol-', '');
                    data.set('new_device_configured', JSON.stringify(visible.map(key)));
                    data.set('new_device_protocols', JSON.stringify(visible
                        .filter(panel => panel.querySelector('.protocol-enable input')?.checked).map(key)));
                }
                await post(data);
                baseline.set(basic, snapshot(basic));
                saved++;
            }
            // Save SNMP once before the first neighbour assignment when both are selected.
            if (active.includes(snmp) && (enablingSnmp || neighbours.some(form => active.includes(form)))) {
                errorContext = snmp;
                const settings = new FormData(snmp);
                if (enablingSnmp) settings.set('enable_protocol', '1');
                await post(settings);
                protocolInitial.set(snmpPanel.id, { hidden: false, enabled: true });
                snmpPanel.dataset.saved = '1';
                delete snmp.dataset.presetSyncPending;
                baseline.set(snmp, snapshot(snmp));
                active.splice(active.indexOf(snmp), 1);
                saved++;
            }
            for (const [name, state] of onlyForm && !onlyPanel ? [] : protocolChanges()) {
                if (onlyPanel && name !== onlyPanel.id) continue;
                const p = document.getElementById(name),
                    enabled = p.querySelector('.protocol-enable input')?.checked;
                errorContext = p;
                const data = new FormData();
                data.set('protocol', name.replace('protocol-', ''));
                if (p.hidden && !state.hidden) {
                    data.set('action', 'remove_protocol');
                    if (name === 'protocol-serial') {
                        data.set('assignment_revision', document.querySelector('#remove-protocol-form [name=assignment_revision]').value);
                    }
                }
                else if (!p.hidden && enabled !== state.enabled) {
                    data.set('action', 'toggle_protocol');
                    data.set('enabled', enabled ? '1' : '0');
                } else continue;
                await post(data);
                protocolInitial.set(name, { hidden: p.hidden, enabled });
                saved++;
            }
            const isFaultForm = (form) =>
                ['faults', 'passive_faults', 'netflow_faults'].includes(
                    form.elements.action?.value,
                );
            const discoverySource =
                forms.find(
                    (form) =>
                        form.dataset.discoveryTimingSource === '1' &&
                        !form.closest('.protocol-item')?.hidden,
                ) || active.find((form) => form.elements.action?.value === 'discovery');
            for (const form of active.filter((form) => form !== basic && !isFaultForm(form))) {
                errorContext = form;
                const data = new FormData(form);
                if (form.elements.action?.value === 'discovery') {
                    data.set('discovery_timing_source', form === discoverySource ? '1' : '0');
                }
                const result = await post(data);
                if (result.ssh_verification) {
                    const {endpoint, fingerprint, revision} = result.ssh_verification;
                    const accepted = await icctShowMessage({
                        title: 'Verify SSH host key',
                        text: 'Compare the fingerprint for ' + endpoint + ' with a trusted record before approving. ' + fingerprint,
                        confirm: true, accept: 'Approve host key',
                    });
                    if (!accepted) throw new Error('SSH settings saved. Connection pending host key approval.');
                    const approval = new FormData();
                    approval.set('action', 'confirm_ssh_host');
                    approval.set('endpoint', endpoint);
                    approval.set('fingerprint', fingerprint);
                    approval.set('revision', String(revision));
                    await post(approval);
                }
                if (result.netflow_role_revision && form.elements.netflow_role_revision) {
                    form.elements.netflow_role_revision.value = result.netflow_role_revision;
                }
                delete form.dataset.presetSyncPending;
                const savedPanel = form.closest('.protocol-item');
                if (savedPanel) savedPanel.dataset.saved = '1';
                baseline.set(form, snapshot(form));
                saved++;
            }
            // Graph alarm Save must persist pending graph/query associations first.
            // Other protocol-specific saves must not commit unrelated wizard changes.
            const graphAlarmSave = scopedFaultSave && faultSource === 'rrd';
            const pendingAssociations = !onlyForm || graphAlarmSave ? [...staged] : [];
            // Native indexed graph creation requires its query association to exist first.
            pendingAssociations.sort(([a], [b]) =>
                Number(a.startsWith('graph:')) - Number(b.startsWith('graph:')));
            for (const [k, data] of pendingAssociations) {
                errorContext = document.querySelector(
                    k.startsWith('graph:') ? '#device-graphs' : '#device-data-queries',
                );
                const response = await post(data);
                if (data.get('action') === 'add_graph_template') {
                    clearGraphDraft(data.get('graph_template_id'), true);
                    if (response.message) icctToast({title: 'Graph saved', text: response.message});
                }
                staged.delete(k);
                saved++;
            }
            for (const form of active.filter(isFaultForm)) {
                errorContext = form;
                const data = new FormData(form);
                if (scopedFaultSave) {
                    const rules = JSON.parse(data.get('fault_rules'));
                    data.set('fault_source', faultSource);
                    data.set(
                        'fault_rules',
                        JSON.stringify(rules.filter((rule) => rule.source === faultSource)),
                    );
                }
                const result = await post(data);
                if (result.netflow_revision && form.elements.netflow_revision) {
                    form.elements.netflow_revision.value = result.netflow_revision;
                }
                if (result.netflow_threat_revision && form.elements.netflow_threat_revision) {
                    form.elements.netflow_threat_revision.value = result.netflow_threat_revision;
                }
                form.dispatchEvent(
                    new CustomEvent('icct-fault-saved', {
                        detail: scopedFaultSave
                            ? { source: faultSource, rules: JSON.parse(data.get('fault_rules')) }
                            : (data.get('fault_rules') ??
                              data.get('passive_rules') ??
                              data.get('netflow_rules')),
                    }),
                );
                if (scopedFaultSave) {
                    const previous = new Map(JSON.parse(baseline.get(form)));
                    const oldRules = JSON.parse(previous.get('fault_rules') || '[]');
                    const currentRules = JSON.parse(form.elements.fault_rules.value);
                    const merged = oldRules
                        .filter((rule) => rule.source !== faultSource)
                        .concat(currentRules.filter((rule) => rule.source === faultSource))
                        .sort((a, b) => a.source.localeCompare(b.source));
                    previous.set('fault_rules', JSON.stringify(merged));
                    baseline.set(form, JSON.stringify([...previous]));
                } else {
                    baseline.set(form, snapshot(form));
                }
                saved++;
            }
            // Hidden/disabled draft edits are discarded after a successful explicit save.
            for (const form of scopedFaultSave ? [] : changed) baseline.set(form, snapshot(form));
            for (const [name] of onlyForm && !onlyPanel ? [] : protocolInitial) {
                if (onlyPanel && name !== onlyPanel.id) continue;
                const p = document.getElementById(name);
                protocolInitial.set(name, {
                    hidden: p.hidden,
                    enabled: p.querySelector('.protocol-enable input')?.checked,
                });
            }
            if (!basic.dataset.staticPreview)
                history.replaceState(
                    null,
                    '',
                    new URL(
                        'inventory/controllers/device.php?id=' + id + location.hash,
                        document.baseURI,
                    ).href,
                );
            showStep();
            return true;
        } catch (error) {
            const panel = errorContext.closest('.protocol-item');
            if (panel) {
                panel.hidden = false;
                panel.open = true;
                location.hash = 'protocol';
                showStep();
            } else if (errorContext === basic) {
                location.hash = 'basic';
                showStep();
            } else if (errorContext.closest('#device-fcaps')) {
                location.hash = 'fcaps';
                showStep();
            } else if (errorContext.closest('#diagnostics')) {
                location.hash = 'diagnostics';
                showStep();
            } else if (errorContext.id === 'device-graphs') {
                location.hash = 'graphs';
                showStep();
            } else if (errorContext.closest('#device-ports')) {
                location.hash = 'ports';
                showStep();
            } else if (errorContext.id === 'device-data-queries') {
                location.hash = 'data-query';
                showStep();
            }
            await icctShowMessage({
                title: 'Unable to save changes',
                text: `${error.message}${saved ? ' Some changes were saved. Remaining edits are still in this draft.' : ' Your edits are still in this draft.'}`,
                danger: true,
                context: errorContext,
            });
            return false;
        } finally {
            busy = false;
            wizard.inert = false;
            document.querySelectorAll('[data-wizard-save]').forEach((b) => (b.disabled = false));
        }
    }
    async function leave(url) {
        if (busy) return;
        if (!dirty()) {
            leaving = true;
            location.href = url;
            return;
        }
        if (dialog.open) return;
        dialog.showModal();
        const choice = await new Promise((resolve) =>
            dialog.addEventListener('close', () => resolve(dialog.returnValue), { once: true }),
        );
        if (choice === 'discard' || (choice === 'save' && (await save()))) {
            if (choice === 'save')
                icctQueueToast({
                    title: 'Saved',
                    text: basic.dataset.staticPreview
                        ? 'Changes saved in this preview. Live device configuration is unchanged.'
                        : 'Device changes saved successfully.',
                });
            leaving = true;
            location.href = url;
        }
    }
    dialog
        .querySelectorAll('[data-draft-choice]')
        .forEach((b) => b.addEventListener('click', () => dialog.close(b.dataset.draftChoice)));
    async function explicitSave(returnToInventory = false, onlyForm = null) {
        if (!(await save(onlyForm))) return;
        const message = {
            title: 'Saved',
            text: basic.dataset.staticPreview
                ? 'Changes saved in this preview. Live device configuration is unchanged.'
                : 'Device changes saved successfully.',
        };
        if (basic.dataset.staticPreview || !returnToInventory) icctToast(message);
        else {
            icctQueueToast(message);
            leaving = true;
            location.href = new URL('inventory/controllers/inventory.php', document.baseURI).href;
        }
    }
    document
        .querySelectorAll('[data-wizard-save]')
        .forEach((b) => b.addEventListener('click', () => explicitSave(true)));
    document.addEventListener(
        'click',
        (event) => {
            if (event.defaultPrevented) return;
            const link = event.target.closest('a[href]');
            if (!link) return;
            const url = new URL(link.href, location.href);
            if (url.origin === location.origin && url.pathname === location.pathname && url.hash)
                return;
            if (url.protocol === 'javascript:') return;
            if (link.closest('.steps')) return;
            if (link.target === '_blank') return;
            event.preventDefault();
            leave(link.href);
        },
        true,
    );
    function refreshQueryTable(section, html, changedId) {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const body = doc.querySelector('.data-query-table > tbody');
        const choices = doc.querySelector('.data-query-add select[name="snmp_query_id"]');
        if (!body || !choices) throw Error('Reload the device to see the saved queries.');
        // Preserve graph selections in other accordions and edits in other steps.
        for (const toggle of body.querySelectorAll('[data-query-toggle]')) {
            const panelId = toggle.getAttribute('aria-controls');
            const previous = document.getElementById(panelId);
            if (!previous || toggle.dataset.queryToggle === changedId) continue;
            toggle.setAttribute('aria-expanded', String(!previous.hidden));
            doc.getElementById(panelId).replaceWith(previous);
        }
        section.querySelector('.data-query-table > tbody').replaceChildren(...body.children);
        const select = section.querySelector('.data-query-add select[name="snmp_query_id"]');
        select.replaceChildren(...choices.children);
        select.disabled = section.querySelector('.data-query-add button.primary').disabled = choices.disabled;
        select.dispatchEvent(new Event('change', {bubbles:true}));
        section.querySelector('#data-query-add-panel').hidden = true;
        section.querySelector('.add-data-query-button').setAttribute('aria-expanded', 'false');
    }
    async function saveQuery(form) {
        const section = form.closest('#device-data-queries');
        const data = new FormData(form);
        const action = data.get('action');
        const method = action === 'change_data_query';
        if (busy || !id || basic.dataset.staticPreview) {
            if (method) form.reset();
            if (!busy) icctShowMessage({title:'Save device first', text:'Open a saved device to manage its data queries.', context:section});
            return;
        }
        if (action === 'remove_data_query' && !await icctShowMessage({
            title:'Remove Data Query', confirm:true, danger:true, accept:'Remove',
            text:'Remove ' + form.dataset.queryName + ' from this device? Existing graphs and data sources remain saved.',
        })) return;
        if (busy || !form.isConnected) return;
        busy = true;
        wizard.inert = true;
        try {
            const payload = await post(data);
            if (action === 'verbose_data_query') {
                icctInlineMessage({title:'Data query details', text:payload.message, context:section});
                return;
            }
            if (method) {
                for (const radio of form.querySelectorAll('[data-query-method]')) radio.defaultChecked = radio.checked;
            } else {
                refreshQueryTable(section, payload.queries, data.get('snmp_query_id'));
            }
            icctInlineMessage({title:payload.message, text:'', context:section});
        } catch (error) {
            if (method) form.reset();
            icctShowMessage({title:'Data query error', text:error.message, danger:true, context:section});
        } finally {
            busy = false;
            wizard.inert = false;
        }
    }
    wizard.addEventListener('change', event => {
        if (event.target.matches('[data-query-method]')) saveQuery(event.target.form);
    });
    document.addEventListener(
        'submit',
        async (event) => {
            if (!wizard.contains(event.target) || event.target.hasAttribute('data-ntp-preset-copy')) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            const form = event.target,
                action = form.elements.action?.value;
            if (
                form === basic ||
                [
                    'snmp',
                    'ssh',
                    'serial',
                    'syslog',
                    'netflow',
                    'ntp',
                    'discovery',
                    'diagnostics',
                    'ports',
                    'faults',
                    'passive_faults',
                    'netflow_faults',
                    'trap_sender',
                ].includes(action)
            ) {
                explicitSave(
                    false,
                    ['ntp', 'netflow', 'faults', 'passive_faults', 'netflow_faults'].includes(action)
                        ? form
                        : null,
                );
                return;
            }
            if (action === 'create_query_graphs') {
                createQueryGraphs(form);
                return;
            }
            if (action === 'add_graph_template') {
                try {
                    await addGraph(form);
                } catch (error) {
                    icctShowMessage({
                        title: 'Unable to add graph',
                        text: error.message,
                        danger: true,
                        context: document.querySelector('#device-graphs'),
                    });
                }
                return;
            }
            if (action?.endsWith('_data_query')) {
                saveQuery(form);
                return;
            }
            if (action === 'remove_graph_template') {
                const data = new FormData(form);
                if (busy) return;
                const instance = data.get('graph_instance_id');
                if ((instance || data.get('delete_indexed') === '1') && !await icctShowMessage({
                    title: instance ? 'Remove graph' : 'Remove graphs', confirm: true, danger: true, accept: 'Remove',
                    text: (instance ? 'Remove only ' + form.dataset.templateName : 'Remove all indexed graphs of ' + form.dataset.templateName) +
                        ' from this device when you save? Data sources, history and shared templates will remain saved.',
                })) return;
                if (busy || form.isConnected === false) return;
                staged.set(instance ? 'graph:instance:' + instance : 'graph:' + data.get('graph_template_id'), data);
                const row = form.closest('.graph-association');
                if (row) {
                    row.hidden = true;
                    row.setAttribute('data-graph-removed', '');
                }
                renderGraphs();
            }
        },
        true,
    );
    window.addEventListener('beforeunload', (event) => {
        if (!leaving && dirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
})();
