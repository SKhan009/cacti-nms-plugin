<?php
$ntpGraphReadings = icct_nms_ntp_graph_readings((int) $id, '1h');
$ntpDefinitions = icct_nms_ntp_metrics();
?>
<h3>NTP graphs <?php
$ntpHelpText = 'Latest values come from the device’s Cacti archive. Open a graph to see its full history.';
require __DIR__ . '/help.php'; ?></h3>
<p>Selected sync source: <strong><?= icct_nms_h($ntpCurrent['sample']['source_address'] ?? 'Not reported') ?></strong>
    <?php $ntpHelpText = 'Upstream source reported by the device. It can differ from the server that Cacti queries.';
    require __DIR__ . '/help.php'; ?></p>
<?php if ($ntpGraphReadings): ?>
    <div class="site-table-wrap">
        <table class="site-table" aria-label="NTP graph readings">
            <thead><tr><th>Reading</th><th>Latest value</th><th>Recorded at</th><th>Graph</th></tr></thead>
            <tbody>
                <?php foreach ($ntpGraphReadings as $metric => $reading): ?>
                    <tr>
                        <td><?= icct_nms_h($ntpDefinitions[$metric][0]) ?></td>
                        <td><?= icct_nms_h($reading['last_recorded']) ?></td>
                        <td><?= icct_nms_h($reading['recorded_at']) ?></td>
                        <td><a href="<?= icct_nms_h(icct_nms_ntp_graph_page_url($reading['graph_id'])) ?>"
                            aria-label="<?= icct_nms_h('View ' . $ntpDefinitions[$metric][0] . ' graph') ?>">View graph</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php else: ?>
    <p>No NTP graphs are assigned or available to this account.</p>
<?php endif; ?>
