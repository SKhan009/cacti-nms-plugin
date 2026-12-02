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
