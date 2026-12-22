<?php /** Shared read-only triggered alarm rows; caller provides authorized device alarms. */
$displayAlarm = static fn($value) => icct_nms_h(trim((string)$value) !== '' ? $value : '—');
?>
            <?php foreach ($deviceAlarms as $alarm): ?>
                <tr data-alarm-severity="<?= icct_nms_h($alarm['severity']) ?>"
                    data-alarm-status="<?= icct_nms_h($alarm['state']) ?>" data-alarm-source="<?= icct_nms_h($alarm['source']) ?>">
                    <td><a class="fault-alarm-link" href="alarms/controllers/alarms.php?view=<?= icct_nms_h($alarm['alarm_key']) ?>"><?= $displayAlarm($alarm['name']) ?></a><?php if (!empty($alarm['graph_name'])): ?><br><small><?= $displayAlarm($alarm['graph_name']) ?></small><?php endif; ?></td>
                    <td><span class="device-status" data-log-status="<?= icct_nms_h($alarm['severity']) ?>"><?= $displayAlarm($alarm['severity']) ?></span></td>
                    <td><?= $displayAlarm($alarm['source']) ?></td>
                    <td><span class="device-alarm-state" data-state="<?= icct_nms_h($alarm['state']) ?>"><?= $displayAlarm($alarm['state']) ?></span></td>
                    <td><?= $displayAlarm(icct_nms_alarm_format_time($alarm['occurred_epoch'])) ?></td>
                    <td><?= $displayAlarm(icct_nms_alarm_format_time($alarm['observed_epoch'])) ?></td>
                    <td><?= (int) $alarm['occurrences'] ?></td>
                </tr>
            <?php endforeach; ?>
