<?php
$historyZone = new DateTimeZone('Asia/Kolkata');
$historyStart = isset($ntpFilters['ntp_from'])
    ? (new DateTimeImmutable($ntpFilters['ntp_from'], $historyZone))->getTimestamp()
    : null;
$historyEnd = isset($ntpFilters['ntp_to'])
    ? min(time(), (new DateTimeImmutable($ntpFilters['ntp_to'] . ' 23:59:59', $historyZone))->getTimestamp())
    : time();
$historyStart ??= $historyEnd - 3600;
$earliestArchive = $historyEnd - icct_nms_ntp_graph_ranges()['30d'][1];
$archiveLimited = $historyStart < $earliestArchive;
$historyStart = max($historyStart, $earliestArchive);
$archive = $historyStart < $historyEnd ? icct_nms_ntp_graph_archive((int) $id, $historyStart, $historyEnd) : [];
$definitions = icct_nms_ntp_metrics();
$rows = [];
foreach ($archive as $metric => $series) {
    foreach ($series['points'] as $timestamp => $point) {
        $rows[$timestamp][$metric] = $point;
    }
}
$recordedRows = array_filter($rows, static fn ($points) => count(array_filter($points, static fn ($point) => $point !== null)) > 0);
$missingIntervals = count($rows) - count($recordedRows);
$rows = $recordedRows;
krsort($rows, SORT_NUMERIC);
$shownRows = array_slice($rows, 0, 60, true);
?>
<section class="syslog-detail-panel ntp-overview-card">
    <h3>Graph readings</h3>
    <p class="ntp-archive-description">Cacti archive averages for the <?= icct_nms_ntp_data_source_interval((int) $id) ?>-second NTP data source.
        <?= !isset($ntpFilters['ntp_from']) ? 'Showing the hour ending at the selected end date or now.' : '' ?>
        <?= $archiveLimited ? 'Showing the final 30 days of the selected range.' : '' ?>
        The observation status filter applies to the reports below.</p>
    <?php if ($missingIntervals): ?>
        <p class="ntp-archive-gap"><?= $missingIntervals ?> archive <?= $missingIntervals === 1 ? 'interval has' : 'intervals have' ?>
            no recorded values.</p>
    <?php endif; ?>
    <?php if (!$shownRows): ?>
        <p>No graph readings are available for this device and time range.</p>
    <?php else: ?>
        <?php if (count($rows) > count($shownRows)): ?>
            <p>Showing the latest <?= count($shownRows) ?> archive rows in this range.</p>
        <?php endif; ?>
        <div class="site-table-wrap">
            <table class="site-table ntp-archive-table" aria-label="NTP graph readings from Cacti RRD">
                <thead><tr>
                    <th scope="col">Archive time</th>
                    <?php foreach ($archive as $metric => $series):
                        [$label, $unit] = $definitions[$metric];
                        $graphUrl = icct_nms_ntp_graph_image_url($series['graph_id'], $historyStart, $historyEnd);
                        ?>
                        <th scope="col"><a href="<?= icct_nms_h($graphUrl) ?>"><?= icct_nms_h($label) ?></a>
                            <?= $unit !== '' ? icct_nms_h(' (' . $unit . ')') : '' ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody>
                    <?php foreach ($shownRows as $timestamp => $points): ?>
                        <tr>
                            <td class="ntp-time-lines"><?= icct_nms_h(str_replace('Asia/Kolkata', 'IST', icct_nms_ntp_report_time($timestamp))) ?></td>
                            <?php foreach ($archive as $metric => $series): ?>
                                <?php $point = $points[$metric] ?? null; ?>
                                <td>
                                    <?php if ($point === null): ?>
                                        <span class="ntp-archive-unknown" aria-label="No recorded value">—</span>
                                    <?php elseif (in_array($metric, ['synchronized', 'collection_ok'], true) && ($point === 0.0 || $point === 1.0)): ?>
                                        <span class="ntp-archive-state <?= $point === 1.0 ? 'is-yes' : 'is-no' ?>">
                                            <?= $point === 1.0 ? 'Yes' : 'No' ?>
                                        </span>
                                    <?php else: ?>
                                        <?= icct_nms_h(sprintf('%.3F', $point)) ?>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
