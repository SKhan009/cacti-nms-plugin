<?php
// Standalone regression test: no Cacti instance or database required.
$source = file_get_contents(__DIR__.'/../../fcaps/services/fcaps_service.php');
$start = strpos($source, 'function icct_nms_fault_query_graph_ids(');
$end = strpos($source, '/** Improve legacy generated preset names', $start);
if ($start === false || $end === false) throw new RuntimeException('Scope functions missing');
eval(substr($source,$start,$end-$start));
function db_fetch_assoc($sql) {
    if (!str_contains($sql,'snmp_query_graph')) throw new RuntimeException('Unexpected SQL');
    return [['graph_template_id'=>'21'],['graph_template_id'=>'22'],['graph_template_id'=>'23']];
}
function db_fetch_assoc_prepared($sql,$params) {
    if (!str_contains($sql,'snmp_query_id>0')) throw new RuntimeException('Not restricted to created query graphs');
    return $params[0] === 42 ? [['graph_template_id'=>'22'],['graph_template_id'=>'23']] : [];
}
$catalogue = [
    ['template_id'=>1,'template_name'=>'Device - Uptime','template_hash'=>'normal'],
    ['template_id'=>21,'template_name'=>'Interface - Traffic','template_hash'=>'normal'],
    ['template_id'=>22,'template_name'=>'Interface - Errors','template_hash'=>'normal'],
    ['template_id'=>23,'template_name'=>'Maksat - Radio - Column 03','template_hash'=>'58b93f63f6addd594cd4ae781ebac0bf'],
];
function expect($condition,$message) { if (!$condition) throw new RuntimeException($message); }
$hidden = icct_nms_fault_device_editor_hidden_ids(42,$catalogue);
sort($hidden);
expect($hidden === [21,23],'Hide uncreated query graph and raw radio graph only');
expect(!icct_nms_fault_device_editor_hidden_rule(['source'=>'rrd','template_id'=>22],$hidden),'Created query graph must be visible');
expect(icct_nms_fault_device_editor_hidden_rule(['source'=>'rrd','template_id'=>21],$hidden),'Uncreated query graph must be hidden');
expect(!icct_nms_fault_device_editor_hidden_rule(['source'=>'snmp','template_id'=>21],$hidden),'Non-graph alarms unaffected');
$hidden = icct_nms_fault_device_editor_hidden_ids(0,$catalogue);sort($hidden);
expect($hidden === [21,22,23],'New devices have no created query graphs');
$catalogue[3]['template_name']='Maksat - Verified Metric';
$hidden = icct_nms_fault_device_editor_hidden_ids(42,$catalogue);
expect($hidden === [21],'A renamed, verified metric can be configured after graph creation');
echo "Device alarm query scope tests passed.\n";
