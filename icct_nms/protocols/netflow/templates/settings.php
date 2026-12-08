<?php
$nfAuto = $nfObserved = $nfInterfaces = $nfRoles = $nfPortMonitoring = [];
$nfError = '';
$nfHelp = static function (string $label, string $text): string {
    return '<span class="field-info" role="img" tabindex="0" data-tooltip="' . icct_nms_h($text) . '" aria-label="' . icct_nms_h($label) . '"><svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="10" cy="10" r="8"/><path d="M10 9v5M10 6v.5"/></svg></span>';
};
if (!$presetMode && $id) {
    try {
        $nfAuto = array_replace($netflow, icct_nms_netflow_native_context((int) $id, $netflow));
        $nfObserved = icct_nms_netflow_observed_settings((int) $id, $nfAuto);
        $nfInterfaces = icct_nms_netflow_interfaces((int) $id);
        $nfRoles = icct_nms_netflow_detected_roles((int) $id);
        $nfPortMonitoring = icct_nms_netflow_port_monitoring((int) $id);
    } catch (Throwable $error) { $nfError = $error->getMessage(); }
}
if ($presetMode && ($failedProtocol ?? '') === 'netflow') {
    foreach (['netflow_version'=>'expected_version', 'netflow_transport'=>'transport', 'netflow_destination'=>'collector', 'netflow_destination_port'=>'port'] as $field=>$key) {
        if (isset($netflow[$field]) && is_scalar($netflow[$field])) $netflow[$key] = $netflow[$field];
    }
}
$nfAuto = $nfAuto ?: $netflow;
$nfDetected = implode(', ', $nfObserved['versions'] ?? []) ?: 'Waiting for records';
?>
<div class="netflow-automatic-settings">

        <?php if ($nfError): ?><p class="error" role="alert"><?= icct_nms_h($nfError) ?></p><?php endif; ?>
        <div class="netflow-destination-editor netflow-compact-editor">
            <div class="field">
                <label class="netflow-label-help" for="netflow-version">NetFlow version <?= $nfHelp('About NetFlow version', 'Currently detected: ' . $nfDetected . '. The first option follows the received format automatically. Selecting a specific version validates incoming records without changing router configuration. TCP supports IPFIX; NetFlow v5, v7 and v9 use UDP.') ?></label>
                <span class="select-wrap"><select id="netflow-version" name="netflow_version">
                    <?php foreach ([0=>$nfDetected,5=>'NetFlow v5',7=>'NetFlow v7',9=>'NetFlow v9',10=>'IPFIX'] as $version=>$label): ?>
                        <option value="<?= $version ?>" <?= (int) ($netflow['expected_version'] ?? 0) === $version ? 'selected' : '' ?>><?= icct_nms_h($label) ?></option>
                    <?php endforeach; ?>
                </select></span>
            </div>
            <div class="field">
                <label class="netflow-label-help" for="netflow-transport">Export transport <?= $nfHelp('About export transport', 'UDP supports NetFlow v5/v7/v9 and IPFIX. TCP supports IPFIX with connection-specific templates and durable record spooling. This selects export transport, not the protocol of monitored traffic.') ?></label>
                <span class="select-wrap"><select id="netflow-transport" name="netflow_transport">
                    <option value="udp" <?= ($netflow['transport'] ?? 'udp') === 'udp' ? 'selected' : '' ?>>UDP</option>
                    <option value="tcp" <?= ($netflow['transport'] ?? 'udp') === 'tcp' ? 'selected' : '' ?>>TCP (IPFIX)</option>
                </select></span>
            </div>
            <div class="field">
                <label class="netflow-label-help" for="netflow-destination">Flow destination <?= $nfHelp('About flow destination', 'Receiver IP address or hostname reachable by the exporter. Leave blank to use the device’s assigned collector. Configure the router to export here; this field does not move collection to another Cacti poller or configure the router.') ?></label>
                <input id="netflow-destination" name="netflow_destination" type="text" maxlength="253" placeholder="Assigned collector" value="<?= icct_nms_h(($netflow['destination_mode'] ?? '') === 'manual' ? ($nfAuto['collector'] ?? '') : '') ?>">
            </div>
            <div class="field">
                <label class="netflow-label-help" for="netflow-destination-port">Destination port <?= $nfHelp('About destination port', 'Listener port for this device, from 1 to 65535, using the selected transport. Changing it requires matching router export settings and firewall access.') ?></label>
                <input id="netflow-destination-port" name="netflow_destination_port" type="number" min="1" max="65535" required value="<?= (int) ($nfAuto['port'] ?? 2055) ?>">
            </div>
        </div>
        <?php if (!$presetMode): ?>
        <?php if ($id && !empty($netflow)): ?>
            <div data-netflow-reception="<?= (int) $id ?>">
                <button class="button" type="button" data-netflow-test>Test Reception</button>
                <div data-netflow-test-result role="status" hidden></div>
            </div>
        <?php endif; ?>
        <h3 class="netflow-label-help">Physical ports <?= $nfHelp('About physical ports', 'Discovered physical ports shared with Port Config. LAN/WAN is inferred from interface labels and addresses. Link alarms use the saved Port Config rules.') ?></h3>
        <?php if ($nfInterfaces): ?>
            <div class="site-table-wrap"><table class="site-table netflow-interface-roles">
                <thead><tr><th scope="col">Interface</th><th scope="col">Traffic role</th><th scope="col">Link status</th><th scope="col">Port monitoring</th><th scope="col">Alarm state</th></tr></thead>
                <tbody><?php foreach ($nfInterfaces as $index=>$name):
                    $role = ($nfRoles[$index]['name'] ?? '') === $name ? ($nfRoles[$index]['role'] ?? '') : ''; ?>
                    <tr><th scope="row"><span class="netflow-label-help"><?= icct_nms_h($name) ?> <?= $nfHelp('Interface index for ' . $name, 'ifIndex ' . (int) $index) ?></span></th>
                        <td><span class="netflow-label-help"><strong><?= icct_nms_h($role === 'Unknown' || $role === '' ? 'Unclassified' : $role) ?></strong>
                            <?= $nfHelp('Traffic role evidence for ' . $name, $nfRoles[$index]['reason'] ?? 'Waiting for interface discovery') ?></span>
                        </td>
                        <td><?= icct_nms_h($nfPortMonitoring[$index]['status'] ?? 'Unknown') ?></td>
                        <td><a href="#ports" data-tooltip="Open Port Config" aria-label="Port Config for <?= icct_nms_h($name) ?>"><?= icct_nms_h($nfPortMonitoring[$index]['monitoring'] ?? 'Not configured') ?></a></td>
                        <td><a href="inventory/controllers/device.php?id=<?= (int) $id ?>&amp;view=1&amp;ports_tab=history#view-ports" data-tooltip="Open port alarm history" aria-label="Port alarm history for <?= icct_nms_h($name) ?>"><?= icct_nms_h($nfPortMonitoring[$index]['alarm'] ?? 'Unknown') ?></a><?php if (!empty($nfPortMonitoring[$index]['utilization_alarm'])): ?> · <a href="alarms/controllers/alarms.php?view=<?= hash('sha256', 'netflow:' . (int) $id . ':port_' . (int) $index . '_' . substr(hash('sha256', $name), 0, 16)) ?>"><?= icct_nms_h($nfPortMonitoring[$index]['utilization_alarm']) ?> utilization</a><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php else: ?><p role="status">No physical network ports discovered yet. Waiting for Cacti interface discovery.</p><?php endif; ?>
    <?php else:
        $templateProtocol='netflow'; $templateSettings=$netflow;
        require __DIR__.'/../../shared/templates/template_selection.php';
    ?>
    <?php endif; ?>
</div>
<div class="protocol-actions"><button class="button primary" type="submit">Save</button></div>
