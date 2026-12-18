(() => {
    'use strict';
    const details = document.querySelector('#view-details');
    const table = document.querySelector('#device-live-readings');
    const ntpPanel = document.querySelector('#view-ntp');
    const ntpOverview = ntpPanel?.querySelector('[data-ntp-overview]');
    const graphPanel = document.querySelector('#view-graphs');
    const hasNtpGraphs = !!graphPanel?.querySelector('[data-ntp-graph]');
    if (!details && !table && !ntpPanel && !hasNtpGraphs) return;
    const deviceId = new URLSearchParams(location.search).get('id');
    if (!deviceId) return;
    let busy = false;
    let graphAttempt = null;
    const active = () => !document.hidden &&
        ((details && !details.hidden) || (table && !document.querySelector('#view-fcaps').hidden) ||
            (ntpPanel && !ntpPanel.hidden &&
                (ntpOverview || ntpPanel.querySelector('#ntp-history-results'))) ||
            (hasNtpGraphs && !graphPanel.hidden));
    const display = (value) => value === null || value === undefined || value === '' ? '—' : String(value);
    const readingsPanel = document.querySelector('#device-readings-panel');
    const search = readingsPanel?.querySelector('#device-reading-search');
    const category = readingsPanel?.querySelector('#device-reading-category');
    const filter = readingsPanel?.querySelector('#device-reading-status-filter');
    const showOid = readingsPanel?.querySelector('#device-reading-oid');
    const detail = readingsPanel?.querySelector('#device-reading-detail');
    let rows = [], selectedKey = null, lastGraphSignature = '', lastReadingsRefresh = 0;
    let pollSeconds = Number(readingsPanel?.dataset.pollSeconds) || 60;
    const make = (tag, value, cls) => {
        const el = document.createElement(tag);
        if (value !== undefined) el.textContent = display(value);
        if (cls) el.className = cls;
        return el;
    };
    const timeText = epoch => Number(epoch) > 0 ? new Date(Number(epoch) * 1000).toLocaleString() : '—';
    const rowCategory = row => row.category || row.source || 'Other';
    const rowKey = row => row.key || row.source + ':' + row.name;
    function badge(text, status) {
        const el = make('span', text, 'reading-tag');
        el.dataset.status = status;
        return el;
    }
    function renderDetail(row) {
        if (!detail) return;
        if (!row) { detail.hidden = true; detail.replaceChildren(); lastGraphSignature = ''; return; }
        const graphSignature = [row.key, row.graph_image, row.sample_time].join(':');
        const oldImage = graphSignature === lastGraphSignature ? detail.querySelector('img') : null;
        detail.hidden = false;
        const heading = make('header');
        const close = make('button', 'Close', 'button');
        close.type = 'button';
        close.addEventListener('click', () => { selectedKey = null; renderTable(); });
        heading.append(make('h3', row.name), close);
        const fields = make('dl');
        for (const [label, value] of [
            ['Current reading (RRD for graphs)', display(row.reading) + (row.units && row.units !== '—' ? ' ' + row.units : '')],
            ['Raw SNMP sample', row.raw_value === null || row.raw_value === undefined ? 'Not available' : row.raw_value],
            ['Raw sample time', timeText(row.raw_time)],
            ['Numeric OID', row.oid || 'Not available / non-SNMP data source'],
            ['Instance', row.instance || 'Scalar or unindexed'],
            ['Effective polling interval', row.interval ? row.interval + ' seconds' : '—'],
            ['Last RRD sample', timeText(row.sample_time)],
            ['Data status', (row.status || 'Other') + (row.reason ? ' · ' + row.reason : '')],
        ]) fields.append(make('dt', label), make('dd', value));
        detail.replaceChildren(heading, fields);
        if (row.graph_url && row.graph_image) {
            const anchor = make('a', 'Open full Cacti graph');
            anchor.href = row.graph_url;
            anchor.target = '_blank'; anchor.rel = 'noopener';
            const image = oldImage || make('img');
            if (!oldImage) {
                const url = new URL(row.graph_image, location.origin);
                url.searchParams.set('reading_sample', row.sample_time || 0);
                image.src = url.href;
                image.alt = 'Historical Cacti graph for ' + row.name;
                image.loading = 'lazy';
            }
            detail.append(make('h4', 'Historical graph'), anchor, image);
        }
        lastGraphSignature = graphSignature;
        detail.append(make('h4', 'Cacti configuration'));
        if (!row.configurations?.length) detail.append(make('p', 'No associated Cacti graph.'));
        for (const item of row.configurations || []) {
            const config = make('dl');
            for (const [label, value] of [
                ['Graph', item.graph_name], ['Graph template', item.template], ['Data query', item.query || 'Not indexed'],
                ['Index', item.instance], ['Data source', item.data_source + ' (#' + item.local_data_id + ')'],
                ['Data source item', item.metric], ['Data input method', item.input], ['Graph axis label', item.graph_units],
                ['Polling interval', item.interval + ' seconds'], ['RRD reading', item.reading + ' · ' + item.status],
            ]) config.append(make('dt', label), make('dd', value));
            detail.append(config);
        }
        detail.append(make('h4', 'Associated alarm rules'));
        if (!row.rules?.length) detail.append(make('p', 'No alarm configured for this measurement.'));
        for (const rule of row.rules || []) {
            const line = make('p');
            line.append(make('strong', rule.name), document.createTextNode(' · ' + rule.condition + ' ' + rule.threshold + ' ' + rule.units + ' · '));
            line.append(badge(rule.enabled ? rule.state : 'Disabled', rule.enabled && !['Normal','Unknown','Disabled'].includes(rule.state) ? 'Alarm' : rule.state));
            detail.append(line);
        }
    }
    function renderTable() {
        if (!table || !readingsPanel) return;
        const phrase = (search?.value || '').trim().toLowerCase();
        const shown = rows.filter(row => (!category?.value || rowCategory(row) === category.value || (row.configurations || []).some(c => (c.query || 'Graph templates') === category.value)) &&
            (!filter?.value || (row.status || 'Other') === filter.value) &&
            (!phrase || [row.name, row.oid, row.instance, rowCategory(row),
                ...(row.configurations || []).map(c => c.graph_name + ' ' + c.metric + ' ' + c.template)].join(' ').toLowerCase().includes(phrase)));
        const fragment = document.createDocumentFragment();
        for (const row of shown) {
            const tr = make('tr');
            if (rowKey(row) === selectedKey) tr.className = 'reading-selected';
            const name = make('td');
            name.append(make('strong', row.name), make('small', rowCategory(row) + (row.instance ? ' · Index ' + row.instance : '')));
            if (showOid?.checked && row.oid) name.append(make('code', row.oid));
            const value = make('td');
            value.append(make('span', row.reading, 'reading-value'));
            if (row.units && row.units !== '—') value.append(make('small', row.units));
            if (row.raw_value !== null && row.raw_value !== undefined && row.status !== 'Fresh') {
                value.append(make('small', 'Raw SNMP: ' + row.raw_value + ' · ' + timeText(row.raw_time)));
            }
            if (row.reason) value.title = row.reason;
            const state = make('td');
            state.append(badge(row.status || 'Other', row.status || 'Other'));
            const alarm = make('td');
            alarm.textContent = row.rules ? row.rules.filter(r => r.enabled).length + ' / ' + row.rules.length + ' enabled' : display(row.alarm_enabled);
            if (row.alarm_active) alarm.append(make('br'), badge('Matched', 'Alarm'));
            const action = make('td');
            const button = make('button', 'View', 'button');
            button.type = 'button';
            button.setAttribute('aria-label', 'View details for ' + row.name);
            button.addEventListener('click', () => { selectedKey = rowKey(row); renderTable(); detail?.scrollIntoView({block:'nearest'}); });
            action.append(button);
            tr.append(name, value, state, make('td', timeText(row.sample_time)), alarm, action);
            fragment.append(tr);
        }
        if (!shown.length) {
            const tr = make('tr'), td = make('td', rows.length ? 'No measurements match these filters.' : 'No readings configured for this device.');
            td.colSpan = 6; tr.append(td); fragment.append(tr);
        }
        table.replaceChildren(fragment);
        renderDetail(shown.find(row => rowKey(row) === selectedKey));
    }
    function renderRows(next, seconds) {
        if (!table || !readingsPanel) return;
        rows = next;
        if (Number(seconds) > 0) pollSeconds = Number(seconds);
        const categories = [...new Set(rows.flatMap(row => [rowCategory(row), ...(row.configurations || []).map(c => c.query || 'Graph templates')]))].sort();
        const oldCategory = category.value;
        category.replaceChildren(new Option('All categories', ''), ...categories.map(c => new Option(c, c)));
        category.value = categories.includes(oldCategory) ? oldCategory : '';
        const measured = rows.filter(r => r.key);
        const counts = {oids:measured.filter(r => r.oid).length, fresh:measured.filter(r => r.status === 'Fresh').length,
            alarms:measured.filter(r => r.alarm_active).length, missing:measured.filter(r => ['Stale','No data'].includes(r.status)).length};
        for (const el of readingsPanel.querySelectorAll('[data-reading-count]')) el.textContent = counts[el.dataset.readingCount];
        renderTable();
        const status = document.querySelector('#device-live-readings-status');
        if (status) status.textContent = 'Readings refreshed at ' + new Date().toLocaleTimeString() + '. Refresh interval: ' + pollSeconds + ' seconds (Cacti poller). Individual data sources may have longer intervals.';
        lastReadingsRefresh = Date.now();
    }
    if (readingsPanel) {
        for (const el of [search, category, filter, showOid]) el.addEventListener(el === search ? 'input' : 'change', renderTable);
        try {
            const initial = JSON.parse(document.querySelector('#device-reading-data').textContent);
            renderRows(initial.rows || [], initial.poller_seconds);
        } catch (error) { renderRows([], pollSeconds); }
    }
    function renderNtp(ntp) {
        if (!ntpPanel || !ntp) return;
        const status = document.querySelector('#ntp-live-refresh-status');
        if (status) {
            status.hidden = true;
            status.textContent = '';
        }
        const sample = ntp.sample || {};
        for (const field of ntpPanel.querySelectorAll('[data-ntp-summary]')) {
            field.textContent = ntp.summary?.[field.dataset.ntpSummary] || 'Not reported';
        }
        const raw = ntpPanel.querySelector('[data-ntp-raw]');
        if (raw) raw.textContent = JSON.stringify(ntp, null, 2);
        for (const field of ntpPanel.querySelectorAll('[data-ntp-live]')) {
            const key = field.dataset.ntpLive;
            if (key === 'status') {
                field.textContent = ntp.status;
                field.dataset.logStatus = ntp.status;
            } else if (key === 'error') {
                field.textContent = ntp.error || '';
                field.hidden = !ntp.error;
            } else if (key === 'last_success') {
                field.textContent = display(ntp.last_success_display);
            } else if (key === 'last_attempt') {
                field.textContent = display(ntp.last_attempt_display);
            } else if (['measured_host', 'method_used', 'collector'].includes(key)) {
                field.textContent = display(ntp[key]);
            } else if (field.hasAttribute('data-ntp-numeric') || ['offset_ms', 'jitter_ms', 'peer_delay_ms', 'rms_offset_ms', 'root_delay_ms',
                'system_offset_ms', 'frequency_ppm', 'residual_freq_ppm', 'skew_ppm',
                'root_dispersion_ms', 'update_interval_s', 'duration_ms'].includes(key)) {
                const value = ntp.readings?.[key];
                field.textContent = value === null || value === undefined || !Number.isFinite(Number(value))
                    ? '—' : Number(value).toFixed(3);
            } else {
                field.textContent = display(sample[key]);
            }
        }
    }
    function refreshNtpGraphs(ntp) {
        if (!hasNtpGraphs || graphPanel.hidden || document.hidden || !ntp) return;
        const status = graphPanel.querySelector('#ntp-graph-collection-status');
        if (status) {
            status.textContent = ntp.error || '';
            status.hidden = !ntp.error;
        }
        const attempt = String(ntp.attempted_epoch || 0);
        if (graphAttempt === attempt) return;
        graphAttempt = attempt;
        // The shared graph view owns ranges, thumbnails and real-time graphs.
        document.dispatchEvent(new CustomEvent('icct-ntp-graphs-updated'));
    }
    async function refreshNtpHistory(ntp) {
        const history = document.querySelector('#ntp-history-results');
        if (!history || ntpPanel.hidden || !ntp) return;
        const attempted = String(ntp.attempted_epoch || 0);
        if (history.dataset.lastNtpAttempt === attempted) return;
        const response = await fetch(location.href.split('#')[0], {
            credentials: 'same-origin',
            cache: 'no-store', signal: window.icctReadingSignal?.(),
        });
        if (response.redirected || !response.headers.get('content-type')?.includes('text/html')) {
            throw new Error('Unable to refresh NTP history. Reload this page.');
        }
        const next = new DOMParser().parseFromString(await response.text(), 'text/html')
            .querySelector('#ntp-history-results');
        if (!next) throw new Error('Unable to refresh NTP history. Reload this page.');
        if (ntpPanel.hidden) return;
        history.replaceWith(next);
        document.dispatchEvent(new Event('device-readings-replaced'));
        const status = document.querySelector('#ntp-history-refresh-status');
        if (status) status.textContent = 'Observation history updated.';
    }
    async function refresh() {
        if (!active() || busy) return;
        const readingActive = table && !document.querySelector('#view-fcaps').hidden;
        if (readingActive && Date.now() - lastReadingsRefresh < pollSeconds * 1000) return;
        if (readingActive) lastReadingsRefresh = Date.now();
        busy = true;
        try {
            const query = new URLSearchParams({ id: deviceId, fragment: 'live_readings' });
            if (!table || document.querySelector('#view-fcaps').hidden) query.set('scope', 'ntp');
            if (ntpOverview && !ntpPanel.hidden) {
                query.set('scope', 'ntp_overview');
                query.set('ntp_range', ntpOverview.dataset.ntpRange);
            }
            if (details && !details.hidden) query.set('scope', 'details');
            const response = await fetch('inventory/controllers/device.php?' + query, {
                credentials: 'same-origin',
                cache: 'no-store', signal: window.icctReadingSignal?.(),
            });
            if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
                throw new Error('Session expired. Reload and sign in.');
            }
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Unable to refresh readings.');
            const feedback = document.querySelector('#device-live-readings-status');
            if (feedback) feedback.textContent = '';
            if (query.get('scope') === 'details') {
                const snapshot = data.overview;
                for (const field of details.querySelectorAll('[data-device-setting]'))
                    field.textContent = display(snapshot.settings[field.dataset.deviceSetting]);
                for (const field of document.querySelectorAll('[data-device-metric]'))
                    field.textContent = display(snapshot[field.dataset.deviceMetric]);
                const dot = document.querySelector('.device-view-identity .device-status-dot');
                if (dot) {
                    dot.className = 'device-status-dot ' + window.icctStatusClass(snapshot.status);
                    dot.setAttribute('aria-label', snapshot.status);
                }
                const badge = document.querySelector('.device-view-status');
                if (badge) {
                    badge.hidden = snapshot.status === 'Up';
                    badge.textContent = snapshot.status;
                }
                return;
            }
            if (data.rows) renderRows(data.rows, data.poller_seconds);
            renderNtp(data.ntp);
            if (ntpOverview && data.overview) {
                for (const field of ntpOverview.querySelectorAll('[data-ntp-overview-value]')) {
                    field.textContent = data.overview[field.dataset.ntpOverviewValue] ?? '';
                }
                for (const field of ntpOverview.querySelectorAll('[data-ntp-performance]')) {
                    const [metric, statistic] = field.dataset.ntpPerformance.split('.');
                    field.textContent = data.performance?.[metric]?.[statistic] ?? 'Unavailable';
                }
                for (const link of ntpOverview.querySelectorAll('[data-ntp-graph-link]')) {
                    const url = data.performance?.[link.dataset.ntpGraphLink]?.graph_url;
                    if (url) link.href = url;
                }
            }
            refreshNtpGraphs(data.ntp);
            await refreshNtpHistory(data.ntp);
        } catch (error) {
            const status = document.querySelector('#device-live-readings-status');
            if (status) status.textContent = error.message;
            const ntpStatus = document.querySelector('#ntp-live-refresh-status');
            if (ntpStatus) {
                ntpStatus.textContent = error.message;
                ntpStatus.hidden = false;
            }
            const historyStatus = document.querySelector('#ntp-history-refresh-status');
            if (historyStatus) historyStatus.textContent = error.message;
        } finally {
            busy = false;
        }
    }
    window.addEventListener('hashchange', refresh);
    document.addEventListener('visibilitychange', refresh);
    setInterval(() => {
        if (!table || document.querySelector('#view-fcaps').hidden) refresh();
    }, window.icctRefreshMs);
    // The readings tab follows native poller cadence, even when other panels use another refresh interval.
    if (table) setInterval(() => {
        if (!document.querySelector('#view-fcaps').hidden) refresh();
    }, 1000);
})();

