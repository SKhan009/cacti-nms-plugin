<?php
/** Read-only diagnostics: report native graph records, device-owned data sources and port alarm evidence. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require __DIR__ . '/../../../../include/cli_check.php';
$id = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if (!$id) {
    fwrite(STDERR, "Usage: php check_device_graph_alarms.php DEVICE_ID\n");
    exit(2);
}
$host = db_fetch_row_prepared("SELECT id,description,poller_id,disabled FROM host WHERE id=? AND deleted=''", [$id]);
if (!$host) {
    fwrite(STDERR, "Device not found.\n");
    exit(2);
}
$report = ['device'=>$host];
$report['query_graph_types'] = db_fetch_assoc_prepared(
    'SELECT hsq.snmp_query_id,sq.name AS query_name,sqg.id AS graph_type_id,sqg.name AS graph_type,
        sqg.graph_template_id,(SELECT COUNT(DISTINCT c.snmp_index) FROM host_snmp_cache c WHERE c.host_id=hsq.host_id AND c.snmp_query_id=hsq.snmp_query_id) AS discovered_indexes
     FROM host_snmp_query hsq JOIN snmp_query sq ON sq.id=hsq.snmp_query_id
     LEFT JOIN snmp_query_graph sqg ON sqg.snmp_query_id=hsq.snmp_query_id WHERE hsq.host_id=? ORDER BY sq.name,sqg.name', [$id]);
$report['native_graphs'] = db_fetch_assoc_prepared(
    'SELECT gl.id AS graph_id,gl.graph_template_id,gt.name AS template_name,gl.snmp_query_id,gl.snmp_query_graph_id,gl.snmp_index,
        gtg.title_cache, COUNT(DISTINCT dl.id) AS bound_sources
     FROM graph_local gl LEFT JOIN graph_templates gt ON gt.id=gl.graph_template_id
     LEFT JOIN graph_templates_graph gtg ON gtg.local_graph_id=gl.id
     LEFT JOIN graph_templates_item gi ON gi.local_graph_id=gl.id
     LEFT JOIN data_template_rrd dr ON dr.id=gi.task_item_id
     LEFT JOIN data_local dl ON dl.id=dr.local_data_id AND dl.host_id=gl.host_id
     WHERE gl.host_id=? GROUP BY gl.id,gl.graph_template_id,gt.name,gl.snmp_query_id,gl.snmp_query_graph_id,gl.snmp_index,gtg.title_cache ORDER BY gl.id', [$id]);
$meta = static function (string $key) {
    return json_decode((string)db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]), true) ?: [];
};
$rules = $meta('fault_rules_' . $id);
$report['saved_graph_rules'] = array_values(array_map(static fn($r) => array_intersect_key($r,array_flip(['template_id','metric_id','condition','minimum','maximum','enabled','severity'])),
    array_filter($rules,static fn($r) => ($r['source'] ?? 'rrd')==='rrd')));
$settings = $meta('port_monitoring_' . $id);
$snapshot = $meta('ports_snapshot_' . $id);
$states = $meta('port_alarm_state_' . $id);
$report['port_snapshot'] = array_intersect_key($snapshot,array_flip(['time','status_time','source','error']));
$report['port_monitoring_enabled'] = $settings['enabled'] ?? null;
$observed = array_column($snapshot['ports'] ?? [],null,'index');
$report['configured_alarm_ports'] = [];
foreach ($settings['ports'] ?? [] as $index=>$rule) {
    if (empty($rule['alarm'])) continue;
    $port = $observed[$index] ?? [];
    $report['configured_alarm_ports'][] = ['ifIndex'=>$index,'configured_name'=>$rule['name'] ?? '',
        'observed_name'=>$port['name'] ?? null,'reported_name'=>$port['reported_name'] ?? null,
        'admin'=>$port['admin'] ?? null,'oper'=>$port['oper'] ?? null,
        'admin_severity'=>$rule['admin_severity'] ?? '', 'oper_severity'=>$rule['oper_severity'] ?? '',
        'alarm_state'=>$states['ports'][$index]['state'] ?? null,'active'=>$states['ports'][$index]['active'] ?? null];
}
$report['recent_alarms'] = db_fetch_assoc_prepared(
    'SELECT graph_id,source,name,severity,state,last_seen FROM plugin_icct_nms_alarms WHERE host_id=? ORDER BY last_seen DESC LIMIT 50', [$id]);
echo json_encode($report, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
