<?php
$overview = icct_nms_ntp_overview((int) $id, $ntpCurrent, $ntpAssignment);
$ranges = icct_nms_ntp_graph_ranges();
$range = is_string($_GET['ntp_range'] ?? null) && isset($ranges[$_GET['ntp_range']]) ? $_GET['ntp_range'] : '1h';
$graphReadings = icct_nms_ntp_graph_readings((int) $id, $range);
?>
<section class="syslog-detail-panel ntp-overview-card" data-ntp-overview data-ntp-range="<?= icct_nms_h($range) ?>">
    <h3>Time synchronization</h3>
    <p class="ntp-last-poll">Last polled <strong class="ntp-time-lines" data-ntp-overview-value="polled"><?= icct_nms_h($overview['polled']) ?></strong>
        · Cacti data source every <?= icct_nms_ntp_data_source_interval((int) $id) ?> seconds</p>
    <p id="ntp-live-refresh-status" role="status"></p>
    <p role="alert" data-ntp-live="error" <?= $ntpCurrent['error'] === '' ? 'hidden' : '' ?>><?= icct_nms_h($ntpCurrent['error']) ?></p>
    <dl class="ntp-clock-grid">
        <?php foreach ([
            'device_time' => 'Device time at poll',
            'source_time' => 'Upstream reference time',
            'reference' => 'Last synchronization update',
            'offset' => 'Time offset',
            'jitter' => 'Jitter',
            'delay' => 'Round-trip delay',
            'stratum' => 'Device stratum',
            'reachability' => 'Reachability',
            'poll' => 'Reported NTP poll interval',
        ] as $field => $label): ?>
            <div>
                <dt <?= $field === 'device_time' ? 'data-field-help="Time reported by the device, shown in Cacti server time. NTP does not report the device’s time zone."' : '' ?>><?= icct_nms_h($label) ?></dt>
                <dd class="ntp-time-lines" data-ntp-overview-value="<?= $field ?>"><?= icct_nms_h($overview[$field]) ?></dd>
                <?php if ($field === 'reference'): ?>
                    <small data-ntp-overview-value="reference_age"><?= icct_nms_h($overview['reference_age']) ?></small>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </dl>
    <p data-ntp-summary="explanation"><?= icct_nms_h($ntpCurrent['summary']['explanation'] ?? '') ?></p>

    <h3>NTP server details</h3>
    <div class="site-table-wrap">
        <table class="site-table">
            <thead><tr><th>Server address</th><th>Port</th><th>Stratum</th><th>Offset</th><th>Status</th></tr></thead>
            <tbody><tr>
                <?php foreach (['endpoint', 'port', 'stratum', 'offset', 'endpoint_status'] as $field): ?>
                    <td data-ntp-overview-value="<?= $field ?>"><?= icct_nms_h($overview[$field]) ?></td>
                <?php endforeach; ?>
            </tr></tbody>
        </table>
    </div>

    <h3>Performance readings</h3>
    <nav class="device-view-tabs ntp-subtabs" aria-label="NTP performance range">
        <?php foreach ($ranges as $key => [$label]): ?>
            <a href="<?= icct_nms_h($ntpUrl('overview', ['ntp_range' => $key])) ?>"
                <?= $range === $key ? 'class="current" aria-current="page"' : '' ?>><?= icct_nms_h($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <p class="ntp-archive-description">Performance readings use Cacti archive averages. The time synchronization cards show the last recorded poll.</p>
    <div class="ntp-clock-grid">
        <?php foreach (['offset_ms' => 'Clock offset', 'jitter_ms' => 'Jitter', 'peer_delay_ms' => 'Round-trip delay'] as $metric => $label): ?>
            <article>
                <h4><?= icct_nms_h($label) ?></h4>
                <dl>
                    <?php foreach (['last_recorded' => 'Latest in range', 'recorded_at' => 'Recorded at', 'minimum' => 'Minimum', 'average' => 'Average', 'maximum' => 'Maximum'] as $key => $caption): ?>
                        <div><dt><?= $caption ?></dt><dd class="ntp-time-lines" data-ntp-performance="<?= $metric ?>.<?= $key ?>"><?= icct_nms_h($graphReadings[$metric][$key] ?? 'Unavailable') ?></dd></div>
                    <?php endforeach; ?>
                </dl>
                <?php if (isset($graphReadings[$metric]['graph_url'])): ?>
                    <a class="ntp-graph-link" data-ntp-graph-link="<?= $metric ?>"
                        href="<?= icct_nms_h($graphReadings[$metric]['graph_url']) ?>">View graph for this range</a>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
</section>
