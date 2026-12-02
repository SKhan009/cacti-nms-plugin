<h2>GPS location</h2>
<form class="collector-picker" method="get" action="dashboard/topology/controllers/topology_configuration.php">
    <input type="hidden" name="tab" value="map">
    <label class="field"><span class="field-label">Collector</span>
        <select name="gnss">
            <?php foreach ($peerCollectors as $collector): ?>
                <option value="<?= (int) $collector['id'] ?>" <?= (int) $collector['id'] === $gnssPoller ? 'selected' : '' ?>><?= icct_nms_h($collector['name'] . ' · ' . $collector['hostname']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button class="button">Select collector</button>
</form>
<?php if ($gnssPoller): ?>
<?php if (!empty($gnssSource['enabled']) && !empty($gnssReading['status'])): ?>
<p class="gps-fix">GPS fix: <?= icct_nms_h($gnssReading['status']) ?><?= !empty($gnssReading['coordinates']) ? ' · ' . icct_nms_h(implode(', ', $gnssReading['coordinates'])) : '' ?></p>
<?php endif; ?>
<?php if ($gnssError): ?><p role="alert"><?= icct_nms_h($gnssError) ?></p><?php elseif (isset($_GET['saved'])): ?><p role="status">GNSS source saved.</p><?php endif; ?>
<?php
$v = array_replace(
            json_decode($gnssSource['config_json'] ?? '{}', true) ?: [],
            ['enabled' => !empty($gnssSource['enabled'])]
        );
        if ($gnssError && ($_POST['action'] ?? '') === 'save_gnss') {
            $v = array_replace($v, $_POST);
        }
        $hosts = icct_nms_inventory();
        ?>
        <h2>GNSS Position Source <span
                class="field-info section-help"
                tabindex="0"
                role="img"
                aria-label="SNMP uses the selected device credentials. Map vendor coordinate and valid-fix OIDs; divisor 1000000 converts microdegrees. NMEA accepts checksum-verified RMC/GGA; gpsd uses valid TPV fixes. Files must be under /var/lib/icct-nms/gnss/. Stale or invalid fixes are marked and never treated as a current position."
                data-tooltip="SNMP uses the selected device credentials. Map vendor coordinate and valid-fix OIDs; divisor 1000000 converts microdegrees. NMEA accepts checksum-verified RMC/GGA; gpsd uses valid TPV fixes. Files must be under /var/lib/icct-nms/gnss/. Stale or invalid fixes are marked and never treated as a current position.">ⓘ</span>
        </h2>
        <form
            method="post"
            action="dashboard/topology/controllers/topology_configuration.php?tab=map&amp;gnss=<?= $gnssPoller ?>"
            id="gnss-config">
            <?php icct_nms_token(); ?>
            <input
                type="hidden"
                name="action"
                value="save_gnss">
            <input
                type="hidden"
                name="poller_id"
                value="<?= $gnssPoller ?>">
            <label class="check-row">
                <input
                    type="checkbox"
                    name="enabled"
                    value="1"
                    <?= !empty($v['enabled']) ? 'checked' : '' ?>>Enable GNSS location
            </label>
            <div class="form-grid">
                <label class="field">
                    <span class="field-label">Transport</span>
                    <select
                        name="transport"
                        id="gnssTransport">
                        <?php foreach (icct_nms_gnss_transports() as $key => $label): ?>
                            <option
                                value="<?= $key ?>"
                                <?= ($v['transport'] ?? 'snmp') === $key ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php foreach (
                    [
                        'interval' => ['Collection Interval (sec)', 30, 5, 3600],
                        'max_age' => ['Fix Maximum Age (sec)', 120, 10, 86400],
                        'timeout' => ['Read Timeout (sec)', 3, 1, 10],
                    ] as $key => [$label, $default, $min, $max]
                ) {
                    icct_nms_input(
                        $label,
                        $key,
                        $v[$key] ?? $default,
                        'number',
                        'required min="' . $min . '" max="' . $max . '"',
                    );
                } ?>
            </div>
            <div
                class="form-grid"
                data-gnss-transports="tcp udp gpsd">
                <?php icct_nms_input('Receiver Address / UDP Sender Filter', 'address', $v['address'] ?? '');
        icct_nms_input(
            'TCP / UDP / gpsd Port',
            'port',
            $v['port'] ?? 10110,
            'number',
            'min="1" max="65535"',
        );
        icct_nms_input('UDP Local Bind IP', 'bind', $v['bind'] ?? '0.0.0.0'); ?>
            </div>
            <div
                class="form-grid"
                data-gnss-transports="serial file">
                <?php icct_nms_input('Serial Device / NMEA File Path', 'path', $v['path'] ?? '');
        icct_nms_input('Serial Baud Rate', 'baud', $v['baud'] ?? 9600, 'number'); ?>
            </div>
            <div
                class="form-grid"
                data-gnss-transports="snmp">
                <label class="field">
                    <span class="field-label">Collector GNSS device</span>
                    <select name="host_id">
                        <option value="0">Select device</option>
                        <?php foreach ($hosts as $host):
                            if ((int)$host['poller_id'] !== $gnssPoller) {
                                continue;
                            } ?>
                            <option
                                value="<?= (int) $host['id'] ?>"
                                <?= (int) ($v['host_id'] ?? 0) === (int) $host['id'] ? 'selected' : '' ?>><?= icct_nms_h($host['description']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php foreach (
                    [
                        'latitude_oid' => 'Latitude OID',
                        'longitude_oid' => 'Longitude OID',
                        'fix_oid' => 'Fix Status OID',
                        'scale' => 'Coordinate Divisor',
                        'fix_values' => 'Valid Fix Values',
                    ] as $key => $label
                ) {
                    icct_nms_input(
                        $label,
                        $key,
                        is_array($v[$key] ?? null)
                            ? implode(',', $v[$key])
                            : $v[$key] ?? (['scale' => 1, 'fix_values' => '1'][$key] ?? ''),
                    );
                } ?>
            </div>
            <div class="protocol-actions">
                <button class="button primary">Save GNSS Source</button>
            </div>
        </form>
        <script
            src="inventory/discovery/js/gnss-settings.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../inventory/discovery/js/gnss-settings.js'), 0, 12) ?>"
            defer></script>
<?php endif; ?>
