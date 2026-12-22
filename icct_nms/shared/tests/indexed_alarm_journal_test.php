<?php
// Exercise the real native RRD reader, threshold evaluator and journal projection.
require_once __DIR__ . '/../../fcaps/services/fcaps_service.php';
require_once __DIR__ . '/../../alarms/services/alarm_service.php';
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }
$root = sys_get_temp_dir() . '/icct-index-alarm-' . bin2hex(random_bytes(8));
mkdir($root . '/lib', 0700, true);
foreach (['rrd','boost'] as $file) file_put_contents($root.'/lib/'.$file.'.php', '<?php');
$config = ['base_path'=>$root,'library_path'=>$root.'/lib'];
function boost_fetch_cache_check($id,$pipe) {}
function rrdtool_function_info($id) {
    return ['last_update'=>$id === 103 ? 100 : 800,
        'ds'=>['int_status'=>['type'=>'GAUGE','last_ds'=>$id === 104 ? '1' : '2','min'=>1,'max'=>7]]];
}
function db_fetch_cell_prepared($sql,$args) {
    check(str_contains($sql,'GET_LOCK') || str_contains($sql,'RELEASE_LOCK'), 'Expected journal lock');
    return 1;
}
function db_fetch_row_prepared($sql,$args) {
    return null; // Each observation is the first occurrence.
}
function db_fetch_assoc_prepared($sql,$args) {
    check(str_contains($sql,'FROM graph_local') && $args[1] === 44, 'Classify the native graph on its own host');
    return [['input_type'=>3,'input_string'=>'','data_input_name'=>'SNMP','query_name'=>'SNMP - Interface Statistics']];
}
$writes = [];
function icct_backend_category_execute($sql,$args) {
    if (str_contains($sql,'INSERT INTO plugin_icct_nms_alarms(')) $GLOBALS['writes'][] = $args;
}
try {
    $rule = ['source'=>'rrd','template_id'=>7,'metric_id'=>8,'name'=>'Interface: Link down',
        'condition'=>'equals','minimum'=>null,'maximum'=>2,'severity'=>'Major','enabled'=>true];
    $source = ['graph_id'=>11,'template_hash'=>'native','title_cache'=>'GigabitEthernet1/0/1',
        'local_data_id'=>101,'data_source_name'=>'int_status','active'=>'on','rrd_step'=>60,'poller_step'=>300];
    $cache = [];
    // The native poller item says 300 seconds; a 200-second-old sample remains fresh.
    $a = icct_nms_fault_graph_observation($rule,0,$source,60,$cache,1000);
    $b = icct_nms_fault_graph_observation($rule,0,array_replace($source,['graph_id'=>12,'local_data_id'=>102,'title_cache'=>'GigabitEthernet1/0/2']),60,$cache,1000);
    $stale = icct_nms_fault_graph_observation($rule,0,array_replace($source,['graph_id'=>13,'local_data_id'=>103]),60,$cache,1000);
    $normal = icct_nms_fault_graph_observation($rule,0,array_replace($source,['graph_id'=>14,'local_data_id'=>104]),60,$cache,1000);
    $disabled = icct_nms_fault_graph_observation(array_replace($rule,['enabled'=>false]),0,$source,60,$cache,1000);
    check($a['state']==='Major' && $b['state']==='Major' && $a['value']===2.0, 'Two fresh link-down instances match');
    check($stale['state']==='Unknown' && $normal['state']==='Normal' && $disabled['state']==='Disabled','No false alarm for stale, normal or disabled data');
    $host = ['id'=>44,'hostname'=>'switch'];
    foreach ([$a,$b,$stale,$normal,$disabled] as $observation) icct_nms_alarm_record($host,$rule,$observation);
    check(count($writes)===2 && $writes[0][0]!==$writes[1][0], 'Two distinct journal entries, not one per template');
    check($writes[0][3]===11 && $writes[1][3]===12 && $writes[0][2]==='SNMP' && $writes[0][7]==='Major' && $writes[0][8]==='Active', 'Correct graph, protocol, severity and active status');
    $other = array_replace($rule,['name'=>'Other threshold','maximum'=>7]);
    $snapshot = ['rules_hash'=>hash('sha256',json_encode([$rule,$other],JSON_THROW_ON_ERROR)),
        'rule_hashes'=>array_map('icct_nms_fault_rule_hash',[$rule,$other]),'results'=>[$a,$b]];
    $remapped = icct_nms_fault_snapshot_results($snapshot,[array_replace($other,['maximum'=>6]),$rule]);
    check(count($remapped)===2 && $remapped[0]['rule']===1 && $remapped[1]['rule']===1, 'Unrelated edit or ordering cannot hide valid matches');
    check(icct_nms_fault_snapshot_results($snapshot,[array_replace($rule,['enabled'=>false])])===[], 'Changed rule requires new evaluation');
    echo "Indexed alarm journal regression passed\n";
} finally {
    unlink($root.'/lib/rrd.php'); unlink($root.'/lib/boost.php'); rmdir($root.'/lib'); rmdir($root);
}
