<?php
$ntpGraphReadings = icct_nms_ntp_graph_readings((int) $id, '1h');
$ntpDefinitions = icct_nms_ntp_metrics();
$ntpDirect = icct_nms_ntp_effective_method($ntpAssignment) === 'udp';
$ntpQueriedServer = ($ntpAssignment['server_address'] ?? '') ?: ($ntpAssignment['hostname'] ?? '');
$ntpGraphHelp = [
    'offset_ms' => 'Estimated difference between the two clocks. For Direct NTP, positive means the queried server is ahead of Cacti and negative means it is behind.',
    'absolute_offset_ms' => 'How far apart the clocks are, regardless of which one is ahead.',
    'rms_offset_ms' => 'Typical size of recent clock offsets, with more weight given to larger differences.',
    'jitter_ms' => 'How much the selected source’s clock offsets vary. A lower value means the offsets are steadier.',
    'peer_delay_ms' => 'Time for the NTP request and reply to make a round trip between Cacti and the queried server in Direct NTP.',
    'root_delay_ms' => 'Total round-trip network delay the server reports along its path to the reference clock.',
    'root_dispersion_ms' => 'Estimated timing uncertainty the server reports along its path to the reference clock.',
    'system_offset_ms' => 'Difference between the system clock and the time estimated by chrony.',
    'frequency_ppm' => 'How much the clock rate needs to be adjusted to keep accurate time.',
    'residual_freq_ppm' => 'Estimated clock drift still remaining after the rate correction.',
    'skew_ppm' => 'How uncertain chrony is about the estimated clock drift.',
    'update_interval_s' => 'Time between recent clock updates.',
    'stratum' => 'Position in the NTP hierarchy. A stratum 1 server reads a reference clock directly. Each step downstream adds one.',
    'synchronized' => 'Whether the server reported that its clock was synchronized. On the chart, 1 means synchronized and 0 means out of sync.',
    'collection_ok' => 'Whether Cacti obtained a reading. On the chart, 1 means Cacti received a reading and 0 means collection failed.',
    'age_seconds' => 'How old the reading was when Cacti recorded this sample.',
    'duration_ms' => 'How long the collector took to complete the NTP check.',
];
?>
<link rel="stylesheet" href="protocols/ntp/css/reading_graphs.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/reading_graphs.css'), 0, 12) ?>">
<h3>NTP readings over the last hour <?php
$ntpHelpText = 'Each chart uses the device’s Cacti archive. Gaps mark times with no recorded value.';
require __DIR__ . '/help.php'; ?></h3>
<p><?php if ($ntpDirect && $ntpQueriedServer !== ''): ?>
        Cacti queries <strong><?= icct_nms_h($ntpQueriedServer) ?></strong> ·
    <?php endif; ?>
    Selected sync source <strong><?= icct_nms_h($ntpCurrent['sample']['source_address'] ?? 'Not reported') ?></strong>
    <?php $ntpHelpText = 'The upstream clock source reported by the device.';
    require __DIR__ . '/help.php'; ?></p>
<?php if ($ntpGraphReadings): ?>
    <div class="ntp-reading-charts">
        <?php foreach ($ntpGraphReadings as $metric => $reading): ?>
            <?php $label = $ntpDefinitions[$metric][0]; ?>
            <article class="ntp-reading-chart">
                <h4><?= icct_nms_h($metric === 'synchronized' ? 'Synchronization status' : $label) ?></h4>
                <p class="ntp-reading-meaning"><?= icct_nms_h($ntpGraphHelp[$metric]) ?></p>
                <p class="ntp-reading-value"><?= icct_nms_h(icct_nms_ntp_graph_value_label($metric, $reading, $ntpDirect)) ?></p>
                <?php if ($reading['value'] !== null): ?>
                    <p class="ntp-reading-time">Recorded <?= icct_nms_h($reading['recorded_at']) ?></p>
                    <img
                        src="<?= icct_nms_h($reading['graph_url']) ?>&amp;graph_width=460&amp;graph_height=125"
                        loading="lazy"
                        decoding="async"
                        alt="<?= icct_nms_h($label . ' trend for the last hour') ?>">
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <p>No NTP graphs are assigned or available to this account.</p>
<?php endif; ?>
