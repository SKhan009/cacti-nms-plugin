<?php
require_once __DIR__ . '/netflow_service.php';
require_once __DIR__ . '/netflow_metrics.php';
require_once __DIR__ . '/../../../ports/services/port_monitoring_service.php';
/** Produce numeric graph samples. Endpoint identities remain in the flow store. */
function icct_nms_netflow_anomaly_samples(int $id, int $end): array
{
    $window = 'host_id=? AND last_seen BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?)';
    $params = [$id, $end - 300, $end];
    $values = db_fetch_row_prepared(
        "SELECT MAX(peers) AS scan_peer_peak, MAX(ports) AS scan_port_peak,
            MAX(smb_peers) AS smb_peer_peak, MAX(syn_packets)/300 AS syn_source_peak
         FROM (
            SELECT COUNT(DISTINCT dst_addr) AS peers, COUNT(DISTINCT NULLIF(dst_port,0)) AS ports,
                COUNT(DISTINCT CASE WHEN protocol IN(6,17) AND dst_port IN(135,139,445) THEN dst_addr END) AS smb_peers,
                SUM(CASE WHEN protocol=6 AND tcp_flags LIKE '%S%' AND tcp_flags NOT LIKE '%A%' THEN packets ELSE 0 END) AS syn_packets
            FROM plugin_icct_nms_netflow_flows WHERE $window GROUP BY src_addr
         ) per_source", $params) ?: [];
    $values += db_fetch_row_prepared(
        "SELECT COALESCE(MAX(CASE WHEN protocol=17 THEN packets END),0)/300 AS udp_dest_peak,
            COALESCE(MAX(CASE WHEN protocol IN(1,58) THEN packets END),0)/300 AS icmp_dest_peak
         FROM (SELECT protocol, SUM(packets) AS packets
            FROM plugin_icct_nms_netflow_flows WHERE $window AND protocol IN(1,17,58)
            GROUP BY protocol,dst_addr) per_destination", $params) ?: [];
    $indicators = icct_nms_netflow_threat_ips($id);
    if (!$indicators) {
        $values['indicator_matches'] = 0;
    } else {
        $marks = implode(',', array_fill(0, count($indicators), '?'));
        $values['indicator_matches'] = db_fetch_cell_prepared(
            "SELECT COUNT(*) FROM plugin_icct_nms_netflow_flows WHERE $window
             AND (src_addr IN ($marks) OR dst_addr IN ($marks))",
            array_merge($params, $indicators, $indicators));
    }
    return $values;
}

/** Use the same monitored physical ports and identity checks as the port alarm. */
function icct_nms_netflow_peak_port_utilization(int $id): ?float
{
    $snapshot = icct_nms_link_snapshot($id);
    $settings = icct_nms_port_monitoring($id);
    if (empty($snapshot['available']) || empty($settings['enabled'])) {
        return null;
    }
    $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted=''", [$id]);
    if (!$host) return null;
    $inventory = array_column(icct_backend_ports_view($host)['ports'], null, 'index');
    $peak = null;
    foreach ($snapshot['interfaces'] as $port) {
        $rule = $settings['ports'][(int) $port['index']] ?? [];
        $discovered = $inventory[(int) $port['index']] ?? [];
        if (($discovered['name'] ?? '') !== ($port['name'] ?? '')
            || !icct_nms_netflow_physical_port($discovered) || empty($rule['alarm'])
            || ($rule['name'] ?? '') !== ($port['name'] ?? '')) {
            continue;
        }
        $value = icct_nms_netflow_port_utilization($port);
        if ($value !== null) {
            $peak = $peak === null ? $value : max($peak, $value);
        }
    }
    return $peak;
}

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
        'port_util_peak' => icct_nms_netflow_peak_port_utilization($id),
        'flow_age' => $health['last_data_epoch'] > 0 ? max(0, time() - $health['last_data_epoch']) : null];
    // A receiver error cannot invalidate records that were already imported.
    if ($reading['flows'] > 0) {
        $values += $reading['values'];
        $values += icct_nms_netflow_anomaly_samples($id, $end);
        $values['distributed_syn'] = $values['distributed_syn_rate'] ?? null;
        unset($values['distributed_syn_rate']);
        $values['flows'] = $reading['flows'];
        $baselineBytes = db_fetch_cell_prepared(
            'SELECT AVG(total_bytes) FROM plugin_icct_nms_netflow_buckets WHERE host_id=?
             AND bucket_start BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?)',
            [$id, $end - 3900, $end - 600]);
        if (is_numeric($baselineBytes) && $baselineBytes > 1000000) {
            $values['bw_base_ratio'] = $values['bandwidth'] / ($baselineBytes * 8 / 300000000);
        }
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
