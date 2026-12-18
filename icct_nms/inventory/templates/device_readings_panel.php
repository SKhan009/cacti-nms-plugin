<?php
require_once __DIR__ . '/../services/live_readings.php';
$liveDeviceReadings = icct_nms_device_live_readings($old);
?>
<link rel="stylesheet" href="inventory/css/device-readings.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/device-readings.css'), 0, 12) ?>">
<div id="device-readings-panel" data-poll-seconds="<?= (int)$liveDeviceReadings['poller_seconds'] ?>">
    <h3>Current readings</h3>
    <p class="reading-description">Cacti measurements from this device's configured graphs and data queries. Each resolved OID appears once; measurements without an OID are identified by their native data source.</p>
    <div class="reading-summary" aria-label="Measurement totals">
        <div><span>Monitored OIDs</span><strong data-reading-count="oids">—</strong></div>
        <div><span>Receiving data</span><strong data-reading-count="fresh">—</strong></div>
        <div><span>Alarm threshold matched</span><strong data-reading-count="alarms">—</strong></div>
        <div><span>No data / stale</span><strong data-reading-count="missing">—</strong></div>
    </div>
    <div class="reading-toolbar">
        <label>Search <input id="device-reading-search" type="search" placeholder="Measurement, OID or instance"></label>
        <label>Category <select id="device-reading-category"><option value="">All categories</option></select></label>
        <label>Status <select id="device-reading-status-filter">
            <option value="">All statuses</option><option>Fresh</option><option>Stale</option><option>No data</option><option>Disabled</option><option>Other</option>
        </select></label>
        <label class="reading-check"><input type="checkbox" id="device-reading-oid"> Show numeric OIDs</label>
    </div>
    <p id="device-live-readings-status" role="status">Refresh interval: <?= (int)$liveDeviceReadings['poller_seconds'] ?> seconds (Cacti poller).</p>
    <div class="site-table-wrap reading-table"><table class="site-table">
        <thead><tr><th>Measurement / Instance</th><th>Current reading</th><th>Status</th><th>Last sample</th><th>Alarm rules</th><th>Details</th></tr></thead>
        <tbody id="device-live-readings"><tr><td colspan="6">Loading configured measurements…</td></tr></tbody>
    </table></div>
    <section id="device-reading-detail" class="reading-detail" hidden aria-label="Measurement details"></section>
    <script type="application/json" id="device-reading-data"><?= json_encode($liveDeviceReadings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <noscript>Enable JavaScript to display and refresh the reading table.</noscript>
</div>
