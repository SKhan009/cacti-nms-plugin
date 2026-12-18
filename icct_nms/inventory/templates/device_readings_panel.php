<?php
require_once __DIR__ . '/../services/live_readings.php';
$liveDeviceReadings = icct_nms_device_live_readings($old);
?>
<link rel="stylesheet" href="inventory/css/device-readings.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/device-readings.css'), 0, 12) ?>">
<div id="device-readings-panel" data-poll-seconds="<?= (int)$liveDeviceReadings['poller_seconds'] ?>">
    <h3>Current readings</h3>
    <div class="reading-toolbar">
        <label>Search <input id="device-reading-search" type="search" placeholder="Measurement, OID, instance or alarm name"></label>
        <label>Category <select id="device-reading-category"><option value="">All categories</option></select></label>
        <label>Status <select id="device-reading-status-filter">
            <option value="">All statuses</option><option>Fresh</option><option>Stale</option><option>No data</option><option>Disabled</option>
        </select></label>
    </div>
    <p id="device-live-readings-status" role="status">Refresh interval: <?= (int)$liveDeviceReadings['poller_seconds'] ?> seconds (Cacti poller).</p>
    <div class="site-table-wrap reading-table"><table class="site-table">
        <thead><tr><th>OID</th><th>Measurement / Instance</th><th>Current reading</th><th>Units</th><th>Status</th><th>Last sample</th><th>Alarm names / rules</th></tr></thead>
        <tbody id="device-live-readings"><tr><td colspan="7">Loading configured OIDs…</td></tr></tbody>
    </table></div>
    <script type="application/json" id="device-reading-data"><?= json_encode($liveDeviceReadings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <noscript>Enable JavaScript to display and refresh the reading table.</noscript>
</div>
