<?php
$historyColumns = [
    'Cacti server time' => 'Cacti clock when the reply arrived. For older or failed polls, this shows when the poll started.',
    'NTP source' => 'Queried server and, where available, the upstream source selected by the device.',
    'Source jitter (ms)' => 'Measured variation in the selected source’s offsets. A dash means the poll could not measure jitter.',
    'Device time' => 'Clock time reported by the monitored device, shown in Cacti’s time zone. If a separate NTP server was queried, the device clock was not measured.',
    'Clock difference' => 'Estimated offset from the NTP exchange. The two displayed timestamps correspond to different points in the exchange.',
    'Sync result' => 'Status reported at this poll. Cacti monitors the clocks. The device is responsible for synchronizing its own clock.',
];
?>
<div class="site-table-wrap">
    <table class="site-table" aria-label="NTP observations">
        <thead>
            <tr>
                <?php foreach ($historyColumns as $label => $ntpHelpText): ?>
                    <th scope="col"><?= icct_nms_h($label) ?> <?php require __DIR__ . '/help.php'; ?></th>
                <?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($ntpHistory as $observation):
                $sample = $observation['sample'] ?? [];
                $context = $observation['context'] ?? [];
                $device = $sample['device_address'] ?? $context['device_address'] ?? '';
                $collector = $sample['collector'] ?? $context['collector'] ?? '';
                $direct = ($sample['collection_method'] ?? $context['method'] ?? '') === 'udp'
                    || isset($sample['server_sent_epoch']);
                $source = $direct
                    ? (($sample['server_address'] ?? $context['server_address'] ?? '') ?: ($sample['measured_host'] ?? $device))
                    : ($sample['source_address'] ?? '');
                $syncSource = $sample['source_address'] ?? null;
                $jitter = $sample['jitter_ms'] ?? null;
                $directToDevice = $direct && $device !== '' && strcasecmp($device, $source) === 0;
                $collectorTime = $sample['response_received_epoch'] ?? $context['attempted_epoch'] ?? $observation['observed_at'];
                $sourceTime = $direct ? ($sample['server_sent_epoch'] ?? null) : ($sample['source_clock_epoch'] ?? null);
                $deviceTime = $direct ? ($directToDevice ? $sourceTime : null) : ($sample['target_clock_epoch'] ?? null);
                $offset = $sample['offset_ms'] ?? null;
                $difference = 'Not measured';
                if (is_numeric($offset) && is_finite((float) $offset)) {
                    $magnitude = round(abs((float) $offset), 3);
                    if ($magnitude === 0.0) {
                        $difference = 'No measurable difference';
                    } elseif ($direct) {
                        $clockLabel = $directToDevice ? 'Device' : 'NTP server';
                        $direction = $offset > 0 ? 'ahead of' : 'behind';
                        $difference = sprintf('%s %.3F ms %s Cacti', $clockLabel, $magnitude, $direction);
                    } else {
                        $difference = sprintf('%.3F ms measured offset', $magnitude);
                    }
                }
                ?>
                <tr>
                    <td>
                        <?= icct_nms_h(icct_nms_ntp_clock_time($collectorTime, 'Not recorded', isset($sample['response_received_epoch']))) ?>
                        <?php if ($collector !== ''): ?><br><small><?= icct_nms_h($collector) ?></small><?php endif; ?>
                    </td>
                    <td>
                        <?= icct_nms_h($source ?: 'Not reported') ?>
                        <?php if ($directToDevice): ?>
                            <br><small>Device is the queried server</small>
                        <?php elseif ($sourceTime !== null): ?>
                            <br><small><?= icct_nms_h(icct_nms_ntp_clock_time($sourceTime, 'Not measured', $direct)) ?></small>
                        <?php endif; ?>
                        <?php if ($direct): ?>
                            <br><small>Selected upstream: <?= icct_nms_h($syncSource ?: 'Not reported') ?></small>
                        <?php endif; ?>
                    </td>
                    <td><?= is_numeric($jitter) ? icct_nms_h(sprintf('%.3F', $jitter)) : '—' ?></td>
                    <td>
                        <?= icct_nms_h(icct_nms_ntp_clock_time($deviceTime, 'Not measured', $direct)) ?>
                        <?php if ($device !== ''): ?><br><small><?= icct_nms_h($device) ?></small><?php endif; ?>
                    </td>
                    <td>
                        <?= icct_nms_h($difference) ?>
                        <?php if (is_numeric($sample['peer_delay_ms'] ?? null)): ?>
                            <br><small>Round trip <?= icct_nms_h(sprintf('%.3F ms', $sample['peer_delay_ms'])) ?></small>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="device-status" data-log-status="<?= icct_nms_h($observation['status']) ?>"><?= icct_nms_h($observation['status']) ?></span>
                        <?php if (!empty($observation['error'])):
                            $ntpHelpText = $observation['error'];
                            require __DIR__ . '/help.php';
                        endif; ?>
                        <?php if (!empty($sample['reference_epoch'])): ?>
                            <br><small>Last reported clock update<br><?= icct_nms_h(icct_nms_ntp_clock_time($sample['reference_epoch'])) ?></small>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
