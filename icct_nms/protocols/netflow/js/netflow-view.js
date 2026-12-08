(() => {
    'use strict';
    const section = document.querySelector('#view-netflow');
    if (!section) return;
    const feedback = section.querySelector('#netflow-feedback'),
        tabs = [...section.querySelectorAll('.fcaps-tabs > [role="tab"]')],
        forms = [...section.querySelectorAll('[data-netflow-view]')],
        applied = new Map(
            forms.map((form) => [
                form.dataset.netflowView,
                new URLSearchParams(new FormData(form)),
            ]),
        );
    const reportViews = ['hosts', 'protocols', 'applications', 'conversations', 'overuse'];
    const refreshInterval = 30000;
    const graphPanel = document.querySelector('#view-graphs');
    let graphReport = null;
    let page = 1,
        busy = false,
        pending = false,
        activeView = 'overview';
    const make = (tag, text = '', cls = '') => {
        const n = document.createElement(tag);
        n.textContent = text;
        if (cls) n.className = cls;
        return n;
    };
    // Missing observations stay missing; a measured numeric zero remains valid.
    const numeric = (value) => {
        if (
            (typeof value !== 'number' && typeof value !== 'string') ||
            (typeof value === 'string' && value.trim() === '')
        )
            return null;
        const parsed = Number(value);
        return Number.isFinite(parsed) ? parsed : null;
    };
    const number = (value) => {
        const parsed = numeric(value);
        return parsed === null ? '—' : parsed.toLocaleString('en-IN');
    };
    const bytes = (value) => {
        let parsed = numeric(value);
        if (parsed === null) return '—';
        for (const unit of ['B', 'KB', 'MB', 'GB', 'TB']) {
            if (parsed < 1000 || unit === 'TB') {
                return parsed.toLocaleString('en-IN', { maximumFractionDigits: 2 }) + ' ' + unit;
            }
            parsed /= 1000;
        }
    };
    const formatDate = (epoch, timeZone) => {
        const parts = Object.fromEntries(
            new Intl.DateTimeFormat('en-GB', {
                timeZone,
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: true,
            })
                .formatToParts(new Date(Number(epoch) * 1000))
                .map((part) => [part.type, part.value]),
        );
        return `${parts.day}-${parts.month}-${parts.year} ${parts.hour}:${parts.minute}:${parts.second} ${parts.dayPeriod.toUpperCase()}`;
    };
    const date = (epoch) => Number(epoch)
        ? formatDate(epoch, 'UTC') + ' UTC / ' + formatDate(epoch, 'Asia/Kolkata') + ' Asia/Kolkata'
        : '—';
    const proto = (v) => ({ 1: 'ICMP', 6: 'TCP', 17: 'UDP', 58: 'ICMPv6' })[v] || String(v);
    function cell(text, small) {
        const td = make('td', text);
        if (small) td.append(make('small', small));
        return td;
    }
    function timeCell(first, last) {
        const td = make('td');
        td.dataset.tooltip = 'Detected: ' + date(first) + ' · Updated: ' + date(last);
        td.tabIndex = 0;
        for (const epoch of [first, last]) {
            const pair = make('div', '', 'netflow-time-pair');
            date(epoch).split(' / ').forEach((value) => pair.append(make('div', value)));
            td.append(pair);
        }
        return td;
    }
    function render(data) {
        document.querySelector('#netflow-health').textContent = data.health;
        document.querySelector('#netflow-health').className =
            'netflow-health ' + (data.health === 'Receiving' ? 'online' : '');
        const report = data.live_readings?.observed_epoch;
        if (graphPanel && !graphPanel.hidden && report && graphReport !== report) {
            graphReport = report;
            document.dispatchEvent(new CustomEvent('icct-netflow-graphs-updated'));
        }
        section.querySelector('#netflow-last-report').textContent = 'Updated: ' +
            (report ? date(report) : 'Not reported');
        const a = data.assignment;
        document.querySelector('#netflow-configuration').textContent = a
            ? (data.loopback_exporter ? 'Local loopback exporter ' : 'Exporter ') +
              a.exporter_address +
              ' → ' +
              a.collector +
              ':' +
              a.port +
              ' · ' +
              (data.detected?.versions?.join(', ') || 'Detecting flow format')
            : 'Configure NetFlow under Protocol Config to associate this device with an exporter.';
        feedback.textContent = data.error || (data.health === 'Waiting for flows'
            ? 'The collector is waiting for flow records from the configured exporter.'
            : '');
        const coverage = section.querySelector('#netflow-coverage');
        if (coverage && data.totals) coverage.textContent = Number(data.totals.flows) ?
            'Export coverage: ' + number(data.totals.flows) + ' records · ' + number(data.totals.missing_interfaces || 0) + ' without interface indexes · ' + number(data.totals.unclassified || 0) + ' unclassified · ' + number(data.totals.identified_applications || 0) + ' with exporter application identity.' : 'No exported records match this selection.';
        if (coverage) {
            coverage.hidden = activeView === 'overview' || activeView === 'anomalies';
            if (data.totals) {
            coverage.dataset.tooltip = coverage.textContent;
            coverage.textContent = !Number(data.totals.flows) ? 'No matching traffic' :
                Number(data.totals.missing_interfaces) || Number(data.totals.unclassified) ? 'Partial traffic coverage ⓘ' : 'Traffic received ⓘ';
            }
        }
        if (activeView === 'overview') renderOverview(data);
        if (reportViews.includes(activeView)) renderBreakdown(data);
        if (activeView === 'records') renderRecords(data);
        if (activeView === 'anomalies') renderAnomalies(data);
    }
    function renderOverview(data) {
        const live = data.live_readings;
        const liveStatus = document.querySelector('#netflow-live-status');
        const liveSummary = (live?.observed_epoch ? 'Cacti report ' + date(live.observed_epoch) + ' · ' : '') +
            (live?.health || 'Not collected') +
            (live?.flows ? ' · ' + number(live.flows) + ' average flow records per five-minute window · Estimated latest flow ' + date(live.latest_epoch) : '');
        liveStatus.dataset.tooltip = liveSummary + ' · Values use the completed RRD AVERAGE interval; counts can be fractional after consolidation.';
        liveStatus.textContent = (live?.health || 'Not collected') + ' · RRD average ⓘ';
        section.querySelectorAll('[data-netflow-live]').forEach((reading) => {
            const value = numeric(live?.values?.[reading.dataset.netflowLive]);
            reading.textContent =
                reading.dataset.netflowLive === 'collector_ok' && value !== null ? (value === 1 ? 'Available' : 'Unavailable') :
                value === null
                    ? '—'
                    : value.toLocaleString('en-IN', { maximumFractionDigits: 6 }) +
                      ' ' +
                      reading.dataset.unit;
        });
        const chart = section.querySelector('#netflow-native-chart');
        if (chart && data.range) {
            const params = new URLSearchParams({
                graph_start: data.range[0],
                graph_end: data.range[1],
            });
            const url = chart.dataset.graphUrl + '&' + params;
            if (chart.getAttribute('src') !== url) chart.setAttribute('src', url);
        }
    }
    function renderBreakdown(data) {
        const rankings = document.querySelector('#netflow-rankings-' + activeView);
        rankings.replaceChildren();
        const seconds = Math.max(1, data.range[1] - data.range[0]);
        if (activeView === 'overuse') {
            const utilization = numeric(data.live_readings?.values?.port_util_peak);
            document.querySelector('#netflow-overuse-explanation').textContent = utilization === null
                ? 'No current port utilization reading in Cacti.'
                : 'Latest monitored port peak: ' + utilization.toFixed(2) + '% · Cacti RRD';
        }
        for (const [key, label] of [
            ['hosts', 'Top source talkers'],
            ['destinations', 'Top destination talkers'],
            ['protocols', 'Protocols'],
            ['applications', 'Applications'],
            ['conversations', 'Conversations'],
        ].filter(([key]) => activeView === 'overuse' || key === activeView || (activeView === 'hosts' && key === 'destinations'))) {
            const panel = make('div', '', 'netflow-ranking'),
                table = make('table', '', 'site-table'),
                head = make('thead'),
                hr = make('tr'),
                body = make('tbody');
            hr.append(make('th', label), make('th', 'Bytes'), make('th', 'Packets'), make('th', 'Flows'), make('th', 'Average Mbps'), make('th', 'Traffic share'));
            head.append(hr);
            for (const r of data.rankings[key]) {
                const tr = make('tr');
                const labelCell = cell(key === 'protocols' ? proto(r.label) : r.label),
                    bar = make('span', '', 'netflow-bar');
                bar.setAttribute('aria-hidden', 'true');
                bar.style.width =
                    (100 * Number(r.bytes)) / Math.max(1, Number(data.totals.bytes)) +
                    '%';
                labelCell.append(bar);
                tr.append(labelCell, cell(bytes(r.bytes)), cell(number(r.packets)), cell(number(r.flows)),
                    cell((Number(r.bytes) * 8 / seconds / 1000000).toLocaleString('en-IN', {maximumFractionDigits: 6})),
                    cell((100 * Number(r.bytes) / Math.max(1, Number(data.totals.bytes))).toFixed(2) + '%'));
                body.append(tr);
            }
            if (!body.children.length) {
                const tr = make('tr'),
                    td = cell('No readings.');
                td.colSpan = 6;
                tr.append(td);
                body.append(tr);
            }
            table.append(head, body);
            panel.append(table);
            rankings.append(panel);
        }
    }
    function renderRecords(data) {
        const records = document.querySelector('#netflow-records');
        const open = new Set([...records.querySelectorAll('details[open]')].map((item) => item.dataset.recordId));
        const rawSelected = new Set([...records.querySelectorAll('[data-raw-tab][aria-selected="true"]')].map((tab) => tab.dataset.rawTab));
        records.replaceChildren();
        for (const r of data.rows) {
            const id = String(r.id), item = make('details', '', 'device-record-item');
            item.dataset.recordId = id;
            item.name = 'netflow-history-records';
            item.open = open.has(id);
            const heading = make('summary');
            for (const [label, value] of [
                ['Report date and time', date(r.received_epoch)],
                ['Source', r.src_addr + ':' + r.src_port],
                ['Destination', r.dst_addr + ':' + r.dst_port],
                ['Traffic', bytes(r.bytes)],
            ]) {
                const field = make('span');
                field.append(make('small', label), make('span', value));
                heading.append(field);
            }
            const body = make('div', '', 'device-record-body'), reading = make('div', '', 'diagnostic-reading');
            body.append(make('h4', 'NetFlow report'), reading);
            const tabs = make('div', '', 'device-view-tabs diagnostic-reading-tabs');
            tabs.setAttribute('role', 'tablist');
            tabs.setAttribute('aria-label', 'NetFlow report');
            reading.append(tabs);
            for (const kind of ['summary', 'raw']) {
                const selected = rawSelected.has(id) ? kind === 'raw' : kind === 'summary';
                const key = 'netflow-report-' + id + '-' + kind;
                const tab = make('button', kind === 'summary' ? 'Summary' : 'Raw data');
                tab.type = 'button'; tab.id = key + '-tab'; tab.tabIndex = selected ? 0 : -1;
                tab.setAttribute('role', 'tab'); tab.setAttribute('aria-selected', String(selected));
                tab.setAttribute('aria-controls', key);
                if (kind === 'raw') tab.dataset.rawTab = id;
                tabs.append(tab);
                const panel = make('div', '', 'diagnostic-reading-panel');
                panel.id = key; panel.hidden = !selected; panel.setAttribute('role', 'tabpanel');
                panel.setAttribute('aria-labelledby', tab.id);
                if (kind === 'raw') {
                    const raw = make('pre', JSON.stringify(r, null, 2), 'device-record-output');
                    raw.tabIndex = 0; panel.append(raw);
                } else {
                    const group = make('section', '', 'diagnostic-summary-section');
                    group.append(make('h5', 'Traffic details'));
                    const fields = make('dl', '', 'diagnostic-summary-grid');
                    for (const [label, value] of [
                        ['Report date and time', date(r.received_epoch)],
                        ['First seen', date(r.first_epoch)], ['Last seen', date(r.last_epoch)],
                        ['Exporter', data.assignment?.exporter_address || '—'],
                        ['Collector', data.assignment ? data.assignment.collector + ':' + data.assignment.port : '—'],
                        ['Version', Number(r.version) === 10 ? 'IPFIX' : 'NetFlow v' + r.version],
                        ['Source IP', r.src_addr], ['Source port', r.src_port],
                        ['Destination IP', r.dst_addr], ['Destination port', r.dst_port],
                        ['Protocol', proto(r.protocol)], ['Traffic', bytes(r.bytes)],
                        ['Packets', number(r.packets)], ['Application', r.application || '—'],
                        ['Application identification', r.application_basis || '—'],
                        ['LAN / WAN', r.traffic_scope === 'Unknown' ? 'Unclassified' : r.traffic_scope],
                        ['Input interface', r.input_if], ['Output interface', r.output_if],
                        ['TCP flags', r.tcp_flags || '—'], ['Sampled', Number(r.sampled) ? 'Yes' : 'No'],
                    ]) {
                        const field = make('div'); field.append(make('dt', label), make('dd', String(value ?? '—'))); fields.append(field);
                    }
                    group.append(fields); panel.append(group);
                }
                reading.append(panel);
            }
            item.append(heading, body); records.append(item);
        }
        if (!records.children.length) records.append(make('p', 'No flow records match the selected filters.', 'device-record-empty'));
        document.dispatchEvent(new Event('device-readings-replaced'));
        page = data.page;
        const picker = document.querySelector('#netflow-page');
        picker.max = String(data.pages);
        if (document.activeElement !== picker) picker.value = String(page);
        document.querySelector('#netflow-pages').textContent = 'of ' + data.pages + ' pages';
        document.querySelector('#netflow-range').textContent = Number(data.totals.flows)
            ? (page - 1) * data.size +
              1 +
              '–' +
              Math.min(page * data.size, Number(data.totals.flows)) +
              ' of ' +
              number(data.totals.flows) +
              ' items'
            : '0 items';
        document.querySelector('#netflow-prev').disabled = page === 1;
        document.querySelector('#netflow-next').disabled = page === data.pages;
    }
    function renderAnomalies(data) {
        const check = data.anomaly_check;
        const status = document.querySelector('#netflow-anomaly-status');
        let result = 'Anomaly check has not completed yet.';
        if (!data.assignment) result = 'Anomaly checks require a configured exporter.';
        else if (data.health !== 'Receiving') result = data.health + ' · Awaiting fresh traffic for anomaly checks.';
        else if (check?.checked_at) {
            const fresh = Date.now() / 1000 - check.checked_at < 90;
            result = !fresh ? 'Anomaly check is overdue.' : !check.has_recent_data
                ? 'Waiting for recent flow records to evaluate.'
                : Number(check.findings) > 0
                    ? check.findings + ' findings in the latest 5-minute traffic window.'
                    : 'No anomalies detected in the latest 5-minute traffic window.';
            result += ' Last checked: ' + date(check.checked_at) + '.';
        }
        status.dataset.tooltip = result + ' Device-wide checks use recent traffic; resolved rows below are historical findings.';
        status.textContent = data.health !== 'Receiving' || !check?.has_recent_data || !check?.checked_at || Date.now()/1000-check.checked_at >= 90 ? 'Detection waiting for fresh data ⓘ' : Number(check.findings) ? check.findings + ' current findings · All alert types ⓘ' : 'No current findings · Last 5 minutes ⓘ';

        const graphAlerts = section.querySelector('#netflow-graph-alerts');
        graphAlerts.replaceChildren();
        if (data.graph_alerts) {
            const { alerts, evaluated, unknown } = data.graph_alerts;
            status.removeAttribute('data-tooltip');
            status.textContent = evaluated
                ? alerts.length + ' active graph alerts · ' + evaluated + ' evaluated' + (unknown ? ' · ' + unknown + ' awaiting readings' : '')
                : 'Waiting for graph readings';
            for (const alert of alerts) {
                const item = make('li');
                const link = make('a', alert.name);
                link.href = section.dataset.cactiBase + 'graph.php?local_graph_id=' + alert.graph_id;
                const severity = make('span', alert.severity, 'alarm-severity');
                icctSetSeverity(severity, alert.severity);
                item.append(link, ' · ' + alert.value + ' ' + alert.units + ' ', severity);
                for (const [label, value] of [['Description', alert.description], ['Fix', alert.fix]]) {
                    if (!value) continue;
                    const help = make('p');
                    help.append(make('strong', label), ' — ', value);
                    item.append(help);
                }
                graphAlerts.append(item);
            }
        }

        const events = document.querySelector('#netflow-events');
        events.replaceChildren();
        for (const r of data.events) {
            const tr = make('tr'),
                sev = make('span', r.severity, 'alarm-severity');
            icctSetSeverity(sev, r.severity);
            const td = cell('');
            td.append(sev);
            const alarm = cell(r.alarm_key ? '' : '—');
            if (r.alarm_key) {
                const link = make('a', 'View alarm');
                link.href = 'alarms/controllers/alarms.php?view=' + encodeURIComponent(r.alarm_key);
                alarm.append(link);
            }
            const finding = cell('');
            const message = r.message || '';
            const label = /flood/i.test(message) ? 'Possible DoS / DDoS' : /worm-like/i.test(message) ? 'Possible worm activity' : /malware-associated/i.test(message) ? 'Malware indicator match' : /network scan/i.test(message) ? 'Possible network scan' : /High port utilization/i.test(message) ? 'High port utilization' : /Unusually high bandwidth/i.test(message) ? 'Traffic spike / top talkers' : 'Custom traffic rule';
            finding.append(make('strong', label));
            const evidence = make('details', '', 'netflow-evidence');
            evidence.append(make('summary', 'Why / affected hosts'), make('p', message));
            finding.append(evidence);
            tr.append(
                timeCell(r.opened_epoch, r.updated_epoch),
                td,
                cell(r.state),
                finding,
                alarm,
            );
            events.append(tr);
        }
        if (!events.children.length) {
            let message = 'No findings match this alert type, time range and status.';
            if (!data.assignment)
                message =
                    'No exporter is configured for this device. Add one in Protocol Config to start checking for anomalies.';
            else if (data.health === 'Waiting for flows' && !data.totals?.flows)
                message =
                    'Detection is waiting for recent traffic. See Overview for collection status.';
            const tr = make('tr'),
                td = cell(message);
            td.colSpan = 5;
            tr.append(td);
            events.append(tr);
        }
    }
    function filterQuery(filters) {
        const query = new URLSearchParams(filters);
        query.set('id', forms[0].dataset.deviceId);
        return query;
    }
    async function load() {
        if (busy) {
            pending = true;
            return;
        }
        busy = true;
        const view = activeView;
        const filters = applied.get(view);
        const requestedPage = page;
        const requestedSize = document.querySelector('#netflow-size').value;
        const isCurrent = () =>
            activeView === view &&
            applied.get(view) === filters &&
            (view !== 'records' || (page === requestedPage &&
                document.querySelector('#netflow-size').value === requestedSize));
        const query = filterQuery(filters);
        query.set('live', '1');
        query.set('view', view);
        if (view === 'records') {
            query.set('page', String(requestedPage));
            query.set('size', requestedSize);
        }
        const request = new AbortController();
        const deadline = setTimeout(() => request.abort(), 15000);
        try {
            const response = await fetch('protocols/netflow/controllers/netflow.php?' + query, {
                credentials: 'same-origin',
                cache: 'no-store',
                signal: request.signal,
            });
            if (
                response.redirected ||
                !response.headers.get('content-type')?.includes('application/json')
            )
                throw Error('Session expired. Reload and sign in.');
            const result = await response.json();
            if (!response.ok) throw Error(result.error || 'Unable to load readings.');
            if (isCurrent()) render(result);
        } catch (e) {
            if (isCurrent()) {
                const message = request.signal.aborted ? 'The request timed out. Use Refresh to retry.' : e.message;
                feedback.textContent = message;
                if (view === 'overview') section.querySelector('#netflow-live-status').textContent = 'Unable to refresh readings. ' + message;
            }
        } finally {
            clearTimeout(deadline);
            busy = false;
            if (pending) {
                pending = false;
                load();
            }
        }
    }
    function applyFilters(form, reset) {
        if (!form.checkValidity()) return;
        const view = form.dataset.netflowView;
        const filters = new URLSearchParams(new FormData(form));
        const previous = applied.get(view);
        if (!reset && filters.toString() === previous.toString()) return;
        applied.set(view, filters);
        if (view === 'records') {
            page = 1;
            document.querySelector('#netflow-export').href =
                'protocols/netflow/controllers/netflow.php?' + filterQuery(filters) + '&export=1';
        }
        updateInterfaceExports();
        if (activeView === view) load();
    }
    forms.forEach((form) => {
        let inputTimer;
        const apply = (reset = false) => {
            clearTimeout(inputTimer);
            applyFilters(form, reset);
        };
        form.addEventListener('change', () => apply());
        form.addEventListener('input', (event) => {
            if (
                !event.target.matches('input[type="text"], input:not([type]), input[type="number"]')
            )
                return;
            clearTimeout(inputTimer);
            inputTimer = setTimeout(apply, 350);
        });
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            apply();
        });
        form.addEventListener('reset', () => {
            clearTimeout(inputTimer);
            setTimeout(() => apply(true), 0);
        });
    });
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => {
            activeView = forms[index].dataset.netflowView;
            tabs.forEach((button, i) => {
                button.setAttribute('aria-selected', String(i === index));
                button.tabIndex = i === index ? 0 : -1;
                forms[i].closest('[role="tabpanel"]').hidden = i !== index;
            });
            feedback.textContent = '';
            load();
        });
        tab.addEventListener('keydown', (event) => {
            const next = {
                ArrowLeft: (index + tabs.length - 1) % tabs.length,
                ArrowRight: (index + 1) % tabs.length,
                Home: 0,
                End: tabs.length - 1,
            }[event.key];
            if (next === undefined) return;
            event.preventDefault();
            tabs[next].focus();
            tabs[next].click();
        });
    });
    function updateInterfaceExports() {
        section.querySelector('#netflow-export').href = 'protocols/netflow/controllers/netflow.php?' +
            filterQuery(applied.get('records')) + '&export=1';
        for (const view of reportViews) {
            section.querySelector('[data-netflow-report-export="' + view + '"]').href =
                'protocols/netflow/controllers/netflow.php?' + filterQuery(applied.get(view)) + '&export=breakdown&group=' + view;
        }
        const events = new URLSearchParams(applied.get('anomalies'));
        events.set('id', forms[0].dataset.deviceId);
        section.querySelector('#netflow-anomalies-export').href = 'protocols/netflow/controllers/netflow.php?' + events + '&export=events';
    }
    updateInterfaceExports();
    document.querySelector('#netflow-size').addEventListener('change', () => {
        page = 1;
        load();
    });
    document.querySelector('#netflow-page').addEventListener('change', (e) => {
        const requested = e.target.valueAsNumber;
        if (!Number.isInteger(requested) || !e.target.validity.valid) {
            e.target.value = String(page);
            return;
        }
        page = requested;
        load();
    });
    document.querySelector('#netflow-prev').addEventListener('click', () => {
        page--;
        load();
    });
    document.querySelector('#netflow-next').addEventListener('click', () => {
        page++;
        load();
    });
    document.querySelector('#netflow-refresh').addEventListener('click', load);
    const refreshVisible = () => {
        if ((!section.hidden || (graphPanel && !graphPanel.hidden)) && !document.hidden && !busy) load();
    };
    window.addEventListener('hashchange', refreshVisible);
    document.addEventListener('visibilitychange', refreshVisible);
    setInterval(refreshVisible, refreshInterval);
    if (['#view-netflow', '#view-graphs'].includes(location.hash)) load();
})();
