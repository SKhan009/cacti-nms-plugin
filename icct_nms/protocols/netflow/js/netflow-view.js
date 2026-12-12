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
    const reportViews = ['hosts', 'protocols', 'applications', 'conversations'];
    const reportPages = new Map([...reportViews, 'anomalies'].map(view => [view, {}]));
    const archivePages = new Map([['overview', 1], ['overuse', 1]]);
    const refreshInterval = window.icctRefreshMs;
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
    const timeZone = section.dataset.timezone || 'UTC';
    const dateFormatter = new Intl.DateTimeFormat('en-GB', {
        timeZone, day: '2-digit', month: 'short', year: 'numeric',
        hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', timeZoneName: 'short',
    });
    function dateParts(epoch) {
        if (!numeric(epoch)) return ['—', ''];
        const parts = Object.fromEntries(dateFormatter.formatToParts(new Date(Number(epoch) * 1000))
            .map(part => [part.type, part.value]));
        const zone = ['Asia/Kolkata', 'Asia/Calcutta'].includes(timeZone) ? 'IST' : parts.timeZoneName;
        return [parts.day + ' ' + parts.month + ' ' + parts.year, parts.hour + ':' + parts.minute + ':' + parts.second + ' ' + zone];
    }
    const date = epoch => dateParts(epoch).filter(Boolean).join(', ');
    const endpoint = (address, port) => {
        if (!address) return '—';
        if (!Number(port)) return address;
        return (address.includes(':') ? '[' + address + ']' : address) + ':' + port;
    };
    const readingUnit = (unit) => (unit ?? '').replace(/\/5 min$/, '');
    const proto = (v) => ({ 1: 'ICMP', 6: 'TCP', 17: 'UDP', 58: 'ICMPv6' })[v] || String(v);
    function cell(text, small) {
        const td = make('td', text);
        if (small) td.append(make('small', small));
        return td;
    }
    function markReading(element, severity, explanation, focusable = true) {
        element.classList.add('netflow-reading-severity');
        element.dataset.netflowSeverity = severity;
        element.dataset.tooltip = explanation;
        if (focusable) element.tabIndex = 0;
        return element;
    }

    function findingTimeCell(first, last) {
        const td = make('td', '', 'netflow-finding-time');
        if (last) {
            td.dataset.tooltip = 'Last updated ' + date(last);
            td.tabIndex = 0;
        }
        for (const value of dateParts(first).filter(Boolean)) td.append(make('div', value));
        return td;
    }
    function render(data) {
        document.querySelector('#netflow-health').textContent = data.health +
            (data.last_data_epoch ? ' · Last received ' + date(data.last_data_epoch) : '');
        document.querySelector('#netflow-health').className =
            'netflow-health ' + (data.health === 'Receiving' ? 'online' : '');
        const report = data.archive?.latest_epoch;
        if (graphPanel && !graphPanel.hidden && report && graphReport !== report) {
            graphReport = report;
            document.dispatchEvent(new CustomEvent('icct-netflow-graphs-updated'));
        }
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
            coverage.hidden = archivePages.has(activeView) || activeView === 'anomalies';
            if (data.totals) {
            coverage.dataset.tooltip = coverage.textContent;
            coverage.textContent = !Number(data.totals.flows) ? 'No matching traffic' :
                Number(data.totals.missing_interfaces) || Number(data.totals.unclassified) ? 'Partial traffic coverage ⓘ' : 'Traffic received ⓘ';
            }
        }
        if (archivePages.has(activeView)) renderArchive(data.archive);
        if (reportViews.includes(activeView)) renderBreakdown(data);
        if (activeView === 'records') renderRecords(data);
        if (activeView === 'anomalies') renderAnomalies(data);
    }
    function renderArchive(archive) {
        const panel = section.querySelector('#netflow-panel-' + activeView);
        const table = panel.querySelector('.netflow-archive-table');
        const pager = panel.querySelector('[data-netflow-archive-pager]');
        const status = panel.querySelector('[data-netflow-archive-status]');
        const columns = Object.entries(archive.metrics);
        archivePages.set(activeView, archive.page);
        table.replaceChildren();
        table.parentElement.hidden = !archive.rows.length;
        pager.hidden = !archive.rows.length;
        status.hidden = Boolean(archive.rows.length);
        if (!archive.rows.length) {
            status.textContent = columns.length ? 'No archived readings match the selected filters.'
                : activeView === 'overuse' ? 'No monitored port utilization graph is available for this device.'
                : 'No NetFlow graphs are available for this device.';
            return;
        }
        status.textContent = '';
        const head = make('thead'), headings = make('tr'), body = make('tbody');
        const timeHeading = columnHeading('Interval end', 'Local time at the end of the archive interval.');
        headings.append(timeHeading);
        for (const [, [label, unit]] of columns) {
            const displayUnit = readingUnit(unit);
            const th = columnHeading(label, 'Archived reading for this interval' +
                (displayUnit ? ' in ' + displayUnit : '') + '. A dash means no reading was recorded.');
            if (displayUnit) th.append(make('small', displayUnit));
            headings.append(th);
        }
        head.append(headings);
        for (const row of archive.rows) {
            const tr = make('tr'), time = make('th');
            time.scope = 'row';
            for (const part of dateParts(row.epoch).filter(Boolean)) time.append(make('div', part));
            tr.append(time);
            for (const [metric] of columns) {
                const value = numeric(row.values[metric]);
                const text = value === null ? '—' : value.toLocaleString('en-IN', {maximumFractionDigits: 6});
                const reading = cell(text);
                const alarm = row.alarms?.[metric];
                if (alarm) {
                    reading.replaceChildren(markReading(make('span', text), alarm.severity, alarm.severity + ' · ' + alarm.rule));
                }
                tr.append(reading);
            }
            body.append(tr);
        }
        table.append(head, body);
        const first = (archive.page - 1) * 10 + 1;
        pager.querySelector('[data-archive-range]').textContent =
            first + '–' + (first + archive.rows.length - 1) + ' of ' + number(archive.total) + ' readings';
        pager.querySelector('[data-archive-pages]').textContent = 'Page ' + archive.page + ' of ' + archive.pages;
        pager.querySelector('[data-archive-direction="-1"]').disabled = archive.page <= 1;
        pager.querySelector('[data-archive-direction="1"]').disabled = archive.page >= archive.pages;
    }
    function columnHeading(label, help) {
        const heading = make('th');
        const text = make('span', label);
        text.dataset.fieldHelp = help;
        heading.scope = 'col';
        heading.append(text);
        return heading;
    }

    function renderReportPager(target, key, label, pager, count) {
        if (!count || !pager) return;
        const nav = make('nav', '', 'type-pagination');
        nav.setAttribute('aria-label', label + ' pages');
        const first = (pager.page - 1) * pager.size + 1;
        nav.append(make('span', number(first) + '–' + number(first + count - 1) + ' of ' + number(pager.total)),
            make('span', 'Page ' + pager.page + ' of ' + pager.pages, 'type-page-count'));
        for (const [direction, text, title] of [[-1, '‹', 'Previous'], [1, '›', 'Next']]) {
            const button = make('button', text, 'pagination-control');
            button.type = 'button';
            button.id = 'netflow-' + key + '-page-' + title.toLowerCase();
            button.setAttribute('aria-label', title + ' page for ' + label);
            button.disabled = direction < 0 ? pager.page <= 1 : pager.page >= pager.pages;
            button.addEventListener('click', () => {
                reportPages.set(activeView, {...reportPages.get(activeView), [key]: pager.page + direction});
                load();
            });
            nav.append(button);
        }
        target.append(nav);
    }

    function renderBreakdown(data) {
        const rankings = document.querySelector('#netflow-rankings-' + activeView);
        rankings.replaceChildren();
        const seconds = Math.max(1, data.range[1] - data.range[0]);
        const key = activeView;
        const talkers = key === 'hosts';
        const label = {hosts: 'Top talkers', protocols: 'Protocols', applications: 'Applications',
            conversations: 'Conversations'}[key];
        const panel = make('div', '', 'netflow-ranking'),
            table = make('table', '', 'site-table'),
            head = make('thead'),
            hr = make('tr'),
            body = make('tbody');
        const groupHelp = {
            hosts: 'IP addresses ranked by bytes in each role. An address can appear as both a source and a destination.',
            protocols: 'IP protocol recorded by the exporter. Other protocols are shown by number.',
            applications: 'Reported application name and how it was identified. Service-port names are inferred.',
            conversations: 'Source and destination endpoints grouped by IP address, port, and protocol.',
        };
        const checks = [
            ['interface_gaps', 'Interface gaps', 'Warning', 'Flows with an input or output interface the exporter did not report.'],
        ];
        if (data.ranking_checks?.unmatched_interfaces) {
            checks.push(['unmatched_interfaces', 'Unmatched indexes', 'Major', 'Flows with a reported interface index absent from the current device inventory.']);
        }
        if (data.ranking_checks?.indicator_matches) {
            checks.push(['indicator_matches', 'Indicator matches', 'Major', 'Flows with a source or destination IP that matches a configured indicator.']);
        }
        hr.append(
            columnHeading(talkers ? 'IP address' : label, groupHelp[key]),
            ...(talkers ? [
                columnHeading('Role', 'Source sent the traffic. Destination received it.'),
                columnHeading('Last seen', 'Date and time when the latest matching flow for this address and role ended.'),
            ] : []),
            columnHeading('Bytes', 'Total bytes reported for this entry in the selected traffic.'),
            columnHeading('Packets', 'Total packets reported for this entry in the selected traffic.'),
            columnHeading('Flows', 'Number of exported flow records in this entry.'),
            columnHeading('Average Mbps', 'Total bits for this entry divided by the full report duration, in megabits per second.'),
            columnHeading('Traffic share', talkers
                ? 'Share of the filtered byte total for this role. Source and destination shares each use the same total.'
                : 'Percentage of bytes in all traffic matching the filters, across every page.'),
            ...checks.map(([, label, , help]) => columnHeading(label, help)),
        );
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
            tr.append(labelCell);
            if (talkers) {
                const seen = make('td', '', 'netflow-talker-time');
                for (const part of dateParts(r.last_epoch).filter(Boolean)) seen.append(make('div', part));
                tr.append(cell(r.talker_role), seen);
            }
            tr.append(cell(bytes(r.bytes)), cell(number(r.packets)), cell(number(r.flows)),
                cell((Number(r.bytes) * 8 / seconds / 1000000).toLocaleString('en-IN', {maximumFractionDigits: 6})),
                cell((100 * Number(r.bytes) / Math.max(1, Number(data.totals.bytes))).toFixed(2) + '%'));
            for (const [field, , severity, help] of checks) {
                const reading = cell('');
                const value = make('span', number(r[field]));
                if (Number(r[field]) > 0) markReading(value, severity, help);
                reading.append(value);
                tr.append(reading);
            }
            body.append(tr);
        }
        if (!body.children.length) {
            const tr = make('tr'),
                td = cell('No exported flows match the selected filters.');
            td.colSpan = (talkers ? 8 : 6) + checks.length;
            tr.append(td);
            body.append(tr);
        }
        table.append(head, body);
        panel.append(table);
        renderReportPager(panel, key, label, data.ranking_pages?.[key], data.rankings[key].length);
        rankings.append(panel);
    }
    function recordInterface(value, inventory) {
        const index = Number(value);
        if (!Number.isInteger(index) || index <= 0) {
            return {label: 'Not reported', state: 'missing', help: 'The exporter did not supply an interface index.'};
        }
        if (Object.hasOwn(inventory.names, index)) {
            const name = inventory.names[index];
            return {label: name ? name + ' (#' + index + ')' : 'Index ' + index};
        }
        return inventory.verified
            ? {label: 'Index ' + index + ' · Not in inventory', state: 'unmatched',
                help: 'The exporter reported this index, but it is absent from the latest verified device inventory.'}
            : {label: 'Index ' + index + ' · Unverified', help: 'A current device interface inventory is unavailable.'};
    }

    const formatFlowCount = (value) => /^\d+$/.test(String(value)) ? BigInt(value).toLocaleString('en-IN') : '—';

    function flowStatistics(record, totals) {
        const first = numeric(record.first_epoch), last = numeric(record.last_epoch);
        const duration = first !== null && first > 0 && last !== null && last >= first ? last - first : null;
        const packetCount = numeric(record.packets), byteCount = numeric(record.bytes);
        const divide = (value, total) => value !== null && value >= 0 && total !== null && total > 0 ? value / total : null;
        const share = (value, total) => {
            const fraction = divide(value, numeric(total));
            return fraction === null ? null : fraction * 100;
        };
        return {
            duration,
            packetsPerSecond: divide(packetCount, duration),
            bitsPerSecond: divide(byteCount === null ? null : byteCount * 8, duration),
            bytesPerPacket: divide(byteCount, packetCount),
            flowShare: share(1, totals.flows),
            packetShare: share(packetCount, totals.packets),
            byteShare: share(byteCount, totals.bytes),
        };
    }

    function renderFlowStatistics(record, totals) {
        const stats = flowStatistics(record, totals);
        const format = (value) => {
            if (value === null) return '—';
            if (value > 0 && value < 0.000001) return '<0.000001';
            return value.toLocaleString('en-IN', {maximumFractionDigits: 6});
        };
        const share = (value) => value === null ? '—' : format(value) + '% of filtered traffic';
        const fields = [
            ['First seen', 'When the exporter first observed this flow.', date(record.first_epoch)],
            ['Last seen', 'When the exporter last observed this flow.', date(record.last_epoch)],
            ['Duration', 'Time from first seen to last seen, in seconds.', stats.duration === null ? '—' : format(stats.duration) + ' s'],
            ['Protocol', 'The IP protocol reported by the exporter.', proto(record.protocol)],
            ['Source', 'Source IP and port as reported by the exporter.', endpoint(record.src_addr, record.src_port)],
            ['Destination', 'Destination IP and port as reported by the exporter.', endpoint(record.dst_addr, record.dst_port)],
            ['Flows', 'One exported record. The percentage uses all flow records matching the applied filters.', '1', share(stats.flowShare)],
            ['Packets', 'Reported packet count and its share of packets in all filtered records.', formatFlowCount(record.packets), share(stats.packetShare)],
            ['Bytes', 'Reported byte count and its share of bytes in all filtered records.', formatFlowCount(record.bytes), share(stats.byteShare)],
            ['Packets/s', 'Packets divided by the flow duration. A zero or unknown duration has no rate.', format(stats.packetsPerSecond)],
            ['Bits/s', 'Bytes multiplied by eight and divided by the flow duration. A zero or unknown duration has no rate.', format(stats.bitsPerSecond)],
            ['Bytes/packet', 'Bytes divided by the reported packet count. A zero or unknown packet count has no average.', format(stats.bytesPerPacket)],
        ];
        const wrap = make('div', '', 'netflow-flow-statistics');
        wrap.tabIndex = 0;
        wrap.setAttribute('role', 'region');
        wrap.setAttribute('aria-label', 'Flow statistics table');
        const table = make('table', '', 'site-table');
        const head = make('thead'), headings = make('tr'), body = make('tbody'), row = make('tr');
        for (const [label, help, value, note] of fields) {
            headings.append(columnHeading(label, help));
            row.append(cell(value, note));
        }
        head.append(headings);
        body.append(row);
        table.append(head, body);
        wrap.append(table);
        return wrap;
    }

    function renderRecords(data) {
        const records = document.querySelector('#netflow-records');
        const open = new Set([...records.querySelectorAll('details[data-record-id][open]')].map(item => item.dataset.recordId));
        const statisticsSelected = new Set([...records.querySelectorAll('[data-statistics-tab][aria-selected="true"]')]
            .map(tab => tab.dataset.statisticsTab));
        const openJson = new Set([...records.querySelectorAll('[data-flow-json][open]')].map(item => item.dataset.flowJson));
        records.replaceChildren();
        const inventory = {names: {}, verified: false, ...data.record_interfaces};
        for (const r of data.rows) {
            const id = String(r.id), item = make('details', '', 'device-record-item');
            item.dataset.recordId = id;
            item.name = 'netflow-history-records';
            item.open = open.has(id);
            const heading = make('summary');
            const input = recordInterface(r.input_if, inventory);
            const output = recordInterface(r.output_if, inventory);
            const indicators = data.record_indicators?.[id] ?? [];
            const indicatorHelp = 'This IP matches an indicator configured for this exporter.';
            for (const [label, value, indicator] of [
                ['Last seen', date(r.last_epoch)],
                ['Source', endpoint(r.src_addr, r.src_port), indicators.includes('src_addr')],
                ['Destination', endpoint(r.dst_addr, r.dst_port), indicators.includes('dst_addr')],
                ['Traffic', bytes(r.bytes)],
            ]) {
                const field = make('span');
                const reading = make('span', value);
                if (indicator) {
                    markReading(reading, 'Major', indicatorHelp, false);
                    reading.append(make('small', 'Indicator match', 'netflow-record-indicator'));
                }
                field.append(make('small', label), reading);
                heading.append(field);
            }
            const interfaceField = make('span');
            interfaceField.append(make('small', 'Interface coverage'));
            for (const [direction, observed] of [['In', input], ['Out', output]]) {
                const value = make('span', direction + ': ' + observed.label, 'netflow-interface-direction');
                if (observed.state) value.dataset.interfaceCoverage = observed.state;
                if (observed.help) value.dataset.tooltip = observed.help;
                interfaceField.append(value);
            }
            heading.append(interfaceField);
            const body = make('div', '', 'device-record-body'), reading = make('div', '', 'diagnostic-reading');
            body.append(make('h4', 'NetFlow report'), reading);
            const tabs = make('div', '', 'device-view-tabs diagnostic-reading-tabs');
            tabs.setAttribute('role', 'tablist');
            tabs.setAttribute('aria-label', 'NetFlow report');
            reading.append(tabs);
            for (const kind of ['summary', 'statistics']) {
                const selected = statisticsSelected.has(id) ? kind === 'statistics' : kind === 'summary';
                const key = 'netflow-report-' + id + '-' + kind;
                const tab = make('button', kind === 'summary' ? 'Summary' : 'Flow Statistics');
                tab.type = 'button'; tab.id = key + '-tab'; tab.tabIndex = selected ? 0 : -1;
                tab.setAttribute('role', 'tab'); tab.setAttribute('aria-selected', String(selected));
                tab.setAttribute('aria-controls', key);
                if (kind === 'statistics') tab.dataset.statisticsTab = id;
                tabs.append(tab);
                const panel = make('div', '', 'diagnostic-reading-panel');
                panel.id = key; panel.hidden = !selected; panel.setAttribute('role', 'tabpanel');
                panel.setAttribute('aria-labelledby', tab.id);
                if (kind === 'statistics') {
                    const json = make('details', '', 'netflow-flow-json');
                    json.dataset.flowJson = id;
                    json.open = openJson.has(id);
                    const raw = make('pre', JSON.stringify(r, null, 2), 'device-record-output');
                    raw.tabIndex = 0;
                    json.append(make('summary', 'Raw data (JSON)'), raw);
                    panel.append(renderFlowStatistics(r, data.totals), json);
                } else {
                    const group = make('section', '', 'diagnostic-summary-section');
                    group.append(make('h5', 'Traffic details'));
                    const fields = make('dl', '', 'diagnostic-summary-grid');
                    for (const [label, value, interfaceReading, indicator] of [
                        ['Received by collector', date(r.received_epoch)],
                        ['First seen', date(r.first_epoch)], ['Last seen', date(r.last_epoch)],
                        ['Exporter', data.assignment?.exporter_address || '—'],
                        ['Collector', data.assignment ? data.assignment.collector + ':' + data.assignment.port : '—'],
                        ['Version', Number(r.version) === 10 ? 'IPFIX' : 'NetFlow v' + r.version],
                        ['Source IP', r.src_addr, null, indicators.includes('src_addr')],
                        ['Source port', r.src_port],
                        ['Destination IP', r.dst_addr, null, indicators.includes('dst_addr')],
                        ['Destination port', r.dst_port],
                        ['Protocol', proto(r.protocol)],
                        ['Traffic bytes', formatFlowCount(r.bytes)],
                        ['Packets', formatFlowCount(r.packets)], ['Application', r.application || '—'],
                        ['Application identification', r.application_basis || '—'],
                        ['LAN / WAN', r.traffic_scope === 'Unknown' ? 'Unclassified' : r.traffic_scope],
                        ['Input interface', input.label, input], ['Output interface', output.label, output],
                        ['TCP flags', r.tcp_flags || '—'], ['Sampled', Number(r.sampled) ? 'Yes' : 'No'],
                    ]) {
                        const field = make('div'), reading = make('dd', String(value ?? '—'));
                        if (indicator) markReading(reading, 'Major', indicatorHelp);
                        if (interfaceReading?.state) reading.dataset.interfaceCoverage = interfaceReading.state;
                        if (interfaceReading?.help) {
                            reading.dataset.tooltip = interfaceReading.help;
                            reading.tabIndex = 0;
                        }
                        field.append(make('dt', label), reading);
                        fields.append(field);
                    }
                    group.append(fields); panel.append(group);
                }
                reading.append(panel);
            }
            item.append(heading, body); records.append(item);
        }
        if (!records.children.length) {
            const unavailable = !inventory.verified && applied.get('records').get('interface_coverage') === 'unmatched';
            records.append(make('p', unavailable
                ? 'A current device interface inventory is needed to verify exporter indexes.'
                : 'No flow records match the selected filters.', 'device-record-empty'));
        }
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
        status.textContent = data.health !== 'Receiving' || !check?.has_recent_data || !check?.checked_at || Date.now()/1000-check.checked_at >= 90 ? 'Detection waiting for fresh data ⓘ' : Number(check.findings) ? check.findings + ' current anomaly findings ⓘ' : 'No current findings · Last 5 minutes ⓘ';

        const graphAlerts = section.querySelector('#netflow-graph-alerts');
        graphAlerts.replaceChildren();
        const graphStatus = section.querySelector('#netflow-graph-alert-status');
        graphStatus.hidden = !data.graph_alerts;
        if (data.graph_alerts) {
            const { alerts, evaluated, unknown } = data.graph_alerts;
            graphStatus.textContent = evaluated || unknown
                ? alerts.length + ' current graph alerts · ' + evaluated + ' evaluated' + (unknown ? ' · ' + unknown + ' without a current reading' : '')
                : 'No enabled NetFlow graph alarms.';
            for (const alert of alerts) {
                const item = make('li');
                const link = make('a', alert.name);
                link.href = section.dataset.cactiBase + 'graph.php?local_graph_id=' + alert.graph_id;
                const severity = make('span', alert.severity, 'alarm-severity');
                icctSetSeverity(severity, alert.severity);
                const value = [alert.value, readingUnit(alert.units)].filter(part => part !== '').join(' ');
                item.append(link, ' · ', markReading(make('span', value), alert.severity,
                    alert.severity + ' · ' + alert.name), ' ', severity);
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
            const title = make('strong', label);
            const detail = make('p', message || 'No trigger details were recorded.', 'netflow-finding-reason');
            if (r.state === 'Active') {
                markReading(title, r.severity, r.severity + ' · ' + label);
                markReading(detail, r.severity, r.severity + ' · Reported traffic evidence', false);
            }
            const affected = make('td', '', 'netflow-finding-ips');
            if (r.affected_ips?.length) {
                for (const ip of r.affected_ips) affected.append(make('div', ip));
            } else {
                affected.textContent = 'Not recorded';
            }
            finding.append(title, detail);
            tr.append(
                findingTimeCell(r.opened_epoch, r.updated_epoch),
                td,
                cell(r.state),
                affected,
                finding,
                alarm,
            );
            events.append(tr);
        }
        if (!events.children.length) {
            let message = 'No retained findings match the selected filters.';
            if (!data.assignment)
                message =
                    'No exporter is configured for this device. Add one in Protocol Config to start checking for anomalies.';
            const tr = make('tr'),
                td = cell(message);
            td.colSpan = 6;
            tr.append(td);
            events.append(tr);
        }
        const pagination = section.querySelector('#netflow-findings-pagination');
        pagination.replaceChildren();
        renderReportPager(pagination, 'events', 'Findings history', data.event_pager, data.events.length);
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
        const requestedArchivePage = view === 'overview' || view === 'overuse' ? archivePages.get(view) : null;
        const requestedReportPages = view !== 'records' && reportPages.get(view);
        const requestedSize = document.querySelector('#netflow-size').value;
        const isCurrent = () =>
            activeView === view &&
            applied.get(view) === filters &&
            (requestedArchivePage === null || archivePages.get(view) === requestedArchivePage) &&
            (!requestedReportPages || reportPages.get(view) === requestedReportPages) &&
            (view !== 'records' || (page === requestedPage &&
                document.querySelector('#netflow-size').value === requestedSize));
        const query = filterQuery(filters);
        query.set('live', '1');
        query.set('view', view);
        if (requestedArchivePage !== null) query.set('archive_page', String(requestedArchivePage));
        for (const [group, current] of Object.entries(requestedReportPages || {})) {
            query.set(group + '_page', String(current));
        }
        if (view === 'records') {
            query.set('page', String(requestedPage));
            query.set('size', requestedSize);
        }
        const request = new AbortController();
        const deadline = setTimeout(() => request.abort(), refreshInterval);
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
            if (isCurrent()) {
                const focusedPager = document.activeElement?.closest('nav.type-pagination') && document.activeElement.id;
                render(result);
                if (focusedPager) {
                    const control = document.getElementById(focusedPager);
                    (control?.disabled ? control.parentElement.querySelector('button:not(:disabled)') : control)?.focus();
                }
            }
        } catch (e) {
            if (isCurrent()) {
                const message = request.signal.aborted ? 'The request timed out. Use Refresh to retry.' : e.message;
                feedback.textContent = message;
                if (requestedArchivePage !== null) {
                    const panel = section.querySelector('#netflow-panel-' + view);
                    const status = panel.querySelector('[data-netflow-archive-status]');
                    status.hidden = false;
                    status.textContent = 'Unable to refresh archived readings.';
                    panel.querySelector('.netflow-archive-table-wrap').hidden = true;
                    panel.querySelector('[data-netflow-archive-pager]').hidden = true;
                }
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
        if (archivePages.has(view)) archivePages.set(view, 1);
        if (reportPages.has(view)) reportPages.set(view, {});
        if (view === 'records') {
            page = 1;
            document.querySelector('#netflow-export').href =
                'protocols/netflow/controllers/netflow.php?' + filterQuery(filters) + '&export=1';
        }
        updateInterfaceExports();
        if (activeView === view) load();
    }
    forms.forEach((form) => {
        const usesApply = Boolean(form.querySelector('button[type="submit"]'));
        if (!usesApply) form.addEventListener('change', () => applyFilters(form, false));
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            applyFilters(form, false);
        });
        form.addEventListener('reset', () => {
            setTimeout(() => applyFilters(form, true), 0);
        });
    });
    function showReport(panel) {
        const reports = [...panel.querySelectorAll('[data-netflow-report-panel]')];
        activeView = panel.querySelector('[data-netflow-report]')?.value ?? reports[0].dataset.netflowReportPanel;
        for (const report of reports) report.hidden = report.dataset.netflowReportPanel !== activeView;
        feedback.textContent = '';
        load();
    }
    const panels = tabs.map(tab => section.querySelector('#' + tab.getAttribute('aria-controls')));
    tabs.forEach((tab, index) => {
        const panel = panels[index];
        panel.querySelector('[data-netflow-report]')?.addEventListener('change', () => showReport(panel));
        tab.addEventListener('click', () => {
            tabs.forEach((button, i) => {
                button.setAttribute('aria-selected', String(i === index));
                button.tabIndex = i === index ? 0 : -1;
                panels[i].hidden = i !== index;
            });
            showReport(panel);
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
        for (const view of [...reportViews, 'overuse']) {
            section.querySelector('[data-netflow-report-export="' + view + '"]').href =
                'protocols/netflow/controllers/netflow.php?' + filterQuery(applied.get(view)) + '&export=breakdown&group=' + view + (view === 'overuse' ? '' : '&all_matches=1');
        }
        const events = new URLSearchParams(applied.get('anomalies'));
        events.set('id', forms[0].dataset.deviceId);
        section.querySelector('#netflow-anomalies-export').href = 'protocols/netflow/controllers/netflow.php?' + events + '&export=events';
    }
    updateInterfaceExports();
    section.querySelectorAll('[data-archive-direction]').forEach(button => button.addEventListener('click', () => {
        const current = archivePages.get(activeView);
        if (current === undefined) return;
        archivePages.set(activeView, current + Number(button.dataset.archiveDirection));
        load();
    }));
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
