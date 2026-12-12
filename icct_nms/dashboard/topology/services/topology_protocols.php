<?php
require_once __DIR__ . '/topology_rrd_service.php';
require_once __DIR__ . '/../../../protocols/netflow/services/netflow_service.php';
require_once __DIR__ . '/../../../protocols/netflow/services/netflow_templates.php';

require_once __DIR__ . '/../../../shared/services/device_readings.php';

/** Device-wide RRD counts are separate from interface-filtered flow records. */
function icct_nms_link_netflow(int $id, int $index, array $sources): array
{
    $assignment = icct_nms_netflow_assignment($id);
    if (!$assignment || !$assignment['enabled'] || !icct_backend_protocol_enabled($id, 'netflow')) {
        return ['state' => 'Not enabled'];
    }
    $result = [];
    $native = icct_nms_visible_flow_readings($id, $sources);
    if (in_array($native['health'], ['Disabled','Settings changed'], true)) return ['state'=>$native['health']];
    if (isset($native['flows']) && $native['flows'] >= 0) {
        $result['device_records'] = round($native['flows'], 3);
        $result['at'] = $native['observed_epoch'];
    }
    if (!$index) return $result + ['state' => 'No mapped interface'];
    $end = time();
    try {
        $filter = icct_nms_netflow_filter($id, ['interface_index'=>$index, 'interface_direction'=>'both',
            'start'=>'@' . ($end - 300), 'end'=>'@' . $end]);
    } catch (InvalidArgumentException $error) {
        return $result + ['state'=>'Interface unavailable in NetFlow'];
    }
    $totals = db_fetch_row_prepared('SELECT COUNT(*) AS records,
        COUNT(DISTINCT src_addr,dst_addr,src_port,dst_port,protocol) AS active,
        SUM(input_if=?) AS inbound,SUM(output_if=?) AS outbound,UNIX_TIMESTAMP(MAX(last_seen)) AS latest
        FROM plugin_icct_nms_netflow_flows WHERE ' . $filter['where'],
        array_merge([$index,$index], $filter['args']));
    if (!$totals) return $result + ['state'=>'Flow records unavailable'];
    if (!$totals['records']) return $result + ['state'=>'No interface records in the last 5 min'];
    $filter['top_n'] = 3;
    $groups = icct_nms_netflow_rankings($filter, ['hosts','destinations','applications','protocols']);
    foreach ($groups as $key => $rows) $result[$key] = array_column($rows, 'label');
    return $result + ['active'=>(int) $totals['active'], 'inbound'=>(int) $totals['inbound'],
        'outbound'=>(int) $totals['outbound'], 'latest'=>(int) $totals['latest']];
}

function icct_nms_link_protocols(array $device, array $reading): array
{
    $id = (int) $device['id'];
    $sources = icct_nms_link_sources($id);
    $reading['settings'] = icct_nms_saved_device_settings($id);
    $reading['diagnostics'] = $device['ping'] ?? icct_nms_link_diagnostics($device, $sources['ping'] ?? []);
    try {
        $reading['netflow'] = $device['status'] === 'Disabled' ? ['state'=>'Disabled'] :
            icct_nms_link_netflow($id, !empty($reading['available']) ? (int) ($reading['ifindex'] ?? 0) : 0,
                $sources['flow'] ?? []);
    } catch (Throwable $error) {
        $reading['netflow'] = ['state'=>'Flow readings unavailable'];
    }
    return $reading;
}
