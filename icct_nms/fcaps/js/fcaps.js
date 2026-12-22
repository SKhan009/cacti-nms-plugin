'use strict';
(() => {
    const panel = document.querySelector('#device-fcaps');
    if (!panel) return;
    const form = document.querySelector('#fault-form'),
        list = document.querySelector('#fault-rule-list'),
        hidden = form.elements.fault_rules;
    const catalogue = JSON.parse(document.querySelector('#fault-catalogue').textContent),
        saved = JSON.parse(document.querySelector('#saved-fault-rules').textContent);
    const queryGraphIds = JSON.parse(document.querySelector('#fault-query-graphs')?.textContent || '[]').map(Number);
    const basicGraphIds = JSON.parse(document.querySelector('#fault-basic-graphs')?.textContent || 'null');
    const templateLinks = JSON.parse(document.querySelector('#alarm-template-links')?.textContent || 'null');
    const typeProtocolPanel = templateLinks && document.querySelector('#type-panel-1');
    const navigation = document.querySelector('#fault-alarm-navigation'),
        empty = document.querySelector('#fault-alarm-empty');
    const oidSection = document.querySelector('#fault-oid-section'),
        oidNavigation = document.querySelector('#fault-oid-navigation'),
        mibNavigation = document.querySelector('#fault-mib-navigation');
    const sourcePicker = document.querySelector('#type-alarm-source');
    // One visible selector carries graph protocols and the SNMP trap route.
    const protocolPicker = {value: ''};
    const protocolLabels = {snmp:'SNMP', ssh:'SSH', serial:'Serial Communication', ntp:'NTP', netflow:'NetFlow / IPFIX', cdp:'CDP', lldp:'LLDP'};
    const sourceProtocols = {snmp:'snmp', trap:'snmp', ntp:'ntp', netflow:'netflow'};
    function isQueryGraph(item) {
        const ids = templateLinks ? (templateLinks.queryGraphs?.[selectedAlarmTemplate()] || []) : queryGraphIds;
        return ids.map(Number).includes(Number(item.template_id));
    }
    const matchesProtocol = item => item.protocol !== 'syslog' &&
        (protocolPicker.value === 'query' ? isQueryGraph(item) :
            (!protocolPicker.value || (item.protocol || 'other') === protocolPicker.value));
    // Graph alarms includes every instantiated graph; query/protocol filters are subsets.
    function countAlarmSource(totals, item) {
        if (!item || item.protocol === 'syslog') return;
        totals.rrd++;
        if (isQueryGraph(item)) totals['rrd:query']++;
        const group = 'rrd:' + (item.protocol || 'other');
        if (Object.prototype.hasOwnProperty.call(totals, group)) totals[group]++;
    }
    const rowMatchesProtocol = row => {
        const source = row.querySelector('[data-source]').value;
        if (source !== 'rrd' && !protocolPicker.value) return true;
        if (source !== 'rrd') return sourceProtocols[source] === protocolPicker.value;
        const item = catalogue.find(item => String(item.template_id) === row.querySelector('[data-template]').value &&
            String(item.metric_id) === row.querySelector('[data-metric]').value);
        return item ? matchesProtocol(item) : matchesProtocol({template_id:row.querySelector('[data-template]').value});
    };
    function alarmRoute(value) {
        if (value === 'netflow') return {source:'netflow', protocol:'netflow'};
        if (value === 'trap') return {source:value, protocol:'snmp'};
        return {source:'rrd', protocol:value.startsWith('rrd:') ? value.slice(4) : ''};
    }
    function syncAlarmPicker(source) {
        const value = source === 'netflow' ? 'rrd:netflow' : source === 'rrd' && protocolPicker.value ? 'rrd:' + protocolPicker.value : source;
        if ([...sourcePicker.options].some(option => option.value === value)) sourcePicker.value = value;
    }
    const alarmSourceCounts = new Map();
    // Notifications are passive and do not have an RRD graph template.
    function trapProtocolSelected() {
        const section = document.querySelector('#protocol-snmp_notifications');
        return Boolean(section && !section.hidden && !['0','false'].includes(section.dataset.enabled) && section.querySelector('[name="trap_enabled"]')?.value === '1');
    }
    function refreshAlarmChoices() {
        const value = sourcePicker.value;
        const allowed = associated();
        const selected = catalogue.filter(item => allowed.has(Number(item.template_id)) && item.protocol !== 'syslog');
        const available = new Set(selected.map(item => item.protocol));
        const traps = trapProtocolSelected();
        const choices = [];
        if (selected.length) choices.push(new Option('Graph alarms','rrd'));
        if (selected.some(isQueryGraph)) choices.push(new Option('Data Query alarms','rrd:query'));
        for (const [key,label] of Object.entries(protocolLabels)) {
            if (available.has(key)) choices.push(new Option(label, 'rrd:' + key));
            if (key === 'snmp' && traps) choices.push(new Option('SNMP — Traps / Informs','trap'));
        }
        sourcePicker.disabled = !choices.length;
        sourcePicker.replaceChildren(...(choices.length ? choices : [new Option('No selected alarm sources','')]));
        for (const option of choices) {
            option.dataset.label = option.text;
            option.textContent = `${option.dataset.label} (${alarmSourceCounts.get(option.value) ?? 0})`;
        }
        sourcePicker.value = choices.some(option => option.value === value) ? value : (choices[0]?.value || '');
        if (sourcePicker.value !== value) protocolPicker.value = alarmRoute(sourcePicker.value).protocol;
    }
    function refreshGraphChoices() {
        refreshAlarmChoices();
        const allowed = associated();
        for (const control of list.querySelectorAll('[data-template]')) {
            const value = control.value;
            const entries = new Map(catalogue.filter(item => allowed.has(Number(item.template_id)) && matchesProtocol(item))
                .map(item => [String(item.template_id),item.template_name]));
            if (value && !entries.has(value)) entries.set(value, catalogue.find(item => String(item.template_id) === value)?.template_name || 'Previously selected template');
            control.replaceChildren(new Option('Select associated template',''));
            entries.forEach((label,id) => control.add(new Option(label,id)));
            control.value = value;
            const metric = control.closest('.fault-rule').querySelector('[data-metric]');
            const selected = metric.value;
            const metrics = catalogue.filter(item => String(item.template_id) === value &&
                (matchesProtocol(item) || String(item.metric_id) === selected));
            metric.replaceChildren(new Option('Select parameter', ''));
            for (const item of metrics) metric.add(new Option(measurementLabel(item), item.metric_id));
            if (selected && !metrics.some(item => String(item.metric_id) === selected))
                metric.add(new Option('Previously selected parameter', selected));
            metric.value = selected;
        }
    }
    const search = document.querySelector('#type-alarm-search');
    function sourceCount(source, count) {
        alarmSourceCounts.set(source, count);
        const option = sourcePicker?.querySelector(`option[value="${source}"]`);
        if (!option) return;
        option.dataset.label ||= option.textContent;
        option.textContent = `${option.dataset.label} (${count})`;
    }
    function filterSidebar() {
        if (!search) return;
        const query = search.value.trim().toLowerCase();
        for (const item of panel.querySelectorAll('.fault-alarm-sidebar :is(.fault-data-source-link, .fault-oid-link)')) {
            const group = item.closest('details')?.querySelector('summary')?.textContent || '';
            item.hidden = !(group + ' ' + item.textContent).toLowerCase().includes(query);
        }
        for (const group of panel.querySelectorAll('.fault-template-group')) {
            group.hidden = !group.querySelector('.fault-data-source-link:not([hidden])');
            if (query && !group.hidden) group.open = true;
        }
    }
    search?.addEventListener('input', filterSidebar);
    sourcePicker?.addEventListener('change', () => {
        search.value = '';
        const route = alarmRoute(sourcePicker.value);
        protocolPicker.value = route.protocol;
        refreshGraphChoices();
        showFaultSource(route.source);
        filterSidebar();
    });
    const sourceRadios = [...document.querySelectorAll('.fault-source-options input')];
    const passiveForm = document.querySelector('#passive-fault-form');
    const netflowSummary = document.querySelector('#fault-netflow-summary');
    const addFaultButton = document.querySelector('#add-fault-rule');
    const saveFaultButton = document.querySelector('#save-fault-rule');
    let activeFaultSource = 'rrd';
    let addNetflowRule;
    let addTrapRule;
    let canAddNetflowRule = () => true;
    const snmpRuleType = document.querySelector('#snmp-fault-rule-type');
    const snmpRuleRadios = [...document.querySelectorAll('[name="snmp_fault_view"]')];
    const ntpSection = document.querySelector('#fault-ntp-section'),
        ntpNavigation = document.querySelector('#fault-ntp-navigation'),
        mibPicker = document.querySelector('#fault-mib-presets');
    const ntpParameters = JSON.parse(
            document.querySelector('#fault-ntp-parameters')?.textContent || '{}',
        ),
        ntpReadings = JSON.parse(
            document.querySelector('#fault-ntp-readings')?.textContent || '{}',
        ),
        mibPresets = JSON.parse(
            document.querySelector('#fault-mib-preset-values')?.textContent || '[]',
        );

    const measurementParameters = { ntp: ntpParameters };
    const protocolGraphItems = catalogue.filter(item => ['ntp', 'netflow'].includes(item.protocol));
    const protocolGraphIds = new Map(protocolGraphItems
        .map(item => [Number(item.template_id), item.protocol]));
    const protocolGraphHashes = new Map(protocolGraphItems.map(item => [
        item.protocol + '|' + item.template_hash, Number(item.template_id),
    ]));
    // Both editors expose every saved alarm for the selected graph data source.
    const typeGraphPresets = mibPresets.filter(preset => preset.source === 'rrd');
    const typeGraphPresetKeys = new Set(typeGraphPresets.map(preset => preset.preset_key));
    // Retired direct-reading and UDP rules remain stored unchanged when editing graph alarms.
    const isHiddenFaultRule = rule => rule.source === 'iperf3_udp' || (sourcePicker && ['snmp','ntp'].includes(rule.source));
    const hiddenLegacyRules = saved.filter(isHiddenFaultRule);

    let selectedSource = saved.find(rule => !isHiddenFaultRule(rule) && ['rrd','snmp'].includes(rule.source))?.source || 'rrd',
        selectedRow = null;
    let discardTrapDraft = () => {};
    const graphSection = document.querySelector('#fault-graph-section');
    const alarmList = document.querySelector('#fault-saved-alarm-list');
    const repositoryEdit = document.querySelector('#fault-mib-repository-edit');
    let selectedRepositoryItem = null;
    let pendingMeasurement = null;
    let editedMibPreset = null;
    let editingRow = null;
    const presetEditOriginals = new WeakMap();
    let savedPollingCounts = countRulesByOid(saved, 'snmp');
    function oidKey(oid) {
        return (oid || '').trim().replace(/^\.+/, '');
    }
    function countRulesByOid(rules, source) {
        const counts = new Map();
        for (const rule of rules) {
            if (rule.source !== source) continue;
            const oid = oidKey(rule.oid);
            if (oid) counts.set(oid, (counts.get(oid) || 0) + 1);
        }
        return counts;
    }
    function showOidRuleCount(badge, counts, oid) {
        const count = counts.get(oidKey(oid)) || 0;
        if (sourcePicker) {
            badge.classList.add('fault-oid-rule-count');
            badge.classList.toggle('has-rules', count > 0);
            badge.textContent = String(count);
            badge.title = `${count} configured alarm rules`;
            badge.setAttribute('aria-label', badge.title);
            return;
        }
        badge.textContent = `${count} saved`;
        badge.title = `${count} saved ${count === 1 ? 'rule' : 'rules'}`;
    }
    function alarmEditButton(label) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'icon-button fault-alarm-edit';
        button.innerHTML =
            '<svg class="icct-edit-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m16 3 5 5L8 21l-5 1 1-5ZM14 5l5 5"/></svg>';
        button.setAttribute('aria-label', label);
        button.title = label;
        return button;
    }
    function graphAlarmKey(template, metric) {
        return template && metric ? template + '|' + metric : '';
    }
    function rowGraphAlarmKey(row) {
        return graphAlarmKey(row?.querySelector('[data-template]').value, row?.querySelector('[data-metric]').value);
    }
    function countGraphAlarm(counts, key, enabled) {
        const count = counts.get(key) || {total:0, enabled:0};
        count.total++;
        if (enabled) count.enabled++;
        counts.set(key, count);
    }
    function showGraphAlarmCount(badge, count = {total:0, enabled:0}) {
        badge.classList.toggle('has-rules', count.enabled > 0);
        badge.textContent = String(count.total);
        badge.title = `${count.total} configured ${count.total === 1 ? 'alarm' : 'alarms'}; ${count.enabled} enabled`;
        badge.setAttribute('aria-label', badge.title);
    }
    function alarmSwitch(name, checked) {
        const toggle = document.createElement('input');
        toggle.type = 'checkbox';
        toggle.className = 'type-alarm-switch';
        toggle.setAttribute('role', 'switch');
        toggle.setAttribute('aria-label', name);
        toggle.checked = checked;
        toggle.title = checked ? 'Disable alarm' : 'Enable alarm';
        return toggle;
    }
    function renderAlarmList(container, entries, passive, edit) {
        if (!container) return;
        container.replaceChildren();
        for (const row of entries) {
            const field = (key) =>
                row.querySelector(passive ? `[data-field="${key}"]` : `[data-${key}]`);
            const name = field('name').value.trim() || 'Untitled alarm';
            const entry = document.createElement('li');
            const text = document.createElement('div');
            const title = document.createElement('strong');
            const detail = document.createElement('small');
            title.textContent = name;
            detail.textContent = [
                row.dataset.alarmSaved ? 'Saved' : 'Draft',
                row.dataset.limitMissing ? 'Device limit unavailable' : row.dataset.limitGraph ? 'Device limit' : typeGraphPresetKeys.has(row.dataset.presetKey) ? 'Graph preset' : row.dataset.presetKey ? 'MIB preset' : '',
                field('enabled').checked ? 'Enabled' : 'Disabled',
            ]
                .filter(Boolean)
                .join(' · ');
            text.append(title, detail);
            const button = alarmEditButton(`Edit ${name}`);
            button.addEventListener('click', () => {
                edit(row);
                if (!passive) row.dispatchEvent(new Event('refresh-graph-reading'));
                const nameField = field('name');
                nameField.focus({ preventScroll: true });
                nameField.scrollIntoView({ block: 'center' });
            });
            const severity = document.createElement('span');
            severity.className = 'severity-badge';
            severity.textContent = field('severity').value;
            icctSetSeverity(severity, field('severity').value);
            entry.append(text, severity);
            if (sourcePicker) {
                const enabled = field('enabled');
                const toggle = alarmSwitch(`Enable ${name}`, enabled.checked);
                if (row.dataset.limitMissing) toggle.disabled = true;
                toggle.addEventListener('change', () => {
                    enabled.checked = toggle.checked;
                    const index = [...container.children].indexOf(entry);
                    enabled.dispatchEvent(new Event('change', {bubbles: true}));
                    container.children[index]?.querySelector('[role="switch"]')?.focus({preventScroll:true});
                });
                entry.append(toggle);
            }
            entry.append(button);
            container.append(entry);
        }
        if (!entries.length) {
            const message = document.createElement('li');
            message.textContent = 'No alarm rules for this source.';
            container.append(message);
        }
    }
    const netflowForm = document.querySelector('#netflow-fault-form');
    if (netflowForm) {
        const choices = [...netflowForm.querySelectorAll('[data-netflow-metric]')];
        const labels = new Map(
            choices.map((choice) => [choice.dataset.netflowMetric, choice.dataset.metricLabel]),
        );
        const editors = netflowForm.querySelector('[data-netflow-rule-editors]');
        const template = netflowForm.querySelector('[data-netflow-rule-template]');
        const list = netflowForm.querySelector('[data-netflow-rule-list]');
        const empty = netflowForm.querySelector('[data-netflow-rule-empty]');
        const stored = netflowForm.elements.netflow_rules;
        canAddNetflowRule = () => editors.children.length < 20;
        let metric = choices[0].dataset.netflowMetric;
        let selected = null;
        const field = (row, key) => row.querySelector(`[data-field="${key}"]`);
        const fields = (row) => [...row.querySelectorAll('[data-field]')];
        function render() {
            const rows = [...editors.children];
            sourceCount('netflow', rows.length);
            choices.forEach((choice) => {
                const key = choice.dataset.netflowMetric;
                choice.setAttribute('aria-pressed', String(key === metric));
                const count = rows.filter(
                    (row) => (sourcePicker || row.dataset.alarmSaved) && row.dataset.ruleMetric === key,
                ).length;
                const detail = choice.querySelector('[data-netflow-rule-count]');
                if (sourcePicker) showOidRuleCount(detail, new Map([[key,count]]), key);
                else detail.textContent = `${detail.dataset.unit} · ${count} saved`;
            });
            rows.forEach((row) => (row.hidden = row !== selected));
            empty.hidden = Boolean(selected);
            list.hidden = rows.length === 0;
            if (activeFaultSource === 'netflow') addFaultButton.disabled = !canAddNetflowRule();
            renderAlarmList(list, sourcePicker ? rows.filter(row => row.dataset.ruleMetric === metric) : rows, true, (row) => {
                selected = row;
                metric = row.dataset.ruleMetric;
                render();
            });
        }
        function sync() {
            stored.value = JSON.stringify(
                [...editors.children].map((row) => ({
                    id: row.dataset.ruleId,
                    metric: row.dataset.ruleMetric,
                    ...Object.fromEntries(
                        fields(row).map((input) => [
                            input.dataset.field,
                            input.type === 'checkbox' ? input.checked : input.value,
                        ]),
                    ),
                })),
            );
        }
        function append(rule, saved) {
            const row = template.content.firstElementChild.cloneNode(true);
            row.dataset.ruleId = rule.id;
            row.dataset.ruleMetric = rule.metric;
            if (saved) row.dataset.alarmSaved = '1';
            row.querySelector('[data-netflow-metric-display]').value = labels.get(rule.metric);
            for (const input of fields(row)) {
                const value = rule[input.dataset.field];
                if (input.type === 'checkbox') input.checked = Boolean(value);
                else input.value = value ?? '';
            }
            if (rule.metric === 'distributed_syn_rate') {
                field(row, 'src_addr').closest('label').hidden = true;
                field(row, 'dst_addr').setAttribute('aria-required', 'true');
                row.querySelector('[data-netflow-destination-label]').textContent =
                    'Destination IP (required)';
                row.querySelector('[data-netflow-distributed-help]').hidden = false;
            }
            editors.append(row);
            return row;
        }
        JSON.parse(stored.value).forEach((rule) => append(rule, true));
        choices.forEach((choice) =>
            choice.addEventListener('click', () => {
                metric = choice.dataset.netflowMetric;
                selected =
                    [...editors.children].find((row) => row.dataset.ruleMetric === metric) || null;
                render();
            }),
        );
        addNetflowRule = () => {
            if (!canAddNetflowRule()) return;
            const id = Array.from(crypto.getRandomValues(new Uint8Array(12)), (byte) =>
                byte.toString(16).padStart(2, '0'),
            ).join('');
            selected = append({ id, metric, severity: 'Major', enabled: true }, false);
            sync();
            render();
            field(selected, 'name').focus();
        };
        const updateNetflowRule = () => {
            sync();
            render();
        };
        editors.addEventListener('input', (event) => {
            if (!event.target.matches('select, input[type=checkbox]')) updateNetflowRule();
        });
        editors.addEventListener('change', (event) => {
            if (event.target.matches('select, input[type=checkbox]')) updateNetflowRule();
        });
        editors.addEventListener('click', (event) => {
            const button = event.target.closest('[data-netflow-rule-remove]');
            if (!button) return;
            selected.remove();
            selected = null;
            sync();
            render();
            addFaultButton.focus();
        });
        netflowForm.addEventListener('icct-fault-saved', () => {
            for (const row of editors.children) {
                row.dataset.alarmSaved = '1';
            }
            render();
        });
        render();
    }
    function sameMeasurement(row, target) {
        if (
            !target ||
            row.querySelector('[data-source]').value !== target.querySelector('[data-source]').value
        )
            return false;
        const source = target.querySelector('[data-source]').value;
        if (measurementParameters[source])
            return (
                row.querySelector('[data-parameter]').value ===
                target.querySelector('[data-parameter]').value
            );
        if (source === 'snmp') {
            const oid = target.querySelector('[data-oid]').value;
            return oid ? row.querySelector('[data-oid]').value === oid : row === target;
        }
        const template = target.querySelector('[data-template]').value,
            metric = target.querySelector('[data-metric]').value;
        return template && metric
            ? row.querySelector('[data-template]').value === template &&
                  row.querySelector('[data-metric]').value === metric
            : row === target;
    }
    function renderMeasurements(preferred = null, closeEditor = false, openEditor = false) {
        form.dataset.faultSource = selectedSource;
        if (sourcePicker && !form.hidden) { activeFaultSource = selectedSource; syncAlarmPicker(selectedSource); }
        const allowed = associated();
        const rows = [...list.children],
            matching = rows.filter(
                (row) => row.querySelector('[data-source]').value === selectedSource && rowMatchesProtocol(row) &&
                    (row === editedMibPreset || selectedSource !== 'rrd' || !row.querySelector('[data-template]').value ||
                     allowed.has(Number(row.querySelector('[data-template]').value))),
            );
        const metricCounts = new Map();
        const graphCounts = new Map();
        const templateCounts = new Map();
        if (sourcePicker) {
            const totals = {rrd:0, snmp:0, 'rrd:query':0};
            for (const key of Object.keys(protocolLabels)) totals['rrd:' + key] = 0;
            savedPollingCounts = new Map();
            for (const row of rows) {
                const source = row.querySelector('[data-source]').value;
                if (source === 'snmp') totals.snmp++;
                if (source === 'rrd') {
                    const template = row.querySelector('[data-template]').value;
                    const metric = row.querySelector('[data-metric]').value;
                    if (allowed.has(Number(template))) {
                        const entry = catalogue.find(item =>
                            String(item.template_id) === template && String(item.metric_id) === metric);
                        countAlarmSource(totals, entry);
                        const graphKey = graphAlarmKey(template, metric);
                        if (graphKey) {
                            countGraphAlarm(graphCounts, graphKey, row.querySelector('[data-enabled]').checked);
                            countGraphAlarm(templateCounts, String(template), row.querySelector('[data-enabled]').checked);
                        }
                    }
                }
                const key = source === 'rrd' ? row.querySelector('[data-template]').value + '|' + row.querySelector('[data-metric]').value :
                    source === 'snmp' ? oidKey(row.querySelector('[data-oid]').value) : row.querySelector('[data-parameter]').value;
                const counts = source === 'snmp' ? savedPollingCounts : metricCounts;
                counts.set(key, (counts.get(key) || 0) + 1);
            }
            const configuredPresets = new Set(rows.map(row => row.dataset.presetKey));
            for (const preset of typeGraphPresets) {
                const template = Number(preset.template_id);
                if (!allowed.has(template) || configuredPresets.has(preset.preset_key)) continue;
                const entry = catalogue.find(item => Number(item.template_id) === template && Number(item.metric_id) === Number(preset.metric_id));
                if (!entry || entry.protocol === 'syslog') continue;
                // Count available configured presets as inactive until selected; never double count an installed row.
                countGraphAlarm(graphCounts, graphAlarmKey(preset.template_id, preset.metric_id), false);
                countGraphAlarm(templateCounts, String(template), false);
                countAlarmSource(totals, entry);
            }
            for (const [source, count] of Object.entries(totals)) sourceCount(source, count);
        }
        if (preferred && matching.includes(preferred)) {
            pendingMeasurement = null;
            selectedRow = preferred;
        }
        const typeGraphView = selectedSource === 'rrd';
        const graphItems = selectedSource === 'rrd'
            ? catalogue.filter(item => allowed.has(Number(item.template_id)) && matchesProtocol(item)) : [];
        if (!form.hidden && selectedSource === 'rrd') addFaultButton.disabled = !graphItems.length;
        if (!matching.includes(selectedRow)) selectedRow = matching[0] || null;
        if (typeGraphView && !pendingMeasurement && !selectedRow && graphItems.length) {
            const item = graphItems[0];
            pendingMeasurement = {...item, source: 'rrd', name: measurementLabel(item)};
        }
        const selectedGraphKey = typeGraphView && (pendingMeasurement
            ? graphAlarmKey(pendingMeasurement.template_id, pendingMeasurement.metric_id) : rowGraphAlarmKey(selectedRow));
        if (pendingMeasurement) closeEditor = true;
        if (!form.hidden) {
            sourceRadios.forEach((radio) => (radio.checked = radio.value === selectedSource));
            if (snmpRuleType) snmpRuleType.hidden = selectedSource !== 'snmp';
            if (selectedSource === 'snmp') {
                snmpRuleRadios.forEach((radio) => (radio.checked = radio.value === 'snmp'));
            }
        }
        if (closeEditor || !matching.includes(editingRow)) editingRow = null;
        if (openEditor && matching.includes(preferred)) editingRow = preferred;
        if (pendingMeasurement || (closeEditor && !sourcePicker)) selectedRow = null;
        const measurementRows = typeGraphView ? matching.filter(row => rowGraphAlarmKey(row) === selectedGraphKey)
            : pendingMeasurement ? [] : sourcePicker && selectedRow
            ? matching.filter(row => sameMeasurement(row, selectedRow)) : matching;
        if (empty) empty.hidden = sourcePicker ? !!editingRow || measurementRows.length > 0 : !!selectedRow;
        rows.forEach((row) => (row.hidden = sourcePicker ? row !== editingRow : !sameMeasurement(row, selectedRow)));
        renderAlarmList(alarmList, measurementRows, false, (row) => renderMeasurements(row, false, true));
        // Both Device Type and Add/Edit Device use this same measurement-scoped
        // bulk selector. Never change rules belonging to a different data source.
        if (sourcePicker && typeGraphView && selectedGraphKey) {
            const configured = new Set(rows.map(row => row.dataset.presetKey).filter(Boolean));
            const available = typeGraphPresets.filter(preset =>
                graphAlarmKey(preset.template_id, preset.metric_id) === selectedGraphKey &&
                allowed.has(Number(preset.template_id)) && !configured.has(preset.preset_key));
            const total = measurementRows.length + available.length;
            if (total) {
                const bulk = document.createElement('li');
                bulk.className = 'type-alarm-bulk';
                const label = document.createElement('label');
                const toggle = document.createElement('input');
                toggle.type = 'checkbox';
                const enabled = measurementRows.filter(row => row.querySelector('[data-enabled]').checked).length;
                toggle.checked = enabled === total;
                toggle.indeterminate = enabled > 0 && enabled < total;
                const count = document.createElement('span');
                count.textContent = enabled + ' of ' + total + ' enabled';
                label.append(toggle, document.createTextNode(' Select all alarms'));
                bulk.append(label, count);
                toggle.addEventListener('change', () => {
                    const enable = toggle.checked;
                    if (enable && list.children.length + hiddenLegacyRules.length + available.length > 250) {
                        toggle.checked = enabled === total;
                        toggle.indeterminate = enabled > 0 && enabled < total;
                        count.textContent = 'Maximum 250 rules. Remove unused rules first.';
                        count.setAttribute('role', 'alert');
                        return;
                    }
                    measurementRows.forEach(row => {
                        if (row.dataset.limitMissing) return;
                        row.querySelector('[data-enabled]').checked = enable;
                        row.dispatchEvent(new Event('threshold-required'));
                    });
                    if (enable) available.forEach(preset => addRule({...preset, enabled: true}));
                    sync();
                    renderMeasurements();
                    alarmList.querySelector('.type-alarm-bulk input')?.focus({preventScroll:true});
                });
                alarmList.prepend(bulk);
            }
        }
        graphSection.hidden = selectedSource !== 'rrd';
        graphSection.querySelector('h3').textContent = protocolPicker.value === 'query' ? 'Data Queries' : 'Graph Templates';
        navigation.replaceChildren();
        if (selectedSource === 'rrd') {
            const items = graphItems,
                seen = new Set(),
                groups = new Map(),
                sections = [];
            // Preserve access to saved rules whose template association was removed.
            matching.forEach((row) => {
                if (templateLinks) return;
                const template = row.querySelector('[data-template]'),
                    metric = row.querySelector('[data-metric]');
                if (
                    template.value &&
                    metric.value &&
                    !items.some(
                        (item) =>
                            String(item.template_id) === template.value &&
                            String(item.metric_id) === metric.value,
                    )
                )
                    items.push({
                        template_id: template.value,
                        metric_id: metric.value,
                        template_name: (catalogue.find(item => String(item.template_id) === template.value)?.template_name || 'Removed template ' + template.value) + (allowed.has(Number(template.value)) ? ' (saved data source)' : ' (not associated)'),
                        data_source_name:
                            row.querySelector('[data-parameter]').value ||
                            'Data source ' + metric.value,
                    });
            });
            if (!items.length) {
                const message = document.createElement('p');
                message.className = 'fault-oid-empty';
                message.textContent = templateLinks && ['ntp', 'netflow'].includes(protocolPicker.value)
                    ? 'Select graph templates for this protocol in Protocol Config.'
                    : 'No data sources for this protocol are associated with the selected device or device template.';
                navigation.append(message);
            }
            items.forEach((item) => {
                const key = String(item.template_id) + '|' + String(item.metric_id);
                if (seen.has(key)) return;
                seen.add(key);
                let group = groups.get(String(item.template_id));
                if (!group) {
                    const section = document.createElement('details');
                    section.className = 'fault-template-group';
                    if (!sourcePicker) section.setAttribute('name', 'fault-graph-templates');
                    section.open = pendingMeasurement ? String(item.template_id) === String(pendingMeasurement.template_id) : selectedRow
                        ? String(item.template_id) ===
                          selectedRow.querySelector('[data-template]').value
                        : groups.size === 0;
                    sections.push(section);
                    section.addEventListener('toggle', () => {
                        if (section.open && !sourcePicker)
                            sections.forEach((other) => {
                                if (other !== section) other.open = false;
                            });
                    });
                    const title = document.createElement('summary');
                    const titleLabel = document.createElement('span');
                    titleLabel.className = 'fault-template-label';
                    titleLabel.textContent = item.template_name.replace(/^Cisco Router - LNMS - /, '').replace(/\s*\(Data query\)$/i, '');
                    title.append(titleLabel);
                    if (sourcePicker && typeGraphView) {
                        const badge = document.createElement('span');
                        badge.className = 'fault-oid-rule-count fault-graph-alarm-count';
                        showGraphAlarmCount(badge, templateCounts.get(String(item.template_id)));
                        title.append(badge);
                    }
                    section.append(title);
                    group = document.createElement('div');
                    group.className = 'fault-data-sources';
                    group.setAttribute('aria-label', 'Data sources');
                    section.append(group);
                    navigation.append(section);
                    groups.set(String(item.template_id), group);
                }
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'fault-data-source-link';
                button.textContent = measurementLabel(item);
                button.dataset.sourceName = item.data_source_name;
                button.title = [item.data_input_name, item.data_template_name, item.template_name].filter(Boolean).join(' → ');
                if (sourcePicker) {
                    const badge = document.createElement('span');
                    badge.className = 'fault-oid-rule-count';
                    if (typeGraphView) {
                        badge.classList.add('fault-graph-alarm-count');
                        showGraphAlarmCount(badge, graphCounts.get(key));
                    }
                    else showOidRuleCount(badge, metricCounts, key);
                    button.append(badge);
                }
                button.setAttribute(
                    'aria-pressed',
                    (pendingMeasurement?.source === 'rrd' && String(item.template_id) === String(pendingMeasurement.template_id) && String(item.metric_id) === String(pendingMeasurement.metric_id)) || selectedRow &&
                        String(item.template_id) ===
                            selectedRow.querySelector('[data-template]').value &&
                        String(item.metric_id) === selectedRow.querySelector('[data-metric]').value
                        ? 'true'
                        : 'false',
                );
                button.addEventListener('click', () =>
                    selectMeasurement({ ...item, source: 'rrd' }),
                );
                group.append(button);
            });
        }
        renderOids();
        renderParameterNavigation(metricCounts);
        renderMibPresets(selectedGraphKey);
        filterSidebar();
    }
    function renderParameterNavigation(metricCounts) {
        if (!ntpSection) return;
        const choices = measurementParameters[selectedSource];
        ntpSection.hidden = !choices;
        ntpNavigation.replaceChildren();
        if (!choices) return;
        for (const [parameter, item] of Object.entries(choices)) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'fault-data-source-link';
            button.textContent = item.label;
            if (sourcePicker) {
                const badge = document.createElement('span');
                badge.className = 'fault-oid-rule-count';
                showOidRuleCount(badge, metricCounts, parameter);
                button.append(badge);
            }
            button.setAttribute(
                'aria-pressed',
                (pendingMeasurement?.parameter || selectedRow?.querySelector('[data-parameter]').value) === parameter
                    ? 'true'
                    : 'false',
            );
            button.addEventListener('click', () =>
                selectMeasurement({
                    source: selectedSource,
                    parameter,
                    units: item.units,
                    label: item.label,
                }),
            );
            ntpNavigation.append(button);
        }
    }
    function renderMibPresets(selectedGraphKey) {
        if (!mibPicker) return;
        const presetSection = document.querySelector('#fault-mib-preset-section');
        const graphView = selectedSource === 'rrd';
        const rows = [...list.children];
        const configuredByPreset = new Map(rows.filter(row => row.dataset.presetKey)
            .map(row => [row.dataset.presetKey, row]));
        const presets = graphView ? typeGraphPresets.filter(preset =>
            graphAlarmKey(preset.template_id, preset.metric_id) === selectedGraphKey &&
            !configuredByPreset.has(preset.preset_key)
        ) : mibPresets.filter(preset => !typeGraphPresetKeys.has(preset.preset_key));
        if (presetSection) {
            presetSection.hidden = (!graphView && selectedSource !== 'snmp') || !presets.length;
            presetSection.querySelector('[data-fault-preset-title]').textContent = graphView ? 'Graph Alarm Presets' : 'MIB Fault Presets';
            presetSection.querySelector('.field-info').hidden = Boolean(graphView);
        }
        mibPicker.replaceChildren();
        mibPicker.setAttribute('aria-label', graphView ? 'Select graph alarm presets' : 'Select MIB fault presets');
        if (!presets.length) {
            const empty = document.createElement('p');
            empty.className = 'fault-oid-empty';
            empty.textContent = 'No saved MIB fault presets associated with this device.';
            mibPicker.append(empty);
            return;
        }
        for (const preset of presets) {
            const row = configuredByPreset.get(preset.preset_key);
            const label = document.createElement('label');
            label.className = 'check-row';
            const checked = row ? row.querySelector('[data-enabled]').checked : false;
            const checkbox = sourcePicker ? alarmSwitch(preset.name, checked) : document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.checked = checked;
            checkbox.setAttribute('aria-label', preset.name);
            const title = document.createElement('span');
            title.textContent = preset.name + ' · ';
            const badge = document.createElement('span');
            badge.className = 'severity-badge';
            badge.textContent = preset.severity;
            icctSetSeverity(badge, preset.severity);
            title.append(badge);
            label.append(checkbox, title);
            checkbox.addEventListener('change', () => {
                const current = [...list.children].find(
                    (item) => item.dataset.presetKey === preset.preset_key,
                );
                if (current) current.querySelector('[data-enabled]').checked = checkbox.checked;
                else if (list.children.length + hiddenLegacyRules.length < 250)
                    addRule({ ...preset, enabled: checkbox.checked });
                else {
                    checkbox.checked = false;
                    return;
                }
                sync();
                if (sourcePicker) {
                    const index = [...mibPicker.children].indexOf(checkbox.closest('.type-alarm-preset'));
                    renderMeasurements();
                    mibPicker.children[index]?.querySelector('[role="switch"]')?.focus({preventScroll:true});
                }
            });
            const edit = alarmEditButton(`Edit thresholds for ${preset.name}`);
            edit.addEventListener('click', () => {
                let target = [...list.children].find(
                    (item) => item.dataset.presetKey === preset.preset_key,
                );
                const original = target && serializeRule(target);
                if (!target && list.children.length + hiddenLegacyRules.length < 250) {
                    addRule(preset);
                    target = list.children[list.children.length - 1];
                }
                if (target) {
                    if (!presetEditOriginals.has(target)) presetEditOriginals.set(target, original);
                    editedMibPreset = target;
                    selectedSource = target.querySelector('[data-source]').value;
                    renderMeasurements(target, false, true);
                    const threshold = target.querySelector('[data-minimum]:not(:disabled), [data-maximum]:not(:disabled)');
                    if (threshold?.getClientRects().length) threshold.focus();
                    else target.querySelector('[data-name]')?.focus();
                }
            });
            if (sourcePicker) {
                const entry = document.createElement('div');
                entry.className = 'type-alarm-preset';
                title.textContent = preset.name;
                checkbox.setAttribute('aria-label', `Enable ${preset.name}`);
                entry.append(title, badge, checkbox, edit);
                mibPicker.append(entry);
            } else {
                mibPicker.append(label, edit);
            }
        }
    }
    function selectMeasurement(item) {
        const row = [...list.children].find(
            (row) =>
                row.querySelector('[data-source]').value === item.source &&
                (measurementParameters[item.source]
                    ? row.querySelector('[data-parameter]').value === item.parameter
                    : item.source === 'snmp'
                      ? row.querySelector('[data-oid]').value === item.oid
                      : row.querySelector('[data-template]').value === String(item.template_id) &&
                        row.querySelector('[data-metric]').value === String(item.metric_id)),
        );
        if (row) {
            renderMeasurements(row, Boolean(sourcePicker));
            return;
        }
        const draft = {
            source: item.source,
            name: item.label || item.parameter || measurementLabel(item),
            parameter: item.parameter || '',
            oid: item.oid || '',
            units: item.units || '',
            scale: item.scale || 1,
            template_id: item.template_id || 0,
            metric_id: item.metric_id || 0,
            ...(item.source === 'ntp' ? ntpParameters[item.parameter]?.starter : {}),
        };
        if (sourcePicker) {
            pendingMeasurement = draft;
            renderMeasurements(null, true);
            return;
        }
        if (list.children.length + hiddenLegacyRules.length >= 100) return;
        addRule(draft);
        const added = list.children[list.children.length - 1];
        renderMeasurements(added);
        sync();
    }
    function showFaultSource(source) {
        // Direct OID rules are not an alarm editor route any more.
        if (sourcePicker && ['snmp','ntp'].includes(source)) { source = 'rrd'; protocolPicker.value = ''; }
        pendingMeasurement = null;
        editingRow = null;
        const tab = source === 'trap' ? 'snmp' : source;
        const passive = source === 'trap';
        const netflow = source === 'netflow';
        sourceRadios.forEach((radio) => (radio.checked = radio.value === tab));
        if (snmpRuleType) snmpRuleType.hidden = tab !== 'snmp';
        if (tab === 'snmp') {
            snmpRuleRadios.forEach((radio) => (radio.checked = radio.value === source));
        }
        form.hidden = passive || netflow;
        if (netflowSummary) netflowSummary.hidden = !netflow;
        activeFaultSource = source;
        if (source !== 'rrd') protocolPicker.value = sourceProtocols[source] || '';
        if (sourcePicker) syncAlarmPicker(source);
        saveFaultButton?.setAttribute(
            'form',
            passive ? 'passive-fault-form' : netflow ? 'netflow-fault-form' : 'fault-form',
        );
        addFaultButton.disabled = netflow && !canAddNetflowRule();
        if (passiveForm) {
            if (source !== 'trap') discardTrapDraft();
            passiveForm.hidden = !passive;
            passiveForm.querySelectorAll('[data-passive-panel]').forEach((pane) => {
                pane.hidden = pane.dataset.passivePanel !== source;
            });
        }
        if (!passive && !netflow) {
            selectedSource = source;
            renderMeasurements();
        }
    }
    sourceRadios.forEach((radio) =>
        radio.addEventListener('change', () => {
            if (radio.checked) {
                const snmpView = snmpRuleRadios.find((option) => option.checked)?.value;
                showFaultSource(radio.value === 'snmp' ? snmpView || 'snmp' : radio.value);
            }
        }),
    );
    snmpRuleRadios.forEach((radio) =>
        radio.addEventListener('change', () => {
            if (radio.checked) showFaultSource(radio.value);
        }),
    );
    if (passiveForm) {
        passiveForm.addEventListener('click', (event) => {
            if (event.target.closest('label .field-info')) event.preventDefault();
        });
        const panes = [...passiveForm.querySelectorAll('[data-passive-panel]')];
        const trapPane = panes.find((pane) => pane.dataset.passivePanel === 'trap');
        const trapChoices = [...trapPane.querySelectorAll('[data-trap-choice]')];
        const savedPassiveRules = JSON.parse(
            document.querySelector('#saved-passive-rules').textContent,
        );
        // The trap editor must retain rules belonging to the hidden Syslog source.
        const syslogRules = savedPassiveRules.filter((rule) => rule.source === 'syslog');
        function updateTrapRuleCounts(rules) {
            const counts = countRulesByOid(rules, 'trap');
            for (const choice of trapChoices) {
                showOidRuleCount(
                    choice.closest('label').querySelector('[data-trap-rule-count]'),
                    counts,
                    choice.value,
                );
            }
        }
        const payloadOids = JSON.parse(
            document.querySelector('#passive-trap-payload-oids').textContent,
        );
        const fields = (row) => [...row.querySelectorAll('[data-field]')];
        const rows = (pane) => [...pane.querySelector('[data-passive-rules]').children];
        const trapOid = (row) => row.querySelector('[data-field="oid"]').value;
        const atRuleLimit = () => syslogRules.length + rows(trapPane).length >= 100;
        let selectedTrapOid = '';
        let untouchedTrapDraft = null;
        function syncPassive() {
            if (sourcePicker) {
                const entries = rows(trapPane);
                sourceCount('trap', entries.length);
                updateTrapRuleCounts(entries.map(row => ({source:'trap', oid:trapOid(row)})));
            }
            trapChoices.forEach((choice) => (choice.checked = choice.value === selectedTrapOid));
            passiveForm.elements.passive_rules.value = JSON.stringify([
                ...syslogRules,
                ...panes.flatMap((pane) => {
                    const entries = rows(pane);
                    if (pane === trapPane) {
                        entries.forEach((row) => (row.hidden = trapOid(row) !== selectedTrapOid));
                    }
                    pane.querySelector('[data-passive-empty]').hidden = entries.some(
                        (row) => !row.hidden,
                    );
                    renderAlarmList(
                        pane.querySelector('[data-passive-alarm-list]'),
                        sourcePicker ? entries.filter(row => !row.hidden) : entries,
                        true,
                        (row) => {
                            if (pane === trapPane) selectedTrapOid = trapOid(row);
                            syncPassive();
                        },
                    );
                    return entries.map((row) => ({
                        source: pane.dataset.passivePanel,
                        ...Object.fromEntries(
                            fields(row).map((field) => [
                                field.dataset.field,
                                field.type === 'checkbox' ? field.checked : field.value,
                            ]),
                        ),
                    }));
                }),
            ]);
        }
        let trapPayloadListSequence = 0;
        function updateTrapPayload(row, selectedOid) {
            const oid = row.querySelector('[data-field="oid"]')?.value;
            const varbind = row.querySelector('[data-field="varbind"]');
            const expected = row.querySelector('[data-field="value"]');
            const options = row.querySelector('[data-trap-payload-options]');
            if (!options.id) {
                options.id = 'trap-payload-options-' + (++trapPayloadListSequence);
                varbind.setAttribute('list', options.id);
            }
            options.replaceChildren();
            for (const fieldOid of new Set(payloadOids[oid] || [])) {
                const option = document.createElement('option');
                option.value = fieldOid;
                const match = fieldOid.match(/^1\.3\.6\.1\.2\.1\.2\.2\.1\.(1|7|8)\.([0-9]+)$/);
                if (match) option.label = ({1:'ifIndex',7:'ifAdminStatus',8:'ifOperStatus'})[match[1]] + '.' + match[2];
                options.append(option);
            }
            varbind.value = selectedOid || '';
            expected.disabled = varbind.value.trim() === '';
            expected.required = !expected.disabled;
            if (expected.disabled) expected.value = '';
        }
        function addPassive(pane, rule) {
            const row = pane.querySelector('template').content.firstElementChild.cloneNode(true);
            for (const field of fields(row)) {
                if (field.type === 'checkbox') field.checked = !!rule[field.dataset.field];
                else field.value = rule[field.dataset.field] ?? '';
            }
            updateTrapPayload(row, rule.varbind ?? '');
            pane.querySelector('[data-passive-rules]').append(row);
            row.querySelector('[data-passive-remove]').addEventListener('click', () => {
                if (row === untouchedTrapDraft) untouchedTrapDraft = null;
                row.remove();
                syncPassive();
            });
            return row;
        }
        updateTrapRuleCounts(savedPassiveRules);
        for (const rule of savedPassiveRules) {
            const pane = panes.find((item) => item.dataset.passivePanel === rule.source);
            if (pane) addPassive(pane, rule).dataset.alarmSaved = '1';
        }
        if (rows(trapPane).length) selectedTrapOid = trapOid(rows(trapPane)[0]);

        function addTrapDraft(choice) {
            const symbol = choice.closest('label').querySelector('[data-trap-name]').textContent;
            return addPassive(trapPane, {
                oid: choice.value,
                name: symbol.split('::').pop().slice(0, 160),
            });
        }
        discardTrapDraft = () => {
            if (!untouchedTrapDraft) return;
            untouchedTrapDraft.remove();
            untouchedTrapDraft = null;
            syncPassive();
        };
        trapPane.addEventListener('change', (event) => {
            const choice = event.target;
            if (!choice.matches('[data-trap-choice]') || !choice.checked) return;
            if (untouchedTrapDraft && trapOid(untouchedTrapDraft) !== choice.value) {
                discardTrapDraft();
            }
            selectedTrapOid = choice.value;
            if (!sourcePicker && !atRuleLimit() && !rows(trapPane).some((row) => trapOid(row) === selectedTrapOid)) {
                untouchedTrapDraft = addTrapDraft(choice);
            }
            syncPassive();
        });
        const updatePassiveRule = (event) => {
            const row = event.target.closest('.passive-rule');
            if (!row) return;
            if (row === untouchedTrapDraft) untouchedTrapDraft = null;
            if (event.target.dataset.field === 'varbind') {
                updateTrapPayload(row, row.querySelector('[data-field="varbind"]').value);
            }
            syncPassive();
        };
        passiveForm.addEventListener('input', (event) => {
            if (!event.target.matches('select, input[type=checkbox]')) updatePassiveRule(event);
        });
        passiveForm.addEventListener('change', (event) => {
            if (event.target.matches('select, input[type=checkbox]')) updatePassiveRule(event);
        });
        addTrapRule = () => {
            if (atRuleLimit()) return;
            const choice = trapChoices.find((item) => item.checked);
            if (!choice) {
                trapChoices[0]?.focus();
                return;
            }
            const row =
                untouchedTrapDraft && trapOid(untouchedTrapDraft) === choice.value
                    ? untouchedTrapDraft
                    : addTrapDraft(choice);
            syncPassive();
            row.querySelector('[data-field="name"]').focus();
        };
        passiveForm.addEventListener(
            'invalid',
            (event) => {
                // Keep the first invalid rule visible when the wizard checks multiple source panels.
                if (event.target !== passiveForm.querySelector(':invalid:not(fieldset)')) return;
                const source = event.target.closest('[data-passive-panel]')?.dataset.passivePanel;
                if (source === 'trap') {
                    selectedTrapOid = trapOid(event.target.closest('.passive-rule'));
                    syncPassive();
                }
                if (source) showFaultSource(source);
            },
            true,
        );
        passiveForm.addEventListener('icct-fault-saved', (event) => {
            updateTrapRuleCounts(JSON.parse(event.detail));
            if (passiveForm.elements.passive_rules.value !== event.detail) return;
            panes.flatMap(rows).forEach((row) => (row.dataset.alarmSaved = '1'));
            syncPassive();
        });
        syncPassive();
    }
    let validationRow = null;
    form.addEventListener(
        'invalid',
        (event) => {
            const row = event.target.closest('.fault-rule');
            if (row && !validationRow) {
                validationRow = row;
                protocolPicker.value = ''; refreshGraphChoices();
                showFaultSource(row.querySelector('[data-source]').value);
                renderMeasurements(row, false, true);
                queueMicrotask(() => (validationRow = null));
            }
        },
        true,
    );
    // Query associations must be saved in Step 5 before they are available here.
    function measurementLabel(item) {
        const labels = {
            traffic_in: 'Inbound traffic', traffic_out: 'Outbound traffic',
            errors_in: 'Inbound errors', errors_out: 'Outbound errors',
            discards_in: 'Inbound discards', discards_out: 'Outbound discards',
            unicast_in: 'Inbound unicast packets', unicast_out: 'Outbound unicast packets',
            nonunicast_in: 'Inbound non-unicast packets', nonunicast_out: 'Outbound non-unicast packets',
            int_status: 'Interface operational status', admin_state: 'Interface administrative status',
            temperature: 'Temperature', temp_state: 'Temperature status',
            volt_state: 'Voltage status', fan_state: 'Fan status', power_state: 'Power supply status',
            '5min_cpu': 'CPU usage (5 minutes)', if_speed: 'Interface speed', if_mtu: 'Interface MTU',
            out_queue: 'Output queue length', last_change: 'Interface last change',
        };
        const raw = item.data_source_name || '';
        if (item.template_hash === 'ed3f434a9ebd2f23ab9bc173d608b3d7') {
            if (raw === 'nonunicast_in') return 'Inbound broadcast packets';
            if (raw === 'nonunicast_out') return 'Outbound broadcast packets';
        }
        if (labels[raw]) return labels[raw];
        if (raw === 'value') return (item.template_name || 'Value').replace(/^Cisco Router - LNMS - /, '');
        return raw.replace(/_/g, ' ').replace(/^./, c => c.toUpperCase());
    }
    function selectedAlarmTemplate() {
        const choice = document.querySelector('#type-rule-choice');
        return choice ? (choice.value && document.querySelector('#type-rule-fields [data-rule-field="host_template"]').value) : templateLinks?.saved;
    }
    function associated() {
        if (templateLinks) {
            const id = selectedAlarmTemplate();
            const allowed = new Set((templateLinks.graphs[id] || []).filter(template => !protocolGraphIds.has(template)));
            const ssh = typeProtocolPanel?.querySelector('#protocol-ssh:not([hidden])');
            const health = catalogue.filter(item => item.ssh_health).map(item => Number(item.template_id));
            if (!ssh || ssh.dataset.enabled === 'false') {
                for (const template of health) allowed.delete(template);
            } else if (!health.some(template => allowed.has(template))) {
                for (const template of health) allowed.add(template);
            }
            for (const protocol of ['ntp', 'netflow']) {
                const editor = typeProtocolPanel?.querySelector('#protocol-' + protocol + ':not([hidden]) [data-netflow-template-editor]');
                if (!editor) continue;
                const selected = JSON.parse(editor.querySelector('[data-template-value]').value);
                for (const hash of selected.graphs || []) {
                    const template = protocolGraphHashes.get(protocol + '|' + hash);
                    if (template) allowed.add(template);
                }
            }
            return allowed;
        }
        return new Set(
            [
                ...document.querySelectorAll(
                    '.graph-association:not([data-graph-removed])[data-graph-template-id],.wizard-pending:not([data-graph-removed])[data-graph-template-id]',
                ),
            ].map((node) => Number(node.dataset.graphTemplateId)).concat(queryGraphIds)
                .filter(id => catalogue.some(item => Number(item.template_id) === id))
                .filter(id => !Array.isArray(basicGraphIds) || basicGraphIds.map(Number).includes(id)),
        );
    }
    const parameters = JSON.parse(document.querySelector('#fault-parameters')?.textContent || '[]');
    const observations = JSON.parse(
        document.querySelector('#fault-current-readings')?.textContent || '[]',
    );
    function renderOids() {
        oidSection.hidden = selectedSource !== 'snmp';
        oidNavigation.replaceChildren();
        mibNavigation?.replaceChildren();
        if (repositoryEdit) repositoryEdit.hidden = true;
        if (selectedSource !== 'snmp') return;
        const type = document.querySelector('#device-form [name=device_type]')?.value || '';
        const repository = parameters.filter((item) => item.repository);
        if (repositoryEdit) {
            const selectedOid = selectedRow?.querySelector('[data-oid]').value;
            const item =
                selectedRepositoryItem?.oid === selectedOid
                    ? selectedRepositoryItem
                    : repository.find((candidate) => candidate.oid === selectedOid);
            if (item) {
                repositoryEdit.href = item.repository_url;
                repositoryEdit.hidden = false;
            }
        }
        const available = parameters.filter(
            (item) => !item.repository && (!item.type_id || String(item.type_id) === type),
        );
        for (const row of list.children)
            if (row.querySelector('[data-source]').value === 'snmp') {
                const oid = row.querySelector('[data-oid]').value;
                if (
                    oid &&
                    !available.some((item) => item.oid === oid) &&
                    !repository.some((item) => item.oid === oid)
                )
                    available.push({
                        oid,
                        parameter: row.querySelector('[data-parameter]').value || oid,
                    });
            }
        for (const [navigation, items, emptyText] of [
            [oidNavigation, available, 'No known OIDs for this device.'],
            [mibNavigation, repository, 'No numeric scalar OIDs in the MIB Repository.'],
        ]) {
            if (!navigation) continue;
            const seen = new Set();
            for (const item of items) {
                const key = item.repository ? `${item.repository_url}#${item.oid}` : item.oid;
                if (seen.has(key)) continue;
                seen.add(key);
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'fault-oid-link';
                const heading = document.createElement('span');
                heading.className = 'fault-oid-heading';
                const title = document.createElement('span');
                title.textContent = item.repository ? item.label : item.parameter;
                const badge = document.createElement('span');
                badge.className = 'fault-oid-rule-count';
                showOidRuleCount(badge, savedPollingCounts, item.oid);
                heading.append(title, badge);
                const oid = document.createElement('small');
                oid.textContent = item.oid;
                button.append(heading, oid);
                button.setAttribute(
                    'aria-pressed',
                    (pendingMeasurement?.oid || selectedRow?.querySelector('[data-oid]').value) === item.oid ? 'true' : 'false',
                );
                button.addEventListener('click', () => {
                    selectedRepositoryItem = item.repository ? item : null;
                    selectMeasurement({ ...item, source: 'snmp' });
                });
                if (!item.repository) {
                    navigation.append(button);
                    continue;
                }
                const status = document.createElement('small');
                const presets = item.repository_faults || [];
                status.textContent = presets.length
                    ? `MIB presets · ${presets.join(', ')}`
                    : 'No MIB preset';
                button.append(status);
                navigation.append(button);
            }
            if (!seen.size) {
                const message = document.createElement('p');
                message.className = 'fault-oid-empty';
                message.textContent = emptyText;
                navigation.append(message);
            }
        }
    }
    document
        .querySelector('#device-form [name=device_type]')
        ?.addEventListener('change', () => renderMeasurements());
    function serializeRule(row) {
        return {
            preset_key: row.dataset.presetKey || '',
            ...(row.dataset.limitGraph ? {limit_graph_id: Number(row.dataset.limitGraph)} : {}),
            description: row.querySelector('[data-description]').value,
            source: row.querySelector('[data-source]').value,
            parameter: row.querySelector('[data-parameter]').value,
            oid: row.querySelector('[data-oid]').value,
            expected_source: row.querySelector('[data-expected-source]')?.value || '',
            units: row.querySelector('[data-units]').value,
            scale: row.querySelector('[data-scale]').value,
            condition: row.querySelector('[data-condition]').value,
            template_id: row.querySelector('[data-template]').value,
            metric_id: row.querySelector('[data-metric]').value,
            minimum: row.querySelector('[data-minimum]').value,
            maximum: row.querySelector('[data-maximum]').value,
            name: row.querySelector('[data-name]').value,
            corrective_action: row.querySelector('[data-corrective-action]').value,
            email_recipients: row.querySelector('[data-email-recipients]').value,
            email: row.querySelector('[data-email]').checked,
            audio: row.querySelector('[data-audio]').checked,
            severity: row.querySelector('[data-severity]').value,
            enabled: row.querySelector('[data-enabled]').checked,
        };
    }
    function sync() {
        const allowed = associated();
        hidden.value = JSON.stringify(
            [...list.children]
                .filter(row => {
                    const source = row.querySelector('[data-source]').value;
                    const template = Number(row.querySelector('[data-template]').value);
                    const metric = Number(row.querySelector('[data-metric]').value);
                    if (row.dataset.limitMissing) return false;
                    if (source === 'rrd' && row.dataset.presetKey && !row.querySelector('[data-enabled]').checked &&
                        !row.querySelector('[data-minimum]').value && !row.querySelector('[data-maximum]').value) return false;
                    if (templateLinks) return row.dataset.alarmSaved ||
                        !typeGraphPresetKeys.has(row.dataset.presetKey) || allowed.has(template);
                    // A previously saved graph alarm can become obsolete after a graph
                    // is removed or its template/metric is reimported. Don't submit an
                    // invisible obsolete row with the alarms still in use.
                    if (source !== 'rrd' || !row.dataset.alarmSaved) return true;
                    return allowed.has(template) && catalogue.some(item =>
                        Number(item.template_id) === template && Number(item.metric_id) === metric);
                })
                .map(serializeRule)
                .concat(hiddenLegacyRules)
                .sort((a, b) => a.source.localeCompare(b.source)),
        );
    }
    function option(select, value, label) {
        const o = document.createElement('option');
        o.value = String(value);
        o.textContent = label;
        select.append(o);
    }
    const fieldHelp = {
        name: 'A short name for this alarm, e.g. UPS battery low.',
        source: 'Use collected Cacti, SNMP or NTP measurements.',
        'expected-source':
            'Expected NTP source IP for this rule. The comparison uses the selected source reported by chrony; it never changes the time server.',
        'parameter-choice':
            'Select a known SNMP parameter to fill its OID and available details. Choose Manual OID for another parameter.',
        parameter: 'Name of the measurement, e.g. Battery charge or Temperature.',
        template:
            'Select an associated graph template containing the measurement you want to monitor.',
        metric: 'Select the actual measurement, e.g. load_1min, battery charge or temperature.',
        oid: 'Full numeric OID from the device MIB: include .0 for a scalar or the actual table index.',
        units: 'Label the measured units, e.g. %, °C or V. This label does not convert the reading.',
        scale: 'Multiply the raw SNMP value by this number. Use 1 for no conversion, or 0.1 for values reported in tenths.',
        reading: 'Read-only measurement. Missing or stale values are Unknown.',
        condition:
            'Choose >, <, outside the range, = or ≠. Above and below use strict comparisons.',
        minimum:
            'Raise a fault below this value, in the same units as the reading. E.g. 20 for battery charge below 20%.',
        maximum:
            'Raise a fault above this value, in the same units as the reading. For = or ≠, enter the numeric device status code.',
        severity: 'Alarm level for this rule. Add separate rules for other severity levels.',
        enabled: 'Enable this rule for automatic evaluation after saving.',
        description: 'Describe the condition reported by this alarm.',
        'corrective-action':
            'Steps to investigate and fix this alarm, e.g. Check UPS power supply.',
    };
    function field(row, label, kind, key) {
        const wrapper = document.createElement('label');
        wrapper.className = 'field';
        wrapper.dataset.ruleField = key;
        const caption = document.createElement('span');
        caption.className = 'field-label';
        const title = document.createElement('span');
        title.className = 'field-title';
        title.textContent = label;
        caption.append(title);
        if (fieldHelp[key]) {
            const icon = document.createElement('span');
            icon.className = 'field-info';
            icon.tabIndex = 0;
            icon.setAttribute('role', 'img');
            icon.setAttribute('aria-label', 'Information about ' + label);
            icon.dataset.tooltip = fieldHelp[key];
            icon.innerHTML =
                '<svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="10" cy="10" r="8"/><path d="M10 9v5M10 6v.5"/></svg>';
            icon.addEventListener('click', (event) => event.preventDefault());
            caption.append(icon);
        }
        const input = document.createElement(
            ['select', 'textarea'].includes(kind) ? kind : 'input',
        );
        input.setAttribute('data-' + key, '');
        input.setAttribute('aria-label', label);
        if (!['select', 'textarea'].includes(kind)) {
            input.type = kind;
            if (kind === 'number') input.step = 'any';
        }
        wrapper.append(caption, input);
        row.append(wrapper);
        return input;
    }
    const wrapper = (input) => input.closest('.field');
    function addRule(rule = {}, index = -1) {
        const row = document.createElement('div');
        row.className = 'fault-rule';
        row.dataset.presetKey = rule.preset_key || '';
        if (rule.limit_graph_id) row.dataset.limitGraph = rule.limit_graph_id;
        if (rule.limit_missing) row.dataset.limitMissing = '1';
        if (index >= 0) row.dataset.alarmSaved = '1';
        row.dataset.presetDescription = rule.description || '';
        const name = field(row, 'Alarm Name', 'text', 'name');
        name.maxLength = 120;
        name.placeholder = 'e.g. UPS battery low';
        name.value = rule.name || '';
        const source = field(row, 'Measurement Source', 'select', 'source');
        option(source, 'rrd', 'Cacti Data Source');
        option(source, 'snmp', 'SNMP OID');
        option(source, 'ntp', 'NTP');
        source.value = rule.source || 'rrd';
        wrapper(source).hidden = true;
        const picker = field(row, 'SNMP Parameter', 'select', 'parameter-choice');
        const parameter = field(row, 'Parameter Name', 'text', 'parameter');
        parameter.maxLength = 120;
        parameter.placeholder = 'e.g. Battery charge';
        parameter.value = rule.parameter || '';
        const expectedSource = field(row, 'Expected NTP source IP', 'text', 'expected-source');
        expectedSource.maxLength = 45;
        expectedSource.value = rule.expected_source || '';

        const template = field(row, 'Graph Template', 'select', 'template'),
            metric = field(row, 'Data Source', 'select', 'metric');
        const oid = field(row, 'Full Instance OID', 'text', 'oid');
        oid.maxLength = 512;
        oid.placeholder = 'Numeric OID including .0 or table index';
        oid.value = rule.oid || '';
        const units = field(row, 'Stored Units', 'hidden', 'units');
        units.value = rule.units || '';
        wrapper(units).hidden = true;
        const initialParameter = measurementParameters[source.value]
            ? measurementParameters[source.value][rule.parameter]
            : parameters.find((item) =>
                  source.value === 'snmp'
                      ? item.oid === String(rule.oid || '').replace(/^\./, '')
                      : Number(item.metric_id) === Number(rule.metric_id) &&
                        Number(item.template_id) === Number(rule.template_id),
              );
        if (initialParameter && (source.value !== 'rrd' || !units.value)) units.value = initialParameter.units;
        const scale = field(row, 'Scale Multiplier', 'hidden', 'scale');
        scale.value = rule.scale ?? 1;
        wrapper(scale).hidden = true;
        const reading = field(row, 'Current Reading', 'text', 'reading');
        reading.readOnly = true;
        const values = observations.filter((item) => Number(item.rule) === index);
        reading.value = values.length
            ? values
                  .map((item) =>
                      item.value === null
                          ? 'Unknown'
                          : String(item.value) + (units.value ? ' ' + units.value : ''),
                  )
                  .join(' / ')
            : 'Awaiting collection';
        const condition = field(row, 'Condition', 'select', 'condition');
        [
            ['at_or_above', '≥ At or above'],
            ['at_or_below', '≤ At or below'],
            ['above', '> Above'],
            ['below', '< Below'],
            ['outside', '< Min or > Max'],
            ['equals', '= Equals'],
            ['not_equals', '≠ Not equal'],
        ].forEach(([value, label]) => option(condition, value, label));
        condition.value =
            rule.condition ||
            (rule.minimum != null && rule.maximum != null
                ? 'outside'
                : rule.minimum != null
                  ? 'below'
                  : 'above');
        const minimum = field(row, 'Threshold Value', 'number', 'minimum'),
            maximum = field(row, 'Threshold Value', 'number', 'maximum'),
            severity = field(row, 'Severity', 'select', 'severity');
        severity.required = true;
        option(severity, '', 'Select severity');
        ['Information', 'Minor', 'Warning', 'Major', 'Critical'].forEach((value) =>
            option(severity, value, value),
        );
        severity.value = rule.severity || '';
        minimum.value = rule.minimum ?? '';
        maximum.value = rule.maximum ?? '';
        option(template, '', 'Select associated template');
        const allowedTemplates = associated();
        if (rule.template_id && !allowedTemplates.has(Number(rule.template_id)))
            option(template, rule.template_id, 'Removed graph template — choose another source');
        const seen = new Set();
        catalogue.forEach((item) => {
            if (allowedTemplates.has(Number(item.template_id)) && matchesProtocol(item) && !seen.has(item.template_id)) {
                seen.add(item.template_id);
                option(template, item.template_id, item.template_name);
            }
        });
        template.value = String(rule.template_id || '');
        function metrics(reset) {
            metric.replaceChildren();
            option(metric, '', 'Select parameter');
            catalogue
                .filter((item) => String(item.template_id) === template.value && (matchesProtocol(item) || String(item.metric_id) === String(rule.metric_id || '')))
                .forEach((item) => option(metric, item.metric_id, measurementLabel(item)));
            if (!reset) metric.value = String(rule.metric_id || '');
        }
        function ntpReading() {
            const age =
                ntpReadings.attempted_epoch == null
                    ? null
                    : Date.now() / 1000 - ntpReadings.attempted_epoch;
            const value =
                parameter.value === 'age_seconds' && age != null
                    ? Math.floor(age)
                    : ntpReadings.values?.[parameter.value];
            reading.value =
                age == null ||
                age < 0 ||
                (age > Number(ntpReadings.stale_seconds) &&
                    !['age_seconds', 'collection_available'].includes(parameter.value)) ||
                value == null
                    ? 'Unknown'
                    : String(value) + (units.value ? ' ' + units.value : '');
            if (
                parameter.value === 'collection_available' &&
                age > Number(ntpReadings.stale_seconds) &&
                value != null
            )
                reading.value = '0';
            if (parameter.value === 'source_matches')
                reading.value = 'Save rule to evaluate expected source';
        }
        function chooseMeasurementParameter() {
            parameter.value = picker.value;
            const item = measurementParameters[source.value][parameter.value];
            units.value = item?.units || '';
            scale.value = 1;
            oid.value = '';
            if (!name.value && item) name.value = item.label;
            wrapper(expectedSource).hidden = parameter.value !== 'source_matches';
            expectedSource.required = parameter.value === 'source_matches';
            if (!expectedSource.required) expectedSource.value = '';
            if (source.value === 'ntp') ntpReading();
            else reading.value = 'Save rule to show the latest test result';
            sync();
        }
        function choices() {
            if (source.value === 'rrd') return;
            if (measurementParameters[source.value]) {
                picker.replaceChildren();
                option(picker, '', 'Select a measurement');
                for (const [key, item] of Object.entries(measurementParameters[source.value]))
                    option(picker, key, item.label);
                picker.value = parameter.value;
                return;
            }
            const previous = picker.value,
                type = document.querySelector('#device-form [name=device_type]')?.value || '';
            picker.replaceChildren();
            option(picker, '', 'Manual OID');
            parameters.forEach((item, i) => {
                if (
                    item.repository ||
                    !item.type_id ||
                    String(item.type_id) === type ||
                    item.oid === oid.value
                ) {
                    option(picker, i, item.label);
                }
            });
            picker.value = [...picker.options].some((o) => o.value === previous) ? previous : '';
        }
        let readGeneration = 0;
        async function readParameter() {
            const generation = ++readGeneration;
            const native = source.value === 'rrd';
            if (native ? !template.value || !metric.value : source.value !== 'snmp' || !oid.value)
                return;
            const id = document.querySelector('#device-wizard')?.dataset.deviceId;
            if (!id || id === '0') {
                reading.value = 'Save device and SNMP setup first';
                return;
            }
            reading.value = 'Reading…';
            const data = new FormData();
            data.set('action', 'fault_parameter_read');
            data.set('source', source.value);
            data.set('template_id', template.value);
            data.set('metric_id', metric.value);
            if (row.dataset.limitGraph) data.set('limit_graph_id', row.dataset.limitGraph);
            data.set('oid', oid.value);
            const token = form.querySelector('input[name="__csrf_magic"]');
            if (!token?.value) {
                reading.value = 'Reload the page before reading';
                return;
            }
            data.set('__csrf_magic', token.value);
            try {
                const response = await fetch(
                    'inventory/controllers/device.php?id=' + encodeURIComponent(id),
                    {
                        method: 'POST',
                        body: data,
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json' },
                    },
                );
                if (
                    response.redirected ||
                    !response.headers.get('Content-Type')?.includes('application/json')
                )
                    throw new Error('Request expired. Reload the page and try again.');
                const result = await response.json();
                if (generation !== readGeneration) return;
                if (!response.ok) throw new Error(result.error || 'Reading unavailable');
                if (native) {
                    if (!Array.isArray(result.readings)) throw new Error('Reading unavailable');
                    reading.value = result.readings
                        .map((item) => {
                            const prefix = item.index && result.readings.length > 1 ? '#' + item.index + ' ' : '';
                            if (item.state_label) return prefix + item.value + ' (' + item.state_label + ')';
                            return prefix + (item.value === null ? item.reason
                                : String(item.value) + (units.value ? ' ' + units.value : ''));
                        })
                        .join(' / ');
                    return;
                }
                if (!Object.prototype.hasOwnProperty.call(result, 'value'))
                    throw new Error('Session expired. Reload the page and sign in.');
                reading.value =
                    result.value === null
                        ? 'Unsupported or no response'
                        : String(Number(result.value) * Number(scale.value || 1)) +
                          (units.value ? ' ' + units.value : '');
            } catch (error) {
                if (generation === readGeneration) reading.value = error.message;
            }
        }
        row.addEventListener('refresh-graph-reading', () => {
            if (source.value === 'rrd') readParameter();
        });
        function fillParameter(item) {
            if (!item) return;
            oid.value = item.oid;
            parameter.value = item.parameter;
            units.value = item.units || '';
            scale.value = item.scale || 1;
            if (!name.value) name.value = item.parameter;
            sync();
            readParameter();
        }
        choices();
        const savedParameter = parameters.findIndex(
            (item) => item.oid === String(rule.oid || '').replace(/^\./, ''),
        );
        if (
            savedParameter >= 0 &&
            [...picker.options].some((option) => option.value === String(savedParameter))
        )
            picker.value = String(savedParameter);
        picker.addEventListener('change', () => {
            if (measurementParameters[source.value]) {
                chooseMeasurementParameter();
                return;
            }
            ++readGeneration;
            reading.value = 'Awaiting collection';
            fillParameter(picker.value !== '' ? parameters[Number(picker.value)] : null);
        });
        document
            .querySelector('#device-form [name=device_type]')
            ?.addEventListener('change', choices);
        oid.addEventListener('change', () => {
            const item = parameters.find((p) => p.oid === oid.value.trim().replace(/^\./, ''));
            scale.value = item?.scale || 1;
            if (item?.units) units.value = item.units;
            sync();
            readParameter();
        });
        function sourceFields() {
            row.dataset.measurement = source.value;
            ++readGeneration;
            const direct = source.value === 'snmp',
                ntp = source.value === 'ntp',
                measured = ntp;
            const pickerLabel = ntp ? 'NTP Parameter' : 'SNMP Parameter';
            choices();
            wrapper(picker).querySelector('.field-title').textContent = pickerLabel;
            picker.setAttribute('aria-label', pickerLabel);
            wrapper(picker)
                .querySelector('.field-info')
                .setAttribute('aria-label', 'Information about ' + pickerLabel);
            wrapper(picker).querySelector('.field-info').dataset.tooltip = ntp
                ? 'Choose an actual chrony measurement or collection status. Offsets and delay use milliseconds; age uses seconds; synchronization and source-match flags use 1=yes and 0=no.'
                : fieldHelp['parameter-choice'];
            wrapper(source).hidden = true;
            wrapper(reading).querySelector('.field-info').dataset.tooltip = ntp
                ? 'Actual tracking observation from Protocol Config collection. Missing clock measurements remain Unknown; status flags use 1=yes and 0=no. Age is seconds since the last attempt.'
                : direct
                  ? 'Read-only SNMP value after automatic unit conversion. Selecting a parameter fetches a reading using saved SNMP settings.'
                  : 'Read-only latest completed AVERAGE sample from this data source, before graph transformations. Enter thresholds in its stored units.';
            for (const field of [template, metric]) {
                wrapper(field).hidden = direct || measured;
                field.required = !direct && !measured;
            }
            wrapper(picker).hidden = !(direct || measured);
            picker.required = measured;
            wrapper(expectedSource).hidden = !(ntp && parameter.value === 'source_matches');
            expectedSource.required = ntp && parameter.value === 'source_matches';
            for (const field of [oid, parameter]) wrapper(field).hidden = !direct;
            wrapper(units).hidden = true;
            wrapper(scale).hidden = true;
            oid.required = parameter.required = direct;
            reading.value = 'Awaiting collection';
        }
        function conditionFields(reset = false) {
            row.dataset.condition = condition.value;
            const lower = ['below', 'at_or_below', 'outside'].includes(condition.value),
                upper = !['below', 'at_or_below'].includes(condition.value);
            wrapper(minimum).hidden = !lower;
            wrapper(maximum).hidden = !upper;
            const required = !row.dataset.presetKey || enabled.checked || minimum.value !== '' || maximum.value !== '';
            minimum.required = lower && required;
            maximum.required = upper && required;
            wrapper(minimum).querySelector('.field-title').textContent =
                condition.value === 'outside' ? 'Minimum Value' : 'Threshold Value';
            wrapper(maximum).querySelector('.field-title').textContent =
                condition.value === 'outside' ? 'Maximum Value' : 'Threshold Value';
            if (reset) {
                if (!lower) minimum.value = '';
                if (!upper) maximum.value = '';
            }
            if (reset) sync();
        }
        metrics(false);
        sourceFields();
        reading.value = values.length
            ? values
                  .map((item) =>
                      item.value === null
                          ? 'Unknown'
                          : String(item.value) + (units.value ? ' ' + units.value : ''),
                  )
                  .join(' / ')
            : 'Awaiting collection';
        if (source.value === 'ntp' && !values.length) ntpReading();
        expectedSource.addEventListener('change', () => {
            if (source.value === 'ntp') reading.value = 'Save rule to evaluate expected source';
        });
        template.addEventListener('change', () => {
            metrics(true);
            reading.value = 'Awaiting collection';
            readParameter();
            sync();
        });
        metric.addEventListener('change', () => {
            const item = parameters.find(
                (p) =>
                    String(p.metric_id) === metric.value &&
                    String(p.template_id) === template.value,
            );
            if (item) {
                parameter.value = item.parameter;
                units.value = item.units || '';
                oid.value = item.oid;
                scale.value = item.scale || 1;
            }
            reading.value = 'Awaiting collection';
            readParameter();
            sync();
        });
        source.addEventListener('change', () => {
            sourceFields();
            if (source.value === 'snmp') {
                const item = parameters.find(
                    (p) =>
                        String(p.metric_id) === metric.value &&
                        String(p.template_id) === template.value,
                );
                if (item) {
                    picker.value = String(
                        parameters.findIndex((parameter) => parameter.oid === item.oid),
                    );
                    fillParameter(item);
                } else if (oid.value) readParameter();
            }
            sync();
        });
        condition.addEventListener('change', () => conditionFields(true));
        const notes = document.createElement('div');
        notes.className = 'fault-rule-notes';
        row.append(notes);
        const description = field(notes, 'Description', 'textarea', 'description');
        description.rows = 3;
        description.maxLength = 1000;
        description.value = rule.description || '';
        const guidance = field(notes, 'Fix', 'textarea', 'corrective-action');
        guidance.rows = 3;
        guidance.maxLength = 1000;
        guidance.placeholder = 'Suggested action when a fault occurs';
        guidance.value = rule.corrective_action || '';
        // Preserve existing notification preferences without presenting inactive delivery controls.
        const preferences = document.createElement('div');
        preferences.hidden = true;
        row.append(preferences);
        const email = field(preferences, 'Email', 'checkbox', 'email'),
            audio = field(preferences, 'Audio', 'checkbox', 'audio'),
            recipients = field(preferences, 'Email Recipients', 'text', 'email-recipients');
        email.checked = !!rule.email;
        audio.checked = !!rule.audio;
        recipients.value = rule.email_recipients || '';
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'button';
        remove.textContent = 'Remove';
        remove.addEventListener('click', () => {
            row.remove();
            sync();
            renderMeasurements();
        });
        const actions = document.createElement('div');
        actions.className = 'fault-rule-actions';
        const enabled = field(actions, 'Enabled', 'checkbox', 'enabled');
        enabled.checked = rule.enabled ?? true;
        if (panel.hasAttribute('data-type-alarms')) {
            const buttons = document.createElement('div');
            buttons.className = 'fault-rule-buttons';
            const cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.className = 'button';
            cancel.textContent = 'Cancel';
            cancel.addEventListener('click', () => {
                const fromPreset = row === editedMibPreset;
                const original = presetEditOriginals.has(row)
                    ? presetEditOriginals.get(row)
                    : index >= 0 ? rule : null;
                if (original) {
                    addRule(original, index);
                    row.before(list.lastElementChild);
                }
                row.remove();
                if (fromPreset) {
                    editedMibPreset = null;
                    showFaultSource(selectedSource);
                }
                sync();
                renderMeasurements(null, true);
                addFaultButton.focus();
            });
            buttons.append(cancel, remove);
            actions.append(buttons);
        } else {
            actions.append(remove);
        }
        row.append(actions);
        row.addEventListener('input', () => {
            sync();
            renderMeasurements();
        });
        row.addEventListener('change', () => {
            sync();
            renderMeasurements(row);
        });
        list.append(row);
        if (rule.limit_graph_id) {
            minimum.readOnly = maximum.readOnly = true;
            condition.disabled = template.disabled = metric.disabled = true;
        } else if (rule.preset_key && rule.minimum == null && rule.maximum == null) {
            minimum.placeholder = maximum.placeholder = 'Enter approved limit' + (units.value ? ' (' + units.value + ')' : '');
        }
        row.addEventListener('change', () => conditionFields());
        row.addEventListener('threshold-required', () => conditionFields());
        conditionFields();
        if (index < 0 && (source.value === 'rrd' || (source.value === 'snmp' && oid.value))) readParameter();
    }
    saved.forEach((rule, index) => {
        if (!isHiddenFaultRule(rule) && (rule.source !== 'ntp' || ntpParameters[rule.parameter])) {
            addRule(rule, index);
        }
    });
    form.addEventListener('icct-fault-saved', (event) => {
        if (typeof event.detail === 'object') {
            const { source, rules } = event.detail;
            if (source === 'snmp') savedPollingCounts = countRulesByOid(rules, 'snmp');
            [...list.children]
                .filter((row) => row.querySelector('[data-source]').value === source)
                .forEach((row) => (row.dataset.alarmSaved = '1'));
            renderMeasurements();
            return;
        }
        savedPollingCounts = countRulesByOid(JSON.parse(event.detail), 'snmp');
        if (hidden.value !== event.detail) {
            renderOids();
            return;
        }
        [...list.children].forEach((row) => (row.dataset.alarmSaved = '1'));
        renderMeasurements();
    });
    sync();
    // New NTP alarm editing follows the same native graph/data-source path as SNMP.
    // Existing direct-reading rules remain stored and are never rewritten by navigation.
    function preferNtpGraphView() {
        return saved.find(rule => !['iperf3_udp','snmp'].includes(rule.source))?.source === 'ntp' &&
            catalogue.some(item => item.protocol === 'ntp' && associated().has(Number(item.template_id)));
    }
    refreshGraphChoices();
    if (preferNtpGraphView() && [...sourcePicker.options].some(option => option.value === 'rrd:ntp')) {
        protocolPicker.value = 'ntp';
        showFaultSource('rrd');
    } else {
        showFaultSource(sourcePicker ? alarmRoute(sourcePicker.value).source : selectedSource);
    }
    addFaultButton.addEventListener('click', () => {
        if (activeFaultSource === 'trap') {
            addTrapRule?.();
            return;
        }
        if (activeFaultSource === 'netflow') {
            addNetflowRule?.();
            return;
        }
        if (addFaultButton.disabled) return;
        if (list.children.length + hiddenLegacyRules.length < 250) {
            const rule = pendingMeasurement ? {...pendingMeasurement} : { source: selectedSource };
            if (selectedRow && !pendingMeasurement)
                for (const key of [
                    'name',
                    'parameter',
                    'oid',
                    'units',
                    'scale',
                    'template',
                    'metric',
                ]) {
                    const value = selectedRow.querySelector('[data-' + key + ']').value;
                    rule[
                        key === 'template' ? 'template_id' : key === 'metric' ? 'metric_id' : key
                    ] = value;
                }
            // Each added alarm is a new rule, never an edit of the selected preset.
            delete rule.preset_key;
            delete rule.limit_graph_id;
            addRule(rule);
            sync();
            renderMeasurements(list.children[list.children.length - 1], false, true);
        }
    });
    // Rebuild protocol choices after a real association or notification change.
    function refreshTemplate() {
        editedMibPreset = null;
        pendingMeasurement = null;
        refreshGraphChoices();
        sync();
        const route = alarmRoute(sourcePicker.value);
        if (activeFaultSource !== route.source) showFaultSource(route.source);
        else renderMeasurements();
    }
    const trapSection = document.querySelector('#protocol-snmp_notifications');
    trapSection?.addEventListener('change', event => {
        if (event.target.matches('[name="trap_enabled"], .type-protocol-switch')) refreshTemplate();
    });
    if (trapSection) new MutationObserver(refreshTemplate).observe(trapSection, {attributes:true, attributeFilter:['hidden','data-enabled']});
    if (panel.hasAttribute('data-type-alarms')) {
        document.querySelector('#type-panel-2')?.addEventListener('change', event => {
            if (event.target.matches('#type-rule-choice, [data-rule-field="host_template"]')) refreshTemplate();
        });
        typeProtocolPanel?.addEventListener('input', event => {
            if (event.target.matches('[data-template-value]')) refreshTemplate();
        });
        const protocolChanges = new MutationObserver(refreshTemplate);
        for (const section of typeProtocolPanel?.querySelectorAll('#protocol-ntp, #protocol-netflow') || []) {
            protocolChanges.observe(section, {attributes:true, attributeFilter:['hidden']});
        }
        document.addEventListener('DOMContentLoaded', refreshTemplate, {once:true});
        const editor = document.querySelector('#device-type-editor');
        for (const alarmForm of panel.querySelectorAll('form')) {
            alarmForm.addEventListener('submit', event => { event.preventDefault(); editor.requestSubmit(); });
        }
        editor.addEventListener('formdata', event => {
            sync();
            for (const key of ['fault_rules', 'passive_rules', 'netflow_rules']) {
                const field = panel.querySelector('[name="' + key + '"]');
                if (field) event.formData.set('type_alarms[' + key + ']', field.value);
            }
        });
        return;
    }
    const graphList = document.querySelector('.graph-accordion-list');
    if (graphList) new MutationObserver(refreshTemplate).observe(graphList, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ['data-graph-removed'],
    });
})();

