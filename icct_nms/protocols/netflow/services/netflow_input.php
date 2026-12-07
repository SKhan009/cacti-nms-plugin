<?php
require_once __DIR__ . '/netflow_service.php';
require_once __DIR__ . '/netflow_metrics.php';
/** The receiver imports packets continuously; only Cacti schedules numeric graph samples. */
function icct_nms_netflow_native_input(int $id): array
{
    global $config;
    $host = db_fetch_row_prepared('SELECT * FROM host WHERE id=? AND deleted=\'\'', [$id]);
    $assignment = icct_nms_netflow_assignment($id);
    if (!$host || $host['disabled'] !== '' || !$assignment || !$assignment['enabled'] ||
        !icct_backend_protocol_enabled($id, 'netflow') || (int) $host['poller_id'] !== (int) $config['poller_id']) return [];
    $health = icct_nms_netflow_reception($id);
    $end = time();
    $reading = icct_nms_netflow_live_readings($id, $end);
    $collectorOk = in_array($health['health'], ['Receiving', 'Waiting for flows'], true) && $health['listener_status'] === 'Running';
    $values = ['collector_ok' => $collectorOk ? 1 : 0,
        'flow_age' => $health['last_data_epoch'] > 0 ? max(0, time() - $health['last_data_epoch']) : null];
    // A receiver error cannot invalidate records that were already imported.
    if ($reading['flows'] > 0) {
        $values += $reading['values'];
        $values['distributed_syn'] = $values['distributed_syn_rate'] ?? null;
        unset($values['distributed_syn_rate']);
        $values['flows'] = $reading['flows'];
        $values['packet_rate'] = (float) db_fetch_cell_prepared(
            'SELECT SUM(packets)/300 FROM plugin_icct_nms_netflow_flows WHERE host_id=? AND last_seen BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?)',
            [$id, $end - 300, $end]);
    }
    // No traffic is not proof of zero traffic: absent/failed imports remain unknown in RRD.
    icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        ['netflow_sample_' . $id, json_encode(['values'=>$values, 'flows'=>$reading['flows'],
            'latest_epoch'=>$reading['latest_epoch'], 'observed_epoch'=>$end, 'health'=>$health['health'],
            'configuration'=>icct_nms_netflow_sample_hash($assignment)], JSON_THROW_ON_ERROR)]);
    return $values;
}
