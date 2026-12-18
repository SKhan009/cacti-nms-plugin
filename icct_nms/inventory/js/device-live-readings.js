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
    let rows = [], lastReadingsRefresh = 0;
    let pollSeconds = Number(readingsPanel?.dataset.pollSeconds) || 60;
    const make = (tag, value, cls) => {
        const el = document.createElement(tag);
        if (value !== undefined) el.textContent = display(value);
        if (cls) el.className = cls;
        return el;
    };
    const timeText = epoch => Number(epoch) > 0 ? new Date(Number(epoch) * 1000).toLocaleString() : '—';
    const rowCategory = row => row.category || row.source || 'Other';
    function badge(text, status) {
        const el = make('span', text, 'reading-tag');
        el.dataset.status = status;
        return el;
    }
    // RRD averages and raw SNMP values are different measurements (especially
    // for COUNTER/DERIVE data sources). Use a verified raw sample as the OID
    // reading only when RRD has no fresh value, and keep graph alarm states
    // separate; the server already validates the raw sample's identity and age.
    const usesRawSample = row => row.status !== 'Fresh' && row.status !== 'Disabled' &&
        row.raw_value !== null && row.raw_value !== undefined && row.raw_value !== '' && Number(row.raw_time) > 0;
    const readingStatus = row => usesRawSample(row) ? 'Fresh' : (row.status || 'Other');
    const ruleMatched = rule => rule.enabled && rule.state && !['Normal', 'Unknown', 'Disabled'].includes(rule.state);
    function renderTable() {
        if (!table || !readingsPanel) return;
        const phrase = (search?.value || '').trim().toLowerCase();
        const shown = rows.filter(row => (!category?.value || rowCategory(row) === category.value || (row.configurations || []).some(c => (c.query || 'Graph templates') === category.value)) &&
            (!filter?.value || readingStatus(row) === filter.value) &&
            (!phrase || [row.name, row.oid, row.instance, rowCategory(row),
                ...(row.configurations || []).map(c => c.graph_name + ' ' + c.metric + ' ' + c.template),
                ...(row.rules || []).map(rule => rule.name)].join(' ').toLowerCase().includes(phrase)));
        const fragment = document.createDocumentFragment();
        for (const row of shown) {
            const tr = make('tr');
            const name = make('td');
            name.append(make('strong', row.name), make('small', rowCategory(row) + (row.instance ? ' · Index ' + row.instance : '')));
            const oid = make('td');
            oid.append(make('code', row.oid));
            const raw = usesRawSample(row);
            const value = make('td');
            value.append(make('span', raw ? row.raw_value : row.reading, 'reading-value'));
            if (raw) value.append(make('small', 'Raw SNMP sample'));
            if (row.reason) value.title = row.reason;
            const state = make('td');
            state.append(badge(readingStatus(row), readingStatus(row)));
            if (raw) state.append(make('small', 'RRD: ' + (row.status || 'No data')));
            const alarm = make('td');
            const rules = row.rules || [];
            if (!rules.length) {
                alarm.textContent = 'No alarm rule';
            } else {
                alarm.append(make('small', rules.filter(rule => rule.enabled).length + ' / ' + rules.length + ' enabled', 'reading-rule-count'));
                const list = make('ul', undefined, 'reading-rules');
                for (const rule of rules) {
                    const item = make('li');
                    item.append(make('span', rule.name || 'Alarm'));
                    const label = !rule.enabled ? 'Disabled' : ruleMatched(rule) ? 'Matched · ' + rule.state :
                        'Enabled · ' + (rule.state || 'Unknown');
                    item.append(make('small', label, ruleMatched(rule) ? 'reading-rule-matched' : ''));
                    list.append(item);
                }
                alarm.append(list);
            }
            // Raw OID units are not necessarily graph units (rates, CDEFs or
            // scaled sensors); never attribute those units to a raw fallback.
            tr.append(oid, name, value, make('td', raw ? (row.units === 'State' ? 'State (raw)' : 'Raw SNMP') : row.units),
                state, make('td', timeText(raw ? row.raw_time : row.sample_time)), alarm);
            fragment.append(tr);
        }
        if (!shown.length) {
            const tr = make('tr'), td = make('td', rows.length ? 'No OIDs match these filters.' : 'No resolved numeric OIDs for this device. Check its configured Cacti graphs and data queries.');
            td.colSpan = 7; tr.append(td); fragment.append(tr);
        }
        table.replaceChildren(fragment);
    }
    function renderRows(next, seconds) {
        if (!table || !readingsPanel) return;
        // The server merges configured measurements by canonical numeric OID.
        // Exclude diagnostics and non-SNMP sources; never invent an OID for a data source.
        rows = next.filter(row => typeof row.oid === 'string' && /^\.?[0-9]+(?:\.[0-9]+)+$/.test(row.oid));
        if (Number(seconds) > 0) pollSeconds = Number(seconds);
        const categories = [...new Set(rows.flatMap(row => [rowCategory(row), ...(row.configurations || []).map(c => c.query || 'Graph templates')]))].sort();
        const oldCategory = category.value;
        category.replaceChildren(new Option('All categories', ''), ...categories.map(c => new Option(c, c)));
        category.value = categories.includes(oldCategory) ? oldCategory : '';
        renderTable();
        const status = document.querySelector('#device-live-readings-status');
        if (status) status.textContent = 'Readings refreshed at ' + new Date().toLocaleTimeString() + '. Refresh interval: ' + pollSeconds + ' seconds (Cacti poller). Individual data sources may have longer intervals.';
        lastReadingsRefresh = Date.now();
    }
    if (readingsPanel) {
        for (const el of [search, category, filter]) el.addEventListener(el === search ? 'input' : 'change', renderTable);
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

