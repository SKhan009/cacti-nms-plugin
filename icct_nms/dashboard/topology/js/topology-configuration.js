(() => {
    'use strict';
    if (document.querySelector('[data-live-discovery]'))
        setInterval(() => {
            if (!document.hidden) location.reload();
        }, window.icctRefreshMs);
    document.querySelectorAll('[data-interface-picker]').forEach((select) => {
        const end = select.dataset.interfacePicker;
        const device = document.getElementById(end);
        const identity = select.form.elements[end + '_identity'];
        const label = select.form.elements[end + '_label'];
        const describe = (message) => {
            select.title = message;
            select.setAttribute('aria-description', message);
            const feedback = document.querySelector('[data-interface-message="' + end + '"]');
            if (feedback) feedback.textContent = message;
        };
        let request = 0;
        let loadedDevice = select.dataset.interfaceDevice || '';
        let pending;
        const updateIdentity = () => {
            if (label) {
                label.hidden = label.disabled = select.value !== 'manual';
                label.required = !label.disabled;
            }
            const selected = select.selectedOptions[0];
            // A disabled stale option must be explicitly replaced, not silently
            // converted to an unmapped endpoint by the browser.
            if (selected?.disabled && select.value) {
                select.setCustomValidity('Select an available interface or leave it explicitly unmapped.');
                return;
            }
            identity.value = selected?.dataset.identity || '';
            if (select.getAttribute?.('aria-busy') !== 'true') select.setCustomValidity('');
        };
        select.addEventListener('change', updateIdentity);
        const load = async () => {
            const id = device.value;
            // Browsers may restore devices after navigation without firing change.
            // Re-selecting the same device must not discard an existing mapping.
            if (id === loadedDevice) return;
            loadedDevice = id;
            const current = ++request;
            pending?.abort();
            pending = new AbortController();
            const controller = pending;
            select.replaceChildren(new Option('Interface not mapped', '0'));
            if (label) {
                label.value = '';
                if (id) select.append(new Option('Enter port name', 'manual'));
            }
            updateIdentity();
            select.setCustomValidity(id ? 'Wait for discovered interfaces to load.' : '');
            describe(id ? 'Loading discovered interfaces…' : 'Select a device first.');
            select.removeAttribute('aria-busy');
            if (!id) return;
            select.setAttribute('aria-busy', 'true');
            const timeout = setTimeout(() => controller.abort(), 15000);
            try {
                const url = new URL(location.href);
                url.search = '';
                url.searchParams.set('interface_device', id);
                const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store', signal: controller.signal });
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (!Array.isArray(data.interfaces)) throw new Error();
                if (current !== request || device.value !== id) return;
                for (const port of data.interfaces) {
                    const option = new Option(port.name + ' · ifIndex ' + port.index +
                        (port.alias ? ' · ' + port.alias : '') + (port.inventory ? ' · Inventory' : ''), String(port.index));
                    option.dataset.identity = port.identity;
                    select.append(option);
                }
                if (!data.interfaces.length) {
                    const status = new Option(data.message || 'No collected interfaces available', '');
                    status.disabled = true;
                    select.append(status);
                    loadedDevice = null; // Allow selecting the device again after collection completes.
                }
                describe(data.message || '');
                select.setCustomValidity('');
            } catch {
                if (current !== request) return;
                loadedDevice = null;
                const status = new Option('Interfaces unavailable — select the device again to retry', '');
                status.disabled = true;
                select.append(status);
                describe(status.textContent);
                // Keep the explicit unmapped choice available; never reuse another device’s port.
                select.setCustomValidity('');
            } finally {
                clearTimeout(timeout);
                if (current === request) select.removeAttribute('aria-busy');
            }
        };
        device.addEventListener('input', load);
        device.addEventListener('change', load);
        // Synchronize restored port choices with their hidden identity before submit.
        select.addEventListener('input', updateIdentity);
        select.addEventListener('invalid', () => describe(select.validationMessage || 'Select an available interface.'));
        select.form.addEventListener('submit', updateIdentity);
        window.addEventListener('pageshow', () => { load(); updateIdentity(); });
        load();
        updateIdentity();
    });
    document.querySelectorAll('.connection-device-select').forEach((select) => {
        const picker = document.createElement('div');
        picker.className = 'connection-picker';
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'connection-picker-toggle';
        toggle.setAttribute('aria-expanded', 'false');
        const label =
            select.id === 'source'
                ? 'Source Device'
                : select.id === 'target'
                  ? 'Target Device'
                  : 'Discovery Device';
        toggle.setAttribute('aria-label', label);
        const panel = document.createElement('div');
        panel.className = 'connection-picker-panel';
        panel.hidden = true;
        panel.id = select.id + 'Options';
        toggle.setAttribute('aria-controls', panel.id);
        const search = document.createElement('input');
        search.type = 'search';
        search.placeholder = 'Search device name or address';
        search.setAttribute(
            'aria-label',
            'Search ' +
                (select.id === 'source'
                    ? 'source'
                    : select.id === 'target'
                      ? 'target'
                      : 'discovery') +
                ' devices',
        );
        const list = document.createElement('div');
        list.className = 'connection-picker-options';
        const empty = document.createElement('p');
        empty.textContent = 'No matching devices.';
        empty.hidden = true;
        const close = () => {
            panel.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
        };
        const choices = [...select.options].map((option) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent =
                option.textContent + (option.dataset.address ? ' — ' + option.dataset.address : '');
            button.dataset.search = button.textContent.toLowerCase();
            button.addEventListener('click', () => {
                select.value = option.value;
                select.dispatchEvent(new Event('change', { bubbles: true }));
                close();
                toggle.focus();
            });
            list.append(button);
            return button;
        });
        const filter = () => {
            let count = 0;
            choices.forEach((button) => {
                button.hidden = !button.dataset.search.includes(search.value.trim().toLowerCase());
                if (!button.hidden) count++;
            });
            empty.hidden = count > 0;
        };
        const update = () => {
            toggle.textContent = select.selectedOptions[0]?.textContent || 'Select device';
        };
        toggle.addEventListener('click', () => {
            const opening = panel.hidden;
            close();
            if (opening) {
                panel.hidden = false;
                toggle.setAttribute('aria-expanded', 'true');
                search.value = '';
                filter();
                search.focus();
            }
        });
        search.addEventListener('input', filter);
        picker.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                close();
                toggle.focus();
            }
        });
        document.addEventListener('click', (event) => {
            if (!picker.contains(event.target)) close();
        });
        select.addEventListener('change', update);
        select.addEventListener('invalid', () => {
            toggle.focus();
        });
        select.classList.add('sr-only');
        select.tabIndex = -1;
        select.setAttribute('aria-hidden', 'true');
        select.insertAdjacentElement('afterend', picker);
        panel.append(search, list, empty);
        picker.append(toggle, panel);
        update();
    });
    const connectionSearch = document.querySelector('#connectionSearch'),
        origin = document.querySelector('#connectionOrigin');
    if (connectionSearch) {
        const rows = [...document.querySelectorAll('#connectionResults tr[data-origin]')],
            size = document.querySelector('#connectionSize'),
            pageSelect = document.querySelector('#connectionPageNumber'),
            previous = document.querySelector('#connectionPrevious'),
            next = document.querySelector('#connectionNext');
        let page = 1,
            filtered = [];
        const render = () => {
            const limit = Number(size.value),
                pages = Math.max(1, Math.ceil(filtered.length / limit));
            page = Math.max(1, Math.min(page, pages));
            rows.forEach((row) => (row.hidden = true));
            filtered.slice((page - 1) * limit, page * limit).forEach((row) => (row.hidden = false));
            document.querySelector('#connectionEmpty').hidden = filtered.length > 0;
            document.querySelector('#connectionRange').textContent =
                (filtered.length
                    ? `${(page - 1) * limit + 1}–${Math.min(page * limit, filtered.length)}`
                    : '0') + ` of ${filtered.length} results`;
            pageSelect.replaceChildren(
                ...Array.from(
                    { length: pages },
                    (_, i) => new Option(String(i + 1), String(i + 1), false, i + 1 === page),
                ),
            );
            document.querySelector('#connectionPageCount').textContent = `of ${pages} pages`;
            previous.disabled = page === 1;
            next.disabled = page === pages;
        };
        const filter = () => {
            page = 1;
            filtered = rows.filter(
                (row) =>
                    (!origin.value || row.dataset.origin === origin.value) &&
                    row.textContent
                        .toLowerCase()
                        .includes(connectionSearch.value.trim().toLowerCase()),
            );
            render();
        };
        connectionSearch.addEventListener('input', filter);
        origin.addEventListener('change', filter);
        size.addEventListener('change', filter);
        previous.addEventListener('click', () => {
            page--;
            render();
        });
        next.addEventListener('click', () => {
            page++;
            render();
        });
        pageSelect.addEventListener('change', () => {
            page = Number(pageSelect.value);
            render();
        });
        filter();
        const deviceMatch = location.hash.match(/^#(?:connection|discovery)-device-(\d+)$/);
        if (deviceMatch) {
            const reporter = rows.find((row) => row.dataset.reporterId === deviceMatch[1]);
            if (reporter) {
                connectionSearch.value = reporter.cells[0].firstElementChild.textContent.trim();
                filter();
                document.querySelector('#connectionResults').scrollIntoView({ block: 'start' });
            }
        }
    }

    const editor = document.querySelector('#networkEditor');
    if (editor) {
        const schedule = document.querySelector('#network_sched_type'),
            ping = document.querySelector('#network_ping_method'),
            notify = document.querySelector('#network_notification_enabled');
        const type = editor.querySelector('#network-onboard-type');
        const choices = editor.querySelectorAll('input[data-type-protocol]');
        // Keep user choices across background refreshes, but reset them on a type change.
        const excluded = new Set([...choices].filter(c => !c.disabled && !c.checked).map(c => c.value));
        for (const choice of choices) {
            choice.addEventListener('change', () => {
                if (choice.checked) excluded.delete(choice.value);
                else excluded.add(choice.value);
            });
        }
        function selectTypeProtocols() {
            const inherited = new Set(JSON.parse(type.selectedOptions[0]?.dataset.protocols || '[]'));
            const configured = new Set(JSON.parse(type.selectedOptions[0]?.dataset.configuredProtocols || '[]'));
            for (const choice of choices) {
                choice.disabled = !inherited.has(choice.value);
                choice.checked = !choice.disabled && !excluded.has(choice.value);
                const row = choice.closest('label');
                row.hidden = !configured.has(choice.value) && choice.disabled;
                const origin = row.querySelector('.from-type');
                origin.textContent = !choice.disabled ? 'Device type' : 'Disabled in device type';
                origin.style.display = 'inline-block';
                choice.setAttribute('aria-description', !choice.disabled
                    ? 'Enabled by the selected device type.'
                    : 'Disabled in the selected device type.');
            }
        }
        let refreshingTypeStates = false;
        async function refreshTypeProtocols() {
            if (refreshingTypeStates || document.hidden) return;
            refreshingTypeStates = true;
            const status = editor.querySelector('#network-type-state-status');
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 10000);
            try {
                const url = new URL(location.href);
                url.search = '?tab=networks&type_protocol_states=1';
                url.hash = '';
                const response = await fetch(url, {
                    headers: { Accept: 'application/json' }, cache: 'no-store',
                    credentials: 'same-origin', signal: controller.signal,
                });
                if (!response.ok) throw new Error();
                const payload = await response.json();
                if (!payload.types || typeof payload.types !== 'object') throw new Error();
                for (const option of type.options) {
                    if (!option.value) continue;
                    const state = payload.types[option.value];
                    if (!state || !Array.isArray(state.protocols) || !Array.isArray(state.configured)) continue;
                    option.dataset.protocols = JSON.stringify(state.protocols);
                    option.dataset.configuredProtocols = JSON.stringify(state.configured);
                }
                status.hidden = true;
                selectTypeProtocols();
            } catch (_) {
                status.textContent = 'Could not refresh device type protocols. Reload to check the latest saved settings.';
                status.hidden = false;
            } finally {
                clearTimeout(timeout);
                refreshingTypeStates = false;
            }
        }
        type.addEventListener('change', () => { excluded.clear(); selectTypeProtocols(); refreshTypeProtocols(); });
        window.addEventListener('focus', refreshTypeProtocols);
        window.addEventListener('pageshow', refreshTypeProtocols);
        document.addEventListener('visibilitychange', refreshTypeProtocols);
        selectTypeProtocols();
        refreshTypeProtocols();
        function visibility() {
            editor
                .querySelectorAll('[data-network-schedules]')
                .forEach(
                    (field) =>
                        (field.hidden = !field.dataset.networkSchedules
                            .split(',')
                            .includes(schedule.value)),
                );
            editor
                .querySelectorAll('[data-network-ping]')
                .forEach(
                    (field) =>
                        (field.hidden = !field.dataset.networkPing.split(',').includes(ping.value)),
                );
            editor
                .querySelectorAll('[data-network-notification]')
                .forEach((field) => (field.hidden = !notify.checked));
        }
        [schedule, ping, notify].forEach((input) => input.addEventListener('change', visibility));
        visibility();
    }
    const search = document.querySelector('#discoveredSearch');
    if (!search) return;
    const protocolFilter = document.querySelector('#discoveredProtocol'),
        statusFilter = document.querySelector('#discoveredStatus'),
        network = document.querySelector('#discoveredNetwork'),
        size = document.querySelector('#discoveredSize'),
        previous = document.querySelector('#discoveredPrevious'),
        next = document.querySelector('#discoveredNext'),
        pageNumber = document.querySelector('#discoveredPageNumber'),
        rows = [...document.querySelectorAll('#discoveredTable tbody tr[data-network]')];
    const statuses = new Map(rows.map(row => [
        row, Array.from(row.querySelectorAll('.device-status'), badge => badge.textContent.trim()),
    ]));
    const addDevice = document.querySelector('#manual-device-add');
    const selectAll = document.querySelector('#discoveredSelectAll');
    const selectedCount = document.querySelector('#discoveredSelected');
    const choices = document.querySelectorAll('input[form="manual-device-form"]');
    const eligibleChoices = () => Array.from(choices).filter(choice =>
        !choice.disabled && !choice.closest('tr').hidden);
    function updateSelection() {
        const eligible = eligibleChoices();
        const selected = eligible.filter(choice => choice.checked);
        if (selectAll) {
            selectAll.disabled = eligible.length === 0;
            selectAll.checked = eligible.length > 0 && selected.length === eligible.length;
            selectAll.indeterminate = selected.length > 0 && selected.length < eligible.length;
        }
        if (selectedCount) selectedCount.textContent = `${selected.length} selected · ${eligible.length} eligible on this page`;
        if (addDevice) {
            addDevice.disabled = selected.length === 0;
            addDevice.textContent = selected.length > 1 ? `Review Devices (${selected.length})` : 'Add Device';
        }
    }
    for (const choice of choices) choice.addEventListener('change', updateSelection);
    selectAll?.addEventListener('change', () => {
        eligibleChoices().forEach(choice => { choice.checked = selectAll.checked; });
        updateSelection();
    });
    let page = 1,
        filtered = [];
    function render() {
        const limit = [10, 25, 50, 100].includes(Number(size.value)) ? Number(size.value) : 10,
            pages = Math.max(1, Math.ceil(filtered.length / limit));
        page = Math.max(1, Math.min(page, pages));
        rows.forEach((row) => (row.hidden = true));
        filtered.slice((page - 1) * limit, page * limit).forEach((row) => (row.hidden = false));
        for (const choice of choices) {
            if (choice.closest('tr').hidden) choice.checked = false;
        }
        updateSelection();
        document.querySelector('#discoveredCount').textContent =
            (filtered.length
                ? `${(page - 1) * limit + 1}–${Math.min(page * limit, filtered.length)}`
                : '0') + ` of ${filtered.length} results`;
        document.querySelector('#discoveredRange').textContent =
            document.querySelector('#discoveredCount').textContent;
        pageNumber.replaceChildren(
            ...Array.from(
                { length: pages },
                (_, i) => new Option(String(i + 1), String(i + 1), false, i + 1 === page),
            ),
        );
        document.querySelector('#discoveredPage').textContent = `of ${pages} pages`;
        document.querySelector('#discoveredEmpty').hidden = filtered.length > 0;
        pageNumber.closest('.page-controls').hidden = pages <= 1;
        document.querySelector('.discovered-list').scrollTop = 0;
        previous.disabled = page === 1;
        next.disabled = page === pages;
    }
    function filter() {
        page = 1;
        const protocols = protocolFilter.value.split('|');
        filtered = rows.filter(
            (row) =>
                (!protocolFilter.value || row.dataset.protocols.split('|').some(protocol => protocols.includes(protocol))) &&
                (!statusFilter.value || statuses.get(row).includes(statusFilter.value)) &&
                (!network.value || (row.dataset.networks || row.dataset.network).split('|').includes(network.value)) &&
                row.textContent.toLowerCase().includes(search.value.trim().toLowerCase()),
        );
        render();
    }
    search.addEventListener('input', filter);
    [protocolFilter, statusFilter, network, size].forEach((control) => control.addEventListener('change', filter));
    previous.addEventListener('click', () => {
        page--;
        render();
    });
    next.addEventListener('click', () => {
        page++;
        render();
    });
    pageNumber.addEventListener('change', () => {
        page = Number(pageNumber.value);
        render();
    });
    filter();
})();
