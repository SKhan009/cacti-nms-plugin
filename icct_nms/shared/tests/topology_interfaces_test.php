<?php
require __DIR__ . '/../../ports/services/backend/interface_rates.php';
require __DIR__ . '/../../dashboard/topology/services/topology_link_service.php';
function verifyInterface($condition, $message) { if (!$condition) throw new RuntimeException($message); }
$port = ['index'=>7,'name'=>'Gi1/0/24','name_hex'=>bin2hex('Gi1/0/24'),
    'description'=>'Ethernet port','description_hex'=>bin2hex('Ethernet port'),'mac_hex'=>'001122334455',
    'in_octets'=>'18446744070000000000','out_octets'=>'1000000','discontinuity'=>'0',
    'admin'=>'1','oper'=>'1','high_speed_mbps'=>1000];
$previous = ['collected'=>1000,'uptime'=>100000,'interfaces'=>[7=>$port]];
$current = $previous; $current['collected']=1300; $current['uptime']=130000;
$current['interfaces'][7]['in_octets']='18446744070000037500';
$current['interfaces'][7]['out_octets']='1075000';
$rates = icct_backend_interface_rates($current,$previous,900);
verifyInterface($rates['interfaces'][7]['in_bps']===1000.0 && $rates['interfaces'][7]['out_bps']===2000.0,'Large Counter64 deltas must retain precision.');
verifyInterface($rates['interfaces'][7]['measurement_state']==='valid','Two consistent samples must be valid.');
$zero=$current; $zero['interfaces']=$previous['interfaces'];
$zero=icct_backend_interface_rates($zero,$previous,900);
verifyInterface($zero['interfaces'][7]['in_bps']===0.0 && $zero['interfaces'][7]['measurement_state']==='valid','Zero traffic is a valid rate.');
$first=icct_backend_interface_rates($current,[],900);
verifyInterface($first['interfaces'][7]['measurement_state']==='waiting_for_second_sample','First sample must wait.');
$denied=$current; $denied['interfaces'][7]['in_octets']=null;
$denied=icct_backend_interface_rates($denied,$previous,900);
verifyInterface($denied['interfaces'][7]['measurement_state']==='counters_inaccessible','Denied counters must differ from first sample.');
foreach (['reboot','discontinuity','identity','decrease','gap'] as $case) {
    $changed=$current;
    if($case==='reboot') $changed['uptime']=50;
    if($case==='discontinuity') $changed['interfaces'][7]['discontinuity']='1';
    if($case==='identity') $changed['interfaces'][7]['mac_hex']='ffeeddccbbaa';
    if($case==='decrease') $changed['interfaces'][7]['in_octets']='10';
    if($case==='gap') { $changed['collected']=3000; $changed['uptime']=300000; }
    $r=icct_backend_interface_rates($changed,$previous,900)['interfaces'][7];
    verifyInterface($r['measurement_state']!=='valid' && $r['in_bps']===null,"$case must not produce a rate");
}
$fingerprint=icct_backend_interface_identity($port);
verifyInterface(icct_nms_link_port([7=>$port],'Gi1/0/24',7,$fingerprint)===$port,'Saved identity must resolve.');
$changed=$port;$changed['mac_hex']='ffeeddccbbaa';
verifyInterface(icct_nms_link_port([7=>$changed],'Gi1/0/24',7,$fingerprint)===null,'Reused ifIndex must not retarget a link.');
verifyInterface(icct_nms_link_port([7=>$port,8=>$port],'Gi1/0/24')===null,'Ambiguous legacy labels must fail.');
verifyInterface(icct_nms_link_port([7=>$port],'arbitrary label')===null,'Unindexed legacy labels must match an actual interface.');
verifyInterface(icct_nms_link_port([7=>$port],'LLDP-local-port',7)===$port,'Fresh discovery indexes remain authoritative.');
$host=['id'=>2,'enabled'=>1,'collection_enabled'=>1,'stale_seconds'=>900,'interval_seconds'=>300];
$snapshot=['status'=>'success','succeeded_at'=>date('Y-m-d H:i:s'),'config_hash'=>'current','data_json'=>json_encode($rates)];
function icct_backend_nd_hosts() { global $host; return [$host]; }
function icct_backend_protocol_enabled($id,$protocol) { return true; }
function icct_backend_nd_hash($host) { return 'current'; }
$inventoryHosts = [];
$inventoryRows = [];
function db_fetch_row_prepared($sql,$args) {
    global $snapshot, $inventoryHosts;
    return str_contains($sql, 'FROM host WHERE') ? ($inventoryHosts[$args[0]] ?? null) : $snapshot;
}
function db_fetch_assoc_prepared($sql,$args) {
    global $inventoryRows;
    return $inventoryRows[$args[0]] ?? [];
}
function icct_backend_ports_view($host) { return ['ports' => [], 'profile_changed' => false]; }
$r=icct_nms_link_reading(2,'Gi1/0/24',7,$fingerprint);
verifyInterface($r['measurement_state']==='valid' && $r['in_bps']===1000.0,'Popup must report selected interface rates.');
verifyInterface($r['sample_started']===1000 && $r['sample_ended']===1300,'Popup must retain both sample timestamps.');
$snapshot['data_json']=json_encode($zero);
verifyInterface(icct_nms_link_reading(2,'Gi1/0/24',7,$fingerprint)['in_bps']===0.0,'Popup must retain genuine zero.');
verifyInterface(icct_nms_link_reading(2,'',0)['measurement_state']==='interface_not_mapped','Unmapped state must be explicit.');
$snapshot['data_json']=json_encode($first);
verifyInterface(icct_nms_link_reading(2,'Gi1/0/24',7,$fingerprint)['measurement_state']==='waiting_for_second_sample','Popup must show first sample.');
$snapshot['data_json']=json_encode($denied);
verifyInterface(icct_nms_link_reading(2,'Gi1/0/24',7,$fingerprint)['measurement_state']==='counters_inaccessible','Popup must show inaccessible counters.');
$snapshot['succeeded_at']=date('Y-m-d H:i:s',time()-901);
verifyInterface(icct_nms_link_reading(2,'Gi1/0/24',7,$fingerprint)['measurement_state']==='collection_stale','Stale collection must not report live rates.');
verifyInterface(icct_nms_link_interface_choices(2)['interfaces']===[],'Stale interfaces must not be offered for mapping.');
echo "PASS: Counter64 precision, zero rates, reboot/reset/identity/gap guards, saved mappings and all five measurement states.\n";

// Exercise the real save boundary with isolated database/authorization adapters.
require __DIR__ . '/../../dashboard/topology/services/topology_configuration_service.php';
function icct_backend_nd_host_methods($host) { return ['lldp', 'cdp']; }
$olderDiscovery = [
    'protocol' => 'cdp', 'status' => 'success',
    'succeeded_at' => date('Y-m-d H:i:s', time() - 3600), 'config_hash' => 'current',
];
verifyInterface(icct_nms_discovery_observed($olderDiscovery, $host), 'Keep the last CDP observation after the measurement age limit.');
verifyInterface(icct_nms_discovery_observed(array_replace($olderDiscovery, ['status' => 'failed']), $host), 'A failed retry retains the last successful observation.');
verifyInterface(!icct_nms_discovery_observed(array_replace($olderDiscovery, ['config_hash' => 'old']), $host), 'A changed configuration invalidates old neighbour evidence.');
verifyInterface(!icct_nms_discovery_observed(array_replace($olderDiscovery, ['status' => 'queued', 'succeeded_at' => null]), $host), 'A queued discovery without a successful observation does not create a link.');
function icct_backend_require_management($realm=0) {}
function icct_backend_require_device_access($id) {}
function icct_backend_current_user_id() { return 1; }
function icct_nms_connections() { return ['ethernet'=>['name'=>'Ethernet']]; }
function icct_backend_topology_integer($value,$min,$max,$label) {
    if(!is_scalar($value) || !preg_match('/^[0-9]+$/D',(string)$value) || $value<$min || $value>$max) throw new InvalidArgumentException($label);
    return (int)$value;
}
function db_fetch_cell_prepared($sql,$args) {
    return str_contains($sql,'meta_value') ? '{}' : 1;
}
$saved=[];
function icct_backend_category_execute($sql,$args) { global $saved; $saved=json_decode($args[1],true); }
$snapshot['succeeded_at']=date('Y-m-d H:i:s');$snapshot['data_json']=json_encode($rates);
$input=['source'=>'2','target'=>'3','profile'=>'ethernet','source_ifindex'=>'7',
    'source_identity'=>$fingerprint,'target_ifindex'=>'0','source_port'=>'made-up label'];
icct_nms_connection_save($input);
$link=reset($saved);
verifyInterface($link['source']===2 && $link['source_ifindex']===7 && $link['source_identity']===$fingerprint && $link['source_port']==='Gi1/0/24','Save must bind device, index and observed identity, ignoring supplied free text.');
foreach ([['source_identity'=>str_repeat('0',64)],['source_ifindex'=>'999'],['source_ifindex'=>'0']] as $change) {
    try { icct_nms_connection_save(array_replace($input,$change)); throw new LogicException('Invalid mapping accepted'); }
    catch (InvalidArgumentException $expected) {}
}
$snapshot['succeeded_at']=date('Y-m-d H:i:s',time()-901);
try { icct_nms_connection_save($input); throw new LogicException('Stale mapping accepted'); }
catch (InvalidArgumentException $expected) {}
echo "PASS: Save uses observed identity and rejects changed, missing, forged and stale endpoints.\n";

// A switch with Cacti interface inventory but no neighbour collection may
// configure a manual topology endpoint without claiming live measurements.
$inventoryHosts[3] = ['id'=>3, 'disabled'=>'', 'snmp_version'=>2];
$inventoryRows[3] = [
    ['snmp_index'=>'5','if_name'=>'Gi1/0/5','if_descr'=>'GigabitEthernet1/0/5'],
    ['snmp_index'=>'6','if_name'=>'Gi1/0/6','if_descr'=>''],
    ['snmp_index'=>'6','if_name'=>'Different','if_descr'=>''],
];
$choices = icct_nms_link_interface_choices(3)['interfaces'];
verifyInterface(count($choices)===1 && $choices[0]['index']===5 && $choices[0]['inventory'],
    'Fallback uses only unambiguous, device-specific interface inventory.');
$choice = $choices[0];
$snapshot['succeeded_at'] = date('Y-m-d H:i:s');
$inventoryInput = ['source'=>'3','target'=>'2','profile'=>'ethernet','source_ifindex'=>'5',
    'source_identity'=>$choice['identity'], 'target_ifindex'=>'7', 'target_identity'=>$fingerprint];
icct_nms_connection_save($inventoryInput);
$link = reset($saved);
verifyInterface($link['source_ifindex']===5 && $link['source_inventory'] &&
    $link['source_port']==='Gi1/0/5' && $link['target_ifindex']===7 && !$link['target_inventory'],
    'Inventory source and collected target save both real indexes and names.');
$cache = [];
$readings = icct_nms_link_endpoints($link, $cache, [2=>$host]);
verifyInterface(!$readings[0]['available'] && $readings[0]['in_bps']===null &&
    $readings[0]['ifindex']===5 && $readings[1]['available'],
    'Inventory endpoint must never imply live traffic; collected target still works.');
$inventoryRows[3][0]['if_name'] = 'Reused';
try { icct_nms_connection_save($inventoryInput); throw new LogicException('Changed inventory mapping accepted'); }
catch (InvalidArgumentException $expected) {}
$inventoryHosts[3]['disabled'] = 'on';
verifyInterface(icct_nms_link_interface_choices(3)['interfaces']===[], 'Disabled device inventory not offered.');
echo "PASS: Cacti inventory fallback, save, conflict and measurement isolation.\n";


// Native sampling times can differ from the plugin job's wall clock.
$nativePrevious=$previous; $nativeCurrent=$current;
foreach (['in','out'] as $direction) {
    $nativePrevious['interfaces'][7][$direction.'_sample_time']=900;
    $nativeCurrent['interfaces'][7][$direction.'_sample_time']=1200;
}
$nativeCurrent['collected']=1350; $nativeCurrent['uptime']=135000;
$nativeRates=icct_backend_interface_rates($nativeCurrent,$nativePrevious,900);
verifyInterface($nativeRates['interfaces'][7]['in_bps']===1000.0 && $nativeRates['interfaces'][7]['sample_ended']===1200,
    'Native counter timestamps, not collector execution times, determine rate intervals.');
$repeat=$nativeRates; $repeat['collected']=1400; $repeat['uptime']=140000;
$repeat=icct_backend_interface_rates($repeat,$nativeRates,900);
verifyInterface($repeat['interfaces'][7]['in_bps']===1000.0 && $repeat['interfaces'][7]['sample_ended']===1200,
    'Re-reading one native sample must not report false zero traffic or advance its timestamp.');
echo "PASS: Native counter timing and repeated-sample preservation.\n";
