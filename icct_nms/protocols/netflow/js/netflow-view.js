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
    const chartDate = (epoch) => Number(epoch) ? formatDate(epoch, 'Asia/Kolkata') + ' IST' : '—';
    const proto = (v) => ({ 1: 'ICMP', 6: 'TCP', 17: 'UDP', 58: 'ICMPv6' })[v] || String(v);
    function cell(text, small) {
        const td = make('td', text);
        if (small) td.append(make('small', small));
        return td;
    }
    function timeCell(first, last) {
        const td = make('td');
        for (const epoch of [first, last]) {
            const pair = make('div', '', 'netflow-time-pair');
            date(epoch).split(' / ').forEach((value) => pair.append(make('div', value)));
            td.append(pair);
        }
        return td;
    }
    const charts = new Map();
    const historicalChart = section.querySelector('#netflow-chart');
    function drawChart(svg, rows, interval, range = null) {
        if (!Array.isArray(rows) || numeric(interval) === null || Number(interval) <= 0)
            throw new Error('Invalid flow chart data.');
        if (rows.some((row) => numeric(row.epoch) === null || numeric(row.bps) === null))
            throw new Error('Incomplete flow chart observation.');
        charts.set(svg, { rows, interval, range });
        const width = Math.max(320, svg.clientWidth || 900),
            left = 100, right = width - 16, top = 20, bottom = 188;
        svg.setAttribute('viewBox', `0 0 ${width} 240`);
        svg.replaceChildren();
        const ns = 'http://www.w3.org/2000/svg',
            add = (tag, attrs, text) => {
                const n = document.createElementNS(ns, tag);
                for (const [k, v] of Object.entries(attrs)) n.setAttribute(k, v);
                if (text) n.textContent = text;
                svg.append(n);
                return n;
            };
        if (!rows.length) {
            add(
                'text',
                { x: width / 2, y: 110, 'text-anchor': 'middle', fill: '#777' },
                'No flow readings in this time range.',
            );
            return;
        }
        const times = rows.map((r) => Number(r.epoch)),
            [start, end] = range ?? [Math.min(...times), Math.max(...times)],
            max = Math.max(1, ...rows.map((r) => Number(r.bps))),
            divisor = max >= 1e9 ? 1e9 : max >= 1e6 ? 1e6 : max >= 1e3 ? 1e3 : 1,
            unit = max >= 1e9 ? 'Gbps' : max >= 1e6 ? 'Mbps' : max >= 1e3 ? 'kbps' : 'bps';
        for (let i = 0; i <= 4; i++) {
            const y = top + i * (bottom - top) / 4;
            add('line', { x1: left, y1: y, x2: right, y2: y, stroke: '#e5e5e5', 'stroke-width': 1 });
            add(
                'text',
                { x: left - 10, y: y + 4, 'text-anchor': 'end', fill: '#777', 'font-size': 12 },
                (((1 - i / 4) * max) / divisor).toFixed(2) + ' ' + unit,
            );
        }
        for (const [scope, color] of [
            ['LAN', '#155cff'],
            ['WAN', '#42aa8b'],
            ['Unknown', '#888'],
        ]) {
            const map = new Map(
                    rows
                        .filter((r) => r.traffic_scope === scope)
                        .map((r) => [Number(r.epoch), Number(r.bps)]),
                ),
                points = [];
            // End the line at an absent bucket; never invent traffic for missing intervals/scopes.
            const drawSegment = () => {
                if (points.length > 1) {
                    add('polyline', {
                        points: points.map((point) => point.join(',')).join(' '),
                        fill: 'none',
                        stroke: color,
                        'stroke-width': 2,
                    });
                }
                for (const [x, y, epoch, value] of points) {
                    const label = (scope === 'Unknown' ? 'Unclassified' : scope) + ' · ' +
                        (value / divisor).toLocaleString('en-IN', { maximumFractionDigits: 6 }) +
                        ' ' + unit + ' · ' + date(epoch) + ' (interval start)';
                    add('circle', {
                        cx: x, cy: y, r: 4, fill: points.length === 1 ? color : 'transparent',
                        stroke: 'transparent', 'stroke-width': 10, 'pointer-events': 'all',
                        tabindex: 0, role: 'img', 'aria-label': label, 'data-tooltip': label,
                    });
                }
                points.length = 0;
            };
            for (let t = start; t <= end; t += Number(interval)) {
                if (!map.has(t)) {
                    drawSegment();
                    continue;
                }
                points.push([
                    start === end ? (left + right) / 2 : left + ((t - start) / (end - start)) * (right - left),
                    bottom - (Number(map.get(t)) / max) * (bottom - top),
                    t,
                    map.get(t),
                ]);
            }
            drawSegment();
        }
        if (start === end) {
            add('text', { x: (left + right) / 2, y: 215, 'text-anchor': 'middle', fill: '#777', 'font-size': 12 }, chartDate(start));
            return;
        }
        add('text', { x: left, y: 215, fill: '#777', 'font-size': 12 }, chartDate(start));
        add(
            'text',
            { x: right, y: width < 520 ? 233 : 215, 'text-anchor': 'end', fill: '#777', 'font-size': 12 },
            chartDate(end),
        );
    }
    const chartObserver = new ResizeObserver((entries) => {
        for (const {target} of entries) {
            const data = charts.get(target);
            if (data && !target.hasAttribute('hidden'))
                drawChart(target, data.rows, data.interval, data.range);
        }
    });
    chartObserver.observe(historicalChart);
    function render(data) {
        document.querySelector('#netflow-health').textContent =
            data.health +
            (data.last_data_epoch ? ' · Last received ' + date(data.last_data_epoch) : '');
        document.querySelector('#netflow-health').className =
            'netflow-health ' + (data.health === 'Receiving' ? 'online' : '');
        const report = data.live_readings?.observed_epoch;
        if (graphPanel && !graphPanel.hidden && report && graphReport !== report) {
            graphReport = report;
            document.dispatchEvent(new CustomEvent('icct-netflow-graphs-updated'));
        }
        section.querySelector('#netflow-last-report').textContent = 'Last report date and time: ' +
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
              (Number(a.version) === 10 ? 'IPFIX' : 'NetFlow v' + a.version)
            : 'Configure NetFlow under Protocol Config to associate this device with an exporter.';
        feedback.textContent = data.error || '';
        if (activeView === 'overview') renderOverview(data);
        if (activeView === 'breakdown') renderBreakdown(data);
        if (activeView === 'records') renderRecords(data);
        if (activeView === 'anomalies') renderAnomalies(data);
    }
    function renderOverview(data) {
        const live = data.live_readings;
        const liveStatus = document.querySelector('#netflow-live-status');
        const liveSummary = (live?.observed_epoch ? 'Cacti report ' + date(live.observed_epoch) + ' · ' : '') +
            (live?.health || 'Not collected') +
            (live?.flows ? ' · ' + number(live.flows) + ' flow records in the last 5 minutes · Latest flow ' + date(live.latest_epoch) : '');
        if (liveStatus.textContent !== liveSummary) liveStatus.textContent = liveSummary;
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
        const totals = document.querySelector('#netflow-totals');
        totals.replaceChildren();
        const hasReadings = numeric(data.totals.flows) !== null && Number(data.totals.flows) > 0;
        for (const [label, value] of [
            ['Traffic', hasReadings ? bytes(data.totals.bytes) : '—'],
            ['Packets', hasReadings ? number(data.totals.packets) : '—'],
            ['Flows', hasReadings ? number(data.totals.flows) : '—'],
            ['Source Hosts', hasReadings ? number(data.totals.sources) : '—'],
        ]) {
            const block = make('div');
            block.append(make('span', label), make('strong', value));
            totals.append(block);
        }
        document.querySelector('#netflow-chart-interval').textContent =
            Number(data.chart_interval) / 60 +
            '-minute average throughput from exported flow records.';
        drawChart(historicalChart, data.chart, data.chart_interval);
    }
    function renderBreakdown(data) {
        const rankings = document.querySelector('#netflow-rankings');
        rankings.replaceChildren();
        for (const [key, label] of [
            ['hosts', 'Top Source Hosts'],
            ['destinations', 'Top Destination Hosts'],
            ['protocols', 'Protocols'],
            ['applications', 'Applications'],
            ['conversations', 'Conversations'],
        ]) {
            const panel = make('div', '', 'netflow-ranking'),
                table = make('table', '', 'site-table'),
                head = make('thead'),
                hr = make('tr'),
                body = make('tbody');
            hr.append(make('th', label), make('th', 'Bytes'), make('th', 'Flows'));
            head.append(hr);
            for (const r of data.rankings[key]) {
                const tr = make('tr');
                const labelCell = cell(key === 'protocols' ? proto(r.label) : r.label),
                    bar = make('span', '', 'netflow-bar');
                bar.setAttribute('aria-hidden', 'true');
                bar.style.width =
                    (100 * Number(r.bytes)) / Math.max(1, Number(data.rankings[key][0]?.bytes)) +
                    '%';
                labelCell.append(bar);
                tr.append(labelCell, cell(bytes(r.bytes)), cell(number(r.flows)));
                body.append(tr);
            }
            if (!body.children.length) {
                const tr = make('tr'),
                    td = cell('No readings.');
                td.colSpan = 3;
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
        picker.replaceChildren();
        for (let i = 1; i <= data.pages; i++) picker.append(new Option(String(i), String(i)));
        picker.value = String(page);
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
        status.textContent = result + ' Built-in traffic checks run independently of fault rules.';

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
            tr.append(
                timeCell(r.opened_epoch, r.updated_epoch),
                td,
                cell(r.state),
                cell(r.message),
                alarm,
            );
            events.append(tr);
        }
        if (!events.children.length) {
            let message = 'No anomaly events match the selected time range, severity and status.';
            if (!data.assignment)
                message =
                    'No exporter is configured for this device. Add one in Protocol Config to start checking for anomalies.';
            else if (data.health === 'Waiting for flows' && !data.totals?.flows)
                message =
                    'No recent flow records. Open Overview for the last available traffic readings. Readings do not require fault rules; anomalies appear when collected traffic exceeds detection thresholds.';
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
        if (view === 'records') {
            query.set('page', String(requestedPage));
            query.set('size', requestedSize);
        }
        try {
            const response = await fetch('protocols/netflow/controllers/netflow.php?' + query, {
                credentials: 'same-origin',
                cache: 'no-store',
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
                feedback.textContent = e.message;
                if (view === 'overview') section.querySelector('#netflow-live-status').textContent = 'Unable to refresh readings. ' + e.message;
            }
        } finally {
            busy = false;
            if (pending) {
                pending = false;
                load();
            }
        }
    }
    function showCustomDates(form) {
        const custom = form.elements.hours.value === 'custom';
        form.querySelectorAll('[data-netflow-custom-date]').forEach((label) => {
            label.hidden = !custom;
            const input = label.querySelector('input');
            input.disabled = !custom;
            input.required = custom;
        });
    }
    function applyFilters(form, reset) {
        // Changing to Custom range should allow entry before showing validation errors.
        if (form.elements.hours.value === 'custom' &&
            (!form.elements.start.value || !form.elements.end.value)) return;
        if (!form.checkValidity()) return;
        const view = form.dataset.netflowView;
        const filters = new URLSearchParams(new FormData(form));
        if (filters.get('hours') === 'custom') filters.delete('hours');
        const previous = applied.get(view);
        if (!reset && filters.toString() === previous.toString()) return;
        applied.set(view, filters);
        if (view === 'records') {
            page = 1;
            document.querySelector('#netflow-export').href =
                'protocols/netflow/controllers/netflow.php?' + filterQuery(filters) + '&export=1';
        }
        if (view === 'breakdown') {
            document.querySelector('#netflow-breakdown-export').href =
                'protocols/netflow/controllers/netflow.php?' +
                filterQuery(filters) +
                '&export=breakdown';
        }
        if (activeView === view) load();
    }
    forms.forEach((form) => {
        let inputTimer;
        const apply = (reset = false) => {
            clearTimeout(inputTimer);
            showCustomDates(form);
            applyFilters(form, reset);
        };
        showCustomDates(form);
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
    document.querySelector('#netflow-size').addEventListener('change', () => {
        page = 1;
        load();
    });
    document.querySelector('#netflow-page').addEventListener('change', (e) => {
        page = Number(e.target.value);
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
