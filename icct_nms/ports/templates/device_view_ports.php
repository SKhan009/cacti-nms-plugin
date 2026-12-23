<?php
require_once __DIR__ . '/../services/interface_label.php';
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
// This partial is included in Device Details. Keep port readings separate from its $display formatter.
$portDisplay = static fn ($port) => $port['display_state'] ?? icct_nms_port_display_state(
    $port, (bool) ($port['fresh'] ?? $portView['fresh']), (int) ($port['collected'] ?? $portView['collected']),
);
$portStatusText = static function ($portReading, $field) use ($states) {
    return ($states[$portReading[$field] ?? 0] ?? 'UNKNOWN') .
        (in_array($field, $portReading['retained'], true) ? ' (last reported)' : '');
};
$ifMibFields = [
    'ifIndex'=>'port_number', 'ifDescr'=>'description', 'ifSpeed (Gb/s)'=>'speed_bps', 'ifType'=>'type',
    'ifOperStatus'=>'oper', 'ifAdminStatus'=>'admin', 'Interface OID'=>'interface_oid'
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
        <?php if (!$portView['fresh']): ?><p role="status"><?= icct_nms_h($portView['message']) ?></p><?php endif; ?>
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
                                        : (!empty($port['hardware']) ? (($port['description'] ?? '') ?: $port['name']) : icct_nms_interface_label($port));
                                $shortLabel = !empty($port['hardware']) || !empty($port['usb_slot'])
                                    ? $port['panel_port'] : (string) $port['index'];
                                $portReading = $portDisplay($port);
                                $stateLabel = !empty($port['placeholder']) ? 'Not discovered'
                                    : (!empty($port['hardware']) ? $port['status'] :
                                        'Admin ' . $portStatusText($portReading, 'admin') . ' / Oper ' . $portStatusText($portReading, 'oper'));
                                $description = $label . ' · ' . $portReading['status'] . ' · ' . $stateLabel .
                                    ($portReading['conflict'] ? ' · Device reports Admin DOWN / Oper UP' : ''); ?>
                                <button
                                    type="button"
                                    class="device-port-jack <?= icct_nms_h($portReading['tone']) ?>"<?= $portReading['retained'] ? ' style="outline: 2px dashed #8d8d8d; outline-offset: -2px"' : '' ?>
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
            <span><i class="port-key up"></i> Oper up</span>
            <span><i class="port-key amber"></i> Admin up / Oper down</span>
            <span><i class="port-key down"></i> Oper down / Admin down or unknown</span>
            <span><i class="port-key unknown"></i> Oper status unknown</span>
            <span>Dashed outline: last reported</span>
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
                    placeholder="Search by interface description or OID"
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
                            array_keys($ifMibFields) as $heading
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
                        // Metadata comes from the normalized IF-MIB snapshot. Only status display
                        // may retain a prior explicitly marked reading during a missed poll.
                        $snmp = str_starts_with($portView['source'] ?? '', 'SNMP')
                            && empty($port['hardware']) && empty($port['placeholder']);
                        $fresh = $snmp && !empty($portView['fresh']);
                        $portReading = $portDisplay($port);
                        $descr = $snmp ? trim((string) ($port['description'] ?? '')) : '';
                        $index = (int) ($port['index'] ?? 0);
                        $speed = $fresh ? ($port['speed_bps'] ?? null) : null;
                        $type = $snmp ? ($port['type'] ?? null) : null;
                        $typeNames = [1=>'other', 6=>'ethernetCsmacd', 24=>'softwareLoopback', 53=>'propVirtual', 71=>'ieee80211', 131=>'tunnel', 135=>'l2vlan', 136=>'l3ipvlan', 161=>'ieee8023adLag', 209=>'bridge'];
                        $values = [
                            'port_number' => $snmp && $index > 0 ? $index : null,
                            'description' => $snmp ? icct_nms_interface_label($port) : null,
                            'speed_bps' => is_numeric($speed) ? (string) ((float) $speed / 1e9) : null,
                            'type' => $type !== null && (int) $type > 0 ? ($typeNames[(int) $type] ?? (string) $type) : null,
                            'oper' => $portStatusText($portReading, 'oper'),
                            'admin' => $portStatusText($portReading, 'admin'),
                            'interface_oid' => $descr !== '' && $index > 0 ? '1.3.6.1.2.1.2.2.1.2.' . $index : null,
                        ];
                        ?>
                        <tr data-port-row="<?= $index ?>" data-interface-type="<?= icct_nms_h(icct_nms_port_type_label($port)) ?>">
                            <?php foreach ($ifMibFields as $heading => $field):
                                $value = $values[$field];
                                ?>
                                <td<?= $field === 'description' && $descr !== '' && $descr !== $value ? ' title="' . icct_nms_h('Reported ifDescr: ' . $descr) . '"' : '' ?><?= in_array($field, ['admin','oper'], true) ? ' class="port-state ' . icct_nms_h(icct_nms_port_field_tone($portReading[$field] ?? null)) . '"' : '' ?>
                                    <?= in_array($field, $portReading['retained'], true) && !empty($portReading['reported_at'][$field]) ? 'title="' . icct_nms_h('Last reported ' . date('Y-m-d H:i:s', $portReading['reported_at'][$field])) . '"' : '' ?>><?= icct_nms_h($value ?? 'Not reported') ?></td>
                            <?php endforeach; ?>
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
