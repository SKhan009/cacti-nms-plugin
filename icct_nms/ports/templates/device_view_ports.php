<?php
/** Device port tabs reuse the shared port model and its monitoring permissions. */
$serialView = icct_backend_serial_assignment($id);
if ($serialView && (int) $old['snmp_version'] === 0):
    $serialState = icct_backend_config_connection_status($id);
    $serialTarget = null;
    $serialError = '';
    try {
        $serialTarget = icct_backend_config_target($id, false);
    } catch (Throwable $e) {
        $serialError = $e->getMessage();
    }
    ?>
    <section
        id="view-ports"
        data-device-view-panel="ports"
        hidden>
        <h2>Serial Connection</h2>
        <dl class="device-detail-grid">
            <?php foreach (
                [
                    'Connection' => $serialView['connection_name'],
                    'Endpoint' => $serialView['endpoint'],
                    'Device Bus Address' => $serialView['device_address'],
                    'Status' => $serialState['status'] ?? 'Unavailable',
                ] as $label => $value
            ): ?>
                <div>
                    <dt><?= icct_nms_h($label) ?></dt>
                    <dd><?= icct_nms_h($value) ?></dd>
                </div>
            <?php endforeach; ?>
        </dl>
        <?php if ($serialError): ?>
            <p role="status"><?= icct_nms_h($serialError) ?></p>
        <?php endif; ?>
        <?php if (
            $serialTarget
        ): ?>
            <h3>Register Readings</h3>
            <div class="site-table-wrap">
                <table class="site-table">
                    <thead>
                        <tr>
                            <th>Parameter</th>
                            <th>Register offset</th>
                            <th>Read function</th>
                            <th>Value</th>
                            <th>Units</th>
                            <th>Status</th>
                            <th>Collected</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($serialTarget['fields'] as $key => $field):
                            $reading = icct_backend_config_reading($id, $key); ?>
                            <tr>
                                <td><?= icct_nms_h($field['label']) ?></td>
                                <td><?= (int) $field['offset'] ?></td>
                                <td><?= (int) $field['function'] ?></td>
                                <td><?= icct_nms_h($reading['value'] ?? '—') ?></td>
                                <td><?= icct_nms_h($field['unit']) ?></td>
                                <td><?= icct_nms_h(ucfirst($reading['status'])) ?></td>
                                <td><?= empty($reading['observed_at']) ? 'Awaiting collection' : icct_nms_time_cell($reading['observed_at']) ?></td>
                            </tr>
                        <?php
                        endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if (
            is_realm_allowed(3)
        ): ?>
            <a
                class="button primary"
                href="inventory/controllers/device.php?id=<?= (int) $id ?>#protocol">Configure Serial Registers</a>
        <?php endif; ?>
    </section>
<?php return;
endif;
$portView = icct_nms_config_ports_view($old);
$states = [
    1 => 'UP',
    2 => 'DOWN',
    3 => 'TESTING',
    4 => 'UNKNOWN',
    5 => 'DORMANT',
    6 => 'NOT PRESENT',
    7 => 'LOWER LAYER DOWN',
];
if (!isset($profile)) {
    $classification = db_fetch_row_prepared(
        'SELECT category_id,device_type FROM plugin_icct_nms_device_classification WHERE host_id=?',
        [$id],
    );
    foreach (icct_nms_device_types() as $type) {
        if ((int) $type['category_id'] === (int) ($classification['category_id'] ?? 0) &&
            $type['name'] === ($classification['device_type'] ?? '')
        ) {
            $profile = $type;
            break;
        }
    }
}
require_once __DIR__ . '/../../inventory/discovery/services/onboarding_snapshot.php';
$savedType = icct_nms_onboarding_type((int) $id, ['category_id'=>$profile['category_id'] ?? 0, 'device_type'=>$profile['name'] ?? '']);
$slots = icct_nms_port_slots($portView['ports'], ($savedType ?? $profile)['physical_ports'] ?? null);
$physicalPorts = array_values(
    array_filter($slots['chassis'], static fn ($port) => empty($port['placeholder'])),
);
$visualHardware = icct_nms_visual_hardware_ports($portView['ports']);
$usbPanel = icct_nms_usb_panel_ports($portView['usb_hosts'] ?? [], $visualHardware);
$physicalPorts = array_merge($physicalPorts, $visualHardware);
$otherInterfaces = array_values(array_filter(
    $slots['ports'],
    static fn ($port) => empty($port['hardware']) && icct_nms_port_kind($port) !== 'Physical',
));
$allPorts = array_merge($physicalPorts, $otherInterfaces);
$portTab = ($_GET['ports_tab'] ?? 'interfaces') === 'history' ? 'history' : 'interfaces';
$portHistoryActive = $portTab === 'history';
$portView['ports'] = $portHistoryActive ? [] : $allPorts;
$isPhysicalTab = false;
$portConnections = $portHistoryActive
    ? [] : icct_nms_port_connections($id, $portView['ports'], true);
$portBanks = $portHistoryActive ? [] : array_merge(
    array_chunk($slots['chassis'], 16),
    array_chunk($usbPanel, 16),
);
$portTabs = ['interfaces' => 'Interface/Port', 'history' => 'Port alarm history'];
$portDisplayState = static function ($port) {
    return array_replace($port, $port['last_reported'] ?? []);
};
$portAvailability = static function ($port) {
    if (!empty($port['placeholder'])) {
        return 'Unknown';
    }
    if (!empty($port['hardware'])) {
        return match ($port['status'] ?? '') {
            'connected' => 'In use',
            'disconnected', 'Not present' => 'Not in use',
            'Enumerated' => 'Present',
            default => 'Unknown',
        };
    }
    return match (icct_backend_ports_status($port, true)) {
        'In use', 'connected' => 'In use',
        'Available (link down)', 'Disabled', 'disconnected', 'Not present', 'Dormant', 'Lower layer down' => 'Not in use',
        default => 'Unknown',
    };
};
$portTone = static function ($port) use ($portView) {
    if (!empty($port['placeholder'])) return 'unknown';
    if (!empty($port['hardware'])) {
        return match ($port['oper'] ?? null) { 1 => 'up', 2 => 'down', default => 'unknown' };
    }
    if (empty($portView['fresh'])) return 'unknown';
    $admin = $port['admin'] ?? null;
    $oper = $port['oper'] ?? null;
    if ($admin === 2) return 'down';
    if ($admin === 1 && $oper === 1) return 'up';
    if ($admin === 1 && in_array($oper, [2, 7], true)) return 'amber';
    return 'unknown';
};
$ifMibFields = [
    'ifIndex'=>'index', 'ifDescr'=>'description', 'Interface OID'=>'interface_oid', 'ifType'=>'type', 'ifMtu'=>'mtu',
    'ifSpeed'=>'speed_bps', 'ifPhysAddress'=>'phys_address', 'ifAdminStatus'=>'admin',
    'ifOperStatus'=>'oper', 'ifLastChange'=>'last_change', 'ifInOctets'=>'in_octets',
    'ifInUcastPkts'=>'in_ucast', 'ifInNUcastPkts'=>'in_nucast', 'ifInDiscards'=>'in_discards',
    'ifInErrors'=>'in_errors', 'ifInUnknownProtos'=>'in_unknown', 'ifOutOctets'=>'out_octets',
    'ifOutUcastPkts'=>'out_ucast', 'ifOutNUcastPkts'=>'out_nucast', 'ifOutDiscards'=>'out_discards',
    'ifOutErrors'=>'out_errors', 'ifOutQLen'=>'out_qlen', 'ifSpecific'=>'specific'
];
?>
<section
    id="view-ports"
    data-device-view-panel="ports"
    hidden>
    <h2 class="device-help-heading">Interfaces/Ports <?php
    $headingHelpText = 'Groups use the device-reported connector and interface type. Network connection details come from LLDP/CDP or learned MAC and IP observations. Power inputs appear when the monitored Linux device reports their online state.';
    require __DIR__ . '/../../shared/templates/heading_help.php';
    ?>
 </h2>
    <?php
    $portTabUrl = static fn ($tab) => 'inventory/controllers/device.php?' .
        http_build_query(['id' => (int) $id, 'view' => 1, 'ports_tab' => $tab]) . '#view-ports';
    ?>
    <nav
        class="device-view-tabs device-port-tabs"
        aria-label="Interface sections">
        <?php foreach ($portTabs as $key => $label): ?>
            <a
                href="<?= icct_nms_h($portTabUrl($key)) ?>"
                class="<?= $key === $portTab ? 'current' : '' ?>"
                <?= $key === $portTab ? 'aria-current="page"' : '' ?>><?= $label ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if (!$portHistoryActive && $portView['collected']): ?>
        <p>Interfaces last collected <?= icct_nms_time_cell(date('Y-m-d H:i:s', $portView['collected'])) ?></p>
    <?php elseif (!$portHistoryActive): ?>
        <p role="status"><?= icct_nms_h($portView['message']) ?></p>
    <?php endif; ?>
    <?php if ($portBanks): ?>
        <div
            class="device-port-chassis"
            role="group"
            aria-label="Network, USB and power ports">
            <?php foreach ($portBanks as $bank): ?>
                <div class="device-port-bank">
                    <?php foreach (
                        array_chunk($bank, 2) as $pair
                    ): ?>
                        <div class="device-port-pair <?= count($pair) === 1 && count($bank) === 1 ? 'single' : '' ?>">
                            <?php
                            foreach ($pair as $port):
                                // Panel colors use current evidence, not retained status.
                                $label = !empty($port['placeholder'])
                                        ? (!empty($port['usb_slot']) ? 'USB port ' : 'Slot ') . $port['panel_port']
                                        : (($port['description'] ?? '') !== '' ? $port['description'] : $port['name']);
                                $shortLabel = !empty($port['hardware']) || !empty($port['usb_slot'])
                                    ? $port['panel_port'] : (string) $port['index'];
                                $stateLabel = !empty($port['placeholder']) ? 'Not discovered'
                                    : (!empty($port['hardware']) ? $port['status'] : ($states[$port['oper'] ?? 0] ?? 'UNKNOWN'));
                                $description = $label . ' · ' . $portAvailability($port) . ' · ' . $stateLabel; ?>
                                <button
                                    type="button"
                                    class="device-port-jack <?= $portTone($port) ?>"
                                    data-port-index="<?= (int) $port['index'] ?>"
                                    <?= !empty($port['placeholder']) ? 'disabled' : '' ?>

                                    aria-label="<?= icct_nms_h($description) ?>"
                                    title="<?= icct_nms_h($description) ?>">
                                    <span><?= icct_nms_h($shortLabel) ?></span>
                                    <svg
                                        viewBox="0 0 40 30"
                                        aria-hidden="true">
                                        <path d="M3 27V9h7V5h7V2h6v3h7v4h7v18Z" />
                                    </svg>
                                </button>
                            <?php
                            endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($portBanks): ?>
        <div class="device-port-legend">
            <span><i class="port-key up"></i> Admin up / Oper up</span>
            <span><i class="port-key amber"></i> Admin up / Oper down</span>
            <span><i class="port-key down"></i> Admin down</span>
            <span><i class="port-key unknown"></i> Unknown</span>
        </div>
    <?php endif; ?>
    <?php if ($portHistoryActive): ?>
        <?php require __DIR__ . '/device_port_history.php'; ?>
    <?php else: ?>
        <div class="device-port-toolbar">
            <div class="field">
                <input
                    id="device-port-search"
                    type="search"
                    aria-label="Search interfaces"
                    placeholder="Search by interface description, index, MAC or OID"
                    aria-controls="device-port-rows">
            </div>
            <button
                type="button"
                class="device-port-export"
                id="device-port-export"
                aria-label="Export interfaces CSV"
                title="Export interfaces CSV">
                <svg
                    viewBox="0 0 24 24"
                    aria-hidden="true">
                    <path d="M12 15V3m-4 4 4-4 4 4M5 12v8h14v-8" />
                </svg>
            </button>
        </div>
        <div class="device-port-table-wrap">
            <table
                class="device-port-table"
                id="device-port-table">
                <thead>
                    <tr>
                        <?php foreach (
                            array_merge(array_keys($ifMibFields), ['Index Value', 'SNMP OID (status)']) as $heading
                        ): ?>
                            <th><?= icct_nms_h($heading) ?></th>
                        <?php endforeach; ?>
                        <?php if ($isPhysicalTab): ?>
                            <th>Learned endpoints</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody id="device-port-rows">
                    <?php foreach ($portView['ports'] as $port):
                        $raw = !empty($portView['fresh']) && str_starts_with($portView['source'] ?? '', 'SNMP')
                            && empty($port['hardware']) && empty($port['placeholder']) ? ($port['if_mib'] ?? []) : [];
                        $tone = $portTone($port);
                        ?>
                        <tr data-port-row="<?= (int) $port['index'] ?>" data-interface-type="<?= icct_nms_h(icct_nms_port_type_label($port)) ?>">
                            <?php foreach ($ifMibFields as $heading => $field):
                                $value = $raw[$field] ?? null;
                                if ($field === 'interface_oid' && isset($raw['description']) && (int) $port['index'] > 0) {
                                    $value = '1.3.6.1.2.1.2.2.1.2.' . (int) $port['index'];
                                }
                                if ($value !== null && in_array($field, ['admin','oper'], true)) {
                                    $value = $states[icct_backend_ports_integer($value) ?? 0] ?? $value;
                                } elseif ($value !== null && $field === 'type' && icct_backend_ports_integer($value) === 6) {
                                    $value = 'ethernetCsmacd';
                                } elseif ($value !== null && $field === 'last_change') {
                                    $ticks = icct_backend_ports_ticks($value);
                                    if ($ticks !== null) $value = ($ticks * 10) . ' ms';
                                }
                                ?>
                                <td<?= in_array($field, ['admin','oper'], true) ? ' class="port-state ' . icct_nms_h($tone) . '"' : '' ?>><?= icct_nms_h($value ?? 'Not reported') ?></td>
                            <?php endforeach; ?>
                            <td><?= !$raw ? 'Not reported' : (int) $port['index'] ?></td>
                            <td class="port-status-oids">
                                <?php foreach (['admin'=>'7','oper'=>'8'] as $field=>$column): ?>
                                    <?php if (isset($raw[$field])): ?>
                                        <div><small><?= $field === 'admin' ? 'ifAdminStatus' : 'ifOperStatus' ?></small><code><?= icct_nms_h('1.3.6.1.2.1.2.2.1.' . $column . '.' . (int) $port['index']) ?></code></div>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                <?= !isset($raw['admin']) && !isset($raw['oper']) ? 'Not reported' : '' ?>
                            </td>
                        </tr>
                    <?php
                    endforeach; ?>
                </tbody>
            </table>
        </div>
        <p
            id="device-port-empty"
            <?= $portView['ports'] ? 'hidden' : '' ?>>No interfaces reported for the current configuration.</p>
        <p
            id="device-port-count"
            role="status"
            aria-live="polite"></p>
    <?php endif; ?>
</section>
