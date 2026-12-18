<?php
/** Exercise the actual Cacti API boundary without needing a database or collector. */
require_once __DIR__ . '/../../inventory/services/configured_readings.php';
function check($condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$fixture = sys_get_temp_dir() . '/icct-rrd-reading-' . bin2hex(random_bytes(8));
mkdir($fixture . '/lib', 0700, true);
file_put_contents($fixture . '/lib/rrd.php', '<?php');
file_put_contents($fixture . '/lib/boost.php', '<?php');
$config = ['base_path'=>$fixture,'library_path'=>$fixture.'/lib','url_path'=>'/cacti/'];
$flushed = [];
$infoCalls = 0;
$fetchCalls = 0;
$fetchArgs = [];
function boost_fetch_cache_check($id, $pipe) {
    $GLOBALS['flushed'][$id] = true;
    echo 'Boost acknowledgement';
}
function rrdtool_function_info($id) {
    check(!empty($GLOBALS['flushed'][$id]), 'RRD metadata must follow the Boost flush');
    $GLOBALS['infoCalls']++;
    return $GLOBALS['fixtures'][$id] ?? false;
}
function rrdtool_function_fetch($id,$start,$end,$resolution,$unknown,$file,$cf) {
    $GLOBALS['fetchCalls']++;
    $GLOBALS['fetchArgs'] = [$id,$start,$end,$resolution,$unknown,$cf];
    return $GLOBALS['archive'];
}
function gauge($value, $min='NaN', $max='NaN'): array {
    return ['type'=>'GAUGE','last_ds'=>$value,'min'=>$min,'max'=>$max];
}
$fixtures = [
    1=>['step'=>60,'last_update'=>963,'ds'=>['temperature'=>gauge('24')]],
    2=>['step'=>60,'last_update'=>961,'ds'=>['temperature'=>gauge('U')]],
    3=>['step'=>60,'last_update'=>962,'ds'=>['temperature'=>gauge('0'),'state'=>gauge('1')]],
    4=>['step'=>60,'last_update'=>964,'ds'=>['temperature'=>gauge('42')]],
    5=>['step'=>60,'last_update'=>850,'ds'=>['temperature'=>gauge('38')]],
    6=>['step'=>60,'last_update'=>1001,'ds'=>['temperature'=>gauge('50')]],
    7=>['step'=>60,'last_update'=>970,'ds'=>['temperature'=>gauge('125',-40,100)]],
    8=>['step'=>60,'last_update'=>975,'ds'=>['temperature'=>gauge('-5',-40,100)]],
    9=>['step'=>60,'last_update'=>969,'ds'=>['octets'=>['type'=>'COUNTER','last_ds'=>'123456789']],
        'rra'=>[['cf'=>'AVERAGE','pdp_per_row'=>1],['cf'=>'MAX','pdp_per_row'=>1]]],
    10=>['step'=>60,'last_update'=>969,'ds'=>['octets'=>['type'=>'COUNTER','last_ds'=>'U']],
        'rra'=>[['cf'=>'AVERAGE','pdp_per_row'=>1]]],
    11=>['step'=>60,'last_update'=>969,'ds'=>['octets'=>['type'=>'DERIVE','last_ds'=>'99']],
        'rra'=>[['cf'=>'AVERAGE','pdp_per_row'=>1]]],
    12=>['step'=>60,'last_update'=>969,'ds'=>['octets'=>['type'=>'COUNTER','last_ds'=>'999']],
        'rra'=>[['cf'=>'AVERAGE','pdp_per_row'=>1]]],
];
// The actual Current Readings service must keep the four configured graph
// instances and their alarm evaluations independent.
function icct_nms_device_graphs($id): array {
    check($id === 38, 'Device graph scope');
    return array_map(static fn($id)=>['local_graph_id'=>$id], [1,2,3,4]);
}
function db_fetch_assoc_prepared($sql,$args): array {
    check($args === [38,1,2,3,4], 'Only the selected host and authorized graphs');
    return array_map(static fn($index)=>[
        'graph_id'=>$index,'template_id'=>1,'snmp_query_id'=>1,
        'snmp_index'=>(string)$index,'template_name'=>'Cisco - Temperature',
        'template_hash'=>'test','graph_name'=>'Sensor '.$index,'graph_units'=>'°C',
        'query_name'=>'Cisco - Temperature Sensors','local_data_id'=>100+$index,
        'data_source_name'=>'temperature','data_source_type_id'=>1,'metric_id'=>1,
        'data_template_name'=>'Temperature','data_name'=>'Sensor '.$index,
        'rrd_step'=>60,'active'=>'on','input_type'=>3,'input_name'=>'SNMP',
        'poller_action'=>0,'poller_oid'=>'.1.3.6.1.4.1.9.9.13.1.3.1.3.'.$index,'poller_step'=>60,
    ], [1,2,3,4]);
}
function icct_nms_snmp_oid($oid): string { return ltrim((string)$oid,'.'); }
function icct_core_valid_sample($hash,$value): bool { return true; }
function icct_core_state_labels($hash): array { return []; }
function icct_nms_fault_summary_fields($rule,$readings): array {
    return ['condition'=>'Above','threshold'=>'35','units'=>'°C'];
}
function icct_nms_fault_state($rule,$value): string {
    return $value === null ? 'Unknown' : ($value > 35 ? 'Warning' : 'Normal');
}
try {
    $cache = [];
    ob_start();
    $one = icct_nms_rrd_current_sample(1,'temperature',1000,60,$cache);
    $two = icct_nms_rrd_current_sample(2,'temperature',1000,60,$cache);
    $three = icct_nms_rrd_current_sample(3,'temperature',1000,60,$cache);
    $four = icct_nms_rrd_current_sample(4,'temperature',1000,60,$cache);
    $out = ob_get_clean();
    check($out === '', 'Boost output would corrupt the response');
    check($one['value'] === 24.0 && $one['sample_time'] === 963, 'Actual GAUGE sample, not aligned archive bucket');
    check($two['value'] === null && $two['status'] === 'No data', 'Unknown sensor is not replaced by another sensor or historical value');
    check($three['value'] === 0.0 && $four['value'] === 42.0, 'Zero and distinct temperature instances remain valid');
    check(icct_nms_rrd_current_sample(3,'state',1000,60,$cache)['value'] === 1.0 && $infoCalls === 4, 'One metadata read per native archive; use exact DS name');
    check(icct_nms_rrd_current_sample(3,'absent',1000,60,$cache)['value'] === null, 'Unknown DS must not borrow another column');
    check(icct_nms_rrd_current_sample(5,'temperature',1000,60,$cache)['status'] === 'Stale', 'Expired GAUGE sample');
    check(icct_nms_rrd_current_sample(6,'temperature',1000,60,$cache)['value'] === null, 'Reject future GAUGE sample');
    check(icct_nms_rrd_current_sample(7,'temperature',1000,60,$cache)['value'] === null, 'Reject data outside archive bounds');
    check(icct_nms_rrd_current_sample(8,'temperature',1000,60,$cache)['value'] === -5.0, 'Valid negative temperature');
    check($fetchCalls === 0, 'GAUGE must read its current native input, not consolidated history');
    $archive = ['data_source_names'=>['octets'],'values'=>[[900=>'17',960=>'2.5',1020=>'U']]];
    $rate = icct_nms_rrd_current_sample(9,'octets',1000,300,$cache);
    check($rate['value'] === 2.5 && $rate['sample_time'] === 960, 'Counter must display rate, not cumulative input');
    check($fetchArgs === [9,720,960,60,true,'AVERAGE'], 'Archive read uses native step and actual update boundary instead of base poll timing');
    check(icct_nms_rrd_current_sample(10,'octets',1000,60,$cache)['value'] === null && $fetchCalls === 1, 'Unknown newest input cannot reuse prior rate');
    $archive = ['data_source_names'=>['octets'],'values'=>[[900=>17,960=>'U']]];
    check(icct_nms_rrd_current_sample(11,'octets',1000,60,$cache)['value'] === null, 'Unknown latest archive bucket cannot reuse earlier value');
    $archive = ['data_source_names'=>['octets'],'values'=>[[900=>17]]];
    check(icct_nms_rrd_current_sample(12,'octets',1000,60,$cache)['value'] === null, 'Missing newest archive bucket cannot reuse earlier value');
    check(icct_nms_rrd_current_sample(99,'temperature',1000,60,$cache)['value'] === null, 'Missing native archive stays unavailable');
    $actual = time() - 3;
    foreach (['24','U','0','42'] as $offset=>$raw) {
        $fixtures[101+$offset] = ['step'=>60,'last_update'=>$actual,
            'ds'=>['temperature'=>gauge($raw)]];
    }
    $rules = [['source'=>'rrd','template_id'=>1,'metric_id'=>1,'name'=>'Temperature threshold','units'=>'°C','enabled'=>true]];
    $rows = icct_nms_configured_readings(['id'=>38,'disabled'=>''],$rules,[],60);
    check(array_column($rows,'reading') === ['24','—','0','42'], 'Current Readings must use each actual graph input independently');
    check(array_column($rows,'status') === ['Fresh','No data','Fresh','Fresh'], 'Correct readings statuses');
    check(array_map(static fn($row)=>$row['rules'][0]['state'],$rows) === ['Normal','Unknown','Normal','Warning'], 'Each graph alarm evaluates its own value');
    check(array_column($rows,'sample_time') === array_fill(0,4,$actual), 'Actual native update times instead of archive placeholders');
    $before = $infoCalls;
    $rows = icct_nms_configured_readings(['id'=>38,'disabled'=>'on'],$rules,[],60);
    check(array_column($rows,'status') === array_fill(0,4,'Disabled') && $infoCalls === $before, 'Disabled devices must not read their archives');

} finally {
    unlink($fixture . '/lib/rrd.php');
    unlink($fixture . '/lib/boost.php');
    rmdir($fixture . '/lib');
    rmdir($fixture);
}
echo "PASS: actual GAUGE samples, separate sensor instances, Boost, zero, freshness, bounds, counter rates and missing data.\n";
