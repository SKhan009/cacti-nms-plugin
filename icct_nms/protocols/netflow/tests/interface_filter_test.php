<?php
/** Read-only contract tests; no Cacti database or collector required. */
require_once __DIR__ . '/../services/netflow_service.php';
function icct_backend_require_device_access($id) { if ($id !== 7) throw new RuntimeException('Denied'); }
function db_fetch_row_prepared($sql, $args) { return ['id' => $args[0]]; }
function icct_backend_ports_view($host) {
    return ['ports' => $host['id'] === 7 ? [
        ['index'=>2, 'name'=>'Gi0/2','type'=>6], ['index'=>3, 'name'=>'Gi0/3','connector'=>1],
        ['index'=>1, 'name'=>'lo', 'type'=>24],
        ['index'=>5, 'name'=>'vlan10', 'type'=>135],
        ['index'=>4, 'name'=>'Placeholder', 'placeholder'=>true],
        ['index'=>2147483648, 'name'=>'USB', 'hardware'=>true],
    ] : [], 'fresh' => $host['id'] === 7];
}
function verify($value, $message) { if (!$value) throw new RuntimeException($message); }
foreach (['in'=>'input_if=?', 'out'=>'output_if=?', 'both'=>'(input_if=? OR output_if=?)'] as $direction=>$clause) {
    $filter = icct_nms_netflow_filter(7, ['interface_index'=>'2','interface_direction'=>$direction]);
    verify(str_contains($filter['where'], 'host_id=?') && str_contains($filter['where'], $clause), 'Device and direction must constrain every report query.');
    verify($filter['args'][0] === 7, 'Device scope lost.');
    verify(array_slice($filter['args'], 3) === ($direction === 'both' ? [2,2] : [2]), 'Wrong interface binding.');
    verify($filter['interface']['name'] === 'Gi0/2', 'Discovered name lost.');
}
$all = icct_nms_netflow_filter(7, []);
verify(!str_contains($all['where'], 'input_if') && count($all['args']) === 3, 'All-interface reports changed.');
foreach ([['interface_index'=>1], ['interface_index'=>5], ['interface_index'=>4], ['interface_index'=>99], ['interface_index'=>'2 OR 1=1'], ['interface_index'=>[2]], ['interface_index'=>2,'interface_direction'=>'sideways']] as $bad) {
    try { icct_nms_netflow_filter(7, $bad); throw new RuntimeException('Invalid filter accepted.'); }
    catch (InvalidArgumentException $expected) {}
}
verify(icct_nms_netflow_interfaces(8) === [], 'Interfaces crossed device boundaries.');
// Both directions use a single OR predicate: a flow with equal ingress/egress is not UNIONed twice.
verify(icct_nms_netflow_interface_filter(7, ['interface_index'=>2])['where'] === '(input_if=? OR output_if=?)', 'Both directions must count each record once.');
echo "NetFlow interface filter tests passed.\n";

$report = icct_nms_netflow_filter(7, ['interface_index'=>2,'top_n'=>'50','src_addr'=>'192.0.2.1','dst_port'=>'443']);
verify($report['top_n'] === 50 && str_contains($report['where'], 'src_addr=?') && str_contains($report['where'], 'dst_port=?'), 'Report criteria must combine with interface filtering.');
try { icct_nms_netflow_filter(7, ['top_n'=>'500; DROP']); throw new RuntimeException('Invalid top limit accepted.'); }
catch (InvalidArgumentException $expected) {}
[$eventWhere, $eventArgs] = icct_nms_netflow_event_filter(7, ['event_state'=>'Active','event_severity'=>'Critical'], $report);
verify(in_array('e.state=?', $eventWhere) && in_array('e.severity=?', $eventWhere) && end($eventArgs)==='Active', 'Anomaly report filters must match CSV history.');

[$typedWhere, $typedArgs] = icct_nms_netflow_event_filter(7, ['event_type'=>'dos'], $report);
verify(in_array('(e.message LIKE ?)', $typedWhere, true) && end($typedArgs)==='%flood%', 'DoS filter must constrain both screen and CSV events.');
foreach (['bad', ['dos']] as $bad) {
    try { icct_nms_netflow_event_filter(7, ['event_type'=>$bad], $report); throw new RuntimeException('Invalid event type accepted'); }
    catch (InvalidArgumentException $expected) {}
}
echo "PASS: typed attack filters share the CSV query and reject invalid values.\n";

$missing = icct_nms_netflow_filter(7, ['view'=>'records', 'interface_coverage'=>'missing']);
verify(str_contains($missing['where'], '(input_if=0 OR output_if=0)'), 'Either missing direction must match.');
verify($missing['record_interfaces']['names'][1] === 'lo', 'Raw records also recognize logical interfaces.');
$unmatched = icct_nms_netflow_filter(7, ['view'=>'records', 'interface_coverage'=>'unmatched']);
$export = icct_nms_netflow_filter(7, ['interface_coverage'=>'unmatched']);
verify($unmatched['where'] === $export['where'] && array_slice($unmatched['args'], 3) === array_slice($export['args'], 3),
    'CSV and records must check the same exporter indexes.');
verify(str_contains($unmatched['where'], 'input_if>0 AND input_if NOT IN') &&
    str_contains($unmatched['where'], 'output_if>0 AND output_if NOT IN') &&
    count($unmatched['args']) === 15, 'Only nonzero indexes should match, with inventory indexes bound for each direction.');
verify(icct_nms_netflow_interface_coverage('unmatched', ['verified'=>false]) === ['1=0', []],
    'Missing inventory must not classify every nonzero index as an unmatched interface.');
echo "PASS: interface gaps and verified inventory mismatches share the record and export filters.\n";

function db_fetch_assoc_prepared($sql, $args) {
    $GLOBALS['rankQuery'] = [$sql, $args];
    return [];
}
icct_nms_netflow_rank_rows(
    ['where'=>'host_id=?', 'args'=>[7]],
    'protocol',
    10,
    0,
    ['interfaces'=>['verified'=>true, 'names'=>[2=>'eth0']], 'indicators'=>['192.0.2.5']],
);
[$query, $args] = $GLOBALS['rankQuery'];
verify(str_contains($query, 'SUM(input_if=0 OR output_if=0) AS interface_gaps')
    && str_contains($query, 'SUM(src_addr IN (?) OR dst_addr IN (?)) AS indicator_matches'),
    'Coverage gaps and indicator matches must count a record once even if both directions match.');
verify($args === [2, 2, '192.0.2.5', '192.0.2.5', 7], 'Evidence query must bind inventory and indicators before the device scope.');
echo "PASS: traffic breakdown counts evidence per record and binds the device filter.\n";

$evidence = ['interfaces'=>['verified'=>true, 'names'=>[2=>'eth0']], 'indicators'=>['192.0.2.5']];
icct_nms_netflow_rank_rows(['where'=>'host_id=?', 'args'=>[7]], 'talkers', 10, 20, $evidence);
[$query, $args] = $GLOBALS['rankQuery'];
verify(substr_count($query, 'UNIX_TIMESTAMP(MAX(last_seen)) AS last_epoch') === 2
    && str_contains($query, "GROUP BY src_addr UNION ALL SELECT dst_addr")
    && str_contains($query, 'ORDER BY bytes DESC,label,talker_role LIMIT 10 OFFSET 20'),
    'Source and destination talkers must have role-specific last-seen times and share one ranking page.');
verify($args === array_merge([2, 2, '192.0.2.5', '192.0.2.5', 7], [2, 2, '192.0.2.5', '192.0.2.5', 7]),
    'The selected device and evidence filters must apply to both talker roles.');
echo "PASS: combined talkers use one page, role-specific timestamps, and identical filters.\n";
