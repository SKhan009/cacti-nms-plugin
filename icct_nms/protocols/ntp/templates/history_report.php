<?php
/** Shared NTP history report uses the same record and reading tabs as diagnostics. */
$sample = $observation['sample'];
$context = $observation['context'] ?? [];
$method = $sample['collection_method'] ?? $context['method'] ?? icct_nms_ntp_effective_method($ntpAssignment);
$attempt = ['method' => $method, 'error' => $observation['error'] ?? ''];
if ($context) {
    $attempt['measured_host'] = match ($method) {
        'udp' => ($context['server_address'] ?? '') ?: ($context['device_address'] ?? null),
        'local' => $context['collector'] ?? null,
        default => $context['device_address'] ?? null,
    };
}
$historicEndpoint = $context ? array_replace($ntpAssignment, [
    'server_address' => $context['server_address'] ?? '',
    'server_port' => $context['server_port'] ?? 123,
    'hostname' => $context['device_address'] ?? '',
    'method' => $method,
]) : ['method' => $method, 'hostname' => ''];
$reportSummary = icct_nms_ntp_summary($sample, $attempt, $historicEndpoint);
$historicReading = icct_nms_ntp_overview_values([
    'status' => $observation['status'], 'sample' => $sample,
    'attempted_epoch' => $context['attempted_epoch'] ?? null,
], $historicEndpoint);
$readingId = 'ntp-history-report-' . (int) $observation['id'];
$reportFields = [
    'Monitored device / server' => $reportSummary['target'],
    'NTP server' => trim($historicReading['endpoint'] . ' ' . $historicReading['port']) ?: 'Not recorded',
    'Device time at poll' => $historicReading['device_time'],
    'Upstream reference time' => $historicReading['source_time'],
    'Collection method' => icct_nms_ntp_methods()[$method] ?? 'Not reported',
    'Last synchronization update' => $historicReading['reference'],
    'Clock offset' => $historicReading['offset'],
    'Jitter' => $historicReading['jitter'],
    'Round-trip delay' => $historicReading['delay'],
    'Device stratum' => $historicReading['stratum'],
    'Reported NTP poll interval' => $historicReading['poll'],
];
?>
<details class="device-record-item" name="ntp-history-records">
    <summary>
        <span><small>Report date and time</small><span class="ntp-time-lines"><?= icct_nms_h(icct_nms_ntp_report_time($observation['observed_at'])) ?></span></span>
        <span><small>Status</small><span class="device-status" data-log-status="<?= icct_nms_h($observation['status']) ?>"><?= icct_nms_h($observation['status']) ?></span></span>
        <?php foreach (array_slice($reportFields, 0, 4, true) as $label => $value): ?>
        <span><small><?= icct_nms_h($label) ?></small><span class="ntp-time-lines"><?= icct_nms_h($value) ?></span></span>
        <?php endforeach; ?>
    </summary>
    <div class="device-record-body">
        <h4>NTP report</h4>
        <div class="diagnostic-reading">
            <div class="device-view-tabs diagnostic-reading-tabs" role="tablist" aria-label="NTP report">
                <button type="button" role="tab" id="<?= $readingId ?>-summary-tab" aria-selected="true" aria-controls="<?= $readingId ?>-summary">Summary</button>
                <button type="button" role="tab" id="<?= $readingId ?>-raw-tab" aria-selected="false" aria-controls="<?= $readingId ?>-raw" tabindex="-1">Raw data</button>
            </div>
            <div class="diagnostic-reading-panel" id="<?= $readingId ?>-summary" role="tabpanel" aria-labelledby="<?= $readingId ?>-summary-tab" tabindex="0">
                <div class="diagnostic-summary-heading">
                    <strong><?= icct_nms_h($observation['status']) ?></strong>
                    <p><?= icct_nms_h($reportSummary['explanation']) ?></p>
                </div>
                <section class="diagnostic-summary-section">
                    <h5>Time synchronization details</h5>
                    <dl class="diagnostic-summary-grid">
                        <?php foreach ($reportFields as $label => $value): ?>
                        <div><dt><?= icct_nms_h($label) ?></dt><dd class="ntp-time-lines"><?= icct_nms_h($value) ?></dd></div>
                        <?php endforeach; ?>
                    </dl>
                </section>
                <?php if ($sample && !empty($observation['error'])): ?><p><?= icct_nms_h($observation['error']) ?></p><?php endif; ?>
            </div>
            <div class="diagnostic-reading-panel" id="<?= $readingId ?>-raw" role="tabpanel" aria-labelledby="<?= $readingId ?>-raw-tab" hidden>
                <pre class="ntp-report-raw" tabindex="0" aria-label="Raw NTP report"><?= icct_nms_h(json_encode($sample ?? ['status' => $observation['status'], 'error' => $observation['error'], 'context' => $context], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
            </div>
        </div>
    </div>
</details>
