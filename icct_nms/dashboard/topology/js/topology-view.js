(function () {
    'use strict';
    const source = document.querySelector('#topologyData');
    if (!source) return;
    const data = JSON.parse(source.textContent),
        stage = document.querySelector('#topologyStage'),
        canvas = document.querySelector('#topologyCanvas'),
        cards = document.querySelector('#topologyDevices'),
        svg = document.querySelector('#topologyLinks'),
        surface = document.querySelector('#topologySurface'),
        save = document.querySelector('#topologySave'),
        message = document.querySelector('#topologyMessage'),
        dialog = document.querySelector('#topologyDraftDialog');
    let panel = document.querySelector('#icct-panel-topology'),
        view = 'topology';
    function assetForDevice(device) {
        return view === 'image' ? device.image_asset || '' : device.network_asset || '';
    }
    let editing = false,
        busy = false,
        scale = 1,
        dirty = false,
        pending = null,
        bypass = false,
        drag = null;
    function isCoreDevice(device) {
        return Number(device.id) === Number(data.core_id);
    }
    const devices = data.devices,
        positions = {},
        core = devices.find(isCoreDevice);
    const others = devices.filter((d) => !isCoreDevice(d)),
        cols = Math.max(4, Math.ceil(Math.sqrt(others.length * 1.15))),
        rows = Math.ceil(others.length / cols);
    others.forEach((d, i) => {
        const row = Math.floor(i / cols),
            col = i % cols;
        positions[d.id] = [
            0.08 + (col * 0.84) / Math.max(1, cols - 1),
            row < Math.ceil(rows / 2)
                ? 0.08 + (row * 0.32) / Math.max(1, Math.ceil(rows / 2) - 1)
                : 0.6 +
                  ((row - Math.ceil(rows / 2)) * 0.32) /
                      Math.max(1, rows - Math.ceil(rows / 2) - 1),
        ];
    });
    if (core) positions[core.id] = [0.5, 0.5];
    Object.entries(data.layout).forEach(([id, p]) => {
        if (positions[id] && Number(id) !== Number(core?.id)) positions[id] = p;
    });
    let saved = structuredClone(positions);
    const severityColors = icctSeverityColors;
    function el(tag, cls, text) {
        const e = document.createElement(tag);
        e.className = cls;
        if (text !== undefined) e.textContent = text;
        return e;
    }
    function updateDeviceStatus(status) {
        const state = document.querySelector('#topologyDeviceStatus');
        state.className = 'device-status ' + window.icctStatusClass(status);
        state.textContent = status === 'Up' ? 'Online' : status === 'Down' ? 'Offline' : status;
    }
    function showDevice(d, refreshed = false) {
        const detail = document.querySelector('#topologyDeviceDialog');
        detail.dataset.deviceId = String(d.id);
        document.querySelector('#topologyDeviceTitle').textContent = d.name;
        document.querySelector('#topologyDeviceAddress').textContent = d.address;
        updateDeviceStatus(d.status);
        const image = document.querySelector('#topologyDeviceImage');
        const popupAsset = d.image_asset || d.network_asset || '';
        image.hidden = !popupAsset;
        if (popupAsset) image.src = popupAsset;
        else image.removeAttribute('src');
        image.alt = d.name;
        const summary = document.querySelector('#topologyDeviceSummary');
        summary.replaceChildren();
        [
            'System Uptime (DD:HH:MM:SS)',
            'Device Type/Model',
            'Polling Interval (Sec)',
            'Serial Number',
            'Rack Placement',
        ].forEach((label) => {
            const value = d.summary?.[label];
            const row = el('div', '');
            row.append(
                el('dt', '', label),
                el('dd', '', value === null || value === undefined || value === '' ? '—' : String(value)),
            );
            summary.append(row);
        });
        const capacity = document.querySelector('#topologyDeviceCapacity');
        capacity.replaceChildren();
        [
            'Switching Capacity (Tbps)',
            'Forwarding Rate (Bpps)',
            'Hardware Redundancy (W)',
            'Table Scale (TCAM / FIB)',
        ].forEach((label) => {
            const row = el('div', '');
            row.append(
                el('dt', '', label),
                el(
                    'dd',
                    '',
                    d.capacity?.[label] === null || d.capacity?.[label] === undefined
                        ? '—'
                        : Number(d.capacity[label]).toLocaleString(undefined, {
                              maximumFractionDigits: 3,
                          }),
                ),
            );
            capacity.append(row);
        });
        const alarms = document.querySelector('#topologyDeviceAlarms');
        alarms.replaceChildren();
        Object.entries(severityColors).forEach(([severity, color]) => {
            const badge = el('span', ''),
                dot = el('i', '');
            dot.style.background = color;
            badge.append(
                dot,
                document.createTextNode(
                    (severity === 'Warning'
                        ? 'Warn'
                        : severity === 'Information'
                          ? 'Info'
                          : severity) +
                        ': ' +
                        (d.fault_counts?.[severity] || 0),
                ),
            );
            alarms.append(badge);
        });
        const links = document.querySelector('#topologyDeviceLinks');
        links.replaceChildren();
        for (const [label, tab] of [
            ['Device Details', 'details'],
            ['Graphs', 'graphs'],
            ['Active Alarms', 'fcaps'],
        ]) {
            const a = el('a', '', label + ' →');
            a.href =
                'inventory/controllers/device.php?id=' +
                encodeURIComponent(d.id) +
                '&view=1#view-' +
                tab;
            links.append(a);
        }
        if (!detail.open) detail.showModal();
        if (
            !refreshed &&
            !document.documentElement.dataset.staticPreview &&
            source.dataset.summaryUrl
        ) {
            detail.dataset.summaryState = 'loading';
            fetch(source.dataset.summaryUrl + '?device_summary=' + encodeURIComponent(d.id), {
                credentials: 'same-origin',
                cache: 'no-store', signal: window.icctReadingSignal?.(),
            })
                .then((response) => {
                    if (!response.ok) throw new Error('Summary unavailable');
                    return response.json();
                })
                .then((fresh) => {
                    if (detail.open && detail.dataset.deviceId === String(d.id)) {
                        const latest = devices.find(device => device.id === d.id);
                        const status = latest && latest !== d ? latest.status : fresh.status ?? d.status;
                        showDevice({ ...d, ...fresh, status }, true);
                        detail.dataset.summaryState = 'current';
                    }
                })
                .catch(() => {
                    if (detail.dataset.deviceId === String(d.id))
                        detail.dataset.summaryState = 'unavailable';
                });
        }
    }
    function alarmTitle(device) {
        const highest = device.alarm;
        if (!highest) return 'No active fault';
        const title = highest.severity + ': ' + highest.message;
        const trap = device.latest_trap;
        if (!trap) return title;
        const detail = 'SNMP Traps · ' + trap.severity + ' · ' + trap.name;
        return highest.message === trap.name && highest.severity === trap.severity
            ? detail : title + '\n' + detail;
    }
    function render() {
        cards.replaceChildren();
        canvas.style.transform = 'scale(' + scale + ')';
        canvas.style.width = '100%';
        canvas.style.height = '100%';
        const w = canvas.clientWidth,
            h = canvas.clientHeight;
        // Fit dense inventories without changing the saved device coordinates.
        const sizes = { square: [52, 52], rectangle: [64, 52], wide: [156, 44], tall: [44, 72] };
        const dimensions = devices.map((d) => {
            const shape = d.shape || (isCoreDevice(d) ? 'wide' : 'rectangle');
            const size = sizes[shape] || sizes.rectangle;
            return assetForDevice(d)
                ? [
                      size[0],
                      assetForDevice(d).includes('/uploads/')
                          ? shape === 'tall'
                              ? 92
                              : 76
                          : shape === 'tall'
                            ? 76
                            : shape === 'wide'
                              ? 52
                              : 60,
                  ]
                : size;
        });
        const maxWidth = Math.max(1, ...dimensions.map((s) => s[0])),
            maxHeight = Math.max(1, ...dimensions.map((s) => s[1]));
        const halfRows = Math.ceil(rows / 2),
            rowGap = halfRows > 1 ? (h * 0.32) / (halfRows - 1) : h * 0.2;
        const densityScale =
            devices.length > 20
                ? Math.min(
                      1,
                      ((w * 0.84) / Math.max(1, cols - 1) - 8) / maxWidth,
                      (rowGap - 8) / maxHeight,
                  )
                : 1;
        canvas.style.setProperty('--topology-device-scale', String(Math.max(0.15, densityScale)));
        devices.forEach((d) => {
            const card = el(
                'div',
                'topology-device ' +
                    window.icctStatusClass(d.status) +
                    ' shape-' +
                    (['square', 'rectangle', 'wide', 'tall'].includes(d.shape)
                        ? d.shape
                        : isCoreDevice(d)
                          ? 'wide'
                          : 'rectangle'),
            );
            card.dataset.deviceId = d.id;
            card.classList.toggle('fixed-core', isCoreDevice(d));
            card.tabIndex = 0;
            card.setAttribute('role', 'button');
            card.setAttribute('aria-label', d.name + ' · ' + d.status);
            const discovery = (d.discovery || []).filter(row => ['cdp', 'lldp', 'routes'].includes(row.method));
            card.title = [d.name + ' · ' + d.status, ...discovery.map(row =>
                row.label + ' · ' + row.status + (row.count == null ? '' : ' (' + row.count + ')')
            )].join('\n');
            card.style.left = positions[d.id][0] * 100 + '%';
            card.style.top = positions[d.id][1] * 100 + '%';
            card.classList.toggle('has-device-image', !!assetForDevice(d)?.includes('/uploads/'));
            card.classList.toggle('has-device-asset', !!assetForDevice(d));
            const heading = el('div', 'topology-device-heading');
            heading.append(el('strong', '', d.short_name || d.name));
            card.append(heading);
            if (assetForDevice(d)) {
                const icon = el('img', 'topology-device-icon');
                icon.src = assetForDevice(d);
                icon.alt = '';
                icon.draggable = false;
                icon.addEventListener('error', () => {
                    icon.hidden = true;
                    card.classList.remove('has-device-image', 'has-device-asset');
                });
                card.append(icon);
            }
            const badge = el('span', 'topology-alarm', String(d.fault_count || 0));
            badge.style.background = d.alarm ? severityColors[d.alarm.severity] || '#aaa' : 'white';
            badge.title = alarmTitle(d);
            card.append(badge);
            card.addEventListener('click', () => {
                if (!editing && !busy) showDevice(d);
            });
            card.addEventListener('pointerdown', (e) => {
                if (!editing || busy || isCoreDevice(d) || e.button !== 0) return;
                e.preventDefault();
                drag = { id: d.id, card };
                card.setPointerCapture(e.pointerId);
                card.classList.add('dragging');
            });
            card.addEventListener('pointermove', (e) => {
                if (!drag || drag.id !== d.id) return;
                const rect = canvas.getBoundingClientRect();
                positions[d.id] = [
                    Math.max(0.05, Math.min(0.95, (e.clientX - rect.left) / rect.width)),
                    Math.max(0.07, Math.min(0.93, (e.clientY - rect.top) / rect.height)),
                ];
                card.style.left = positions[d.id][0] * 100 + '%';
                card.style.top = positions[d.id][1] * 100 + '%';
                lines();
            });
            function finish() {
                if (!drag) return;
                drag = null;
                card.classList.remove('dragging');
                dirty = JSON.stringify(positions) !== JSON.stringify(saved);
                controls();
            }
            card.addEventListener('pointerup', finish);
            card.addEventListener('pointercancel', finish);
            card.addEventListener('keydown', (e) => {
                if (!editing && ['Enter', ' '].includes(e.key)) {
                    e.preventDefault();
                    showDevice(d);
                    return;
                }
                if (
                    !editing ||
                    busy ||
                    isCoreDevice(d) ||
                    !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(e.key)
                )
                    return;
                e.preventDefault();
                const p = positions[d.id];
                p[0] = Math.max(
                    0.05,
                    Math.min(
                        0.95,
                        p[0] + (e.key === 'ArrowLeft' ? -0.01 : e.key === 'ArrowRight' ? 0.01 : 0),
                    ),
                );
                p[1] = Math.max(
                    0.07,
                    Math.min(
                        0.93,
                        p[1] + (e.key === 'ArrowUp' ? -0.01 : e.key === 'ArrowDown' ? 0.01 : 0),
                    ),
                );
                dirty = true;
                render();
                cards.querySelector('[data-device-id="' + d.id + '"]').focus();
            });
            cards.append(card);
        });
        svg.setAttribute('viewBox', '0 0 ' + w + ' ' + h);
        lines();
        controls();
    }
    const linkTip = el('div', 'topology-link-tooltip');
    linkTip.id = 'topologyLinkTooltip';
    linkTip.setAttribute('role', 'tooltip');
    linkTip.hidden = true;
    surface.append(linkTip);
    let activeLink = null,
        linkRequest = 0,
        linkTimer = null,
        linkRefreshMs = window.icctRefreshMs;
    function hideLink() {
        clearTimeout(linkTimer);
        linkRequest++;
        activeLink?.classList.remove('active-link');
        activeLink = null;
        linkTip.hidden = true;
    }
    function bandwidth(value) {
        if (value === null || value === undefined) return 'Unavailable';
        const units = ['bps', 'Kbps', 'Mbps', 'Gbps', 'Tbps'];
        let n = Number(value),
            i = 0;
        while (n >= 1000 && i < 4) {
            n /= 1000;
            i++;
        }
        return n.toLocaleString(undefined, { maximumFractionDigits: 2 }) + ' ' + units[i];
    }
    function appendProtocols(section, reading) {
        const when = epoch => new Date(epoch * 1000).toLocaleString();
        const add = (title, entries) => {
            section.append(el('b', '', title));
            const rows = el('dl', '');
            for (const [label, value] of Object.entries(entries)) {
                if (value != null) rows.append(el('dt', '', label), el('dd', '', String(value)));
            }
            section.append(rows);
        };
        if (reading.settings) add('Device settings', reading.settings);
        const ping = reading.diagnostics;
        if (ping) {
            add('Diagnostics · device', {
                Source: ping.source,
                Reachability: ping.reachability ?? 'Unknown',
                Latency: ping.latency_ms == null ? 'Unavailable' : Number(ping.latency_ms.toFixed(3)) + ' ms',
                'Packet loss': ping.packet_loss == null ? 'Unavailable' : Number(ping.packet_loss.toFixed(2)) + '%',
                'Last diagnostic': ping.last_ping || ping.at || ping.last_at ? when(ping.last_ping || ping.at || ping.last_at) : 'Unavailable',
                'Graph updated': ping.last_ping && ping.at ? when(ping.at) : null,
                Sample: ping.previous ? 'Last complete interval' : null,
            });
        }
        const flow = reading.netflow;
        if (!flow) return;
        const protocols = flow.protocols?.map(p => ({1:'ICMP',6:'TCP',17:'UDP',58:'ICMPv6'})[p] ?? p);
        add('NetFlow · 5 min', {
            'Device records (RRD)': flow.device_records,
            'RRD updated': flow.at ? when(flow.at) : null,
            Status: flow.state,
            Interface: flow.latest ? reading.port : null,
            'Active flows': flow.active,
            'Records in / out': flow.latest ? flow.inbound + ' / ' + flow.outbound : null,
            'Top sources': flow.hosts?.join(', '),
            'Top destinations': flow.destinations?.join(', '),
            'Top applications': flow.applications?.join(', '),
            'Top protocols': protocols?.join(', '),
            'Last flow': flow.latest ? when(flow.latest) : null,
        });
    }
    function showLink(link, anchor, event) {
        if (editing) return;
        clearTimeout(linkTimer);
        const request = ++linkRequest;
        activeLink?.classList.remove('active-link');
        activeLink = anchor;
        anchor.classList.add('active-link');
        linkTip.replaceChildren();
        linkTip.append(el('strong', '', link.label || 'Network link'));
        const rect = anchor.getBoundingClientRect();
        const left = event?.clientX ?? rect.left + rect.width / 2,
            top = event?.clientY ?? rect.top;
        linkTip.hidden = false;
        linkTip.style.left = Math.max(8, Math.min(left + 14, window.innerWidth - 350)) + 'px';
        linkTip.style.top = Math.max(8, Math.min(top + 14, window.innerHeight - 300)) + 'px';
        const heading = current => {
            linkTip.replaceChildren(el('strong', '', current.label || 'Network link'));
            if (current.protocol === 'routes') {
                linkTip.append(el('p', '', 'Outgoing interface · ' + current.source_port),
                    el('p', '', 'Next hop · ' + current.gateway),
                    el('p', '', 'Last observed · ' + current.observed));
            } else {
                linkTip.append(el('p', '', 'Link status · ' + (current.status || 'Unknown')));
            }
        };
        heading(link);
        const loading = el('p', '', 'Loading link readings…');
        linkTip.append(loading);
        function refresh() {
            fetch(
                'dashboard/controllers/topology.php?link_source=' +
                    encodeURIComponent(link.source) +
                    '&link_target=' +
                    encodeURIComponent(link.target) +
                    '&link_id=' +
                    encodeURIComponent(link.id),
                { credentials: 'same-origin', cache: 'no-store', signal: window.icctReadingSignal?.() },
            )
                .then((r) => {
                    if (!r.ok) throw Error();
                    return r.json();
                })
                .then((fresh) => {
                    if (!activeLink || request !== linkRequest) return;
                    const scrollTop = linkTip.scrollTop;
                    heading(fresh);
                    (fresh.readings || []).forEach((reading, i) => {
                        const device = devices.find(
                            (d) => Number(d.id) === Number(i ? link.target : link.source),
                        );
                        const section = el('section', '');
                        section.append(
                            el(
                                'b',
                                '',
                                (device?.name || 'Device') +
                                    (reading.port === 'Not specified' ? '' : ' · ' + reading.port),
                            ),
                        );
                        if (reading.measurement_message)
                            section.append(el('p', '', reading.measurement_message));
                        if (reading.device_only) section.append(el('p', '', 'Routed next hop'));
                        else if (!reading.available)
                            section.append(el('p', '', 'Bandwidth: unavailable'));
                        else {
                            const rows = el('dl', '');
                            const values = {
                                Source: reading.bandwidth_source || 'SNMP interface',
                                'Port status': reading.status || 'Unknown',
                                Capacity: bandwidth(reading.capacity_bps),
                                Inbound: bandwidth(reading.in_bps),
                                Outbound: bandwidth(reading.out_bps),
                                Updated: reading.collected,
                                'Sample interval': reading.sample_seconds === null ? '—' : reading.sample_seconds + ' seconds',
                                'Interface index': reading.ifindex,
                                'Sample start': reading.sample_started ? new Date(reading.sample_started * 1000).toLocaleString() : '—',
                                'Sample end': reading.sample_ended ? new Date(reading.sample_ended * 1000).toLocaleString() : '—',
                            };
                            if (reading.capacity_bps > 0) {
                                for (const dir of ['in', 'out'])
                                    if (reading[dir + '_bps'] !== null)
                                        values[
                                            dir === 'in'
                                                ? 'Inbound utilization'
                                                : 'Outbound utilization'
                                        ] =
                                            (
                                                (reading[dir + '_bps'] / reading.capacity_bps) *
                                                100
                                            ).toLocaleString(undefined, { maximumSignificantDigits: 3 }) + '%';
                            }
                            Object.entries(values).forEach(([name, value]) => {
                                rows.append(el('dt', '', name), el('dd', '', value));
                            });
                            section.append(rows);
                        }
                        appendProtocols(section, reading);
                        linkTip.append(section);
                    });
                    linkTip.scrollTop = scrollTop;
                    linkTip.style.top =
                        Math.max(
                            8,
                            Math.min(top + 14, window.innerHeight - linkTip.offsetHeight - 8),
                        ) + 'px';
                })
                .catch(() => {
                    if (activeLink && request === linkRequest) {
                        heading(link);
                        linkTip.append(el('p', '', 'Readings unavailable'));
                    }
                })
                .finally(() => {
                    if (activeLink && request === linkRequest)
                        linkTimer = setTimeout(refresh, linkRefreshMs);
                });
        }
        refresh();
    }
    // Place preset symbols just outside each card, including on scaled Image View cards.
    function endpointSymbols(path, link, bounds) {
        if (!['circle', 'square', 'arrow'].includes(link.symbol)) return;
        const length = path.getTotalLength();
        for (const end of ['source', 'target']) {
            const box = bounds.get(String(link[end]));
            if (!box) continue;
            const at = distance => path.getPointAtLength(end === 'source' ? distance : length - distance);
            const center = at(0);
            let lo = 0, hi = length / 2;
            for (let i = 0; i < 12; i++) {
                const mid = (lo + hi) / 2, point = at(mid);
                if (Math.abs(point.x - center.x) <= box.width / 2 + 5 &&
                    Math.abs(point.y - center.y) <= box.height / 2 + 5) lo = mid;
                else hi = mid;
            }
            if (hi >= length / 2) continue;
            const p = at(hi), next = at(hi + 1);
            const marker = document.createElementNS(svg.namespaceURI, 'path');
            const shape = { circle: 'M-4 0a4 4 0 1 0 8 0a4 4 0 1 0 -8 0',
                square: 'M-4 -4h8v8h-8z', arrow: 'M4 -4L-2 0L4 4' };
            marker.setAttribute('d', shape[link.symbol]);
            marker.setAttribute('transform', 'translate(' + p.x + ' ' + p.y + ') rotate(' +
                Math.atan2(next.y - p.y, next.x - p.x) * 180 / Math.PI + ')');
            marker.style.stroke = link.color;
            marker.style.strokeWidth = '2';
            if (link.symbol !== 'arrow') marker.style.fill = link.color;
            marker.setAttribute('aria-hidden', 'true');
            svg.append(marker);
        }
    }
    function lines() {
        // Rebind an open tooltip to its redrawn path without interrupting its request.
        const selectedId = editing ? null : activeLink?.dataset.linkId;
        let replacement = null;
        svg.replaceChildren();
        const w = canvas.clientWidth,
            h = canvas.clientHeight;
        // Group once so drawing parallel cables stays linear in the link count.
        const groups = new Map(),
            offsets = new Map();
        const bounds = new Map();
        const density = Number(canvas.style.getPropertyValue('--topology-device-scale')) || 1;
        for (const card of cards.children) {
            bounds.set(card.dataset.deviceId, { width: card.offsetWidth * density, height: card.offsetHeight * density });
        }
        const visible = [...data.links, ...(data.routed_links || [])];
        for (const link of visible) {
            const pair = [link.source, link.target].sort((a,b) => a-b).join(':');
            if (!groups.has(pair)) groups.set(pair, []);
            groups.get(pair).push(link);
        }
        for (const parallel of groups.values()) {
            parallel.forEach((link, index) =>
                offsets.set(link, (index - (parallel.length - 1) / 2) * 18),
            );
        }
        visible.forEach((link) => {
            const offset = offsets.get(link);
            const a = positions[link.source],
                b = positions[link.target];
            if (!a || !b) return;
            const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            const x = a[0] * w,
                y = a[1] * h,
                X = b[0] * w,
                Y = b[1] * h,
                mid = (y + Y) / 2 + offset;
            if (link.protocol === 'routes') {
                const dx = X - x, dy = Y - y, length = Math.hypot(dx, dy) || 1;
                const bend = (link.source < link.target ? 1 : -1) * (32 + offset * 2);
                path.setAttribute('d', `M${x} ${y} Q${(x+X)/2 - bend*dy/length} ${(y+Y)/2 + bend*dx/length} ${X} ${Y}`);
                path.classList.add('routed-link');
            } else {
                if (Math.abs(X - x) < Math.abs(Y - y) && offset) {
                    const middle = (x + X) / 2 + offset;
                    path.setAttribute('d', `M${x} ${y} H${middle} V${Y} H${X}`);
                } else {
                    path.setAttribute('d', `M${x} ${y} V${mid} H${X} V${Y}`);
                }
                const health = { Up: '#21864a', Down: '#c83232', Disabled: '#454545' };
                path.style.stroke = health[link.status] || link.color || '#777';
                path.style.strokeWidth = '2';
                if (link.dash) path.style.strokeDasharray = link.dash;
            }
            svg.append(path);
            endpointSymbols(path, link, bounds);
            if (link.color && link.status === 'Unknown') {
                const point = path.getPointAtLength(path.getTotalLength() / 2);
                const dot = document.createElementNS(svg.namespaceURI, 'circle');
                dot.setAttribute('cx', point.x);
                dot.setAttribute('cy', point.y);
                dot.setAttribute('r', '4');
                dot.setAttribute('fill', '#777');
                dot.setAttribute('stroke', 'white');
                svg.append(dot);
            }
            const hit = path.cloneNode();
            hit.classList.add('topology-link-hit');
            hit.dataset.linkId = link.id;
            if (selectedId && selectedId === String(link.id)) replacement = hit;
            hit.style.stroke = 'transparent';
            hit.style.removeProperty('stroke-width');
            hit.style.strokeDasharray = 'none';
            hit.setAttribute('tabindex', '0');
            hit.setAttribute('aria-label', (link.protocol === 'routes' ? '' : 'Link bandwidth: ') + link.label +
                (link.status ? ' · Link status ' + link.status : ''));
            hit.setAttribute('aria-describedby', linkTip.id);
            hit.addEventListener('pointerenter', (e) => {
                if (!activeLink) showLink(link, hit, e);
            });
            hit.addEventListener('focus', () => {
                if (!activeLink) showLink(link, hit);
            });
            hit.addEventListener('keydown', (e) => {
                if (['Enter', ' '].includes(e.key)) {
                    e.preventDefault();
                    showLink(link, hit);
                }
            });
            hit.addEventListener('click', (e) => showLink(link, hit, e));
            svg.append(hit);
        });
        if (replacement) {
            activeLink = replacement;
            activeLink.classList.add('active-link');
        } else if (activeLink) hideLink();
    }
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') hideLink();
    });
    document.addEventListener('click', (e) => {
        if (!linkTip.contains(e.target) && !e.target.closest('.topology-link-hit')) hideLink();
    });
    document.addEventListener('icct:before-view-change', hideLink);
    function controls() {
        save.disabled = !dirty || busy;
        document.querySelector('#topologyDiscard').disabled = busy;
        document.querySelector('.topology-actions').hidden = !editing;
        document.querySelector('#topologyEdit').hidden = !data.management;
        document.querySelector('#topologyEdit').setAttribute('aria-pressed', String(editing));
        cards.classList.toggle('editing', editing);
    }
    function discard() {
        if (busy) return;
        Object.assign(positions, structuredClone(saved));
        dirty = false;
        editing = false;
        drag = null;
        message.textContent = '';
        render();
    }
    async function persist() {
        if (busy) return false;
        if (!dirty) return true;
        busy = true;
        controls();
        const body = new FormData(document.querySelector('#topologyToken'));
        body.set('topology_positions', JSON.stringify(positions));
        body.set('revision', data.revision);
        try {
            const response = await fetch('dashboard/controllers/topology.php', {
                    method: 'POST',
                    body,
                    credentials: 'same-origin',
                }),
                result = await response.json();
            if (!response.ok || !result.ok) throw Error(result.error || 'Unable to save layout.');
            data.revision = result.revision;
            saved = structuredClone(positions);
            dirty = false;
            message.textContent = '';
            icctToast({ title: 'Saved', text: 'Topology layout saved successfully.' });
            return true;
        } catch (e) {
            message.textContent = e.message;
            return false;
        } finally {
            busy = false;
            controls();
        }
    }
    function leave(action) {
        if (dirty) {
            pending = action;
            dialog.showModal();
        } else action();
    }
    dialog.querySelectorAll('[data-topology-choice]').forEach((b) =>
        b.addEventListener('click', async () => {
            const choice = b.dataset.topologyChoice;
            if (choice === 'save' && !(await persist())) return;
            if (choice === 'discard') discard();
            dialog.close();
            if (choice !== 'cancel' && pending) {
                const action = pending;
                pending = null;
                bypass = true;
                action();
                bypass = false;
            }
        }),
    );
    dialog.addEventListener('cancel', () => {
        pending = null;
    });
    save.addEventListener('click', async () => {
        if (await persist()) {
            editing = false;
            drag = null;
            render();
            document.querySelector('#topologyEdit').focus();
        }
    });
    document.querySelector('#topologyDiscard').addEventListener('click', () => {
        discard();
        document.querySelector('#topologyEdit').focus();
    });
    document.querySelector('#topologyEdit').addEventListener('click', () => {
        if (busy) return;
        const nextEditing = !editing;
        leave(() => {
            editing = nextEditing;
            render();
        });
    });
    [
        ['topologyZoomIn', 0.15],
        ['topologyZoomOut', -0.15],
    ].forEach(([id, delta]) =>
        document.getElementById(id).addEventListener('click', () => {
            scale = Math.max(0.6, Math.min(2, scale + delta));
            render();
        }),
    );
    document.querySelector('#topologyFit').addEventListener('click', () => {
        scale = 1;
        render();
    });
    document.querySelector('#topologyFullscreen').addEventListener('click', () => {
        if (document.fullscreenElement) document.exitFullscreen();
        else
            document
                .querySelector('.icct-map-panel')
                .requestFullscreen()
                .catch(() => {
                    message.textContent = 'Fullscreen is unavailable.';
                });
    });
    document.addEventListener('icct:before-view-change', (e) => {
        if (!panel.hidden && dirty && !bypass) {
            e.preventDefault();
            leave(() => e.detail.tab.click());
        }
    });
    document.addEventListener(
        'click',
        (e) => {
            const link = e.target.closest('a[href]');
            if (link && !panel.hidden && dirty && !bypass) {
                e.preventDefault();
                leave(() => {
                    window.location.href = link.href;
                });
            }
        },
        true,
    );
    window.addEventListener('beforeunload', (e) => {
        if (dirty) {
            e.preventDefault();
            e.returnValue = '';
        }
    });
    new ResizeObserver(() => {
        if (!panel.hidden) render();
    }).observe(stage);
    function alarmTotals() {
        const totals = { Critical: 0, Major: 0, Minor: 0, Warning: 0, Information: 0 };
        devices.forEach((d) => {
            Object.entries(d.fault_counts || {}).forEach(([severity, count]) => {
                if (severity in totals) totals[severity] += count;
            });
        });
        const alarms = document.querySelector('#topologyAlarms');
        alarms.replaceChildren();
        alarms.append(el('span', '', 'Total: ' + Object.values(totals).reduce((a, b) => a + b, 0)));
        Object.entries(totals).forEach(([name, count]) => {
            const item = el('span', '', name + ': ' + count);
            const dot = el('i', '');
            dot.style.background = severityColors[name];
            item.prepend(dot);
            alarms.append(item);
        });
    }
    document.addEventListener('icct:alarm-readings', (e) => {
        const updates = new Map(e.detail.map((d) => [Number(d.id), d]));
        devices.forEach((d) => {
            const update = updates.get(Number(d.id));
            if (!update) return;
            d.fault_counts = update.counts;
            d.fault_count = Object.values(update.counts).reduce((a, b) => a + b, 0);
            d.alarm = update.alarm;
            d.latest_trap = update.latest_trap;
            const badge = cards.querySelector('[data-device-id="' + d.id + '"] .topology-alarm');
            if (badge) {
                badge.textContent = String(d.fault_count);
                badge.style.background = d.alarm
                    ? severityColors[d.alarm.severity] || '#aaa'
                    : 'white';
                badge.title = alarmTitle(d);
            }
        });
        alarmTotals();
    });
    let topologyRefreshPending = false;
    async function refreshTopology() {
        if (
            topologyRefreshPending ||
            editing ||
            busy ||
            dirty ||
            panel.hidden ||
            document.documentElement.dataset.staticPreview
        )
            return;
        const scope = document.querySelector('#dashboardData');
        const filters = scope ? JSON.parse(scope.textContent) : {};
        const query = new URLSearchParams({
            topology_readings: '1',
            site_id: filters.site_id || 0,
        });
        if (filters.poller_id) query.set('poller_id', filters.poller_id);
        topologyRefreshPending = true;
        try {
            const response = await fetch('dashboard/controllers/topology.php?' + query, {
                credentials: 'same-origin',
                cache: 'no-store', signal: window.icctReadingSignal?.(),
            });
            if (!response.ok) throw Error('Discovery refresh unavailable.');
            const fresh = await response.json();
            if (editing || busy || dirty) return;
            fresh.devices.forEach((device, index) => {
                if (!positions[device.id])
                    positions[device.id] = fresh.layout[device.id] || [
                        0.08 + ((index % cols) * 0.84) / Math.max(1, cols - 1),
                        Math.min(0.92, 0.08 + Math.floor(index / cols) * 0.18),
                    ];
            });
            devices.splice(0, devices.length, ...fresh.devices);
            const detail = document.querySelector('#topologyDeviceDialog');
            if (detail.open) {
                const selected = devices.find(device => String(device.id) === detail.dataset.deviceId);
                if (selected) {
                    updateDeviceStatus(selected.status);
                    if (detail.dataset.summaryState !== 'loading') showDevice(selected);
                }
                else detail.close();
            }
            data.links = fresh.links;
            data.routed_links = fresh.routed_links;
            data.revision = fresh.revision;
            if (message.dataset.refreshError) {
                message.textContent = '';
                delete message.dataset.refreshError;
            }
            const ids = new Set(devices.map((device) => String(device.id)));
            Object.keys(positions).forEach((id) => {
                if (!ids.has(id)) delete positions[id];
            });
            saved = structuredClone(positions);
            alarmTotals();
            render();
        } catch (error) {
            message.textContent = error.message;
            message.dataset.refreshError = '1';
        } finally {
            topologyRefreshPending = false;
        }
    }
    let topologyRefreshTimer;
    function scheduleTopologyRefresh(seconds) {
        clearInterval(topologyRefreshTimer);
        linkRefreshMs = Math.max(5, Number(seconds) || window.icctRefreshMs / 1000) * 1000;
        topologyRefreshTimer = setInterval(refreshTopology, linkRefreshMs);
    }
    const dashboardConfig = document.querySelector('#dashboardData');
    scheduleTopologyRefresh(
        dashboardConfig ? JSON.parse(dashboardConfig.textContent).preferences.refresh_seconds : 30,
    );
    document.addEventListener('icct:refresh-interval', (event) =>
        scheduleTopologyRefresh(event.detail),
    );
    document.addEventListener('icct:refresh-topology', refreshTopology);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshTopology();
    });
    function selectTopologyView(next) {
        if (!['topology', 'image'].includes(next)) return;
        view = next;
        panel = document.querySelector('#icct-panel-' + next);
        panel.append(surface);
        surface.dataset.view = next;
        hideLink();
        render();
        setTimeout(refreshTopology, 0);
    }
    document.addEventListener('icct:view-change', (event) => selectTopologyView(event.detail.view));
    selectTopologyView(
        document.querySelector('.icct-view-tabs [aria-selected="true"]')?.dataset.view ||
            'topology',
    );
    alarmTotals();
    render();
})();
