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
$reportSummary = icct_nms_ntp_summary($sample, $attempt, $ntpAssignment);
$readingId = 'ntp-history-report-' . (int) $observation['id'];
$reportFields = [
    'Monitored device / server' => $reportSummary['target'],
    'Time received from' => $reportSummary['source'],
    'Device time' => $reportSummary['target_time'],
    'Source time' => $reportSummary['source_time'],
    'Collection method' => icct_nms_ntp_methods()[$method] ?? 'Not reported',
    'Last clock update' => $reportSummary['reference_time'],
    'Clock offset (ms)' => isset($sample['offset_ms']) ? number_format($sample['offset_ms'], 3) : 'Not reported',
    'Jitter (ms)' => isset($sample['jitter_ms']) ? number_format($sample['jitter_ms'], 3) : 'Not reported',
    'Round-trip delay (ms)' => isset($sample['peer_delay_ms']) ? number_format($sample['peer_delay_ms'], 3) : 'Not reported',
];
?>
<details class="device-record-item" name="ntp-history-records">
    <summary>
        <span><small>Report date and time</small><?= icct_nms_h(icct_nms_protocol_time($observation['observed_at'])) ?></span>
        <span><small>Status</small><span class="device-status" data-log-status="<?= icct_nms_h($observation['status']) ?>"><?= icct_nms_h($observation['status']) ?></span></span>
        <?php foreach (array_slice($reportFields, 0, 4, true) as $label => $value): ?>
        <span><small><?= icct_nms_h($label) ?></small><?= icct_nms_h($value) ?></span>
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
                        <div><dt><?= icct_nms_h($label) ?></dt><dd><?= icct_nms_h($value) ?></dd></div>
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
