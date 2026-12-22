<?php
require_once __DIR__ . '/../../inventory/services/device_alarm_settings.php';

function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

$input = [
    ['name'=>'Enabled graph', 'enabled'=>true],
    ['name'=>'Disabled graph', 'enabled'=>false],
    ['name'=>'Missing enabled'],
    ['name'=>'Enabled trap', 'enabled'=>1],
    ['name'=>'Disabled syslog', 'enabled'=>0],
];
check(array_column(icct_nms_enabled_alarm_settings($input), 'name') === ['Enabled graph', 'Enabled trap'], 'Enabled rules only');
check(count($input) === 5, 'Saved rules unchanged');
check(icct_nms_enabled_alarm_settings([]) === [], 'Empty configuration');

$settings = ['enabled'=>true, 'ports'=>[
    12=>['name'=>'Enabled port', 'alarm'=>true, 'oper_severity'=>'Major', 'admin_severity'=>'Warning'],
    13=>['name'=>'Disabled port', 'alarm'=>false, 'oper_severity'=>'Critical', 'admin_severity'=>'Major'],
    14=>['name'=>'No configured severity', 'alarm'=>true],
    15=>['name'=>'One condition', 'alarm'=>true, 'oper_severity'=>'Major'],
]];
$ports = icct_nms_enabled_port_alarm_settings($settings);
check(count($ports) === 3, 'Only selected port alarm conditions');
check(array_column($ports, 'name') === ['Enabled port (ifIndex 12) — Operational down', 'Enabled port (ifIndex 12) — Administrative down', 'One condition (ifIndex 15) — Operational down'], 'Correct port conditions');
$settings['enabled'] = false;
check(icct_nms_enabled_port_alarm_settings($settings) === [], 'Disabled global port alarms');
echo "Enabled alarm settings regression passed
";

check(icct_nms_passive_alarm_condition(['source'=>'syslog','severity_code'=>0,'facility_code'=>null,'program'=>'','message'=>'link down']) ===
    'Syslog · Severity code: 0 · Message contains: link down', 'Show actual configured Syslog predicates, including zero');
check(icct_nms_passive_alarm_condition(['source'=>'trap','oid'=>'1.3.6.1.6.3.1.1.5.3','varbind'=>'1.3.6.1.2.1.2.2.1.1.2','value'=>'2']) ===
    'SNMP Trap: 1.3.6.1.6.3.1.1.5.3 · 1.3.6.1.2.1.2.2.1.1.2 = 2', 'Show actual trap predicate');
