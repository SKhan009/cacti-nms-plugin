<?php
require_once __DIR__ . '/../services/ntp_poll_alarms.php';

$ntpPollReadings = [];
$ntpPollCount = 0;
$ntpPollPageSize = 10;
$ntpPollPage = 1;
$ntpDefaultPeriod = !isset($ntpFilters['ntp_from']) && !isset($ntpFilters['ntp_to']);
if ($ntpHistoryError === '') {
    $pollFilter = $ntpFilter;
    if ($ntpDefaultPeriod) {
        $pollFilter['where'] .= ' AND observed_at>=DATE_SUB(NOW(), INTERVAL 1 HOUR)';
    }
    $ntpPollCount = (int) db_fetch_cell_prepared(
        'SELECT COUNT(*) FROM plugin_icct_nms_ntp_monitor_history WHERE ' . $pollFilter['where'],
        $pollFilter['args'],
    );
    $ntpPollPage = min($recordPage('ntp_readings_page'), max(1, (int) ceil($ntpPollCount / $ntpPollPageSize)));
    $ntpPollReadings = array_map('icct_nms_ntp_poll_reading', icct_nms_ntp_history_rows(
        $pollFilter, $ntpPollPageSize, ($ntpPollPage - 1) * $ntpPollPageSize,
    ));
}
$ntpMetrics = icct_nms_ntp_metrics();
if (icct_nms_ntp_effective_method($ntpAssignment) === 'udp') {
    $ntpMetrics = array_intersect_key($ntpMetrics, icct_nms_ntp_supported_metrics('udp') + ['jitter_ms' => true]);
}
if (!array_filter($ntpPollReadings, static fn (array $poll): bool => isset($poll['values']['age_seconds']))) {
    unset($ntpMetrics['age_seconds']);
}
$ntpPollAlarmRules = $ntpPollReadings ? icct_nms_ntp_poll_alarm_rules((int) $id, $ntpMetrics) : [];
$ntpHelpByMetric = [
    'offset_ms' => 'Shows which clock is ahead. In Direct NTP, a positive value means the queried server is ahead of Cacti. A negative value means it is behind.',
    'absolute_offset_ms' => 'Shows how far apart the clocks are. Use it to compare the difference with an alarm threshold.',
    'rms_offset_ms' => 'Typical size of recent clock offsets, with more weight given to larger differences.',
    'jitter_ms' => 'Shows how much the selected source’s offsets vary. Rising jitter can mean the source or network path is becoming less stable.',
    'peer_delay_ms' => 'Measures how long the NTP request and reply take. Rising delay can point to congestion on the path to the queried server.',
    'root_delay_ms' => 'Shows the total network delay from the server to its reference clock. Use it to distinguish upstream delay from the delay between Cacti and the server.',
    'root_dispersion_ms' => 'Shows the server’s estimated timing uncertainty relative to its reference clock. Higher values mean less confidence in its time.',
    'system_offset_ms' => 'Difference between the system clock and the time estimated by chrony.',
    'frequency_ppm' => 'How much the clock rate needs to be adjusted to keep accurate time.',
    'residual_freq_ppm' => 'Estimated clock drift still remaining after the rate correction.',
    'skew_ppm' => 'How uncertain chrony is about the estimated clock drift.',
    'update_interval_s' => 'Time between recent clock updates.',
    'stratum' => 'Shows the server’s position in the NTP hierarchy. A stratum 1 server reads a reference clock directly. Each step downstream adds one.',
    'synchronized' => 'Use this to check whether the server reported a synchronized clock. 1 means synchronized and 0 means out of sync.',
    'collection_ok' => 'Use this to check whether the poll succeeded. 1 means Cacti received a reading and 0 means collection failed.',
    'age_seconds' => 'How old the reading was when Cacti recorded this sample.',
    'duration_ms' => 'Measures how long the poller took to run the check. Compare it with the usual duration to spot slow or timing-out polls.',
];
$ntpShortLabels = [
    'absolute_offset_ms' => 'Absolute offset', 'peer_delay_ms' => 'Peer delay',
    'collection_ok' => 'Poll succeeded', 'duration_ms' => 'Poll duration',
];
?>
<link rel="stylesheet" href="protocols/ntp/css/reading_graphs.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/reading_graphs.css'), 0, 12) ?>">
<h3><?= $ntpDefaultPeriod ? 'NTP readings over the last hour' : 'NTP readings' ?> <?php
$ntpHelpText = 'Each row shows one recorded NTP poll. A dash means the poll did not record that value.';
require __DIR__ . '/help.php'; ?></h3>
<form method="get" action="inventory/controllers/device.php#view-ntp"
    class="device-history-filters ntp-history-filters" aria-label="NTP readings filters">
    <input type="hidden" name="id" value="<?= (int) $id ?>">
    <input type="hidden" name="view" value="1">
    <input type="hidden" name="ntp_tab" value="graph_readings">
    <?php foreach (['ntp_from' => 'From', 'ntp_to' => 'Through'] as $field => $label): ?>
        <label class="field">
            <span><?= $label ?></span>
            <input type="date" name="<?= $field ?>"
                value="<?= icct_nms_h(is_string($_GET[$field] ?? null) ? $_GET[$field] : '') ?>">
        </label>
    <?php endforeach; ?>
    <label class="field">
        <span>Status</span>
        <select name="ntp_status">
            <option value="">All statuses</option>
            <?php foreach (icct_nms_ntp_history_statuses() as $status): ?>
                <option <?= ($ntpFilters['ntp_status'] ?? '') === $status ? 'selected' : '' ?>><?= icct_nms_h($status) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <div class="device-history-actions">
        <button type="submit" class="button primary">Apply</button>
        <a class="button" href="<?= icct_nms_h($ntpUrl('graph_readings')) ?>">Clear filters</a>
    </div>
</form>
<?php if ($ntpHistoryError !== ''): ?>
    <p role="alert"><?= icct_nms_h($ntpHistoryError) ?></p>
<?php elseif ($ntpPollReadings): ?>
    <?php if ($ntpPollAlarmRules): ?>
        <p class="ntp-poll-alarm-note">Severity colors show where a recorded reading meets an alarm rule enabled today.</p>
    <?php endif; ?>
    <div class="ntp-poll-table-wrap" tabindex="0" role="region" aria-label="NTP poll readings">
        <table class="site-table ntp-poll-table" aria-label="Numeric NTP readings by poll time">
            <thead>
                <tr>
                    <th scope="col"><span class="ntp-poll-heading"><span>Poll time</span><?php
                        $ntpHelpText = 'Time the poller started the check, in Cacti’s time zone. Older readings use their recorded time.';
                        require __DIR__ . '/help.php'; ?></span></th>
                    <th scope="col"><span class="ntp-poll-heading"><span>Sync source</span><?php
                        $ntpHelpText = 'Identifies the upstream clock used for this poll so you can see when the device changes sources.';
                        require __DIR__ . '/help.php'; ?></span></th>
                    <?php foreach ($ntpMetrics as $metric => [$label, $unit]): ?>
                        <th scope="col">
                            <span class="ntp-poll-heading">
                                <span><?= icct_nms_h($ntpShortLabels[$metric] ?? $label) ?>
                                    <?php if ($unit !== ''): ?><small class="ntp-poll-unit"><?= icct_nms_h($unit) ?></small><?php endif; ?>
                                </span>
                                <?php $ntpHelpText = $ntpHelpByMetric[$metric]; require __DIR__ . '/help.php'; ?>
                            </span>
                        </th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($ntpPollReadings as $poll):
                    $alarmMatches = icct_nms_ntp_poll_alarm_matches($poll['values'], $ntpPollAlarmRules);
                    ?>
                    <tr>
                        <th scope="row"><?php
                            foreach (explode(', ', icct_nms_ntp_report_time($poll['time']), 2) as $line): ?>
                                <span class="ntp-poll-time"><?= icct_nms_h($line) ?></span>
                            <?php endforeach; ?></th>
                        <td><?= icct_nms_h($poll['source'] ?? '—') ?></td>
                        <?php foreach ($ntpMetrics as $metric => [, $unit]):
                            $value = $poll['values'][$metric] ?? null;
                            $alarm = $alarmMatches[$metric] ?? null;
                            $format = in_array($metric, ['stratum', 'synchronized', 'collection_ok'], true) ? '%d' : '%.3F';
                            $text = is_numeric($value) && is_finite((float) $value) ? sprintf($format, $value) : '—';
                            ?>
                            <td>
                                <?php if ($alarm): ?>
                                    <span class="ntp-poll-severity" tabindex="0" data-ntp-severity="<?= icct_nms_h($alarm['severity']) ?>"
                                        data-tooltip="<?= icct_nms_h($alarm['severity'] . ' · ' . $alarm['rule']) ?>"><?= icct_nms_h($text) ?></span>
                                <?php else: ?>
                                    <?= icct_nms_h($text) ?>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php $recordPager('ntp_readings_page', $ntpPollPage, $ntpPollCount, 'view-ntp', ['ntp_tab' => 'graph_readings'] + $ntpFilters, $ntpPollPageSize); ?>
<?php else: ?>
    <p>No NTP polls match the selected filters.</p>
<?php endif; ?>
