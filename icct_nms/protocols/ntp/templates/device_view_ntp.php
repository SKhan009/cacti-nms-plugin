<?php
require_once __DIR__ . '/../../../shared/services/presentation.php';
require_once __DIR__ . '/../services/ntp_history.php';
require_once __DIR__ . '/../services/ntp_presets.php';
require __DIR__ . '/../../../inventory/templates/device_record_pager.php';
/** The controller has already checked this device's native Cacti access policy. */
$ntpAssignment = icct_nms_ntp_assignment($id);
$ntpCurrent = icct_nms_ntp_current($id);
$ntpSample = $ntpCurrent['sample'];
$ntpSummary = $ntpAssignment ? icct_nms_ntp_summary($ntpSample, $ntpCurrent, $ntpAssignment) : [];
$ntpMetricHelp = [
    'source_address' => 'IP of the upstream time source selected by chrony. A direct NTP query does not report the server’s upstream IP.',
    'offset_ms' => 'Estimated difference between the clocks, in milliseconds. Values closer to zero indicate closer agreement.',
    'jitter_ms' => 'Variation in offset measurements for the selected chrony source. The collector needs at least three samples. A single direct NTP query does not measure jitter.',
    'peer_delay_ms' => 'Estimated round-trip network delay to the selected peer or directly queried server, in milliseconds.',
];
$ntpTabs = [
    'overview' => 'Current Readings',
    'alarms' => 'NTP Alarms',
    'history' => 'Observation History',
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
$ntpNumber = static function ($value): string {
    return $value === null ? '—' : icct_nms_h(number_format((float) $value, 3, '.', ''));
};
?>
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
    <?php if ($ntpAssignment): ?>
        <nav class="device-view-tabs ntp-subtabs" aria-label="NTP views">
            <?php foreach ($ntpTabs as $tab => $label): ?>
                <a href="<?= icct_nms_h($ntpUrl($tab, $ntpFilters)) ?>"
                    <?= $tab === $ntpTab ? 'class="current" aria-current="page"' : '' ?>><?= icct_nms_h($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($ntpTab === 'overview'): ?>
            <?php
            $pollInterval = max(1, (int) read_config_option('poller_interval'));
            $collectionInterval = $pollInterval * max(1, (int) ceil((int) $ntpAssignment['interval_seconds'] / $pollInterval));
            $directNtp = icct_nms_ntp_effective_method($ntpAssignment) === 'udp';
            ?>
            <p id="ntp-live-refresh-status" role="status" hidden></p>
            <p role="alert" data-ntp-live="error" <?= $ntpCurrent['error'] === '' ? 'hidden' : '' ?>><?= icct_nms_h($ntpCurrent['error']) ?></p>
            <section class="syslog-detail-panel ntp-overview-card" aria-label="NTP readings">
                <dl class="device-detail-grid">
                    <div>
                        <dt data-field-help="Estimated clock difference in milliseconds. Values closer to zero indicate closer agreement.">Clock offset (ms)</dt>
                        <dd data-ntp-live="offset_ms"><?= $ntpNumber($ntpSample['offset_ms'] ?? null) ?></dd>
                    </div>
                    <div>
                        <dt data-field-help="Time for the NTP request and reply to make a round trip.">Round-trip delay (ms)</dt>
                        <dd data-ntp-live="peer_delay_ms"><?= $ntpNumber($ntpSample['peer_delay_ms'] ?? null) ?></dd>
                    </div>
                    <div>
                        <dt data-field-help="NTP hierarchy level. Lower values are closer to the reference clock.">Stratum</dt>
                        <dd data-ntp-live="stratum"><?= $display($ntpSample['stratum'] ?? null) ?></dd>
                    </div>
                    <div>
                        <dt data-field-help="<?= $directNtp ? 'The queried server. Direct NTP does not read its upstream clock.' : 'Device whose clock was measured.' ?>"><?= $directNtp ? 'NTP server' : 'Measured host' ?></dt>
                        <dd data-ntp-summary="target"><?= icct_nms_h($ntpSummary['target']) ?></dd>
                    </div>
                    <div>
                        <dt data-field-help="Device clock at the last successful collection. This is a snapshot.">Device time</dt>
                        <dd data-ntp-summary="target_time"><?= icct_nms_h($ntpSummary['target_time']) ?></dd>
                    </div>
                    <div>
                        <dt data-field-help="Time of the last successful NTP reading. Cacti collects every <?= $collectionInterval ?> seconds.">Last successful read</dt>
                        <dd data-ntp-live="last_success"><?= $display(icct_nms_display_time($ntpCurrent['last_success'])) ?></dd>
                    </div>
                </dl>
            </section>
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
            <link rel="stylesheet" href="protocols/ntp/css/history.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/history.css'), 0, 12) ?>">
            <h3>Observation history <?php $ntpHelpText = 'Collection removes records older than 30 days. Older observations without jitter or peer delay display a dash. Export includes all retained rows matching the applied filters.';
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
            <?php if ($ntpHistory): ?>
                <?php require __DIR__ . '/history_trends.php'; ?>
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
