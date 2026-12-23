<?php /** Read-only device presentation. All data is loaded after device access checks. */
$deviceViewPage = true;
$ntpFocusedView = isset($_GET['ntp_tab']);
$status = icct_backend_device_status_name($old);
$segment = db_fetch_cell_prepared('SELECT name FROM plugin_icct_nms_categories WHERE id=?', [
    $values['category_id'],
]);
$rackName = db_fetch_cell_prepared('SELECT name FROM plugin_icct_nms_racks WHERE id=?', [
    $values['rack_id'],
]);
$profile = [];
foreach (icct_nms_device_types() as $type) {
    if (
        (int) $type['category_id'] === (int) $values['category_id'] &&
        $type['name'] === $values['device_type']
    ) {
        $profile = $type;
        break;
    }
}
require_once __DIR__ . '/../discovery/services/onboarding_snapshot.php';
$profile = icct_nms_onboarding_type((int) $id, $values) ?? $profile;
$ssh = db_fetch_row_prepared(
    'SELECT p.username FROM plugin_icct_nms_ssh_devices d JOIN plugin_icct_nms_ssh_presets p ON p.id=d.preset_id WHERE d.host_id=?',
    [$id],
);
require_once __DIR__ . '/../../shared/services/device_readings.php';
$icctOverview = icct_nms_device_overview($old);
$icctDisplaySettings = $icctOverview['settings'];
$protocols = explode(', ', $icctDisplaySettings['Configured Protocols']);
$snmpInformationEnabled = in_array('SNMP', $protocols, true);
$diagnostics = is_realm_allowed(3) ? icct_backend_diag_selected_labels($id) : [];
$paths = [
    'ping' => 'M3 12h4l3-7 4 14 3-7h4',
    'traceroute' => 'M3 5h5v7h8v7h5 M18 16l3 3-3 3',
    'traceroute_icmp' => 'M3 5h6v7h6v7h6 M3 3v4 M7 3v4',
    'traceroute_tcp' => 'M3 5h6v7h6v7h6 M17 3h4v4 M17 7l4-4',
    'arp' => 'M3 3h6v6H3z M15 3h6v6h-6z M9 15h6v6H9z M6 9v3h12V9 M12 12v3',
    'iperf3' => 'M4 18a9 9 0 1 1 16 0 M12 12l5-5 M4 18h16',
    'netperf' => 'M3 17l5-5 4 3 8-10 M15 5h5v5',
    'pathchar' => 'M3 20h18 M5 17V8 M10 17V4 M15 17V11 M20 17V6',
];
// Collapse transport variants into one control per diagnostic family.
$diagnosticGroups = [];
foreach ($diagnostics as $tool => $label) {
    $family = in_array($tool, ['traceroute', 'traceroute_icmp', 'traceroute_tcp'], true)
        ? 'traceroute'
        : ($tool === 'iperf3_udp' ? 'iperf3' : $tool);
    $diagnosticGroups[$family][$tool] = $label;
}
$display = static function ($value) {
    return icct_nms_h(trim((string) $value) !== '' ? $value : '—');
}; ?>
<div class="device-view">
    <header class="device-view-header">
        <a
            class="device-back"
            href="inventory/controllers/inventory.php"
            aria-label="Back to Device Mgmt">←</a>
        <div class="device-view-identity">
            <h1>
                <span
                    class="device-status-dot <?= $status === 'Up' ? 'online' : ($status === 'Down' ? 'offline' : 'other') ?>"
                    aria-label="<?= icct_nms_h($status) ?>"></span><?= icct_nms_h($values['description']) ?>

            </h1>
            <span><?= icct_nms_h($values['hostname']) ?></span>
            <span class="device-view-status" <?= $status === 'Up' ? 'hidden' : '' ?>><?= icct_nms_h($status) ?></span>
        </div>
        <dl class="device-view-metrics">
            <div>
                <dt>Packet Loss</dt>
                <dd data-device-metric="loss"><?= $display($icctOverview['loss']) ?></dd>
            </div>
            <div>
                <dt>Cacti Response Time</dt>
                <dd data-device-metric="response"><?= $display($icctOverview['response']) ?></dd>
            </div>
            <div>
                <dt>System Uptime</dt>
                <dd data-device-metric="uptime"><?= $display($icctOverview['uptime']) ?></dd>
            </div>
        </dl>
        <div
            class="device-view-actions"
            aria-label="Device diagnostics and actions">
            <?php foreach ($diagnosticGroups as $family => $methods): ?>
                <?php if ($family === 'traceroute'):
                    $familyLabel = 'Traceroute'; ?>
                    <details class="row-menu device-diagnostic-menu">
                        <summary
                            class="device-tool"
                            aria-label="<?= $familyLabel ?> protocols"
                            data-tooltip="<?= $familyLabel ?>">
                            <svg
                                viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path d="<?= $paths['traceroute'] ?>" />
                            </svg>
                            <span
                                class="device-tool-caret"
                                aria-hidden="true">⌄</span>
                        </summary>
                        <div class="row-menu-panel">
                            <?php foreach (
                                $methods as $tool => $label
                            ): ?>
                                <a
                                    href="inventory/diagnostics/controllers/diagnostics.php?host_id=<?= $id ?>&amp;tool=<?= icct_nms_h($tool) ?>#diagnostic-run"
                                    data-host-id="<?= $id ?>"
                                    data-tool="<?= icct_nms_h($tool) ?>"
                                    data-device-name="<?= icct_nms_h($values['description']) ?>"><?= icct_nms_h($label) ?></a>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php else:
                    $tool = array_key_first($methods);
                    $label = $methods[$tool];
                    ?>
                    <a
                        class="device-tool"
                        href="inventory/diagnostics/controllers/diagnostics.php?host_id=<?= $id ?>&amp;tool=<?= icct_nms_h($tool) ?>#diagnostic-run"
                        data-host-id="<?= $id ?>"
                        data-tool="<?= icct_nms_h($tool) ?>"
                        data-device-name="<?= icct_nms_h($values['description']) ?>"
                        aria-label="<?= icct_nms_h($label) ?>"
                        data-tooltip="<?= icct_nms_h($label) ?>">
                        <svg
                            viewBox="0 0 24 24"
                            aria-hidden="true">
                            <path d="<?= $paths[$tool] ?? 'M4 5h16v14H4z M8 9l3 3-3 3 M13 15h4' ?>" />
                        </svg>
                    </a>
            <?php
                endif;endforeach; ?>
            <?php if ($ssh): ?>
                <?php require __DIR__ . '/../../protocols/ssh/templates/terminal_action.php'; ?>
            <?php endif; ?>
            <?php if (
                is_realm_allowed(3) && icct_nms_can('devices', 'edit')
            ): ?>
                <details class="row-menu device-view-menu">
                    <summary
                        class="device-tool"
                        aria-label="More device actions">⋮</summary>
                    <div class="row-menu-panel">
                        <button
                            type="button"
                            disabled
                            title="Alarm suppression unavailable.">Alarm Suppression</button>
                        <form
                            method="post"
                            action="protocols/shared/controllers/protocol.php?id=<?= $id ?>">
                            <?php icct_nms_token(); ?>
                            <input
                                type="hidden"
                                name="action"
                                value="reindex">
                            <button type="submit">Re-Index Device</button>
                        </form>
                        <a href="inventory/controllers/device.php?id=<?= $id ?>">Modify Device</a>
                        <a
                            href="inventory/controllers/device.php?clone_id=<?= $id ?>"
                            data-clone-device
                            data-device-name="<?= icct_nms_h($values['description']) ?>">Clone Device</a>
                        <?php $actionDevice = $old;
                                        require __DIR__ . '/device_action_buttons.php'; ?>
                    </div>
                </details>
            <?php endif; ?>
        </div>
    </header>
    <nav
        class="device-view-tabs"
        aria-label="Device view sections">
        <?php foreach (
            [
                'details' => 'Device Details',
                'graphs' => 'Graphs',
                'diagnostics' => 'Diagnostic readings',
                'ports' =>
                            (int) $old['snmp_version'] === 0 && in_array('Serial', $protocols, true)
                                ? 'Serial Connection'
                                : 'Interfaces/Ports',
                'fcaps' => 'Alarms',
                'syslog' => 'Syslog',
                'traps' => 'SNMP Traps',
                'netflow' => 'NetFlow / IPFIX',
                'ntp' => 'NTP',
                'records' => 'Logs',
            ] as $key => $label
        ): ?>
            <a
                href="inventory/controllers/device.php?id=<?= (int) $id ?>&amp;view=1<?= $key === 'ntp' ? '&amp;ntp_tab=history' : '' ?>#view-<?= $key ?>"
                data-device-view-tab="<?= $key ?>"><?= $label ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if (!$ntpFocusedView): ?>
    <section
        id="view-details"
        data-device-view-panel="details">
        <?php require __DIR__ . '/device_snmp_information.php'; ?>
        <dl class="device-detail-grid">
            <?php foreach (
                [
                    'Short Name' => $values['short_name'],
                    'Segment' => $segment,
                    'Device Type/Model' => $values['device_type'],
                    'Serial Number' => $values['serial_number'],
                    'MAC Address' => $values['mac_address'],

                    'Rack Placement' => $rackName
                                ? (
                                    $rack
                                    ? 'U' .
                                        $rack['start_unit'] .
                                        '–U' .
                                        ($rack['start_unit'] + $rack['unit_height'] - 1) .
                                        ' (' .
                                        $rackName .
                                        ')'
                                    : $rackName . ' (Peripheral)'
                                )
                                : '',
                    'Firmware Version' => $meta['firmware_version'] ?? '',
                    'Last Maintenance Date' => $meta['last_maintenance_date'] ?? '',
                ] + $icctDisplaySettings as $label => $value
            ): ?>
                <div>
                    <dt><?= icct_nms_h($label) ?></dt>
                    <dd<?php if (array_key_exists($label, $icctDisplaySettings)): ?> data-device-setting="<?= icct_nms_h($label) ?>"<?php endif; ?>><?= $display($value) ?></dd>
                </div>
            <?php endforeach; ?>
        </dl>
        <?php if (
            is_realm_allowed(3)
        ): ?>
            <section class="device-view-section">
                <h2>Device Login Credentials</h2>
                <dl class="device-detail-grid">
                    <div>
                        <dt>Username</dt>
                        <dd><?= $display($ssh['username'] ?? '') ?></dd>
                    </div>
                    <div>
                        <dt>Password / Private Key</dt>
                        <dd>Hidden</dd>
                    </div>
                </dl>
            </section>
        <?php endif; ?>
        <section class="device-view-section">
            <h2>Device Image</h2>
            <?php
            $image = icct_nms_type_image_asset($profile['image'] ?? '');
            if ($image !== ''): ?>
                <img
                    class="device-view-image"
                    src="<?= icct_nms_h($image) ?>"
                    alt="<?= icct_nms_h($values['device_type']) ?>">
            <?php else: ?>
                <p>No image saved for this device type.</p>
            <?php endif;
?>
        </section>
        <?php if (
            trim($values['notes']) !== ''
        ): ?>
            <section class="device-view-section">
                <h2>Notes</h2>
                <p><?= nl2br(icct_nms_h($values['notes'])) ?></p>
            </section>
        <?php endif; ?>
    </section>
    <section
        id="view-graphs"
        data-device-view-panel="graphs"
        hidden>
        <h2>Graphs</h2>
        <?php require __DIR__ . '/../../graphs/templates/device_graph_filters.php'; ?>
        <p
            id="device-graph-count"
            role="status"
            aria-live="polite"></p>
        <?php
        require_once __DIR__ . '/../../protocols/ntp/services/ntp_graph_view.php';
        $allowedDeviceGraphs = icct_nms_device_graphs($id);
        $viewGraphs = icct_nms_ntp_filter_device_graphs((int) $id, $allowedDeviceGraphs);
        // Only show alarms for graphs visible to this user on this device.
        $visibleGraphIds = array_fill_keys(array_column($viewGraphs, 'local_graph_id'), true);
        $activeGraphAlarms = [];
        if ($visibleGraphIds) {
            $activeRows = db_fetch_assoc_prepared(
                "SELECT graph_id, severity, alarm_key FROM plugin_icct_nms_alarms
                 WHERE host_id=? AND graph_id>0 AND state='Active' ORDER BY last_seen DESC, alarm_key",
                [(int) $id]
            );
            foreach ($activeRows ?: [] as $activeRow) {
                $activeGraphId = (int) $activeRow['graph_id'];
                if (isset($visibleGraphIds[$activeGraphId])) {
                    $activeGraphAlarms[$activeGraphId][] = $activeRow;
                }
            }
        }
        if (array_filter(array_column($viewGraphs, 'ntp_graph'))):
            $graphNtp = icct_nms_ntp_latest($id);
            ?>
            <p id="ntp-graph-collection-status" role="status" <?= empty($graphNtp['error']) ? 'hidden' : '' ?>><?= icct_nms_h($graphNtp['error']) ?></p>
        <?php endif; ?>
        <div
            class="device-view-graphs"
            id="device-view-graphs"
            data-columns="2">
            <?php
foreach ($viewGraphs as $graph):
    $graphId = (int) $graph['local_graph_id']; ?>
                <figure<?= !empty($graph['ntp_graph']) ? ' data-ntp-graph' : '' ?>>
                    <figcaption><?= icct_nms_h($graph['title_cache']) ?></figcaption>
                    <?php foreach ($activeGraphAlarms[$graphId] ?? [] as $graphAlarm): ?>
                        <a class="fault-alarm-link" href="alarms/controllers/alarms.php?view=<?= icct_nms_h(rawurlencode($graphAlarm['alarm_key'])) ?>">
                            <span class="device-status" data-log-status="<?= icct_nms_h($graphAlarm['severity']) ?>">Active · <?= icct_nms_h($graphAlarm['severity']) ?></span>
                        </a>
                    <?php endforeach; ?>
                    <div class="device-graph-body">
                        <a
                            class="device-graph-image"
                            href="<?= icct_nms_h($config['url_path']) ?>graph.php?action=view&amp;local_graph_id=<?= $graphId ?>">
                            <img
                                loading="lazy"
                                src="<?= icct_nms_h($config['url_path']) ?>graph_image.php?local_graph_id=<?= $graphId ?>&amp;rra_id=0"
                                alt="<?= icct_nms_h($graph['title_cache']) ?>">
                        </a>
                        <?php require __DIR__ . '/../../graphs/templates/device_graph_actions.php'; ?>
                    </div>
                </figure>
            <?php
endforeach;
if (!$viewGraphs): ?>
                <p>No accessible graphs are available for this device.</p>
            <?php endif;
?>
        </div>
        <p
            id="device-graph-empty"
            hidden>No graphs match your search.</p>
        <div class="type-pagination">
            <div class="page-controls">
            <span id="device-graph-page"></span>
            <button
                type="button"
                id="device-graph-prev"
                class="pagination-control"
                aria-label="Previous graph page">
                <svg
                    class="pagination-arrow"
                    viewBox="0 0 24 24"
                    aria-hidden="true"
                    focusable="false">
                    <path d="M15 5 7 12 15 19Z" />
                </svg>
            </button>
            <button
                type="button"
                id="device-graph-next"
                class="pagination-control"
                aria-label="Next graph page">
                <svg
                    class="pagination-arrow"
                    viewBox="0 0 24 24"
                    aria-hidden="true"
                    focusable="false">
                    <path d="M9 5 17 12 9 19Z" />
                </svg>
            </button>
            </div>
        </div>
    </section>
    <?php require __DIR__ . '/device_diagnostics.php'; ?>
    <?php require __DIR__ . '/../../ports/templates/device_view_ports.php'; ?>
    <section
        id="view-fcaps"
        data-device-view-panel="fcaps"
        hidden>
        <h2>Alarms <span
                class="field-info section-help"
                tabindex="0"
                role="img"
                aria-label="Saved fault rules and current device observations."
                data-tooltip="Saved fault rules and current device observations.">ⓘ</span>
        </h2>
        <?php
        $faultTab = $_GET['fault_tab'] ?? ($activeGraphAlarms ? 'triggered' : 'settings');
        if (!in_array($faultTab, ['settings', 'triggered', 'readings', 'live'], true)) $faultTab = 'settings';
        $viewRules = $passiveViewRules = $netflowViewRules = [];
        if ($faultTab === 'settings') {
            require_once __DIR__ . '/../services/device_alarm_settings.php';
            $viewRules = icct_nms_enabled_alarm_settings(icct_nms_fault_rules($id));
            $passiveViewRules = icct_nms_enabled_alarm_settings(icct_nms_passive_fault_rules($id));
            // Legacy flow rules remain active only before migration to graph-backed alarms.
            if (icct_nms_netflow_assignment($id) && db_fetch_cell_prepared(
                'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['netflow_graph_alarm_cutover_' . $id]
            ) !== '1') {
                require_once __DIR__ . '/../../protocols/netflow/services/netflow_rules.php';
                $netflowViewRules = icct_nms_enabled_alarm_settings(icct_nms_netflow_rules($id));
            }
        }
        $graphUnits = [];
        // Alarm Settings only displays configuration. Read unit labels without fetching any samples.
        if ($allowedDeviceGraphs && array_filter($viewRules, static fn ($rule) =>
            ($rule['source'] ?? 'rrd') === 'rrd' && trim((string) ($rule['units'] ?? '')) === ''
        )) {
            $graphIds = array_map('intval', array_column($allowedDeviceGraphs, 'local_graph_id'));
            $graphUnits = array_column(db_fetch_assoc_prepared(
                'SELECT DISTINCT gl.graph_template_id, t.vertical_label FROM graph_local gl ' .
                'JOIN graph_templates_graph t ON t.graph_template_id=gl.graph_template_id AND t.local_graph_id=0 ' .
                'WHERE gl.id IN (' . implode(',', array_fill(0, count($graphIds), '?')) . ')',
                $graphIds,
            ) ?: [], 'vertical_label', 'graph_template_id');
        }
        ?>
        <nav class="device-view-tabs" aria-label="Alarm sections">
            <?php foreach (['settings' => 'Alarm Settings', 'triggered' => 'Triggered Alarms', 'readings' => 'Current Readings', 'live' => 'Live Device Readings'] as $key => $label): ?>
                <a href="inventory/controllers/device.php?id=<?= (int) $id ?>&amp;view=1&amp;fault_tab=<?= $key ?>#view-fcaps" class="<?= $faultTab === $key ? 'current' : '' ?>" <?= $faultTab === $key ? 'aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if (in_array($faultTab, ['settings', 'triggered'], true)):
            $configuredAlarmList = $faultTab === 'settings';
            $alarmTableId = $configuredAlarmList ? 'device-configured-alarms' : 'device-triggered-alarms';
            if (!$configuredAlarmList) {
                require_once __DIR__ . '/../../alarms/services/alarm_service.php';
                $deviceAlarms = icct_nms_device_alarm_rows((int)$id);
                $alarmSources = array_values(array_unique(array_column($deviceAlarms, 'source')));
                sort($alarmSources, SORT_NATURAL | SORT_FLAG_CASE);
            } else {
                $portAlarmSettings = icct_nms_port_monitoring($id, icct_nms_port_alarm_view($old));
                $portAlarmRules = icct_nms_enabled_port_alarm_settings($portAlarmSettings);
            }
        ?>
        <h3><?= $configuredAlarmList ? 'Active configured alarms' : 'Triggered alarms for this device' ?></h3>
        <?php if (!$configuredAlarmList): ?>
            <p id="device-alarm-refresh-status" class="device-alarm-refresh-status" role="status">Updates every <?= (int)icct_nms_poller_seconds() ?> seconds while this tab is open.</p>
        <?php endif; ?>
        <div id="device-alarm-filters" class="device-alarm-filters" hidden>
            <label class="field">
                <span class="field-label">Severity</span>
                <select id="device-alarm-severity" aria-controls="<?= $alarmTableId ?>">
                    <option value="">All severities</option>
                    <?php foreach (['Critical', 'Major', 'Minor', 'Warning', 'Information'] as $severity): ?>
                        <option><?= $severity ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if (!$configuredAlarmList): ?>
            <label class="field">
                <span class="field-label">Status</span>
                <select id="device-alarm-status" aria-controls="<?= $alarmTableId ?>">
                    <option value="">All statuses</option>
                    <?php foreach (['Active', 'Resolved', 'Closed', 'Disabled'] as $state): ?>
                        <option><?= $state ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="field">
                <span class="field-label">Event source</span>
                <select id="device-alarm-source" aria-controls="<?= $alarmTableId ?>">
                    <option value="">All sources</option>
                    <?php foreach ($alarmSources as $source): ?>
                        <option value="<?= icct_nms_h($source) ?>"><?= icct_nms_h($source) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>
            <label class="field device-alarm-search-field">
                <span class="field-label">Search</span>
                <input id="device-alarm-search" type="search" placeholder="<?= $configuredAlarmList ? 'Search active alarms' : 'Search triggered alarms' ?>"
                    aria-controls="<?= $alarmTableId ?>" />
            </label>
            <button type="button" class="button" id="device-alarm-clear" disabled>Clear filters</button>
        </div>
        <?php if ($configuredAlarmList): ?>
        <div class="site-table-wrap">
            <table class="site-table" id="<?= $alarmTableId ?>" data-device-alarm-list>
                <thead>
                    <tr>
                        <th>Rule</th>
                        <th>Severity</th>
                        <th>Condition</th>
                        <th>Threshold Value</th>
                        <th>Units</th>
                        <th>Description</th>
                        <th>Fix</th>
                        <th>Enabled</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($viewRules as $rule):
                        $units = ($rule['source'] ?? 'rrd') === 'rrd' ? ($graphUnits[$rule['template_id']] ?? '') : '';
                        $summaryFields = icct_nms_fault_summary_fields($rule, $units === '' ? [] : [['units' => $units]]);
                    ?>
                        <tr data-alarm-severity="<?= icct_nms_h($rule['severity']) ?>"
                            data-alarm-enabled="1">
                            <td><?= $display($rule['name']) ?></td>
                            <td>
                                <span
                                    class="device-status"
                                    data-log-status="<?= icct_nms_h($rule['severity']) ?>"><?= $display($rule['severity']) ?></span>
                            </td>
                            <td><?= $display($summaryFields['condition']) ?></td>
                            <td><?= $display($summaryFields['threshold']) ?></td>
                            <td><?= $display($summaryFields['units']) ?></td>
                            <td><?= $display($rule['description'] ?? '') ?></td>
                            <td><?= $display($rule['corrective_action'] ?? '') ?></td>
                            <td>Yes</td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($portAlarmRules as $rule): ?>
                        <tr data-alarm-severity="<?= icct_nms_h($rule['severity']) ?>" data-alarm-enabled="1">
                            <td><?= $display($rule['name']) ?></td>
                            <td><span class="device-status" data-log-status="<?= icct_nms_h($rule['severity']) ?>"><?= $display($rule['severity']) ?></span></td>
                            <td><?= $display($rule['condition']) ?></td>
                            <td>Down</td><td>State</td><td>Port Config alarm</td><td>Check interface status</td>
                            <td>Yes</td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($passiveViewRules as $rule): ?>
                        <tr data-alarm-severity="<?= icct_nms_h($rule['severity']) ?>" data-alarm-enabled="1">
                            <td><?= $display($rule['name']) ?></td>
                            <td><span class="device-status" data-log-status="<?= icct_nms_h($rule['severity']) ?>"><?= $display($rule['severity']) ?></span></td>
                            <td><?= $display(icct_nms_passive_alarm_condition($rule)) ?></td>
                            <td><?= $display('') ?></td>
                            <td><?= $display('') ?></td>
                            <td><?php if (!empty($rule['group'])): ?>Incident group: <?= $display($rule['group']) ?><?php else: ?><?= $display('') ?><?php endif; ?></td>
                            <td><?= $display('') ?></td>
                            <td>Yes</td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($netflowViewRules as $rule):
                        $metric = icct_nms_netflow_rule_metrics()[$rule['metric']] ?? null;
                        if (!$metric) continue;
                        $filters = [];
                        foreach (['src_addr'=>'Source','dst_addr'=>'Destination','dst_port'=>'Destination port'] as $key=>$label) {
                            if (!empty($rule[$key])) $filters[] = $label . ': ' . $rule[$key];
                        }
                    ?>
                        <tr data-alarm-severity="<?= icct_nms_h($rule['severity']) ?>" data-alarm-enabled="1">
                            <td><?= $display($rule['name']) ?></td>
                            <td><span class="device-status" data-log-status="<?= icct_nms_h($rule['severity']) ?>"><?= $display($rule['severity']) ?></span></td>
                            <td><?= $display('NetFlow · ' . $metric[0] . ' · Above') ?></td>
                            <td><?= $display($rule['threshold']) ?></td>
                            <td><?= $display($metric[1]) ?></td>
                            <td><?= $display(implode(' · ', $filters)) ?></td>
                            <td><?= $display('') ?></td><td>Yes</td>
                        </tr>
                    <?php endforeach; ?>
                    <tr id="device-alarm-empty" data-no-matches="No active configured alarms match these filters." <?= ($viewRules || $portAlarmRules || $passiveViewRules || $netflowViewRules) ? 'hidden' : '' ?>>
                        <td colspan="8">No enabled alarm rules configured.</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <link rel="stylesheet" href="inventory/css/device-triggered-alarms.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/device-triggered-alarms.css'), 0, 12) ?>">
        <div class="site-table-wrap device-triggered-alarm-table"><table class="site-table" id="<?= $alarmTableId ?>" data-device-alarm-list
            data-alarm-refresh-url="inventory/controllers/device.php?id=<?= (int)$id ?>&amp;fragment=triggered_alarms"
            data-alarm-refresh-ms="<?= max(1000, 1000 * icct_nms_poller_seconds()) ?>">
            <thead><tr><th>Alarm</th><th>Severity</th><th>Event source</th><th>Status</th><th>First occurred</th><th>Last observed</th><th>Count</th></tr></thead>
            <tbody>
            <?php require __DIR__ . '/device_triggered_alarm_rows.php'; ?>
            <tr id="device-alarm-empty" data-no-matches="No triggered alarms match these filters."
                <?= $deviceAlarms ? 'hidden' : '' ?>>
                <td colspan="7">No alarms have been triggered for this device.</td>
            </tr>
            </tbody>
        </table></div>
        <?php endif; ?>
        <div id="device-alarm-pagination" class="inventory-pagination device-alarm-pagination"
            role="navigation" aria-label="<?= $configuredAlarmList ? 'Configured alarm pages' : 'Triggered alarm pages' ?>" hidden>
            <label>Items per page:
                <select id="device-alarm-page-size" aria-controls="<?= $alarmTableId ?>">
                    <option value="all" selected>All</option>
                    <option>10</option>
                    <option>25</option>
                    <option>50</option>
                    <option>100</option>
                </select>
            </label>
            <span id="device-alarm-result-count" aria-live="polite"></span>
            <div class="page-controls" id="device-alarm-page-controls">
                <label>
                    <span class="sr-only">Alarm page</span>
                    <select id="device-alarm-page-number" aria-controls="<?= $alarmTableId ?>"></select>
                </label>
                <span id="device-alarm-page-count"></span>
                <button type="button" id="device-alarm-previous" class="pagination-control"
                    aria-label="Previous alarm page" aria-controls="<?= $alarmTableId ?>">
                    <svg class="pagination-arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                        <path d="M15 5 7 12 15 19Z" />
                    </svg>
                </button>
                <button type="button" id="device-alarm-next" class="pagination-control"
                    aria-label="Next alarm page" aria-controls="<?= $alarmTableId ?>">
                    <svg class="pagination-arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                        <path d="M9 5 17 12 9 19Z" />
                    </svg>
                </button>
            </div>
        </div>
        <?php elseif ($faultTab === 'live'): ?>
        <?php require __DIR__ . '/direct_device_readings_panel.php'; ?>
        <?php else: ?>
        <?php require_once __DIR__ . '/device_readings_panel.php'; ?>
        <?php endif; ?>
    </section>
    <?php require __DIR__ . '/../../protocols/syslog/templates/device_view_syslog.php';
require __DIR__ . '/../../protocols/snmp/traps/templates/history.php';
require __DIR__ . '/../../protocols/netflow/templates/device_view_netflow.php';
require __DIR__ . '/device_records.php'; ?>
    <?php endif; ?>
    <?php require __DIR__ . '/../../protocols/ntp/templates/device_view_ntp.php'; ?>
</div>
<?php require __DIR__ . '/device_action_dialog.php'; ?>
