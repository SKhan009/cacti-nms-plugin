'use strict';
(() => {
    const panel = document.querySelector('#device-ports');
    const preset = document.querySelector('#type-port-settings');
    if (!panel && !preset) return;
    const basic = document.querySelector('#device-form'),
        wizard = document.querySelector('#device-wizard'),
        form = document.querySelector('#port-monitor-form');
    const rows = document.querySelector('#port-rows'),
        enabled = document.querySelector('#port-monitor-enabled'),
        serialized = preset || form.elements.port_settings;
    const settings = JSON.parse(serialized.value); // Interface indices are keys, not array positions (ifIndex starts at 1).
    settings.ports = Object.fromEntries(
        Object.entries(settings.ports || {}).filter(([, row]) => row !== null),
    );
    const editedPorts = new Set();
    let monitoringEdited = false;
    let observation = JSON.parse(document.querySelector('#port-observations').textContent);
    const originalHostname = basic?.elements.hostname.value,
        originalPoller = basic?.elements.poller_id.value;
    function sync() {
        settings.enabled = enabled.checked;
        serialized.value = JSON.stringify(settings);
        document.querySelector('#port-monitor-label').textContent = enabled.checked ? 'Yes' : 'No';
    }
    function field(title, tip, control) {
        const box = document.createElement('label');
        box.className = 'field';
        const label = document.createElement('span');
        label.className = 'field-label';
        label.append(document.createTextNode(title + ' '));
        const info = document.createElement('span');
        info.className = 'field-info';
        info.tabIndex = 0;
        info.dataset.tooltip = tip;
        info.setAttribute('aria-label', 'About ' + title);
        info.textContent = 'ⓘ';
        label.append(info);
        box.append(label, control);
        return box;
    }
    function readonly(value, tip) {
        const input = document.createElement('input');
        input.type = 'text';
        input.value = String(value);
        input.readOnly = true;
        input.className = 'port-identity';
        input.title = tip;
        return input;
    }
    function checkbox(row, key) {
        const wrap = document.createElement('span');
        wrap.className = 'port-alarm-checkbox';
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.checked = !!row[key];
        input.addEventListener('change', () => {
            row[key] = input.checked;
            sync();
            updateValidation();
        });
        wrap.append(input, document.createTextNode('Enable'));
        return wrap;
    }
    const severities = [
        ['', 'Select Severity'],
        ['Critical', 'Critical'],
        ['Major', 'Major'],
        ['Minor', 'Minor'],
        ['Warning', 'Warning'],
        ['Information', 'Info'],
    ];
    function severity(row, key) {
        const wrap = document.createElement('span');
        wrap.className = 'select-wrap';
        const select = document.createElement('select');
        severities.forEach(([value, label]) => select.add(new Option(label, value)));
        select.value = row[key] || '';
        select.dataset.portSeverity = key;
        if (preset) select.setAttribute('form', 'device-type-editor');
        select.addEventListener('change', () => {
            row[key] = select.value;
            sync();
        });
        wrap.append(select);
        return wrap;
    }
    function updateValidation() {
        rows.querySelectorAll('.port-config-row').forEach((box) => {
            const rule = settings.ports[box.dataset.index];
            box.querySelectorAll('[data-port-severity]').forEach(
                (select) => (select.required = enabled.checked && !!rule?.alarm && !(box.dataset.hardware && select.dataset.portSeverity === 'admin_severity')),
            );
        });
    }
    let firstSlot = 1;
    const pageSize = 64;
    const capacityInput = preset && document.querySelector('[name="physical_ports"]');
    function presetRows(count) {
        const observed = observation.ports.filter(port => port.key !== 'default');
        if (!count) return observed;
        const names = new Map();
        for (const port of observation.ports) {
            if (port.hardware || !Number.isInteger(port.panel_port)) continue;
            const labels = names.get(port.panel_port) || new Set();
            labels.add(port.name);
            names.set(port.panel_port, labels);
        }
        if (firstSlot > count) firstSlot = 1;
        const slots = [];
        for (let number = firstSlot; number <= Math.min(count, firstSlot + pageSize - 1); number++) {
            slots.push({key:'slot:' + number, index:number, name:'Port ' + number,
                displayName:[...(names.get(number) || [])].join(' / ') || 'Awaiting discovery'});
        }
        return slots.concat(observed.filter(port =>
            port.hardware || !port.panel_port || port.panel_port > count || settings.ports[port.key]));
    }
    const states = ['', 'Up', 'Down', 'Testing', 'Unknown', 'Dormant', 'Not present', 'Lower layer down'];
    function portTitle(port) {
        const lines = [port.displayName ?? port.name];
        const labels = {ifOperStatus:'Operational', ifAdminStatus:'Administrative',
            ifInErrors:'Inbound errors', ifOutErrors:'Outbound errors',
            ifInDiscards:'Inbound discards', ifOutDiscards:'Outbound discards'};
        for (const [field, sample] of Object.entries(port.graph_metrics || {})) {
            const label = labels[field] || field.replace(/^if(HC)?InOctets$/, 'Inbound').replace(/^if(HC)?OutOctets$/, 'Outbound');
            const value = sample.value == null ? 'Unknown' : sample.unit === 'state'
                ? states[sample.value] : sample.value.toLocaleString(undefined, {maximumSignificantDigits: 6}) + ' ' + sample.unit;
            const stamp = sample.time ? ' · ' + new Date(sample.time * 1000).toLocaleString() : '';
            lines.push(label + ': ' + value + stamp + ' · Cacti graph #' + sample.graph_id);
        }
        return lines.join('\n');
    }
    function render() {
        const changed =
            basic && (basic.elements.hostname.value !== originalHostname ||
            basic.elements.poller_id.value !== originalPoller);
        const count = capacityInput && capacityInput.validity.valid ? Number(capacityInput.value) : 0;
        const ports = preset ? presetRows(count) : (changed ? [] : observation.ports);
        rows.replaceChildren();
        const empty = document.querySelector('#port-empty-state');
        empty.hidden = ports.length > 0;
        enabled.closest('.port-monitor-switch').hidden = ports.length === 0;
        if (!ports.length) {
            document.querySelector('#port-empty-message').textContent = changed
                ? 'Save connection settings to discover ports.'
                : preset
                    ? 'Enter the number of ports in Basic Information to configure port severities, or discover ports from a device of this type.'
                    : 'No ports discovered yet. Ports will appear here after discovery.';
            updateValidation();
            return;
        }
        if (count > pageSize) {
            const pages = document.createElement('select');
            pages.setAttribute('aria-label', 'Port range');
            for (let start = 1; start <= count; start += pageSize) {
                pages.add(new Option(start + '–' + Math.min(start + pageSize - 1, count), start));
            }
            pages.value = firstSlot;
            pages.onchange = () => { firstSlot = Number(pages.value); render(); };
            rows.append(pages);
        }
        for (const p of ports) {
            const key = p.key ?? p.index;
            const saved = settings.ports[key];
            const rule =
                saved?.name === p.name
                    ? saved
                    : {
                          alarm: false,
                          cnms: false,
                          oper_severity: '',
                          admin_severity: '',
                          ...(preset ? settings.ports.default : {}),
                          name: p.name,
                      };
            // Discovery is not a configuration change; default rows serialize only after a user edit.
            const box = document.createElement('div');
            box.className = 'port-config-row';
            box.dataset.index = String(key);
            if (p.hardware) box.dataset.hardware = 'true';
            const bind = () => {
                settings.ports[key] = rule;
                editedPorts.add(String(key));
            };
            box.addEventListener('change', () => {
                bind();
                sync();
                updateValidation();
            });
            box.append(
                field(
                    'Port Number',
                    preset && String(key).startsWith('slot:')
                        ? 'Physical port number. Its severity settings apply when discovery identifies this port.'
                        : 'Device interface index. Filled from discovery.',
                    readonly(p.panel_port || p.index, preset && String(key).startsWith('slot:')
                        ? 'Physical port ' + p.index : 'ifIndex ' + p.index),
                ),
                field(
                    'Port Name',
                    'Interface name reported by the device.',
                    readonly(p.displayName ?? p.name, portTitle(p)),
                ),
                field(
                    'Enable Alarm',
                    p.hardware ? 'Alarm when this device disappears from a fresh inventory or its display connector reports disconnected. Presence does not prove attached equipment health.' : 'Raise a fault when this interface is operationally or administratively down.',
                    checkbox(rule, 'alarm'),
                ),
                field(
                    'Escalate to CNMS',
                    'Optional forwarding preference. Port severities and local alarms work with this unchecked.',
                    checkbox(rule, 'cnms'),
                ),
                field(
                    'If, Operational Down',
                    p.hardware
                        ? 'Severity when fresh hardware inventory reports this device absent or its connector disconnected.'
                        : 'Severity when the interface is enabled (Admin UP) but its reported link is DOWN or LOWER LAYER DOWN. Ping results, traffic volume and missing NetFlow records do not determine link status.',
                    severity(rule, 'oper_severity'),
                ),
                field(
                    'If, Admin Down',
                    p.hardware
                        ? 'Administrative status does not apply to this hardware item.'
                        : 'Severity when device configuration disables the interface (Admin DOWN). This takes priority over Operational Down. An idle port or no received data does not mean Admin DOWN.',
                    severity(rule, 'admin_severity'),
                ),
            );
            if (p.hardware) {
                const admin = box.querySelector('[data-port-severity=admin_severity]');
                admin.required = false; admin.disabled = true;
                admin.replaceChildren(new Option('Not applicable', ''));
            }
            const clear = document.createElement('select');
            clear.add(new Option('Clear', 'Normal'));
            clear.disabled = true;
            const wrap = document.createElement('span');
            wrap.className = 'select-wrap';
            wrap.append(clear);
            const clearField = field(
                'When, UP Status',
                'An enabled interface with link up clears its port fault.',
                wrap,
            );
            clearField.classList.add('port-clear-field');
            box.append(clearField);
            rows.append(box);
        }
        updateValidation();
    }
    enabled.addEventListener('change', () => {
        monitoringEdited = true;
        sync();
        updateValidation();
    });
    if (preset) {
        capacityInput.addEventListener('input', render);
        preset.closest('#device-type-shell').addEventListener('show-port-config', render);
        render();
        return;
    }
    basic.elements.hostname.addEventListener('input', render);
    basic.elements.poller_id.addEventListener('change', render);
    let loading = false;
    async function refresh() {
        if (
            loading ||
            (location.hash !== '#ports' && !(location.hash === '#data-query' &&
                document.querySelector('tr:not([hidden]) > .query-panel [data-port-graph]'))) ||
            document.hidden ||
            basic.dataset.staticPreview ||
            !Number(wizard.dataset.deviceId)
        )
            return;
        loading = true;
        try {
            const response = await fetch(
                'ports/controllers/ports.php?id=' + encodeURIComponent(wizard.dataset.deviceId),
                { credentials: 'same-origin', cache: 'no-store', signal: window.icctReadingSignal?.() },
            );
            if (!response.headers.get('content-type')?.includes('application/json'))
                throw new Error('Reload the page and check your Cacti session.');
            const payload = await response.json();
            if (!response.ok || !payload.ok)
                throw new Error(payload.error || 'Interfaces could not load.');
            observation = payload.data;
            // Refresh values in place so open query selections and device drafts survive polling.
            const byIndex = new Map(observation.ports.map(port => [String(port.index), port]));
            document.querySelectorAll('[data-port-graph]').forEach(cell => {
                const sample = byIndex.get(cell.dataset.portIndex)?.graph_metrics?.[cell.dataset.portField];
                const current = sample?.graph_id === Number(cell.dataset.portGraph) ? sample : null;
                cell.textContent = states[current?.value] || 'Unknown';
                cell.className = 'port-state ' + (current?.tone || 'unknown');
            });
            if (location.hash !== '#ports') return;
            if (payload.settings && typeof payload.settings.enabled === 'boolean' && payload.settings.ports) {
                const inherited = payload.settings.ports;
                for (const key of editedPorts) {
                    if (settings.ports[key]) inherited[key] = settings.ports[key];
                }
                settings.ports = inherited;
                if (!monitoringEdited) enabled.checked = payload.settings.enabled;
                sync();
            }
            document.querySelector('#port-error').hidden = true;
            if (!rows.contains?.(document.activeElement)) render();
        } catch (error) {
            const status = document.querySelector('#port-error');
            status.textContent = error.message;
            status.hidden = false;
        } finally {
            loading = false;
        }
    }
    window.addEventListener('hashchange', refresh);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
    setInterval(refresh, window.icctRefreshMs);
    render();
    refresh();
})();
