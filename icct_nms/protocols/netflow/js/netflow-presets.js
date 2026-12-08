/* Shared device/type settings: changing wire format never replaces saved values. */
(() => {
    'use strict';
    const transport = document.querySelector('#netflow-transport');
    const version = document.querySelector('#netflow-version');
    if (transport && version) {
        const synchronize = () => {
            const tcp = transport.value === 'tcp';
            for (const option of version.options) option.disabled = tcp && option.value !== '10';
            if (tcp && version.value !== '10') version.value = '10';
        };
        transport.addEventListener('change', synchronize);
        synchronize();
    }
    document.querySelectorAll('[data-netflow-template-editor]').forEach((editor) => {
        const hidden = editor.querySelector('[data-template-value]');
        const catalogue = JSON.parse(editor.querySelector('[data-template-catalogue]').textContent);
        const protocol = editor.dataset.protocolLabel;
        let selected = JSON.parse(hidden.value);
        const render = () => {
            editor.querySelectorAll('[data-template-group]').forEach((group) => {
                const kind = group.dataset.templateGroup;
                const chips = group.querySelector('[data-template-chips]');
                const picker = group.querySelector('[data-template-add]');
                chips.replaceChildren();
                selected[kind].forEach((hash) => {
                    const item = catalogue[kind][hash];
                    if (!item) return;
                    const chip = document.createElement('span');
                    chip.className = 'syslog-keyword-chip';
                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.textContent = '×';
                    remove.setAttribute('aria-label', 'Remove ' + item.name + ' from ' + kind);
                    remove.addEventListener('click', async () => {
                        const cascade = kind === 'data' && ['graphs','queries'].some((key) => selected[key].some((value) => catalogue[key][value]?.requires.includes(hash)));
                        const accepted = await icctShowMessage({
                            title: 'Remove preset attachment',
                            text: `Stop automatically attaching ${item.name} to new ${protocol} devices? ${cascade ? 'Its graph and data query selections will also be removed. ' : ''}Existing devices, templates and history remain unchanged. Save to apply.`,
                            confirm: true, danger: true, accept: 'Remove',
                        });
                        if (!accepted) { remove.focus(); return; }
                        selected[kind] = selected[kind].filter((value) => value !== hash);
                        if (kind === 'data') ['graphs','queries'].forEach((key) => { selected[key] = selected[key].filter((value) => !catalogue[key][value]?.requires.includes(hash)); });
                        render(); picker.focus();
                    });
                    const link = document.createElement('a');
                    link.href = item.url; link.textContent = item.name;
                    if (kind !== 'devices') chip.append(remove);
                    chip.append(link); chips.append(chip);
                });
                const available = Object.keys(catalogue[kind]).filter((hash) => !selected[kind].includes(hash));
                picker.replaceChildren(new Option(kind === 'devices' ? 'Change…' : (available.length ? 'Add…' : 'All available items selected'), ''));
                Object.entries(catalogue[kind]).forEach(([hash,item]) => {
                    const alreadySelected = selected[kind].includes(hash);
                    const option = new Option(item.name, hash);
                    option.disabled = alreadySelected || item.compatible === false;
                    if (alreadySelected && item.compatible !== false) option.dataset.presetSelected = 'true';
                    picker.add(option);
                });
                picker.disabled = false;
                const trigger = group.querySelector('.template-select-trigger');
                if (trigger) trigger.textContent = picker.options[0].textContent;
            });
            hidden.value = JSON.stringify(selected);
            hidden.dispatchEvent(new Event('input', {bubbles:true}));
        };
        editor.querySelectorAll('[data-template-add]').forEach((picker) => {
            picker.addEventListener('change', async () => {
                const hash = picker.value;
                const kind = picker.closest('[data-template-group]').dataset.templateGroup;
                if (!hash || catalogue[kind][hash]?.compatible === false) return;
                const dependencies = (catalogue[kind][hash].requires || []).filter((value) => !selected.data.includes(value));
                const needsData = dependencies.length > 0;
                const accepted = await icctShowMessage({
                    title: 'Add preset attachment',
                    text: `${kind === 'devices' ? 'Use as the single device template' : 'Automatically attach'} ${catalogue[kind][hash].name} for new ${protocol} devices? ${needsData ? 'Required data templates will also be added. ' : ''}Existing devices remain unchanged. Save to apply.`,
                    confirm: true, accept: 'Add',
                });
                picker.value = '';
                if (!accepted) { render(); picker.closest('.field').querySelector('.template-select-trigger')?.focus(); return; }
                if (needsData) selected.data = [...new Set([...selected.data, ...dependencies])];
                selected[kind] = kind === 'devices' ? [hash] : [...new Set([...selected[kind], hash])];
                render();
            });
        });
        render();
        editor.querySelectorAll('[data-template-add]').forEach((picker) => {
            const group = picker.closest('[data-template-group]');
            const labels = {devices:'Device Template',data:'Data Templates',graphs:'Graph Templates',queries:'Data Queries'};
            window.icctMakeSearchableSelect(picker, protocol + ' Add ' + labels[group.dataset.templateGroup], labels[group.dataset.templateGroup]);
            group.querySelector('.syslog-keyword-box').append(group.querySelector('.template-select-trigger'));
        });
    });
    document.querySelectorAll('[data-netflow-reception]').forEach((panel) => {
        const button = panel.querySelector('[data-netflow-test]');
        const result = panel.querySelector('[data-netflow-test-result]');
        button.addEventListener('click', async () => {
            button.disabled = true;
            result.hidden = false;
            result.textContent = 'Checking the saved exporter configuration…';
            try {
                const query = new URLSearchParams({id: panel.dataset.netflowReception, reception: '1'});
                const response = await fetch('protocols/netflow/controllers/netflow.php?' + query, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                });
                if (!response.headers.get('content-type')?.includes('application/json')) {
                    throw new Error('Reload and sign in to check flow reception.');
                }
                const data = await response.json();
                if (!response.ok) throw new Error(data.error || 'Could not check flow reception.');
                if (!data.assignment) throw new Error('Save an exporter assignment before testing reception.');
                const assignment = data.assignment;
                const observed = data.observation;
                const exporters = observed?.exporters ?? [];
                const bind = data.listener
                    ? ' on ' + data.listener + ' (' + (assignment.transport || 'udp').toUpperCase() + ' ' + assignment.port + ')'
                    : '';
                const lines = [
                    'Reception: ' + data.health,
                    'Listener: ' + data.listener_status + bind,
                    'Cacti device address: ' + assignment.exporter_address,
                    'Exporter packets: ' + (exporters.length ? exporters.map((exporter) => {
                        const rates = exporter.sampling_rates ?? [];
                        const format = {5: 'NetFlow v5', 7: 'NetFlow v7', 9: 'NetFlow v9', 10: 'IPFIX'}[exporter.version] ?? 'Unknown format';
                        return exporter.source + ' · ' + format + ' · ' + exporter.packets +
                            ' packets' + (rates.length ? ' · Reported sampling: ' + rates.map((rate) => '1 in ' + rate).join(', ') : '');
                    }).join('; ') : 'No packet count reported for this assignment'),
                    'Template decode: ' + (observed?.template_decoded ? 'Confirmed by decoded records' :
                        exporters.some((e) => [9, 10].includes(Number(e.version))) ? 'Awaiting decoded records' : 'No template evidence required or reported'),
                    'Flows stored: ' + (observed ? observed.stored + ' in the latest observed capture' : 'Awaiting capture evidence'),
                ];
                if (observed?.checked_at && observed.checked_at !== data.last_data_epoch) {
                    lines.push('Capture imported: ' + new Date(observed.checked_at * 1000).toLocaleString());
                }
                if (data.last_data_epoch) {
                    lines.push('Last flow stored: ' + new Date(data.last_data_epoch * 1000).toLocaleString());
                }
                if (data.error) lines.push('Import error: ' + data.error);
                const summary = document.createElement('dl');
                summary.className = 'netflow-reception-summary';
                lines.forEach((line) => {
                    const separator = line.indexOf(': ');
                    const row = document.createElement('div');
                    const label = document.createElement('dt');
                    const value = document.createElement('dd');
                    label.textContent = line.slice(0, separator);
                    value.textContent = line.slice(separator + 2);
                    if (label.textContent === 'Reception') {
                        const badge = document.createElement('span');
                        badge.className = 'netflow-reception-badge';
                        badge.dataset.state = data.health === 'Receiving' ? 'healthy'
                            : data.health === 'Waiting for flows' ? 'waiting'
                            : ['Disabled', 'Not configured'].includes(data.health) ? 'inactive' : 'error';
                        badge.textContent = data.health;
                        value.replaceChildren(badge, ' · Timeout ' + data.no_flow_timeout + 's');
                    }
                    row.append(label, value);
                    summary.append(row);
                });
                result.replaceChildren(summary);
            } catch (error) {
                result.textContent = error.message;
            } finally {
                button.disabled = false;
            }
        });
    });
})();
