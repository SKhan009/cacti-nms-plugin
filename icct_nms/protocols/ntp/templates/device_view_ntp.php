<?php
require_once __DIR__ . '/../../../shared/services/presentation.php';
require_once __DIR__ . '/../services/ntp_overview.php';
require_once __DIR__ . '/../services/ntp_graph_view.php';
require_once __DIR__ . '/../services/ntp_presets.php';
require __DIR__ . '/../../../inventory/templates/device_record_pager.php';
/** The controller has already checked this device's native Cacti access policy. */
$ntpAssignment = icct_nms_ntp_assignment($id);
$ntpCurrent = icct_nms_ntp_latest($id);
$ntpTabs = [
    'overview' => 'Overview',
    'alarms' => 'NTP Alarms',
    'history' => 'History',
];
$ntpTab = $_GET['ntp_tab'] ?? (
    isset($_GET['ntp_page']) ||
    isset($_GET['ntp_from']) || isset($_GET['ntp_to']) || isset($_GET['ntp_status'])
        ? 'history'
        : 'overview'
);
$ntpTab = is_string($ntpTab) && isset($ntpTabs[$ntpTab]) ? $ntpTab : 'overview';
$ntpAlarms = $ntpAssignment && $ntpTab === 'alarms' ? db_fetch_assoc_prepared(
    'SELECT alarm_key,name,description,severity FROM plugin_icct_nms_alarms WHERE host_id=? AND source=? AND state=? ' .
        'ORDER BY last_seen DESC,alarm_key',
    [(int) $id, 'NTP', 'Active'],
) : [];
$ntpUrl = static fn ($tab, $params = []) => 'inventory/controllers/device.php?' .
    http_build_query(['id' => (int) $id, 'view' => 1, 'ntp_tab' => $tab] + $params) . '#view-ntp';
$ntpHistory = $ntpFilters = [];
$ntpHistoryError = '';
$ntpTotal = 0;
$ntpPage = 1;
$ntpPageSize = 10;
if ($ntpAssignment) {
    try {
        $ntpFilter = icct_nms_ntp_history_filter((int) $id, $_GET);
        $ntpFilters = $ntpFilter['params'];
        if ($ntpTab === 'history') {
            $ntpTotal = (int) db_fetch_cell_prepared(
                'SELECT COUNT(*) FROM plugin_icct_nms_ntp_monitor_history WHERE ' . $ntpFilter['where'],
                $ntpFilter['args'],
            );
            $ntpPage = min($recordPage('ntp_page'), max(1, (int) ceil($ntpTotal / $ntpPageSize)));
            $ntpHistory = icct_nms_ntp_history_rows($ntpFilter, $ntpPageSize, ($ntpPage - 1) * $ntpPageSize);
        }
    } catch (InvalidArgumentException $error) {
        $ntpHistoryError = $error->getMessage();
    }
}
?>
<link rel="stylesheet" href="protocols/ntp/css/history.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/history.css'), 0, 12) ?>">
<section
    id="view-ntp"
    data-device-view-panel="ntp"
    hidden>
    <div class="device-history-heading ntp-heading">
        <h2>NTP clock monitoring <?php $ntpHelpText = 'Cacti collects these NTP readings. This view checks for updates every 30 seconds.';
        require __DIR__ . '/help.php'; ?></h2>
        <span
            class="device-status"
            role="status"
            data-ntp-live="status"
            data-log-status="<?= icct_nms_h($ntpCurrent['status']) ?>"><?= icct_nms_h($ntpCurrent['status']) ?></span>
    </div>
    <p class="ntp-device-identity"><?= icct_nms_h(implode(' · ', array_unique(array_filter([
        $old['description'] ?? '', $old['hostname'] ?? '',
    ])))) ?></p>
    <?php if ($ntpAssignment): ?>
        <nav class="device-view-tabs ntp-subtabs" aria-label="NTP views">
            <?php foreach ($ntpTabs as $tab => $label): ?>
                <a href="<?= icct_nms_h($ntpUrl($tab, $ntpFilters)) ?>"
                    <?= $tab === $ntpTab ? 'class="current" aria-current="page"' : '' ?>><?= icct_nms_h($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($ntpTab === 'overview'): ?>
            <?php require __DIR__ . '/overview.php'; ?>
        <?php elseif ($ntpTab === 'alarms'): ?>
            <h3 data-field-help="Current NTP alarms for this device. Open an alarm to see the reading or condition that raised it.">Active NTP alarms</h3>
            <?php if ($ntpAlarms): ?>
                <div class="site-table-wrap">
                    <table
                        class="site-table"
                        aria-label="Active NTP alarms">
                        <thead>
                            <tr><th>Alarm</th><th>Severity</th><th>Description</th><th class="ntp-alarm-action">Action</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ntpAlarms as $alarm): ?>
                                <tr>
                                    <td><?= icct_nms_h($alarm['name']) ?></td>
                                    <td><?= icct_nms_severity_badge($alarm['severity']) ?></td>
                                    <td><?= $display($alarm['description']) ?></td>
                                    <td class="ntp-alarm-action"><a class="button"
                                        aria-label="<?= icct_nms_h('View alarm ' . $alarm['name']) ?>"
                                        href="alarms/controllers/alarms.php?view=<?= rawurlencode($alarm['alarm_key']) ?>">View alarm</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="device-record-empty">There are no active NTP alarms for this device.</p>
            <?php endif; ?>
        <?php else: ?>
            <h3>Observation history <?php $ntpHelpText = 'Each report shows the measurements saved at that poll. Export includes all retained rows matching the applied filters.';
            require __DIR__ . '/help.php'; ?></h3>
            <?php require __DIR__ . '/history_settings.php'; ?>
            <form
                method="get"
                action="inventory/controllers/device.php#view-ntp"
                class="device-history-filters ntp-history-filters"
                aria-label="NTP history filters">
                <input
                    type="hidden"
                    name="id"
                    value="<?= (int) $id ?>">
                <input
                    type="hidden"
                    name="view"
                    value="1">
                <input
                    type="hidden"
                    name="ntp_tab"
                    value="history">
                <?php foreach (['ntp_from' => 'From', 'ntp_to' => 'Through'] as $field => $label): ?>
                    <label class="field">
                        <span data-field-help="<?= $field === 'ntp_from' ? 'Include readings from the start of this date.' : 'Include readings through the end of this date.' ?>"><?= $label ?></span>
                        <input
                            type="date"
                            name="<?= $field ?>"
                            value="<?= icct_nms_h($ntpFilters[$field] ?? (is_string($_GET[$field] ?? null) ? $_GET[$field] : '')) ?>">
                    </label>
                <?php endforeach; ?>
                <label class="field">
                    <span data-field-help="Filter by the clock or collection status recorded for each observation.">Status</span>
                    <select name="ntp_status">
                        <option value="">All statuses</option>
                        <?php foreach (icct_nms_ntp_history_statuses() as $status): ?>
                            <option <?= ($ntpFilters['ntp_status'] ?? '') === $status ? 'selected' : '' ?>><?= icct_nms_h($status) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="device-history-actions">
                    <button
                        type="submit"
                        class="button primary">Apply</button>
                    <a
                        class="button"
                        href="<?= icct_nms_h($ntpUrl('history')) ?>">Clear filters</a>
                    <?php if ($ntpTotal): ?>
                        <a class="button" data-tooltip="Download all retained observations matching the applied filters." href="inventory/controllers/export.php?<?= icct_nms_h(http_build_query(['id' => $id, 'ntp' => 1] + $ntpFilters)) ?>">Export CSV</a>
                    <?php endif; ?>
                </div>
            </form>
            <div id="ntp-history-results" data-last-ntp-attempt="<?= (int) ($ntpCurrent['attempted_epoch'] ?? 0) ?>">
            <?php if ($ntpHistoryError !== ''): ?>
                <p role="alert"><?= icct_nms_h($ntpHistoryError) ?></p>
            <?php endif; ?>
            <?php if ($ntpHistoryError === ''): ?>
                <?php require __DIR__ . '/history_graph_readings.php'; ?>
            <?php endif; ?>
            <?php if ($ntpHistory): ?>
                <div class="device-record-list ntp-report-list">
                    <?php foreach ($ntpHistory as $observation):
                        require __DIR__ . '/history_report.php';
                    endforeach; ?>
                </div>
                <?php $recordPager('ntp_page', $ntpPage, $ntpTotal, 'view-ntp', ['ntp_tab' => 'history'] + $ntpFilters, $ntpPageSize); ?>
            <?php elseif ($ntpHistoryError === ''): ?>
                <p>No NTP observations match the selected filters.</p>
            <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <p>Configure NTP in the device's Protocol Config to collect its clock status.</p>
    <?php endif; ?>
</section>
