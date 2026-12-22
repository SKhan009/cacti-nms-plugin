<link rel="stylesheet" href="inventory/css/device-readings.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/device-readings.css'), 0, 12) ?>">
<div id="device-direct-readings" data-url="inventory/controllers/device.php?id=<?= (int)$id ?>" data-poller-seconds="<?= (int)icct_nms_poller_seconds() ?>">
    <h3>Live Device Readings</h3>
    <form class="device-alarm-filters" id="device-direct-filters">
        <?php icct_nms_token(); ?>
        <label class="field"><span class="field-label">OID Type</span>
            <select id="direct-oid-scope"><option value="all">All OIDs</option><option value="standard">Standard (MIB-2)</option><option value="enterprise">Enterprise OIDs</option><option value="sensors">Standard hardware sensors</option></select>
        </label>
        <label class="field"><span class="field-label">Category</span>
            <select id="direct-category"><option value="">All categories</option></select>
        </label>
        <label class="field device-alarm-search-field"><span class="field-label">Search</span>
            <input id="direct-search" type="search" placeholder="Parameter, OID, index or reading">
        </label>
        <button type="submit" class="button primary" id="direct-read">Read device</button>
        <button type="button" class="button" id="direct-clear" disabled>Clear filters</button>
    </form>
    <p class="device-alarm-refresh-status" id="direct-status" role="status">Reads automatically while this tab is open, every <?= (int)icct_nms_poller_seconds() ?> seconds (Cacti poller). No graphs are required.</p>
    <div class="site-table-wrap reading-table"><table class="site-table" id="direct-reading-table">
        <thead><tr><th>Parameter name</th><th>OID</th><th>Index Value</th><th>Actual reading</th><th>Units</th><th>Data type</th><th>Category</th><th>OID Type</th><th>MIB Name</th><th>Last read time</th></tr></thead>
        <tbody id="direct-rows"><tr><td colspan="10">Waiting for device readings.</td></tr></tbody>
    </table></div>
    <div class="inventory-pagination device-alarm-pagination">
        <label>Items per page: <select id="direct-page-size"><option>25</option><option selected>50</option><option>100</option></select></label>
        <span id="direct-count" aria-live="polite"></span>
        <div class="page-controls">
            <button type="button" id="direct-prev" class="button" disabled>Previous</button>
            <button type="button" id="direct-next" class="button" disabled>Next</button>
            <button type="button" id="direct-more" class="button" hidden>Read more OIDs</button>
        </div>
    </div>
    <noscript>Enable JavaScript to request live SNMP readings.</noscript>
</div>
<script src="inventory/js/direct-device-readings.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/direct-device-readings.js'), 0, 12) ?>" defer></script>
