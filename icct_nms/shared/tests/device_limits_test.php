<?php
require_once __DIR__.'/../../fcaps/services/device_limits.php';
require_once __DIR__.'/../../installation/services/core_limits.php';

function checkLimit($ok,$message) {
    if (!$ok) throw new RuntimeException($message);
}
function icct_nms_poller_seconds(){return 300;}
function db_fetch_cell_prepared($sql,$args){return $GLOBALS['meta'][$args[0]] ?? '';}
function db_fetch_assoc_prepared($sql,$args){return $GLOBALS['graphs'];}
function db_fetch_row_prepared($sql,$args){return $GLOBALS['host'];}
function icct_nms_snmp_profile($host){return $host['hostname'];}
function icct_nms_fault_snmp_read($host,$oid){return $GLOBALS['readings'][$oid] ?? null;}

$host=['id'=>11,'disabled'=>'','snmp_version'=>2,'hostname'=>'unit-test'];
$hash=icct_cisco_hash('graph:temperature');
$graphs=[];
foreach ([7,9] as $i) $graphs[]=['graph_template_id'=>20,'snmp_index'=>(string)$i,'id'=>100+$i,'hash'=>$hash];
$readings=['.1.3.6.1.4.1.9.9.13.1.3.1.4.7'=>63,'.1.3.6.1.4.1.9.9.13.1.3.1.4.9'=>85];
$rules=icct_cisco_alarm_rules([['data_source_name'=>'temperature','units'=>'°C','name'=>'Temperature','hash'=>$hash,'graph_id'=>20,'metric_id'=>40]]);
checkLimit(count($rules)===1 && $rules[0]['maximum']===null && !$rules[0]['enabled'],'No guessed temperature');
$snapshot=[];
$live=icct_fault_device_limits($rules,11,$host,$snapshot);
checkLimit(array_column($live,'maximum')===[63,85] && array_column($live,'limit_graph_id')===[107,109],'Wrong sensor mapping');
$meta['fault_status_11']=json_encode(['time'=>time(),'limits'=>$snapshot]);
$view=[];
checkLimit(icct_fault_device_limits($rules,11,null,$view)===$live,'Mismatch between collector and device editor');
$host['hostname']='replacement';
$view=[];
checkLimit(icct_fault_device_limits($rules,11,null,$view)===$rules,'Reused limits for a changed host');
$live[0]['enabled']=true;
$readings=['.1.3.6.1.4.1.9.9.13.1.3.1.4.7'=>70];
$updated=icct_fault_device_limits([$live[0],$rules[0]],11,$host,$snapshot);
checkLimit($updated[0]['enabled'] && $updated[0]['maximum']===70 && $updated[1]['maximum']===null,'Changed and absent limits');
$readings=[];
$unknown=icct_fault_device_limits([$live[0],$rules[0]],11,$host,$snapshot);
checkLimit($unknown[0]['limit_missing'] && $unknown[0]['maximum']===null,'Stale limit');
$rules[0]['maximum']=71;
checkLimit(icct_fault_device_limits($rules,11,$host,$snapshot)===$rules,'Manual override');
$volts=icct_limit_spec(icct_cisco_hash('graph:voltage'),'5');
checkLimit($volts[1]===['.1.3.6.1.4.1.9.9.13.1.2.1.4.5','.1.3.6.1.4.1.9.9.13.1.2.1.5.5'],'Rail OIDs');
checkLimit(icct_read_limit($volts,fn($oid)=>$oid===$volts[1][0]?4750:5250)===[4750,5250],'Voltage limits');
foreach ([null,false,'',INF,'noSuchInstance',5000] as $missing) {
    checkLimit(icct_read_limit($volts,fn($oid)=>$missing)===null,'Invalid range');
}
$ups=icct_limit_spec(icct_ups_hash('graph:runtime_left'),'');
checkLimit(icct_read_limit($ups,fn($oid)=>$oid==='.1.3.6.1.2.1.33.1.9.7.0'?7:null)===[7,null],'UPS low runtime');
$fan=icct_cisco_hash('graph:fan_state');
checkLimit(icct_core_state_labels($fan)[2]==='Warning' && !icct_core_valid_sample($fan,1.5),'Fan average');
checkLimit(icct_limit_signature($rules[0])!==icct_limit_signature($live[0]),'Edited preset must be preserved');
echo "Sensor limits, profiles, missing data and manual overrides passed.\n";
