(function () {
    'use strict';
    const dataElement = document.querySelector('#dashboardData');
    if (!dataElement) return;
    const data = JSON.parse(dataElement.textContent);
    function dashboardTime(epoch) {
        const parts = Object.fromEntries(
            new Intl.DateTimeFormat('en-GB', {
                timeZone: 'Asia/Kolkata',
                day: '2-digit', month: '2-digit', year: 'numeric',
                hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
            }).formatToParts(new Date(Number(epoch) * 1000)).map((part) => [part.type, part.value]),
        );
        return `${parts.day}-${parts.month}-${parts.year} ${parts.hour}:${parts.minute}:${parts.second}`;
    }
    let preferences = data.preferences,
        readings = data.readings,
        mode = 'severity',
        saveAgain = false;
    const names = {
            topology: 'Topology',
            image: 'Image View',
            map: 'Map View',
            rack: 'Rack View',
            birds: 'Birds Eye View',
            alarms: 'Alarm Overview',
            ack: 'Ack Overview',
            escalation: 'Escalation Overview',
            frequent: 'Top 10 Frequent Alarms by Count',
            recent: 'Recent Alarms (25)',
            ports: 'Device Interface (Ports) Overview',
            problematic: 'Problematic Devices by Active Alarms Count',
            ntp: 'NTP Overview',
            netflow_talkers: 'NetFlow Top Talkers',
        },
        descriptions = {
            topology: 'Explore device connections in topology, image, map, and rack views.',
            image: 'Monitor devices through a visual, image-based representation.',
            map: 'Locate and monitor sites on a geographical map.',
            rack: 'Monitor rack-mounted devices and their physical positions.',
            birds: 'Locate and monitor sites on a radar map.',
            alarms: 'See active alarms across severity levels.',
            ack: 'Compare acknowledged and unacknowledged alarms.',
            escalation: 'Track escalated and pending alarms.',
            frequent: 'See the alarms occurring most often.',
            recent: 'Review the latest 25 alarms.',
            ports: 'Monitor device interface and port status.',
            problematic: 'Find devices with the most active alarms.',
            ntp: 'Monitor NTP synchronization and offset.',
            netflow_talkers: 'See devices generating the most network traffic.',
        },
        createDescriptions = {
            topology: 'Helps you visualize network connections and relationships between devices.',
            image: 'Helps you monitor devices through a visual, image-based representation.',
            map: 'Helps you locate and monitor other ICCT sites on a geographical map.',
            rack: 'Helps you monitor rack-mounted devices and their physical positions within a rack.',
            birds: 'Helps you locate and monitor other ICCT sites on a radar map relative to your site.',
            alarms: 'Helps you view the total number of active alarms across all severity levels.',
            ack: 'Helps you view the total number of acknowledged and unacknowledged alarms.',
            escalation: 'Helps you view escalated and pending alarms.',
        },
        colors = icctSeverityColors,
        palette = [
            '#7086fd',
            '#6ed195',
            '#ffad4d',
            '#05dbfa',
            '#9989fc',
            '#1d94ff',
            '#ff928a',
            '#3bc3e0',
        ];
    const segmentColors = {
        power: '#7086fd',
        security: '#6ed195',
        los: '#ffad4d',
        vsat: '#05dbfa',
        voicevideo: '#9989fc',
        computers: '#1d94ff',
        fireprevention: '#ff928a',
        network: '#3bc3e0',
    };
    function alarmSegmentColor(name) {
        const key = String(name)
            .toLowerCase()
            .replace(/[^a-z0-9]/g, '');
        if (Object.prototype.hasOwnProperty.call(segmentColors, key)) return segmentColors[key];
        let hash = 0;
        for (const letter of key) hash = (Math.imul(hash, 31) + letter.charCodeAt(0)) >>> 0;
        return palette[hash % palette.length];
    }
    const select = document.querySelector('#dashboardSelect'),
        status = document.querySelector('#dashboardSaveStatus'),
        side = document.querySelector('#dashboardWidgets'),
        extras = document.querySelector('#dashboardExtraWidgets'),
        grid = document.querySelector('.dashboard-grid');
    function element(tag, text) {
        const e = document.createElement(tag);
        if (text !== undefined) e.textContent = text;
        return e;
    }
    function svg(tag, attributes, text) {
        const e = document.createElementNS('http://www.w3.org/2000/svg', tag);
        Object.entries(attributes).forEach(([k, v]) => e.setAttribute(k, v));
        if (text !== undefined) e.textContent = text;
        return e;
    }
    function widgets() {
        return preferences.dashboards[preferences.selected].widgets;
    }
    const viewKeys = ['topology', 'image', 'rack', 'map'];
    function views() {
        return preferences.dashboards[preferences.selected].views || viewKeys;
    }
    preferences.dashboards.forEach((dashboard) => {
        dashboard.columns = 'auto';
    });
    let statusTimer;
    function reportStatus(message = '', success = false) {
        clearTimeout(statusTimer);
        status.textContent = message;
        status.hidden = !message;
        status.classList.toggle('save-success', success);
        if (success) statusTimer = setTimeout(() => reportStatus(), 4000);
    }
    let savePromise = null;
    function save() {
        if (savePromise) {
            saveAgain = true;
            return savePromise;
        }
        savePromise = (async () => {
            let ok = true;
            reportStatus();
            do {
                saveAgain = false;
                const body = new FormData(document.querySelector('#dashboardToken'));
                body.set('dashboard_preferences', JSON.stringify(preferences));
                try {
                    const r = await fetch('dashboard/controllers/topology.php', {
                        method: 'POST',
                        body,
                        credentials: 'same-origin',
                    });
                    if (!r.ok) throw Error(`HTTP ${r.status}`);
                    const stored = await r.json();
                    if (!stored || !Array.isArray(stored.dashboards)) throw Error();
                    reportStatus('Dashboard saved successfully.', true);
                } catch (e) {
                    ok = false;
                    reportStatus(`Layout could not be saved (${e.message}). Click to retry.`);
                }
            } while (saveAgain);
            return ok;
        })().finally(() => {
            savePromise = null;
        });
        return savePromise;
    }
    function siteUrl(id) {
        const url = new URL(location.href);
        url.searchParams.set('site_id', id);
        return url;
    }
    status.addEventListener('click', save);
    // Pack cards into short grid rows so tall cards do not stretch their neighbours.
    let packFrame = 0;
    function packCards() {
        cancelAnimationFrame(packFrame);
        packFrame = requestAnimationFrame(() => {
            if (extras.hidden) return;
            const columns = Math.max(1, Math.floor((extras.clientWidth + 12) / 372));
            extras.style.gridTemplateColumns = 'repeat(' + columns + ', minmax(0, 1fr))';
            extras.querySelectorAll('.dashboard-card').forEach((card) => {
                card.style.gridColumn = 'span 1';
                if (!card.hidden && !card.classList.contains('widget-expanded'))
                    card.style.gridRowEnd =
                        'span ' + Math.ceil(card.getBoundingClientRect().height + 12);
            });
        });
    }
    const packingObserver = new ResizeObserver(packCards);
    packingObserver.observe(extras);
    document.querySelectorAll('.dashboard-card').forEach((card) => packingObserver.observe(card));
    window.addEventListener('resize', packCards);
    function layout() {
        select.replaceChildren();
        preferences.dashboards.forEach((d, i) => {
            const option = element('option', d.name || 'Untitled dashboard');
            option.value = i;
            select.append(option);
        });
        select.value = preferences.selected;
        const allowedViews = views();
        document.querySelectorAll('.icct-view-tabs [data-view]').forEach((tab) => {
            tab.hidden = !allowedViews.includes(tab.dataset.view);
        });
        const activeTab = document.querySelector('.icct-view-tabs [aria-selected="true"]');
        if (activeTab?.hidden) {
            const first = document.querySelector('.icct-view-tabs [data-view]:not([hidden])');
            first?.click();
        }
        document.querySelector('#dashboardAdd').disabled = preferences.dashboards.length >= 5;
        document
            .querySelectorAll('[data-widget]')
            .forEach((card) => (card.hidden = !widgets().includes(card.dataset.widget)));
        const cards = widgets().filter((key) => key !== 'topology');
        cards.forEach((key, index) =>
            (index < 2 ? side : extras).append(
                document.querySelector('[data-widget="' + key + '"]'),
            ),
        );
        side.hidden = cards.length === 0;
        extras.hidden = cards.length <= 2;
        grid.classList.toggle('dashboard-no-side', side.hidden);
        let empty = document.querySelector('#dashboardEmpty');
        if (!empty) {
            empty = element('p', 'This dashboard is empty. Use Add Widget to add a card.');
            empty.id = 'dashboardEmpty';
            grid.append(empty);
        }
        empty.hidden = widgets().length !== 0;
        window.dispatchEvent(new Event('resize'));
    }
    select.addEventListener('change', async () => {
        preferences.selected = Number(select.value);
        const site = preferences.dashboards[preferences.selected].site_id ?? 0;
        if (site !== data.site_id) {
            if (await save()) location.assign(siteUrl(site));
            return;
        }
        layout();
        if (widgets().includes('netflow_talkers')) refreshReadings();
        save();
    });
    const addWidget = document.querySelector('#dashboardAddWidget'),
        addDashboard = document.querySelector('#dashboardAdd'),
        widgetEditor = document.querySelector('#dashboardWidgetEditor'),
        dashboardToolbar = document.querySelector('.dashboard-toolbar'),
        dashboardConfigTitle = document.querySelector('.dashboard-config-title'),
        choices = document.querySelector('#dashboardWidgetChoices'),
        widgetSave = document.querySelector('#dashboardWidgetSave'),
        widgetNameRow = document.querySelector('#dashboardWidgetNameRow'),
        widgetName = document.querySelector('#dashboardWidgetName'),
        widgetError = document.querySelector('#dashboardWidgetError');
    const configurationPage = document.querySelector('.icct-map-page')?.dataset.dashboardConfig === '1';
    let editorDashboardIndex = preferences.selected;
    let widgetEditorMode = 'widgets';
    function editorDashboard() {
        return preferences.dashboards[editorDashboardIndex];
    }
    function editorViews() {
        return editorDashboard().views || viewKeys;
    }
    function showSavedMessage(message, error = false) {
        const field = document.querySelector('#dashboardSavedMessage');
        if (!field) return;
        if (message && !error && message !== 'No changes to save.') {
            field.textContent = '';
            field.hidden = true;
            field.classList.remove('is-error');
            icctToast({ title: 'Saved', text: message });
            return;
        }
        field.textContent = message;
        field.hidden = !message;
        field.classList.toggle('is-error', error);
    }
    function showConfigurationList(message = '') {
        widgetEditor.hidden = true;
        document.querySelector('#dashboardSavedList').hidden = false;
        renderSavedDashboards();
        showSavedMessage(message);
        window.scrollTo({ top: 0 });
    }
    function renderSavedDashboards() {
        if (!configurationPage) return;
        const rows = document.querySelector('#dashboardSavedRows');
        rows.replaceChildren();
        document.querySelector('#dashboardSavedCount').textContent =
            `${preferences.dashboards.length} of 5 dashboards`;
        document.querySelector('#dashboardConfigAdd').disabled = preferences.dashboards.length >= 5;
        preferences.dashboards.forEach((dashboard, index) => {
            const row = element('tr');
            row.classList.toggle('is-current', index === editorDashboardIndex);
            const title = element('td');
            title.append(element('strong', dashboard.name || 'Untitled dashboard'));
            if (index === preferences.selected) title.append(element('small', 'Currently displayed dashboard'));
            const viewNames = (dashboard.views || viewKeys).map((key) => names[key]);
            const viewsCell = element('td', viewNames.join(', '));
            const widgetNames = dashboard.widgets.filter((key) => key !== 'topology').map((key) => names[key]);
            const widgetsCell = element('td', widgetNames.length ? widgetNames.join(', ') : 'No additional widgets');
            const action = element('td');
            action.className = 'dashboard-saved-actions';
            const buttons = element('div');
            buttons.className = 'dashboard-saved-action-buttons';
            const displayName = dashboard.name || 'Untitled dashboard';
            const iconButton = (label, paths) => {
                const button = element('button');
                button.type = 'button';
                button.setAttribute('aria-label', `${label} ${displayName}`);
                button.title = label;
                const icon = svg('svg', { viewBox: '0 0 24 24', 'aria-hidden': 'true' });
                paths.forEach((path) => icon.append(svg('path', { d: path })));
                button.append(icon);
                return button;
            };
            const viewButton = iconButton('View', ['M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z', 'M12 9a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z']);
            const editButton = iconButton('Edit', ['M4 20h4l11-11-4-4L4 16v4Z', 'm13 7 4 4']);
            const deleteButton = iconButton('Delete', ['M4 7h16', 'M9 7V4h6v3', 'M6 7l1 13h10l1-13', 'M10 10v7', 'M14 10v7']);
            const open = (mode) => {
                editorDashboardIndex = index;
                showSavedMessage('');
                openWidgetEditor(mode);
                window.scrollTo({ top: 0 });
            };
            viewButton.addEventListener('click', () => open('view'));
            editButton.addEventListener('click', () => open('edit'));
            deleteButton.disabled = preferences.dashboards.length === 1;
            deleteButton.addEventListener('click', async () => {
                if (deleteButton.disabled || !await icctShowMessage({
                    title: 'Delete dashboard',
                    text: `Delete ${dashboard.name || 'Untitled dashboard'}?`,
                    confirm: true,
                    danger: true,
                    accept: 'Delete',
                })) return;
                deleteButton.disabled = true;
                const removed = preferences.dashboards.splice(index, 1)[0];
                const oldSelected = preferences.selected;
                preferences.selected = Math.min(
                    oldSelected > index ? oldSelected - 1 : oldSelected,
                    preferences.dashboards.length - 1,
                );
                if (await save()) {
                    editorDashboardIndex = preferences.selected;
                    layout();
                    showConfigurationList('Dashboard deleted successfully.');
                } else {
                    preferences.dashboards.splice(index, 0, removed);
                    preferences.selected = oldSelected;
                    layout();
                    renderSavedDashboards();
                    showSavedMessage('Dashboard could not be deleted.', true);
                }
            });
            buttons.append(viewButton, editButton, deleteButton);
            action.append(buttons);
            row.append(title, viewsCell, widgetsCell, action);
            rows.append(row);
        });
    }
    function closeWidgetEditor() {
        if (configurationPage) {
            showConfigurationList();
            return;
        }
        widgetEditor.hidden = true;
        dashboardToolbar.hidden = false;
        grid.hidden = false;
        if (dashboardConfigTitle) dashboardConfigTitle.hidden = false;
        (widgetEditorMode === 'create' ? addDashboard : addWidget).focus();
    }
    function widgetPreview(key, preview) {
        const source = document.querySelector(`[data-widget="${key}"]`);
        if (!source) return;
        const copy = source.cloneNode(true);
        copy.hidden = false;
        copy.querySelectorAll('[data-widget]').forEach((node) => {
            node.removeAttribute('data-widget');
        });
        copy.removeAttribute('data-widget');
        copy.inert = true;
        copy.classList.add('dashboard-widget-preview-copy');
        const frame = element('span');
        frame.className = 'dashboard-widget-preview-live';
        frame.setAttribute('aria-hidden', 'true');
        frame.append(copy);
        preview.append(frame);
    }
    function widgetIllustration(key, preview) {
        if (key === 'map') {
            const image = document.createElement('img');
            image.className = 'dashboard-widget-illustration';
            image.src = 'shared/assets/maps/india-preview.svg';
            image.alt = '';
            preview.append(image);
            return;
        }
        const art = svg('svg', { viewBox: '0 0 300 150', 'aria-hidden': 'true' });
        art.classList.add('dashboard-widget-illustration');
        const add = (tag, attributes) => art.append(svg(tag, attributes));
        if (key === 'topology' || key === 'image') {
            add('path', { d: 'M55 45v10h190V45M115 45v10M185 45v10M150 55v5M150 95v10H55v5M150 105h95v5M115 105v5M185 105v5', fill: 'none', stroke: '#c8c8c8' });
            [35, 95, 155, 215].forEach((x) => {
                add('rect', { x, y: 20, width: 40, height: 25, fill: '#e4e4e4', stroke: '#c8c8c8' });
                add('rect', { x, y: 110, width: 40, height: 25, fill: '#e4e4e4', stroke: '#c8c8c8' });
            });
            add('rect', { x: 90, y: 60, width: 120, height: 35, fill: '#dedede', stroke: '#c8c8c8' });
        } else if (key === 'rack') {
            add('rect', { x: 112, y: 15, width: 76, height: 120, fill: '#e5e5e5', stroke: '#c8c8c8' });
            [30, 57, 84, 111].forEach((y) => {
                add('rect', { x: 119, y, width: 62, height: 18, fill: '#f2f2f2', stroke: '#bdbdbd' });
                add('line', { x1: 125, y1: y + 6, x2: 169, y2: y + 6, stroke: '#c4c4c4' });
            });
        } else if (key === 'birds') {
            [20, 40, 60].forEach((r) => add('circle', { cx: 150, cy: 75, r, fill: 'none', stroke: '#c7c7c7' }));
            [0, 45, 90, 135].forEach((angle) => {
                const rad = angle * Math.PI / 180;
                add('line', { x1: 150 - 60 * Math.cos(rad), y1: 75 - 60 * Math.sin(rad), x2: 150 + 60 * Math.cos(rad), y2: 75 + 60 * Math.sin(rad), stroke: '#d0d0d0' });
            });
        } else if (['alarms', 'ack', 'escalation'].includes(key)) {
            add('circle', { cx: 125, cy: 75, r: 45, fill: 'none', stroke: '#bcbcbc', 'stroke-width': 25 });
            add('circle', { cx: 125, cy: 75, r: 45, fill: 'none', stroke: '#d7d7d7', 'stroke-width': 25, 'stroke-dasharray': '90 283' });
            [50, 68, 86, 104].forEach((y) => add('rect', { x: 195, y, width: 54, height: 9, fill: '#c8c8c8' }));
        } else {
            [25, 45, 75, 60, 30].forEach((height, index) => add('rect', { x: 65 + index * 36, y: 135 - height, width: 25, height, fill: '#dedede', stroke: '#c8c8c8' }));
        }
        preview.append(art);
    }
    function sizeWidgetPreviews() {
        choices.querySelectorAll('.dashboard-widget-choice-preview').forEach((preview) => {
            const sourceWidth = 520;
            const copy = preview.querySelector('.dashboard-widget-preview-copy');
            const sourceHeight = copy?.scrollHeight || 450;
            const scale = Math.min(preview.clientWidth / sourceWidth, preview.clientHeight / sourceHeight, 1);
            preview.style.setProperty('--widget-preview-width', `${sourceWidth}px`);
            preview.style.setProperty('--widget-preview-scale', String(scale));
            preview.style.setProperty('--widget-preview-left', `${Math.max(0, (preview.clientWidth - sourceWidth * scale) / 2)}px`);
        });
    }
    window.addEventListener('resize', () => {
        if (!widgetEditor.hidden) sizeWidgetPreviews();
    });
    function openWidgetEditor(mode) {
        if (mode === 'create' && preferences.dashboards.length >= 5) return;
        widgetEditorMode = mode;
        widgetEditor.classList.toggle('dashboard-widget-editor-create', mode === 'create');
        widgetEditor.classList.toggle('dashboard-widget-editor-view', mode === 'view');
        widgetNameRow.hidden = !['create', 'edit', 'view'].includes(mode);
        widgetName.value = mode === 'create' ? '' : editorDashboard().name;
        widgetName.readOnly = mode === 'view';
        widgetError.hidden = true;
        widgetError.classList.remove('is-success');
        document.querySelector('#dashboardWidgetTitle').textContent =
            mode === 'create' ? 'Add Dashboard' :
                mode === 'edit' ? 'Edit Dashboard' :
                    mode === 'view' ? 'View Dashboard' : 'Select Widgets';
        document.querySelector('#dashboardWidgetHelp').textContent =
            mode === 'create' ? 'Select Widgets' :
                mode === 'view' ? 'Selected widgets on this dashboard.' :
                    'Choose the widgets to show on this dashboard.';
        widgetSave.textContent = mode === 'create' ? 'Add' : mode === 'edit' ? 'Save' : 'Save Widgets';
        document.querySelector('#dashboardWidgetEdit').hidden = mode !== 'view';
        widgetSave.hidden = mode === 'view';
        widgetSave.disabled = mode === 'create';
        choices.replaceChildren();
        Object.entries(names).forEach(([key, name]) => {
            const card = element('label');
            card.className = 'dashboard-widget-choice';
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.disabled = mode === 'view';
            checkbox.value = key;
            checkbox.checked = mode === 'create'
                ? ['topology', 'image', 'rack', 'birds', 'alarms'].includes(key)
                : viewKeys.includes(key) ? editorViews().includes(key) : editorDashboard().widgets.includes(key);
            card.classList.toggle('is-selected', checkbox.checked);
            checkbox.addEventListener('change', () => {
                card.classList.toggle('is-selected', checkbox.checked);
                widgetError.hidden = true;
                widgetError.classList.remove('is-success');
            });
            const heading = element('span', mode === 'create' && key === 'alarms' ? 'Alarm’s Overview' : name);
            heading.className = 'dashboard-widget-choice-title';
            const description = element('span', mode === 'create' ? (createDescriptions[key] || descriptions[key]) : descriptions[key]);
            description.className = 'dashboard-widget-choice-description';
            const preview = element('span');
            preview.className = 'dashboard-widget-choice-preview';
            preview.dataset.preview = key;
            if (key === 'topology' || mode === 'create' || viewKeys.includes(key)) widgetIllustration(key, preview);
            else widgetPreview(key, preview);
            card.append(checkbox, heading, description, preview);
            choices.append(card);
        });
        dashboardToolbar.hidden = true;
        grid.hidden = true;
        if (dashboardConfigTitle && !configurationPage) dashboardConfigTitle.hidden = true;
        if (configurationPage) document.querySelector('#dashboardSavedList').hidden = true;
        widgetEditor.hidden = false;
        sizeWidgetPreviews();
        if (!configurationPage || mode === 'create' || mode === 'edit')
            (mode === 'create' || mode === 'edit' ? widgetName : choices.querySelector('input')).focus();
    }
    addWidget.addEventListener('click', () => openWidgetEditor('widgets'));
    addDashboard.addEventListener('click', () => openWidgetEditor('create'));
    document.querySelector('#dashboardConfigAdd')?.addEventListener('click', () => openWidgetEditor('create'));
    widgetName.addEventListener('input', () => {
        if (widgetEditorMode === 'create' || widgetEditorMode === 'edit')
            widgetSave.disabled = !widgetName.value.trim();
        widgetError.hidden = true;
    });
    document.querySelector('#dashboardWidgetCancel').addEventListener('click', closeWidgetEditor);
    document.querySelector('#dashboardWidgetEdit').addEventListener('click', () => openWidgetEditor('edit'));
    widgetSave.addEventListener('click', async () => {
        const selected = [...choices.querySelectorAll('.dashboard-widget-choice > input:checked')]
            .map((input) => input.value);
        const selectedViews = viewKeys.filter((key) => selected.includes(key));
        if (!selectedViews.length) {
            widgetError.textContent = 'Select at least one dashboard view.';
            widgetError.hidden = false;
            return;
        }
        if (widgetEditorMode === 'create') {
            const name = widgetName.value.trim();
            if (!name) {
                widgetName.reportValidity();
                return;
            }
            const previousSelected = preferences.selected;
            const current = preferences.dashboards[previousSelected];
            preferences.dashboards.push({
                name,
                columns: 'auto',
                site_id: current.site_id ?? 0,
                views: selectedViews,
                widgets: ['topology', ...selected.filter((key) => !viewKeys.includes(key))],
            });
            if (!configurationPage) preferences.selected = preferences.dashboards.length - 1;
            widgetSave.disabled = true;
            try {
                if (await save()) {
                    layout();
                    if (configurationPage) showConfigurationList('Dashboard added successfully.');
                    else closeWidgetEditor();
                    if (selected.includes('ntp') || selected.includes('netflow_talkers')) refreshReadings();
                } else {
                    preferences.dashboards.pop();
                    preferences.selected = previousSelected;
                    widgetError.textContent = 'Dashboard could not be added. Please try again.';
                    widgetError.hidden = false;
                }
            } finally {
                widgetSave.disabled = false;
            }
            return;
        }
        const previous = [...editorDashboard().widgets];
        const previousViews = [...editorViews()];
        const previousName = editorDashboard().name;
        const nextName = widgetEditorMode === 'edit' ? widgetName.value.trim() : previousName;
        if (!nextName) {
            widgetName.reportValidity();
            return;
        }
        const selectedWidgets = selected.filter((key) => !viewKeys.includes(key));
        const next = ['topology', ...previous.filter((key) => key !== 'topology' && selectedWidgets.includes(key)),
            ...selectedWidgets.filter((key) => !previous.includes(key))];
        if (next.join('|') === previous.join('|') && selectedViews.join('|') === previousViews.join('|') && nextName === previousName) {
            if (configurationPage) {
                showConfigurationList('No changes to save.');
            } else closeWidgetEditor();
            return;
        }
        editorDashboard().widgets = next;
        editorDashboard().views = selectedViews;
        editorDashboard().name = nextName;
        layout();
        widgetSave.disabled = true;
        try {
            if (await save()) {
                if (configurationPage) {
                    showConfigurationList('Dashboard saved successfully.');
                } else closeWidgetEditor();
                if (next.includes('ntp') || next.includes('netflow_talkers')) refreshReadings();
            } else {
                editorDashboard().widgets = previous;
                editorDashboard().views = previousViews;
                editorDashboard().name = previousName;
                layout();
                if (configurationPage) {
                    widgetError.textContent = 'Dashboard could not be saved.';
                    widgetError.hidden = false;
                }
            }
        } finally {
            widgetSave.disabled = false;
        }
    });
    document.querySelectorAll('[data-remove-widget]').forEach((button) =>
        button.addEventListener('click', () => {
            preferences.dashboards[preferences.selected].widgets = widgets().filter(
                (w) => w !== button.dataset.removeWidget,
            );
            if (button.dataset.removeWidget === 'recent') collapseRecent();
            if (button.dataset.removeWidget === 'ports') collapsePorts();
            if (button.dataset.removeWidget === 'problematic') collapseProblematic();
            layout();
            save();
        }),
    );
    function move(key, target, after) {
        const list = widgets(),
            old = list.indexOf(key),
            to = list.indexOf(target);
        if (key === 'topology' || target === 'topology' || old < 0 || to < 0 || old === to) return;
        list.splice(old, 1);
        list.splice(after === undefined ? to : list.indexOf(target) + (after ? 1 : 0), 0, key);
        layout();
        save();
    }
    // Pointer dragging supports both card headers and the gaps between cards.
    let cardDrag = null,
        dragFrame = 0;
    function dropPosition(x, y) {
        const bounds = grid.getBoundingClientRect();
        if (x < bounds.left || x > bounds.right || y < bounds.top || y > bounds.bottom) return null;
        const cards = Array.from(grid.querySelectorAll('.dashboard-card:not([hidden])')).filter(
            (card) => card.dataset.widget !== cardDrag.key,
        );
        let closest = null,
            distance = Infinity;
        for (const card of cards) {
            const r = card.getBoundingClientRect(),
                dx = Math.max(r.left - x, 0, x - r.right),
                dy = Math.max(r.top - y, 0, y - r.bottom),
                score = dx * dx + dy * dy;
            if (score < distance) {
                distance = score;
                closest = card;
            }
        }
        if (!closest) return null;
        const r = closest.getBoundingClientRect(),
            after =
                closest.parentElement === side
                    ? y > r.top + r.height / 2
                    : y >= r.bottom || (y >= r.top && x > r.left + r.width / 2);
        return { card: closest, after };
    }
    function paintDrop() {
        document
            .querySelectorAll('.drag-target,.drag-before,.drag-after')
            .forEach((card) => card.classList.remove('drag-target', 'drag-before', 'drag-after'));
        cardDrag.destination = dropPosition(cardDrag.x, cardDrag.y);
        if (cardDrag.destination) {
            const { card, after } = cardDrag.destination;
            card.classList.add('drag-target', after ? 'drag-after' : 'drag-before');
        }
        if (cardDrag.preview) {
            cardDrag.preview.style.left = cardDrag.x + 12 + 'px';
            cardDrag.preview.style.top = cardDrag.y + 12 + 'px';
        }
    }
    function dragScroll() {
        if (!cardDrag?.active) return;
        const delta = cardDrag.y > window.innerHeight - 55 ? 18 : cardDrag.y < 70 ? -18 : 0;
        if (delta) {
            window.scrollBy(0, delta);
            paintDrop();
        }
        dragFrame = requestAnimationFrame(dragScroll);
    }
    function endCardDrag(commit) {
        if (!cardDrag) return;
        const state = cardDrag;
        cardDrag = null;
        cancelAnimationFrame(dragFrame);
        state.preview?.remove();
        state.card.classList.remove('card-dragging');
        document.body.classList.remove('dashboard-dragging');
        document
            .querySelectorAll('.drag-target,.drag-before,.drag-after')
            .forEach((card) => card.classList.remove('drag-target', 'drag-before', 'drag-after'));
        if (commit && state.destination)
            move(state.key, state.destination.card.dataset.widget, state.destination.after);
    }
    document.querySelectorAll('.dashboard-card header').forEach((header) => {
        const card = header.closest('[data-widget]'),
            grip = header.querySelector('.widget-grip'),
            key = card.dataset.widget;
        header.draggable = true;
        grip.draggable = true;
        header.addEventListener('dragstart', (e) => {
            if (
                card.classList.contains('widget-expanded') ||
                e.target.closest('button:not(.widget-grip),a,input,select')
            ) {
                e.preventDefault();
                return;
            }
            endCardDrag(false);
            cardDrag = { key, card, native: true, active: true, x: e.clientX, y: e.clientY };
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', key);
            card.classList.add('card-dragging');
            document.body.classList.add('dashboard-dragging');
        });
        header.addEventListener('dragend', () => endCardDrag(false));
        header.addEventListener('pointerdown', (e) => {
            if (
                e.pointerType === 'mouse' ||
                e.button !== 0 ||
                card.classList.contains('widget-expanded') ||
                e.target.closest('button:not(.widget-grip),a,input,select')
            )
                return;
            e.preventDefault();
            grip.focus();
            cardDrag = {
                key,
                card,
                id: e.pointerId,
                startX: e.clientX,
                startY: e.clientY,
                x: e.clientX,
                y: e.clientY,
                active: false,
            };
            header.setPointerCapture(e.pointerId);
        });
        grip.addEventListener('keydown', (e) => {
            if (!['ArrowUp', 'ArrowDown'].includes(e.key)) return;
            e.preventDefault();
            const list = widgets().filter((w) => w !== 'topology'),
                destination = list[list.indexOf(key) + (e.key === 'ArrowUp' ? -1 : 1)];
            if (destination) {
                move(key, destination);
                grip.focus();
            }
        });
    });
    document.addEventListener(
        'pointermove',
        (e) => {
            if (!cardDrag || cardDrag.native || e.pointerId !== cardDrag.id) return;
            cardDrag.x = e.clientX;
            cardDrag.y = e.clientY;
            if (!cardDrag.active) {
                if (Math.hypot(e.clientX - cardDrag.startX, e.clientY - cardDrag.startY) < 5)
                    return;
                cardDrag.active = true;
                cardDrag.card.classList.add('card-dragging');
                document.body.classList.add('dashboard-dragging');
                cardDrag.preview = element('div', names[cardDrag.key]);
                cardDrag.preview.className = 'widget-drag-preview';
                document.body.append(cardDrag.preview);
                dragFrame = requestAnimationFrame(dragScroll);
            }
            e.preventDefault();
            paintDrop();
        },
        { passive: false },
    );
    grid.addEventListener('dragover', (e) => {
        if (!cardDrag?.native) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        cardDrag.x = e.clientX;
        cardDrag.y = e.clientY;
        paintDrop();
    });
    grid.addEventListener('drop', (e) => {
        if (!cardDrag?.native) return;
        e.preventDefault();
        cardDrag.x = e.clientX;
        cardDrag.y = e.clientY;
        paintDrop();
        endCardDrag(true);
    });
    document.addEventListener('pointerup', (e) => {
        if (cardDrag && e.pointerId === cardDrag.id) endCardDrag(true);
    });
    // Native HTML dragging cancels its pointer stream while the drag is still active.
    document.addEventListener('pointercancel', () => {
        if (!cardDrag?.native) endCardDrag(false);
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') endCardDrag(false);
    });
    window.addEventListener('blur', () => endCardDrag(false));
    const peerStorageKey = 'icct-nms:birds-peers:' +
        new URL('dashboard/controllers/topology.php', document.baseURI).pathname;

    function savedPeerAddresses() {
        try {
            const saved = JSON.parse(localStorage.getItem(peerStorageKey) || '[]');
            return Array.isArray(saved) ? saved.filter((address) => typeof address === 'string') : [];
        } catch {
            return [];
        }
    }

    window.addEventListener('storage', (event) => {
        if (event.key?.startsWith(peerStorageKey) || event.key === null) radar();
    });

    function mapPeers() {
        const native = new Set((readings.lnms?.nodes || []).map(node => node.address));
        return savedPeerAddresses().filter(address => !native.has(address)).map(address => ({
            address, coordinates: readings.peer_locations?.[address] ?? null,
        }));
    }
    function publishMapPeers(peers) {
        document.dispatchEvent(new CustomEvent('icct:map-peers', { detail: peers }));
    }
    document.addEventListener('icct:request-map-peers', () => publishMapPeers(mapPeers()));

    function renderViewPeers(mapUnknown, topologyPeers) {
        document.querySelectorAll('[data-lnms-view-peers]').forEach((panel) => {
            const addresses = panel.closest('#icct-panel-map') ? mapUnknown : topologyPeers;
            const items = addresses.map((address) => {
                const item = document.createElement('li');
                item.textContent = address;
                return item;
            });
            panel.querySelector('ul').replaceChildren(...items);
            panel.hidden = items.length === 0;
        });
    }

    function radar() {
        const radar = document.querySelector('#birdsRadar');
        const lnms = readings.birds_lnms || readings.lnms || { nodes: [] };
        const sites = [...lnms.nodes];
        const knownAddresses = new Set(lnms.nodes.map(site => site.address));
        const peers = mapPeers().filter(peer => !knownAddresses.has(peer.address));
        publishMapPeers(peers);
        renderViewPeers(peers.filter(peer => !peer.coordinates).map(peer => peer.address),
            peers.map(peer => peer.address));
        if (!radar) return;
        radar.replaceChildren();
        radar.setAttribute('data-refreshed-at', new Date().toISOString());
        const cx = 160, cy = 160, r = 115;
        radar.append(svg('title', {}, 'LNMS servers relative to the configured reference site'));
        for (let i = 1; i <= 9; i++)
            radar.append(
                svg('circle', {
                    cx,
                    cy,
                    r: (r * i) / 9,
                    fill: 'none',
                    stroke: i % 3 === 0 ? '#447cf4' : '#c8d6ff',
                    'stroke-width': i % 3 === 0 ? 1.5 : 0.7,
                }),
            );
        for (let degrees = 0; degrees < 360; degrees += 10) {
            const angle = (degrees * Math.PI) / 180,
                x = cx + Math.sin(angle) * (r + 15),
                y = cy - Math.cos(angle) * (r + 15);
            radar.append(
                svg('line', {
                    x1: cx,
                    y1: cy,
                    x2: cx + Math.sin(angle) * r,
                    y2: cy - Math.cos(angle) * r,
                    stroke: degrees % 30 === 0 ? '#447cf4' : '#c8d6ff',
                    'stroke-width': degrees % 30 === 0 ? 1.4 : 0.6,
                }),
            );
            if (degrees % 30 === 0)
                radar.append(
                    svg(
                        'text',
                        {
                            x,
                            y: y + 3,
                            fill: '#95b0ff',
                            'text-anchor': 'middle',
                            transform: `rotate(${degrees},${x},${y})`,
                        },
                        degrees,
                    ),
                );
        }
        const located = sites.filter(site => Array.isArray(site.coordinates) &&
            site.coordinates.length === 2 && site.coordinates.every(Number.isFinite));
        const origin = located.find(site => site.local) || located[0];
        const fix = origin ? { latitude: origin.coordinates[0], longitude: origin.coordinates[1] } : null;
        const points = sites.filter((site) => fix && Array.isArray(site.coordinates) &&
            site.coordinates.length === 2 && site.coordinates.every(Number.isFinite)).map((site) => {
            const [a, b] = [fix.latitude, fix.longitude].map((v) => v * Math.PI / 180),
                [c, d] = site.coordinates.map((v) => (v * Math.PI) / 180),
                delta = d - b,
                hav =
                    Math.sin((c - a) / 2) ** 2 +
                    Math.cos(a) * Math.cos(c) * Math.sin(delta / 2) ** 2;
            return {
                site,
                distance:
                    6371000 *
                    2 *
                    Math.atan2(Math.sqrt(Math.min(1, hav)), Math.sqrt(Math.max(0, 1 - hav))),
                angle: Math.atan2(
                    Math.sin(delta) * Math.cos(c),
                    Math.cos(a) * Math.sin(c) - Math.sin(a) * Math.cos(c) * Math.cos(delta),
                ),
            };
        });
        const range = Math.max(100, ...points.map(point => point.distance)) * 1.1;
        function dot(site, x, y, isCenter, distance) {
            const group = svg('g', {
                tabindex: 0, role: typeof site.id === 'number' ? 'button' : 'img',
                'aria-label': (site.display_name || site.name) + ' · ' + (site.ip_address || site.address || 'IP unavailable') + ' · ' + site.status,
            });
            group.append(
                svg(
                    'title',
                    {},
                    (site.display_name || site.name) +
                        ' · ' +
                        (site.ip_address || site.address || 'IP unavailable') +
                        ' · ' +
                        site.status +
                        (site.link_status ? ' · Physical links ' + site.link_status : '') +
                        (distance === undefined ? '' : ' · ' + distance.toFixed(1) + ' m from reference site') +
                        ' · Last report: ' + (site.last_seen || 'Not reported'),
                ),
            );
            group.append(
                svg('circle', {
                    cx: x,
                    cy: y,
                    r: 10,
                    fill: 'transparent',
                    stroke: 'none',
                    'pointer-events': 'all',
                }),
            );
            if (isCenter)
                group.append(
                    svg('circle', {
                        cx: x,
                        cy: y,
                        r: 13,
                        fill: 'white',
                        stroke: '#447cf4',
                        'stroke-width': 1.5,
                    }),
                );
            group.append(
                svg('circle', {
                    cx: x,
                    cy: y,
                    r: 5,
                    fill:
                        site.status === 'Online'
                            ? '#2dc658'
                            : site.status === 'Offline'
                              ? '#ff4148'
                              : site.status === 'Disabled'
                                ? '#999'
                                : '#ffb14e',
                    stroke: { Up: '#21864a', Down: '#c83232', Disabled: '#454545', Degraded: '#e58000',
                        Unknown: '#888' }[site.link_status] || 'white',
                    'stroke-width': site.link_status ? 2 : 0.6,
                }),
            );
            const right = distance === undefined || (!isCenter && x >= cx),
                fullName = site.display_name || site.name,
                label = fullName.length > 20 ? fullName.slice(0, 19) + '…' : fullName;
            group.append(
                svg(
                    'text',
                    {
                        x: x + (right ? 8 : -8),
                        y: y + 3,
                        'text-anchor': right ? 'start' : 'end',
                        'font-weight': 700,
                        fill: '#252525',
                    },
                    label,
                ),
            );
            if (typeof site.id === 'number') {
                function open() {
                    document.dispatchEvent(new CustomEvent('icct:show-lnms', { detail: site.id }));
                }
                group.addEventListener('click', open);
                group.addEventListener('keydown', (e) => {
                    if (['Enter', ' '].includes(e.key)) {
                        e.preventDefault();
                        open();
                    }
                });
            }
            radar.append(group);
        }
        const positions = new Map();
        points.forEach(({ site, distance, angle }) => {
            const radius = distance / range * r;
            positions.set(site.id, [
                cx + Math.sin(angle) * radius,
                cy - Math.cos(angle) * radius,
            ]);
        });
        // Separate markers sharing a site so every configured server remains reachable.
        const occupied = new Map();
        positions.forEach((position, id) => {
            const key = position.map(value => Math.round(value)).join(':');
            const group = occupied.get(key) || [];
            group.push(id); occupied.set(key, group);
        });
        occupied.forEach(ids => {
            if (ids.length < 2) return;
            const [x, y] = positions.get(ids[0]);
            ids.forEach((id, i) => positions.set(id, [x + 14 * Math.cos(i * 2 * Math.PI / ids.length), y + 14 * Math.sin(i * 2 * Math.PI / ids.length)]));
        });
        (lnms.links || []).forEach((link) => {
            const a = positions.get(Number(link.source)),
                b = positions.get(Number(link.target));
            if (!a || !b) return;
            const line = svg('line', {
                x1: a[0],
                y1: a[1],
                x2: b[0],
                y2: b[1],
                stroke: { Up: '#21864a', Down: '#c83232', Disabled: '#454545' }[link.status] || link.color || '#777',
                'stroke-width': 2,
                'stroke-dasharray': link.dash ?? (link.protocol === 'cacti' || link.status === 'Unknown' ? '4 4' : ''),
            });
            line.append(svg('title', {}, link.label + ' · ' + link.status));
            radar.append(line);
        });
        points.forEach(({ site, distance }) => {
            const [x, y] = positions.get(site.id);
            dot(site, x, y, site.id === origin?.id, distance);
        });

        radar.setAttribute('viewBox', '0 0 320 320');
    }
    function alarms() {
        const chart = document.querySelector('#alarmDonut'),
            legend = document.querySelector('#alarmLegend');
        chart.replaceChildren();
        legend.replaceChildren();
        const values = Object.entries(readings[mode]),
            total = values.reduce((s, [k, v]) => s + v, 0),
            radius = 59,
            circumference = 2 * Math.PI * radius;
        chart.append(
            svg('circle', {
                cx: 90,
                cy: 90,
                r: radius,
                fill: 'none',
                stroke: '#eceef2',
                'stroke-width': 29,
            }),
        );
        let offset = 0;
        values.forEach(([name, count], i) => {
            const color = mode === 'severity' ? colors[name] : alarmSegmentColor(name);
            if (count > 0) {
                const length = (count / total) * circumference;
                chart.append(
                    svg('circle', {
                        cx: 90,
                        cy: 90,
                        r: radius,
                        fill: 'none',
                        stroke: color,
                        'stroke-width': 29,
                        'stroke-dasharray': length + ' ' + (circumference - length),
                        'stroke-dashoffset': -offset,
                        transform: 'rotate(-90 90 90)',
                    }),
                );
                offset += length;
            }
            const item = element('li'),
                dot = element('i');
            dot.style.background = color;
            item.append(dot, element('span', name), element('b', String(count)));
            item.title = name + ': ' + count;
            legend.append(item);
        });
        chart.append(
            svg(
                'text',
                { x: 90, y: 98, 'text-anchor': 'middle', 'font-size': 26, fill: '#222' },
                total,
            ),
        );
        chart.setAttribute(
            'aria-label',
            total + ' active alarms grouped by ' + (mode === 'severity' ? 'severity' : 'segment'),
        );
        const note = document.querySelector('#alarmNote');
        note.textContent = total ? '' : 'No active alarms.';
        note.hidden = total > 0;
    }
    function frequentAlarms() {
        const body = document.querySelector('#frequentAlarms');
        body.replaceChildren();
        for (const alarm of readings.frequent || []) {
            const row = element('tr'),
                name = element('td', alarm.name),
                severity = element('td'),
                badge = element(
                    'span',
                    { Warning: 'Warn', Information: 'Info' }[alarm.severity] || alarm.severity,
                ),
                count = element('td', String(alarm.count));
            badge.className = 'frequent-severity';
            icctSetSeverity(badge, alarm.severity);
            severity.append(badge);
            row.append(name, severity, count);
            body.append(row);
        }
        if (!body.children.length) {
            const row = element('tr'),
                cell = element('td', 'No active alarms.');
            cell.colSpan = 3;
            row.append(cell);
            body.append(row);
        }
    }
    function problematicDevices() {
        const selected = Array.from(
                document.querySelectorAll('[data-problematic-severity]:checked'),
            ).map((input) => input.dataset.problematicSeverity),
            source = readings.problematic || { devices: [], total_devices: 0 };
        const devices = source.devices
            .map((device) => ({
                ...device,
                count: selected.reduce((sum, key) => sum + Number(device.counts[key] || 0), 0),
            }))
            .filter((device) => device.count > 0)
            .sort((a, b) => b.count - a.count || a.name.localeCompare(b.name));
        document.querySelector('#problematicCount').textContent = devices.length;
        document.querySelector('#problematicDeviceTotal').textContent = '/' + source.total_devices;
        const body = document.querySelector('#problematicDevices');
        body.replaceChildren();
        for (const device of devices) {
            const row = element('tr'),
                name = element('td'),
                link = element('a', device.name);
            link.href = 'inventory/controllers/device.php?id=' + device.id + '&view=1#view-fcaps';
            name.append(link);
            row.append(name, element('td', String(device.count)));
            body.append(row);
        }
        if (!devices.length) {
            const row = element('tr'),
                cell = element(
                    'td',
                    selected.length
                        ? 'No devices with active alarms at the selected severities.'
                        : 'Select a severity to show affected devices.',
                );
            cell.colSpan = 2;
            row.append(cell);
            body.append(row);
        }
    }
    document
        .querySelectorAll('[data-problematic-severity]')
        .forEach((input) => input.addEventListener('change', problematicDevices));
    const problematicCard = document.querySelector('[data-widget=problematic]'),
        problematicExpand = document.querySelector('#problematicExpand');
    function collapseProblematic() {
        problematicCard.classList.remove('widget-expanded');
        problematicExpand.setAttribute('aria-pressed', 'false');
        problematicExpand.setAttribute('aria-label', 'Expand Problematic Devices');
    }
    problematicExpand.addEventListener('click', () => {
        const expanded = problematicCard.classList.toggle('widget-expanded');
        problematicExpand.setAttribute('aria-pressed', String(expanded));
        problematicExpand.setAttribute(
            'aria-label',
            expanded ? 'Collapse Problematic Devices' : 'Expand Problematic Devices',
        );
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') collapseProblematic();
    });
    function recentAlarms() {
        const root = document.querySelector('#recentAlarms');
        root.replaceChildren();
        for (const alarm of readings.recent || []) {
            const detail = element('details'),
                summary = element('summary'),
                dot = element('i'),
                heading = element('span'),
                name = element('strong', alarm.name),
                when = alarm.time ? dashboardTime(alarm.time) : 'Time unavailable',
                meta = element('small', when + ' · ' + alarm.device);
            dot.style.background = colors[alarm.severity] || '#999';
            dot.title = alarm.severity;
            heading.append(name, meta);
            summary.append(dot, heading);
            detail.append(summary);
            const body = element('div');
            body.className = 'recent-detail';
            body.append(
                element(
                    'p',
                    alarm.alarm_key
                        ? [alarm.source, alarm.event_description, alarm.severity]
                              .filter(Boolean)
                              .join(' · ')
                        : alarm.graph +
                              ' · Reading: ' +
                              (alarm.value === null ? 'Unavailable' : alarm.value) +
                              ' · ' +
                              alarm.severity,
                ),
            );
            if (alarm.corrective_action)
                body.append(element('p', 'Fix: ' + alarm.corrective_action));
            const links = element('nav'),
                device = element('a', 'Device Details →');
            device.href =
                'inventory/controllers/device.php?id=' +
                alarm.device_id +
                '&view=1#' +
                ({ 'SNMP Traps': 'view-traps', Syslog: 'view-syslog', NetFlow: 'view-netflow' }[alarm.source] ||
                    'view-fcaps');
            links.append(device);
            if (alarm.alarm_key) {
                const record = element('a', 'Alarm Details →');
                record.href =
                    'alarms/controllers/alarms.php?view=' + encodeURIComponent(alarm.alarm_key);
                links.append(record);
            }
            if (alarm.graph_id) {
                const graph = element('a', 'Graph →');
                graph.href =
                    'inventory/controllers/device.php?id=' +
                    alarm.device_id +
                    '&view=1#view-graphs';
                links.append(graph);
            }
            body.append(links);
            detail.append(body);
            root.append(detail);
        }
        if (!root.children.length) root.append(element('p', 'No active alarms.'));
    }
    function ntpOverview() {
        const root = document.querySelector('#ntpOverview');
        root.replaceChildren();
        for (const device of readings.ntp || []) {
            const detail = element('details'),
                summary = element('summary'),
                heading = element('span'),
                body = element('div'),
                link = element('a', 'NTP Details →');
            heading.append(
                element('strong', device.name),
                element(
                    'small',
                    device.status +
                        ' · ' +
                        device.active_alarms +
                        (device.active_alarms === 1 ? ' active alarm' : ' active alarms'),
                ),
            );
            summary.append(heading);
            body.className = 'recent-detail';
            body.append(
                element('p', 'Source: ' + (device.source ?? 'Unavailable')),
                element(
                    'p',
                    'Clock offset: ' +
                        (device.offset_ms === null
                            ? 'Unavailable'
                            : Number(device.offset_ms).toFixed(3) + ' ms'),
                ),
                element('p', 'Stratum: ' + (device.stratum ?? 'Unavailable')),
                element('p', 'Last successful read: ' + (device.last_success ?? 'Unavailable')),
            );
            link.href = 'inventory/controllers/device.php?id=' + device.id + '&view=1#view-ntp';
            body.append(link);
            detail.append(summary, body);
            root.append(detail);
        }
        if (!root.children.length)
            root.append(element('p', 'No devices configured for NTP in this view.'));
    }
    function netflowTalkers() {
        const root = document.querySelector('#netflowTalkers');
        root.replaceChildren(
            element(
                'p',
                'Top source IPs by reported bytes per exporter over the last five minutes.',
            ),
        );
        const rows = readings.netflow_talkers || [];
        for (const row of rows) {
            const detail = element('details'),
                summary = element('summary'),
                heading = element('span'),
                body = element('div'),
                link = element('a', 'View exporter traffic');
            heading.append(
                element('strong', row.src_addr),
                element(
                    'small',
                    row.device + ' · ' + Number(row.bytes).toLocaleString('en-IN') + ' bytes',
                ),
            );
            summary.append(heading);
            body.className = 'recent-detail';
            link.href =
                'inventory/controllers/device.php?id=' + row.host_id + '&view=1#view-netflow';
            body.append(
                element('p', Number(row.flows).toLocaleString('en-IN') + ' flow records'),
                link,
            );
            detail.append(summary, body);
            root.append(detail);
        }
        if (!rows.length)
            root.append(element('p', 'No recent flows from enabled exporters in this view.'));
    }
    const recentCard = document.querySelector('[data-widget=recent]'),
        expandRecent = document.querySelector('#recentExpand');
    function collapseRecent() {
        recentCard.classList.remove('widget-expanded');
        expandRecent.setAttribute('aria-pressed', 'false');
        expandRecent.setAttribute('aria-label', 'Expand Recent Alarms');
    }
    expandRecent.addEventListener('click', () => {
        const expanded = recentCard.classList.toggle('widget-expanded');
        expandRecent.setAttribute('aria-pressed', String(expanded));
        expandRecent.setAttribute(
            'aria-label',
            expanded ? 'Collapse Recent Alarms' : 'Expand Recent Alarms',
        );
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') collapseRecent();
    });
    const portTip = document.querySelector('#dashboardPortTooltip');
    let tipTimer = null;
    function hidePortTip() {
        portTip.hidden = true;
        clearTimeout(tipTimer);
        document
            .querySelectorAll('.port-dot[aria-describedby]')
            .forEach((e) => e.removeAttribute('aria-describedby'));
    }
    const portLinkColors = {up:'#24a148', amber:'#ffb000', down:'#da1e28', unknown:'#8d8d8d'};
    function portDisplayTone(port, fresh) {
        const tone = port.display_state?.tone ?? (fresh ? port.link_tone : 'unknown');
        return Object.prototype.hasOwnProperty.call(portLinkColors, tone) ? tone : 'unknown';
    }
    function portLinkColor(port, fresh) {
        return portLinkColors[portDisplayTone(port, fresh)];
    }
    function portAvailability(port, fresh) {
        const tone = portDisplayTone(port, fresh);
        if (tone === 'up') return 'In use';
        if (tone === 'down' || tone === 'amber') return 'Unoccupied (link down)';
        return 'Unknown';
    }
    function portsOverview() {
        hidePortTip();
        const root = document.querySelector('#portsOverview');
        root.replaceChildren();
        const states = {
            1: 'Up',
            2: 'Down',
            3: 'Testing',
            4: 'Not reported by device',
            5: 'Dormant',
            6: 'Not present',
            7: 'Lower layer down',
        };
        for (const device of readings.ports || []) {
            const row = element('div'),
                name = element('a', device.name),
                dots = element('div');
            row.className = 'ports-device-row';
            name.href = 'inventory/controllers/device.php?id=' + device.id + '&view=1#view-ports';
            dots.className = 'port-dots';
            for (const port of device.ports.items) {
                const fresh = device.ports.fresh,
                    dot = element('button');
                dot.type = 'button';
                dot.className = 'port-dot';
                const display = port.display_state || {admin:fresh ? port.admin : null, oper:fresh ? port.oper : null, retained:[], reported_at:{}};
                const retained = display.retained || [];
                dot.style.background = portLinkColor(port, fresh);
                if (retained.length) { dot.style.outline = '2px dashed #8d8d8d'; dot.style.outlineOffset = '2px'; }
                dot.setAttribute(
                    'aria-label',
                    device.name +
                        ' · ' +
                        port.name +
                        ' · ' +
                        (display.status || port.status) +
                        (retained.length ? ' · Last reported' : '') +
                        (display.conflict ? ' · Admin DOWN / Oper UP' : '') +
                        ' · Alarm: ' +
                        (port.alarm_state || 'Unmonitored'),
                );
                function show() {
                    clearTimeout(tipTimer);
                    portTip.replaceChildren();
                    const speed = (port.high_speed_mbps || 0) * 1000000 || port.speed_bps || 0;
                    const capacity =
                        speed >= 1e9
                            ? (speed / 1e9).toLocaleString() + ' Gbps'
                            : speed >= 1e6
                              ? (speed / 1e6).toLocaleString() + ' Mbps'
                              : speed > 0
                                ? speed + ' bps'
                                : '';
                    const suffix =
                        Number(port.type) === 24
                            ? ' (Loopback)'
                            : fresh && capacity
                              ? ' (' + capacity + ')'
                              : '';
                    const admin = {1:'Up', 2:'Down', 3:'Testing'}[display.admin] || 'Unknown';
                    const operational = (fresh && !retained.includes('oper') ? port.oper_note : '') ||
                        states[display.oper] || 'Unknown';
                    function reportedText(value, field) {
                        if (!retained.includes(field)) return value;
                        const timestamp = display.reported_at?.[field];
                        return value + ' (last reported' + (timestamp > 0 ? ' ' + new Date(timestamp * 1000).toLocaleString() : '') + ')';
                    }
                    const availability = portAvailability(port, fresh),
                        list = element('dl');
                    for (const [label, value] of [
                        ['Interface Name', device.name + ' · ' + port.name + suffix],
                        ['Admin Status', reportedText(admin, 'admin')],
                        ['Operational Status', reportedText(operational, 'oper')],
                        ...(display.conflict ? [['Device reading', 'Admin DOWN / Oper UP']] : []),
                        ['Availability', availability],
                        ['Alarm state', port.alarm_state || 'Unmonitored'],
                        ['Status collected', retained.length ? 'Last reported; awaiting current reading' : fresh && device.ports.collected ? new Date(device.ports.collected * 1000).toLocaleString() : 'No current reading'],
                    ]) {
                        const dt = element('dt', label),
                            dd = element('dd', value);
                        if (label === 'Admin Status' || label === 'Operational Status')
                            dd.style.color = value.startsWith('Up')
                                ? portLinkColors.up
                                : (value.startsWith('Down') || value.startsWith('Lower layer down'))
                                  ? portLinkColors.down
                                  : ['Testing', 'Dormant', 'Not present'].includes(value)
                                    ? '#946200'
                                    : '#6f6f6f';
                        if (label === 'Availability' && availability === 'Unoccupied (link down)')
                            dd.style.color = '#946200';
                        list.append(dt, dd);
                    }
                    portTip.append(list);
                    portTip.hidden = false;
                    dot.setAttribute('aria-describedby', 'dashboardPortTooltip');
                    const box = dot.getBoundingClientRect(),
                        tip = portTip.getBoundingClientRect();
                    portTip.style.left =
                        Math.max(8, Math.min(box.left, innerWidth - tip.width - 8)) + 'px';
                    portTip.style.top =
                        (box.bottom + 8 + tip.height < innerHeight
                            ? box.bottom + 8
                            : Math.max(8, box.top - tip.height - 8)) + 'px';
                }
                dot.addEventListener('pointerenter', show);
                dot.addEventListener('focus', show);
                dot.addEventListener('click', show);
                dot.addEventListener('pointerleave', () => {
                    tipTimer = setTimeout(hidePortTip, 180);
                });
                dot.addEventListener('blur', hidePortTip);
                dots.append(dot);
            }
            row.append(name, dots);
            root.append(row);
        }
        if (!root.children.length)
            root.append(
                element('p', 'No interfaces reported for the current device configurations.'),
            );
        else {
            const legend = element('div');
            legend.className = 'ports-status-legend';
            legend.setAttribute('aria-label', 'Port status legend');
            for (const [tone, label] of [['up','Oper up'], ['amber','Admin up / Oper down'],
                ['down','Oper down / Admin down or unknown'], ['unknown','Oper status unknown']]) {
                const item = element('span'), key = element('i');
                key.setAttribute('aria-hidden','true');
                key.style.background = portLinkColors[tone];
                item.append(key, document.createTextNode(label));
                legend.append(item);
            }
            legend.append(element('span', 'Dashed outline: last reported'));
            root.append(legend);
        }
    }
    portTip.addEventListener('pointerenter', () => clearTimeout(tipTimer));
    portTip.addEventListener('pointerleave', hidePortTip);
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') hidePortTip();
    });
    document.addEventListener('click', (e) => {
        if (!e.target.closest('.port-dot') && !portTip.contains(e.target)) hidePortTip();
    });
    grid.addEventListener('scroll', hidePortTip);
    const portsCard = document.querySelector('[data-widget=ports]'),
        portsExpand = document.querySelector('#portsExpand');
    portsExpand.addEventListener('click', () => {
        hidePortTip();
        const expanded = portsCard.classList.toggle('widget-expanded');
        portsExpand.setAttribute('aria-pressed', String(expanded));
        portsExpand.setAttribute(
            'aria-label',
            expanded ? 'Collapse Ports Overview' : 'Expand Ports Overview',
        );
    });
    function collapsePorts() {
        hidePortTip();
        portsCard.classList.remove('widget-expanded');
        portsExpand.setAttribute('aria-pressed', 'false');
        portsExpand.setAttribute('aria-label', 'Expand Ports Overview');
    }
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') collapsePorts();
    });
    function workflowCharts() {
        for (const key of ['ack', 'escalation']) {
            const chart = document.querySelector('#' + key + 'Donut'),
                legend = document.querySelector('#' + key + 'Legend'),
                values = Object.entries(readings[key]),
                total = values.reduce((sum, [, count]) => sum + count, 0);
            chart.replaceChildren();
            legend.replaceChildren();
            const radius = 59,
                circumference = 2 * Math.PI * radius;
            chart.append(
                svg('circle', {
                    cx: 90,
                    cy: 90,
                    r: radius,
                    fill: 'none',
                    stroke: total > 0 ? '#eceef2' : '#b5cdff',
                    'stroke-width': 29,
                }),
            );
            let offset = 0;
            values.forEach(([name, count], i) => {
                const color = i === 0 ? '#155cff' : '#b5cdff';
                if (count > 0 && total > 0) {
                    const length = (count / total) * circumference;
                    chart.append(
                        svg('circle', {
                            cx: 90,
                            cy: 90,
                            r: radius,
                            fill: 'none',
                            stroke: color,
                            'stroke-width': 29,
                            'stroke-dasharray': length + ' ' + (circumference - length),
                            'stroke-dashoffset': -offset,
                            transform: 'rotate(-90 90 90)',
                        }),
                    );
                    offset += length;
                }
                const item = element('li'),
                    dot = element('i');
                dot.style.background = color;
                item.append(
                    dot,
                    element('span', name === 'Not_Ack' ? 'Not Ack' : name),
                    element('b', count === null ? 'Unknown' : String(count)),
                );
                legend.append(item);
            });
            chart.append(
                svg(
                    'text',
                    { x: 90, y: 98, 'text-anchor': 'middle', 'font-size': 26, fill: '#222' },
                    total,
                ),
            );
            chart.setAttribute(
                'aria-label',
                total +
                    ' active alarms; ' +
                    values
                        .map(
                            ([name, count]) =>
                                (name === 'Not_Ack' ? 'Not Ack' : name) +
                                ': ' +
                                (count === null ? 'Unknown' : count),
                        )
                        .join(', '),
            );
            const note = document.querySelector('#' + key + 'Note');
            note.textContent =
                total > 0
                    ? key === 'ack'
                        ? ''
                        : 'Escalation status has not been recorded.'
                    : 'No active alarms.';
            note.hidden = !note.textContent;
        }
    }
    document.querySelectorAll('[data-alarm-mode]').forEach((button) =>
        button.addEventListener('click', () => {
            mode = button.dataset.alarmMode;
            document
                .querySelectorAll('[data-alarm-mode]')
                .forEach((b) => b.setAttribute('aria-pressed', String(b === button)));
            alarms();
        }),
    );
    let inventoryCursor = Math.max(
        0,
        ...(readings.inventory_changes || []).map((row) => Number(row.id)),
    );
    function inventoryChanges() {
        const rows = (readings.inventory_changes || []).filter(
            (row) => Number(row.id) > inventoryCursor,
        );
        inventoryCursor = Math.max(inventoryCursor, ...rows.map((row) => Number(row.id)));
        if (rows.length && typeof window.icctShowMessage === 'function')
            window.icctShowMessage({
                title: 'Device Mgmt updated',
                text:
                    rows
                        .slice(0, 3)
                        .map((row) => row.description + ' · ' + row.event)
                        .join('; ') +
                    (rows.length > 3 ? ' · ' + (rows.length - 3) + ' more changes' : ''),
            });
    }
    let refreshPending = false;
    async function refreshReadings(manual = false) {
        if (refreshPending || (!manual && document.hidden)) return;
        refreshPending = true;
        const buttons = [document.querySelector('#birdsRefresh'), document.querySelector('#dashboardRefresh')];
        buttons.forEach((button) => { button.disabled = true; });
        try {
            const url = siteUrl(data.site_id);
            url.searchParams.set('dashboard_readings', '1');
            if (widgets().includes('ntp')) url.searchParams.set('ntp_widget', '1');
            if (widgets().includes('netflow_talkers'))
                url.searchParams.set('netflow_talkers_widget', '1');
            const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: window.icctReadingSignal?.() });
            if (!response.ok) throw Error();
            const next = await response.json();
            readings = next;
            if (next.device_counts)
                document.dispatchEvent(
                    new CustomEvent('icct:device-counts', { detail: next.device_counts }),
                );
            if (next.lnms)
                document.dispatchEvent(
                    new CustomEvent('icct:lnms-readings', { detail: next.lnms }),
                );
            document.dispatchEvent(
                new CustomEvent('icct:alarm-readings', { detail: next.device_alarms || [] }),
            );
            radar();
            alarms();
            workflowCharts();
            frequentAlarms();
            recentAlarms();
            ntpOverview();
            netflowTalkers();
            portsOverview();
            problematicDevices();
            inventoryChanges();
            packCards();
            if (manual) reportStatus();
        } catch (e) {
            reportStatus('Widget refresh failed. Showing last received readings.');
        } finally {
            refreshPending = false;
            buttons.forEach((button) => { button.disabled = false; });
        }
    }
    document.querySelector('#birdsRefresh').addEventListener('click', () => refreshReadings(true));
    document.querySelector('#dashboardRefresh').addEventListener('click', () => {
        document.dispatchEvent(new Event('icct:refresh-topology'));
        refreshReadings(true);
    });
    let readingsTimer;
    function scheduleReadings(seconds) {
        window.icctRefreshMs = seconds * 1000;
        clearInterval(readingsTimer);
        readingsTimer = setInterval(refreshReadings, Math.max(5, seconds) * 1000);
        document.dispatchEvent(new CustomEvent('icct:refresh-interval', { detail: seconds }));
    }
    scheduleReadings(Number(preferences.refresh_seconds) || 30);
    document.querySelector('#dashboardRefreshSettings')?.addEventListener('submit', async event => {
        event.preventDefault();
        const form = event.currentTarget;
        const button = form.querySelector('button');
        if (button.disabled) return;
        button.disabled = true;
        const previous = preferences.refresh_seconds;
        preferences.refresh_seconds = form.elements.seconds.valueAsNumber;
        if (await save()) {
            scheduleReadings(preferences.refresh_seconds);
            showSavedMessage('Live refresh interval saved.');
        } else {
            preferences.refresh_seconds = previous;
            showSavedMessage('Could not save the refresh interval. Try again.', true);
        }
        button.disabled = false;
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshReadings();
    });
    layout();
    radar();
    alarms();
    workflowCharts();
    frequentAlarms();
    recentAlarms();
    ntpOverview();
    netflowTalkers();
    portsOverview();
    problematicDevices();
    inventoryChanges();
    if (configurationPage) showConfigurationList();
})();
