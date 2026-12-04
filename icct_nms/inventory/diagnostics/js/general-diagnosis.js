(() => {
    'use strict';
    const form = document.getElementById('general-diagnosis-form');
    if (!form) return;
    const status = document.getElementById('general-diagnosis-status');
    const results = document.getElementById('general-diagnosis-results');
    const list = results.querySelector('[data-diagnosis-results]');
    const labels = JSON.parse(document.getElementById('general-diagnosis-labels').textContent);
    const endpoint = new URL(form.getAttribute('action'), document.baseURI);
    const fields = form.querySelector('fieldset');
    let running = false;
    const picker = document.getElementById('diagnosis-add-protocol');
    const protocols = form.querySelector('[data-diagnosis-protocols]');
    // Reuse Add Device fields, with explicit add/remove controls for this ad hoc form.
    protocols.querySelector('.diagnostics-settings').classList.remove('diagnostics-settings');
    protocols.querySelector(':scope > .field-label').remove();
    const rows = [...protocols.querySelectorAll('.diagnostic-row')];
    rows.forEach((row, index) => {
        const primary = row.querySelector('.diagnostic-primary');
        const caption = primary.textContent.trim();
        const option = new Option(caption, String(index));
        picker.add(option);
        const selectedInput = primary.querySelector('input');
        selectedInput.hidden = true;
        const title = document.createElement('div');
        title.className = 'diagnostic-primary';
        title.textContent = caption;
        title.append(selectedInput);
        primary.replaceWith(title);
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'button diagnosis-remove';
        remove.textContent = 'Remove';
        remove.setAttribute('aria-label', `Remove ${caption}`);
        row.append(remove);
        const setActive = active => {
            row.hidden = !active;
            row.querySelectorAll('input').forEach(input => {
                input.disabled = !active;
                if (input.type === 'checkbox') input.checked = false;
            });
            if (active) row.querySelector('input[name="diagnostic_tools[]"]').checked = true;
            option.disabled = active;
            protocols.hidden = rows.every(item => item.hidden);
        };
        setActive(false);
        remove.addEventListener('click', () => { setActive(false); picker.focus(); });
        row.addEventListener('input', event => {
            if (event.target.name !== 'bandwidth_seconds') return;
            // iPerf and Netperf share the same duration in the collector profile.
            protocols.querySelectorAll('input[name="bandwidth_seconds"]').forEach(input => {
                input.value = event.target.value;
            });
        });
        row.activate = () => setActive(true);
    });
    picker.addEventListener('change', () => {
        if (picker.value === '') return;
        const row = rows[Number(picker.value)];
        row.activate();
        picker.value = '';
        row.querySelector('input:not([hidden]), button').focus();
    });
    const request = async (url, options = {}) => {
        const response = await fetch(url, {
            credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(15000), ...options,
        });
        const data = await response.json().catch(() => null);
        if (!response.ok || !data?.ok) throw new Error(data?.error || 'Unable to read the diagnostic response. Reload the page and try again.');
        return data;
    };
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (running || !form.reportValidity()) return;
        const snapshot = new FormData(form);
        const methods = [...new Set(snapshot.getAll('diagnostic_tools[]'))];
        if (!methods.length) {
            status.textContent = 'Select at least one diagnostic method.';
            return;
        }
        running = true;
        fields.disabled = true;
        list.replaceChildren();
        results.hidden = false;
        let failures = 0;
        try {
            // Submit one method only after the previous job finishes; never retry a submission.
            for (const [index, tool] of methods.entries()) {
                const card = document.createElement('article');
                card.className = 'general-diagnosis-result';
                const heading = document.createElement('h3');
                heading.textContent = `${labels[tool]} · ${snapshot.get('address').trim()}`;
                const progress = document.createElement('p');
                progress.textContent = 'Submitting…';
                card.append(heading, progress);
                list.append(card);
                status.textContent = `Running ${index + 1} of ${methods.length}: ${labels[tool]}`;
                const discovery = tool.startsWith('discovery_');
                const payload = new FormData();
                for (const [name, value] of snapshot) {
                    if (name !== 'diagnostic_tools[]' || !String(value).startsWith('discovery_')) payload.append(name, value);
                }
                payload.set('action', discovery ? 'discovery' : 'queue');
                payload.set('tool', tool);
                let job;
                try {
                    job = await request(endpoint, {method: 'POST', body: payload});
                    const started = Date.now();
                    while (['queued', 'running'].includes(job.status)) {
                        progress.textContent = job.status === 'queued' ? 'Waiting for collector…' : 'Running…';
                        if (Date.now() - started > 150000) throw new Error('The collector has not returned a result. Check the collector before starting another diagnosis.');
                        await new Promise(resolve => setTimeout(resolve, 1000));
                        const url = new URL(endpoint);
                        url.searchParams.set('action', 'status');
                        url.searchParams.set('job_id', job.job_id);
                        job = await request(url);
                    }
                } catch (error) {
                    progress.textContent = error.message;
                    if (!discovery) throw error;
                    failures++;
                    continue;
                }
                if (job.status !== 'complete') failures++;
                progress.textContent = job.status === 'complete' ? 'Complete' : `Result: ${job.status}`;
                const reading = document.createElement('div');
                reading.className = 'diagnostic-reading';
                const tabs = document.createElement('div');
                tabs.className = 'device-view-tabs diagnostic-reading-tabs';
                tabs.setAttribute('role', 'tablist');
                tabs.setAttribute('aria-label', `${labels[tool]} result`);
                reading.append(tabs);
                const readingId = `general-diagnosis-result-${index}`;
                for (const [key, caption] of [['summary', 'Summary'], ['raw', 'Raw data']]) {
                    const selected = key === (job.status === 'complete' ? 'summary' : 'raw');
                    const tab = document.createElement('button');
                    tab.type = 'button';
                    tab.id = `${readingId}-${key}-tab`;
                    tab.textContent = caption;
                    tab.setAttribute('role', 'tab');
                    tab.setAttribute('aria-selected', String(selected));
                    tab.setAttribute('aria-controls', `${readingId}-${key}`);
                    tab.tabIndex = selected ? 0 : -1;
                    tabs.append(tab);
                    const panel = document.createElement('div');
                    panel.id = `${readingId}-${key}`;
                    panel.className = 'diagnostic-reading-panel';
                    panel.setAttribute('role', 'tabpanel');
                    panel.setAttribute('aria-labelledby', tab.id);
                    panel.tabIndex = 0;
                    panel.hidden = !selected;
                    if (key === 'summary') {
                        // Same-origin server template escapes every diagnostic value.
                        panel.innerHTML = job.summary_html || '<p>No summary was returned.</p>';
                    } else {
                        const output = document.createElement('pre');
                        output.className = 'device-record-output';
                        output.tabIndex = 0;
                        output.setAttribute('aria-label', 'Raw diagnostic output');
                        output.textContent = job.output || 'No output was returned.';
                        panel.append(output);
                    }
                    reading.append(panel);
                }
                card.append(reading);
                // Reuse the Records view's click and keyboard navigation behavior.
                initDiagnosticReadingTabs(reading);
            }
            status.textContent = failures ? `Diagnosis finished. ${failures} of ${methods.length} tests did not complete successfully; see results.` : `Diagnosis complete. ${methods.length} ${methods.length === 1 ? 'test' : 'tests'} finished successfully.`;
        } catch (error) {
            status.textContent = `${error.message} Remaining tests were not submitted.`;
        } finally {
            fields.disabled = false;
            running = false;
        }
    });
})();
