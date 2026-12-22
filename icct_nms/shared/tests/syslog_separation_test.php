<?php
/** Regression: wire capture scope and native Cacti availability lifecycle are independent. */
require __DIR__.'/../../shared/services/backend/functions.php';
require __DIR__.'/../../protocols/syslog/services/backend/syslog.php';
require __DIR__.'/../../alarms/services/alarm_service.php';
require __DIR__.'/../../alarms/services/syslog_console.php';
define('HOST_UNKNOWN',0);
define('HOST_DOWN',1);
define('HOST_RECOVERING',2);
define('HOST_UP',3);
define('HOST_ERROR',4);
function read_config_option($name,$force=false) { return 60; }
function sepCheck($ok,$message) { if (!$ok) throw new RuntimeException($message); }
function icct_nms_inventory() { return [['id'=>7,'description'=>'Switch'],['id'=>9,'description'=>'Router']]; }
function icct_nms_id($id) {return (int)$id;}
$queries=[];
function db_fetch_cell_prepared($sql,$args) {
    $GLOBALS['queries'][]=[$sql,$args];
    return 2;
}
function db_fetch_assoc_prepared($sql,$args) {
    $GLOBALS['queries'][]=[$sql,$args];
    return [
        ['host_id'=>7,'event_origin'=>'syslog','transport'=>'udp'],
        ['host_id'=>7,'event_origin'=>'syslog_drop','transport'=>'tcp'],
    ];
}
$host=['id'=>7,'hostname'=>'192.0.2.7','disabled'=>'','last_updated'=>date('Y-m-d H:i:s')];
$prior=null;
$key=null;
foreach ([HOST_DOWN=>'Major',HOST_RECOVERING=>'Warning',HOST_UP=>'Normal'] as $status=>$expected) {
    [$rule,$observation]=icct_nms_availability_alarm($host+['status'=>$status]);
    sepCheck($rule['source']==='availability' && $observation['state']===$expected,'Native Cacti status mismatch');
    $nextKey=icct_nms_alarm_key($host,$rule,$observation);
    sepCheck($key===null || $nextKey===$key,'One stable availability incident across recovery');
    $key=$nextKey;
    $prior=icct_nms_alarm_transition($prior,$observation);
    sepCheck($prior['state']===($expected==='Normal'?'Resolved':'Active'),'Availability recovery lifecycle');
}
[, $stale]=icct_nms_availability_alarm(array_replace($host,['status'=>HOST_DOWN,'last_updated'=>date('Y-m-d H:i:s',time()-360)]));
sepCheck($stale['state']==='Unknown','Stale data must not create a new availability alarm');
[, $disabled]=icct_nms_availability_alarm(array_replace($host,['status'=>HOST_DOWN,'disabled'=>'on']));
sepCheck($disabled['state']==='Disabled','Disabled host must not raise an alarm');
$deviceEvents=icct_backend_syslog_events([7],['host_id'=>7],10,0,$total,false,false,true);
sepCheck(count($deviceEvents)===2 && $total===2,'Device capture history contains acceptance and rejection');
$console=icct_nms_alarm_syslog_console(['device'=>'7']);
sepCheck(count($console['events'])===2 && $console['total']===2,'Global console includes both capture outcomes');
foreach ($queries as [$sql,$args]) {
    sepCheck(str_contains($sql,"e.event_origin='syslog_drop'") && str_contains($sql,"e.transport IN ('udp','tcp')") &&
        !str_contains($sql,"'availability'") && $args[0]===7,'Both views must select only wire captures in authorized device scope');
}
sepCheck(str_contains(icct_nms_alarm_syslog_transport_label($deviceEvents[0]),'Captured') &&
    str_contains(icct_nms_alarm_syslog_transport_label($deviceEvents[1]),'Not captured'),'Both outcomes are labeled');
echo "PASS: Cacti native availability lifecycle, wire-only Syslog history, observed capture failures and device scope.\n";
