<?php
$terminalArgs = ['ssh-terminal-'.(int)$id.'-%'];
$terminalTotal = (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_icct_nms_meta WHERE meta_key LIKE ?', $terminalArgs);
if ($terminalTotal):
    $terminalPage = min($recordPage('terminal_page'), (int)ceil($terminalTotal / 10));
    $terminalRows = db_fetch_assoc_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key LIKE ?
        ORDER BY meta_key DESC LIMIT 10 OFFSET '.(($terminalPage-1)*10), $terminalArgs);
    ?>
    <h3>SSH terminal activity</h3>
    <div class="site-table-wrap">
        <table class="site-table">
            <thead><tr><th>Recorded at</th><th>Cacti user</th><th>Source IP</th><th>Event</th><th>Session ended</th></tr></thead>
            <tbody>
            <?php foreach ($terminalRows as $entry):
                $activity = json_decode($entry['meta_value'], true);
                if (!is_array($activity)) continue;
                $ended = empty($activity['reference']) ? null : db_fetch_cell_prepared(
                    "SELECT ended_at FROM plugin_icct_nms_ssh_sessions WHERE host_id=? AND user_id=? AND kind='console' AND SHA2(id,256)=?",
                    [(int)$id, $activity['user_id'], $activity['reference']]);
                ?>
                <tr>
                    <td><?= icct_nms_time_cell($activity['time']) ?></td>
                    <td><?= $display($activity['user'] ?: 'User '.$activity['user_id']) ?></td>
                    <td><?= $display($activity['source_ip']) ?></td>
                    <td><?= $display($activity['event']) ?></td>
                    <td><?= $ended ? icct_nms_time_cell($ended) : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php $recordPager('terminal_page', $terminalPage, $terminalTotal); ?>
<?php endif; ?>
