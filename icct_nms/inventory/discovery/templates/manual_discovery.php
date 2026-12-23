<?php /** Automation / single IP. Reuse the existing responsive Cacti plugin styles. */ ?>
<section class="topology-configuration">
    <div class="titlebar">
        <h1>Manual Device Discovery</h1>
        <a class="button" href="dashboard/topology/controllers/topology_configuration.php?tab=discovered">Discovered Devices</a>
    </div>
    <?php if ($manualError !== ''): ?><p role="alert"><?= icct_nms_h($manualError) ?></p><?php endif; ?>
    <form action="<?= icct_nms_h($manualUrl) ?>" method="post" class="topology-config-form network-editor">
        <?php icct_nms_token(); ?>
        <input type="hidden" name="action" value="manual_scan">
        <?php $discoveryForm = $manualForm; require __DIR__.'/discovery_protocol.php'; ?>
        <div class="form-grid">
            <div class="field">
                <label for="manual-address">IP Address *</label>
                <input id="manual-address" name="address" type="text" inputmode="text" autocomplete="off" maxlength="45" required placeholder="IPv4 or IPv6 address" value="<?= icct_nms_h($manualForm['address']) ?>">
            </div>
            <div class="field">
                <label for="manual-poller">Data Collector *</label>
                <select id="manual-poller" name="poller_id" required>
                    <?php foreach ($manualPollers as $id => $name): ?>
                        <option value="<?= (int) $id ?>" <?= (int) $manualForm['poller_id'] === (int) $id ? 'selected' : '' ?>><?= icct_nms_h($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="manual-timeout">Probe timeout (ms)</label>
                <input id="manual-timeout" name="timeout_ms" type="number" required min="100" max="10000" value="<?= icct_nms_h((string)$manualForm['timeout_ms']) ?>">
            </div>
            <div class="field">
                <label for="manual-snmp">Cacti SNMP Credential Set</label>
                <select id="manual-snmp" name="snmp_id">
                    <option value="0" <?= (int) $manualForm['snmp_id'] === 0 ? 'selected' : '' ?>>Select credential set</option>
                    <?php foreach ($manualCredentials as $id => $name): ?>
                        <option value="<?= (int) $id ?>" <?= (int) $manualForm['snmp_id'] === (int) $id ? 'selected' : '' ?>><?= icct_nms_h($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <p>Only the entered address is checked. SNMP also collects reported neighbour tables.</p>
        <div class="topology-heading-actions">
            <a class="button" href="<?= icct_nms_h($manualUrl) ?>">Clear</a>
            <button type="submit" class="button primary" <?= !$canDiscover || !$manualPollers || ($manualJob && in_array($manualJob['state'], ['queued','running'], true)) ? 'disabled' : '' ?>>Discover Device</button>
        </div>
    </form>

    <?php if ($manualJob && $manualResult): ?>
        <?php [$outcome, $tone] = icct_nms_manual_outcome($manualJob, $manualResult);
        $evidence = $manualResult['evidence'];
        $pending = in_array($manualJob['state'], ['queued','running'], true); ?>
        <div class="titlebar">
            <h2>Discovery Result — <?= icct_nms_h($manualResult['address']) ?></h2>
            <a class="button" href="<?= icct_nms_h($manualUrl . '&job=' . (int) $manualJob['id']) ?>">Refresh</a>
        </div>
        <p role="status" <?= $pending ? 'data-live-discovery' : '' ?>>
            <span class="discovery-tag <?= icct_nms_h($tone) ?>"><?= icct_nms_h($outcome) ?></span>
            <?= icct_nms_h(ucfirst($manualJob['state'])) ?>
            <?php if ($pending): ?> — waiting for the assigned collector.<?php endif; ?>
        </p>
        <?php if (!empty($manualJob['last_error']) || !empty($manualResult['error'])): ?>
            <p role="alert"><?= icct_nms_h($manualResult['error'] ?: $manualJob['last_error']) ?></p>
        <?php endif; ?>
        <table class="action-table site-table">
            <thead><tr><th>IP Address</th><th>Device Name</th><th>System Description</th><th>Inventory</th><th>Last Checked</th><th>Actions</th></tr></thead>
            <tbody><tr>
                <td><?= icct_nms_h($manualResult['address']) ?></td>
                <td><?= icct_nms_h($evidence['sysName'] ?? '—') ?></td>
                <td><?= icct_nms_h($evidence['sysDescr'] ?? '—') ?></td>
                <td><?= count($manualMatches) === 1 ? 'Already registered' : (count($manualMatches) > 1 ? 'Multiple matching devices' : 'Not registered') ?></td>
                <td><?= icct_nms_time_cell($manualResult['observed_at'] ?? '') ?></td>
                <td>
                    <?php if (count($manualMatches) === 1 && icct_nms_can('devices')): ?>
                        <a class="button" href="inventory/controllers/device.php?id=<?= (int) $manualMatches[0] ?>">View Device</a>
                    <?php elseif (!$manualMatches && !empty($evidence['reachable']) && $manualResult['state'] === 'observed' && $canDiscover && icct_nms_can('devices','edit')): ?>
                        <a class="button primary" href="inventory/controllers/discovery_selection.php?discovery_results%5B%5D=<?= (int) $manualResult['id'] ?>">Review / Add Device</a>
                    <?php else: ?>—<?php endif; ?>
                </td>
            </tr></tbody>
        </table>
        <h2>Discovery Protocol Results</h2>
        <table class="action-table site-table">
            <thead><tr><th>Method</th><th>Status</th><th>Evidence</th></tr></thead>
            <tbody>
                <?php foreach (icct_nms_scan_methods(true) as $method => $label):
                    if (!in_array($method, $manualSettings['methods'], true)) continue;
                    [$status, $detail] = icct_nms_manual_method_result($method, $manualSettings, $manualResult); ?>
                    <tr><td><?= icct_nms_h($label) ?></td><td><span class="discovery-tag <?= in_array($status, ['Responding','Observed','Verified','Detected'], true) ? 'is-good' : '' ?>"><?= icct_nms_h($status) ?></span></td><td><?= icct_nms_h($detail) ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php foreach (['cdp','lldp'] as $protocol): if (empty($evidence['neighbors'][$protocol])) continue; ?>
            <h3><?= strtoupper($protocol) ?> Reported Neighbours</h3>
            <table class="action-table site-table">
                <thead><tr><th>Remote Device</th><th>Management Address</th><th>Local Port</th><th>Remote Port</th></tr></thead>
                <tbody><?php foreach (array_slice($evidence['neighbors'][$protocol], 0, 100) as $neighbor): ?>
                    <tr><td><?= icct_nms_h($neighbor['remote_name'] ?? $neighbor['peer_label'] ?? '—') ?></td>
                        <td><?= icct_nms_h(implode(', ', icct_nms_management_addresses($neighbor['management_addresses'] ?? []))) ?></td>
                        <td><?= icct_nms_h($neighbor['local_port'] ?? '—') ?></td>
                        <td><?= icct_nms_h($neighbor['remote_port'] ?? '—') ?></td></tr>
                <?php endforeach; ?></tbody>
            </table>
        <?php endforeach; ?>
    <?php endif; ?>
    <h2>Other Monitoring Protocols</h2>
    <p>These protocols cannot be confirmed by a generic IP discovery. Use the existing Add/Edit Device protocol configuration and readings after registration.</p>
    <table class="action-table site-table">
        <thead><tr><th>Protocol</th><th>Detection requirement</th></tr></thead>
        <tbody><?php foreach (array_diff_key(icct_nms_protocol_choices(), array_flip(['snmp','ssh','cdp','lldp'])) as $protocol => $label): ?>
            <tr><td><?= icct_nms_h($label) ?></td><td><?= icct_nms_h(match ($protocol) {
                'syslog', 'snmp_notifications', 'netflow' => 'Device must send events or flows to the configured receiver.',
                'serial' => 'Requires a configured serial interface or gateway.',
                'ssh', 'tacacs' => 'Requires configured authentication; an open TCP port is not authentication.',
                'ntp' => 'Requires a configured NTP monitoring endpoint.',
                default => 'Requires device protocol configuration.',
            }) ?></td></tr>
        <?php endforeach; ?></tbody>
    </table>
</section>
