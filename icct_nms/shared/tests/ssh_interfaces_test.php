<?php
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__.'/../../installation/services/ssh_interfaces.php';
require_once __DIR__.'/../../protocols/ssh/services/terminal_history.php';
function icct_backend_current_user_id() {return 8;}
function db_fetch_cell_prepared($sql,$args) {return 'operator';}
function icct_backend_category_execute($sql,$args) {$GLOBALS['recorded'][]=$args;}
$ports = [
    ['name'=>'vlan.500','index'=>902,'admin'=>1,'oper'=>2,'stats'=>['rx'=>['bytes'=>0,'errors'=>3],'tx'=>['bytes'=>5000000000]]],
    ['name'=>'USB','index'=>123,'hardware'=>true], ['name'=>'bondX','index'=>17]
];
$rows = array_map('icct_nms_ssh_interface_fields', icct_nms_ssh_interface_index($ports));
if (array_keys($rows)!==[17,902] || $rows[902]['ifHCInOctets']!=='0' ||
    $rows[902]['ifHCOutOctets']!=='5000000000' || isset($rows[17]['ifOperStatus']) ||
    $rows[902]['ifOperStatus']!=='2' || $rows[902]['ifInErrors']!=='3') throw new Exception('Interface mapping');
$xml = simplexml_load_file(__DIR__.'/../../installation/queries/ssh_interfaces.xml');
foreach ($rows[902] as $field=>$value) {
    if ((string)$xml->fields->{$field}->query_name !== $field) throw new Exception($field);
}
$_SERVER['REMOTE_ADDR']='192.0.2.5';
$_POST=['password'=>'secret','data'=>'private'];
icct_nms_terminal_event(15,'Terminal opened');
icct_nms_terminal_event(15,'Connected','session-value');
$record = json_decode($recorded[1][1],true);
if ($record['host_id']!==15 || $record['user']!=='operator' || $record['source_ip']!=='192.0.2.5' ||
    $record['event']!=='Connected' || preg_match('/secret|private|session-value/',json_encode($recorded))) {
    throw new Exception('Terminal audit');
}
echo "PASS: dynamic interface indexes, counters, missing values and terminal audit privacy.\n";
