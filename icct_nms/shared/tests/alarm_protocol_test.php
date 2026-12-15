<?php
require __DIR__ . '/../../fcaps/services/fcaps_service.php';
function protocolCheck($actual, $expected) {
    if ($actual !== $expected) throw new RuntimeException(var_export([$actual,$expected], true));
}
foreach ([
    [['input_type'=>2,'data_input_name'=>'Custom method'], 'snmp'],
    [['input_type'=>3], 'snmp'],
    [['input_type'=>1,'input_string'=>'/usr/bin/php /var/www/html/cacti/plugins/icct_nms/protocols/ssh/metrics.php'], 'ssh'],
    [['input_type'=>1,'input_string'=>'php /plugins/nms/serial/metrics.php'], 'serial'],
    [['data_input_name'=>'ICCT NMS - NTP metrics'], 'ntp'],
    [['data_input_name'=>'IPFIX collection'], 'netflow'],
    [['data_input_name'=>'Syslog statistics'], 'syslog'],
    [['data_input_name'=>'Custom script','template_name'=>'SSH CPU'], 'other'],
] as [$input,$expected]) protocolCheck(icct_nms_fault_input_protocol($input),$expected);
function db_fetch_assoc($sql) {
    return [['template_id'=>1,'metric_id'=>2,'data_source_name'=>'cpu','input_type'=>1,
        'data_input_name'=>'SSH metrics','input_string'=>'private command']];
}
$rows = icct_nms_fault_catalogue();
protocolCheck($rows[0]['protocol'], 'ssh');
protocolCheck(isset($rows[0]['input_string']), false);
protocolCheck(isset($rows[0]['input_type']), false);
echo "PASS: protocol classification uses data inputs and keeps commands out of catalogue JSON.\n";

function db_fetch_assoc_prepared($sql, $params) {
    if (strpos($sql, 'host_snmp_query') === false || $params !== [35]) throw new RuntimeException('Unexpected query scope');
    return [['graph_template_id'=>'23'],['graph_template_id'=>'24']];
}
protocolCheck(icct_nms_fault_query_graph_ids(35), [23,24]);
$rule=['source'=>'rrd','preset_key'=>'preset','parameter'=>'Fan Status','severity'=>'Major',
    'condition'=>'equals','maximum'=>6,'name'=>'Fan Status - Major 5'];
protocolCheck(icct_nms_fault_readable_preset($rule)['name'], 'Fan: Not functioning');
$rule['name']='Custom fan policy';
protocolCheck(icct_nms_fault_readable_preset($rule), $rule);
$rule=['source'=>'rrd','preset_key'=>'preset','parameter'=>'Inbound octets','severity'=>'Warning',
    'condition'=>'above','maximum'=>100000,'units'=>'bytes/s','name'=>'Inbound octets - Warning 1'];
protocolCheck(icct_nms_fault_readable_preset($rule)['name'], 'Inbound traffic: above 100000 bytes/s');
echo "PASS: device query scope and readable generated names preserve custom names.\n";

$basic = ['graph_ids'=>[11], 'preset_keys'=>['keep']];
$sample = [['source'=>'rrd','template_id'=>11,'preset_key'=>'keep'],
           ['source'=>'rrd','template_id'=>11,'preset_key'=>'drop'],
           ['source'=>'rrd','template_id'=>12,'preset_key'=>''],
           ['source'=>'rrd','template_id'=>11,'preset_key'=>''],
           ['source'=>'ntp']];
protocolCheck(icct_nms_fault_basic_filter($sample,$basic), [$sample[0],$sample[3],$sample[4]]);
echo "PASS: basic router profile limits generated presets and preserves direct protocol rules.\n";
