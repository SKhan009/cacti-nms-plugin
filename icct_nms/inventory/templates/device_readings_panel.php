<?php
require_once __DIR__ . '/../services/live_readings.php';
$liveDeviceReadings = icct_nms_device_live_readings($old);
?>
<link rel="stylesheet" href="inventory/css/device-readings.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/device-readings.css'), 0, 12) ?>">
<div id="device-readings-panel" data-poll-seconds="<?= (int)$liveDeviceReadings['poller_seconds'] ?>">
    <h3>Current readings</h3>
    <div class="device-alarm-filters reading-toolbar">
        <label class="field">
            <span class="field-label">Category</span>
            <select id="device-reading-category" aria-controls="device-reading-table"><option value="">All categories</option></select>
        </label>
        <label class="field">
            <span class="field-label">Status</span>
            <select id="device-reading-status-filter" aria-controls="device-reading-table">
                <option value="">All statuses</option><option>Fresh</option><option>Stale</option><option>No data</option><option>Disabled</option>
            </select>
        </label>
        <label class="field device-alarm-search-field">
            <span class="field-label">Search</span>
            <input id="device-reading-search" type="search" placeholder="Measurement, OID, instance or alarm name" aria-controls="device-reading-table">
        </label>
        <button type="button" class="button" id="device-reading-clear" aria-controls="device-reading-table" disabled>Clear filters</button>
    </div>
    <p id="device-live-readings-status" class="device-alarm-refresh-status" role="status">Refresh interval: <?= (int)$liveDeviceReadings['poller_seconds'] ?> seconds (Cacti poller).</p>
    <div class="site-table-wrap reading-table"><table class="site-table" id="device-reading-table">
        <thead><tr><th>OID</th><th>Measurement / Instance</th><th>Current reading</th><th>Units</th><th>Status</th><th>Last sample</th><th>Alarm names / rules</th></tr></thead>
        <tbody id="device-live-readings"><tr><td colspan="7">Loading configured OIDs…</td></tr></tbody>
    </table></div>
    <script type="application/json" id="device-reading-data"><?= json_encode($liveDeviceReadings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <noscript>Enable JavaScript to display and refresh the reading table.</noscript>
</div>
