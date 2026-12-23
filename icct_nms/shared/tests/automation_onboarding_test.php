<?php
if (PHP_SAPI !== 'cli') exit(1);
set_error_handler(static function ($n,$m,$f,$l) { throw new ErrorException($m,0,$n,$f,$l); });
// Exercise orchestration with deterministic native/service adapters, without a database or probes.
require __DIR__ . '/../../inventory/discovery/services/onboarding_snapshot.php';
require_once __DIR__ . '/../../protocols/syslog/services/syslog_normalize.php';
require __DIR__ . '/../../protocols/shared/services/backend/protocol_state.php';
require __DIR__ . '/../../presets/services/type_selections.php';
$source = file_get_contents(__DIR__ . '/../../inventory/discovery/services/automation_onboarding.php');
eval(preg_replace('/^\s*require_once .*;\s*$/m', '', substr($source, 5)));
const AUTOMATION_RULE_TYPE_GRAPH_MATCH = 1;
$meta=[]; $writes=[]; $assign=[]; $logs=[]; $queries=[]; $graphs=[]; $failNtp=false; $failNetflow=false;
$catalogue=[]; $global=[]; $config=['base_path'=>'/unused']; $graphRules=[];
function db_fetch_cell_prepared($sql,$a) {
    if (str_contains($sql,'GET_LOCK') || str_contains($sql,'RELEASE_LOCK')) return 1;
    if (str_contains($sql,'FROM host_snmp_query')) return isset($GLOBALS['queries'][$a[1]]) ? 1 : 0;
    if (str_contains($sql,'diagnostic_devices')) return isset($GLOBALS['assign']['diagnostics']) ? 1 : 0;
    return $GLOBALS['meta'][$a[0]] ?? '';
}
function db_fetch_row_prepared($sql,$a) {
    if (str_contains($sql, 'FROM host WHERE')) return $GLOBALS['identity'] ?? [];
    if (str_contains($sql, 'FROM automation_templates')) { $GLOBALS['ruleMatchArgs']=$a; return $GLOBALS['matchedRule'] ?? []; }
    return $GLOBALS['graphRules'][$a[0]] ?? [];
}
function api_device_update_host_template($id,$template) { $GLOBALS['templateWrites'][]=[$id,$template]; }
function icct_backend_category_execute($sql,$a=[]) {
    $GLOBALS['writes'][]=[$sql,$a];
    if (!str_contains($sql,'INTO plugin_icct_nms_meta')) return;
    if (str_contains($sql,'meta_key=VALUES(meta_key)') && array_key_exists($a[0],$GLOBALS['meta'])) return;
    $GLOBALS['meta'][$a[0]]=$a[1];
}
function icct_nms_device_types() { return $GLOBALS['catalogue']; }
function icct_nms_protocol_preset_fields($p) { return $p==='snmp' ? ['snmp_version','snmp_port'] : ['timeout']; }
function icct_nms_protocol_presets() { return $GLOBALS['global']; }
function icct_nms_protocol_choices() { return array_fill_keys(['snmp','snmp_notifications','ssh','serial','syslog','netflow','ntp','cdp','lldp'],''); }
function icct_nms_syslog_link_discovered($id,$address,$settings) { $GLOBALS['assign']['syslog'] ??= $settings; }
function icct_nms_netflow_assignment($id) { return $GLOBALS['assign']['netflow'] ?? []; }
function icct_nms_netflow_store_assignment($id,$host,$input,?array $settings=null) {
    if ($input || $settings === null) throw new RuntimeException('NetFlow needs the onboarding snapshot');
    if ($GLOBALS['failNetflow']) throw new RuntimeException('NetFlow provisioning temporarily unavailable');
    $GLOBALS['assign']['netflow']=$settings;
}
function icct_nms_ntp_effective_method($settings) { return 'udp'; }
function icct_nms_ntp_assignment($id) { return $GLOBALS['assign']['ntp'] ?? []; }
function icct_nms_ntp_store_assignment($id,$s,$defaults=true) {
    if ($GLOBALS['failNtp']) throw new RuntimeException('Collector temporarily unavailable');
    if ($defaults) throw new RuntimeException('Must not append unrelated global alarms');
    $GLOBALS['assign']['ntp']=$s;
}
function icct_nms_discovery_assignment($id) { return $GLOBALS['assign']['neighbours'] ?? []; }
function icct_backend_nd_host_methods($assignment, $active) { return $assignment['methods']; }
function read_config_option($n) { return $n==='automation_graphs_enabled' ? 'on' : 300; }
function icct_backend_nd_preset_validate($s) { return $s; }
function icct_nms_store_discovery_preset($id,$s,$enabled) { $GLOBALS['assign']['neighbours']=$s + ['collection_enabled'=>$enabled]; }
function icct_backend_diag_tools($s) { return $s; }
function icct_nms_store_diagnostic_profile($id,$s) { $GLOBALS['assign']['diagnostics']=$s; }
function cacti_log($m,...$a) { $GLOBALS['logs'][]=$m; }
function get_matching_hosts($rule,$type,$where) { return $rule['id']===3 ? [] : [['id'=>8]]; }
function api_device_dq_add($id,$query,$method) { $GLOBALS['queries'][$query]=$method; }
function icct_nms_sync_ssh_graphs($id,$type) { $GLOBALS['sshGraphCalls'][]=[$id,$type['graph_rule_ids'] ?? []]; }
function create_dq_graphs($id,$query,$rule) { $GLOBALS['graphs'][]=$rule['id']; }
function verifyOnboarding($ok,$message) { if (!$ok) throw new RuntimeException($message); }
$type=['category_id'=>1,'name'=>'Switch','physical_ports'=>12,'protocols'=>['snmp','snmp_notifications','syslog','ntp','netflow','ssh','serial','lldp'],
    'configured_protocols'=>['snmp','snmp_notifications','syslog','ntp','netflow','ssh','serial','lldp','cdp'],
    'protocol_settings'=>['snmp_notifications'=>['trap_enabled'=>'1'],'ntp'=>['timeout'=>7,'method'=>'auto','graphs'=>['quality','sync']], 'ssh'=>['port'=>2222], 'serial'=>['baud_rate'=>19200],
        'lldp'=>['interval_seconds'=>600,'stale_seconds'=>1800,'refresh_seconds'=>45]],
    'diagnostics'=>['tools'=>['ping']], 'notes'=>'Switch notes', 'cross_launch_url'=>'https://switch.example',
    'port_settings'=>['enabled'=>true,'ports'=>['slot:1'=>['oper_severity'=>'Critical']]],
    'alarms'=>['fault_rules'=>[['source'=>'ntp','severity'=>'Critical']],
        'netflow_rules'=>[['metric'=>'bandwidth','threshold'=>150,'severity'=>'Major']]], 'graph_rule_ids'=>[1,2,3]];
$netflowSelection=['data'=>['flow-data'],'graphs'=>['flow-bandwidth'],'queries'=>[]];
$type['protocol_settings']['netflow']=['collector'=>'flows.example','destination_mode'=>'manual','port'=>4739,
    'template_links'=>$netflowSelection,'bandwidth_limit_mbps'=>150];
$catalogue=['switch'=>$type];
$ntpSelection=['data'=>['ntp-data'],'graphs'=>['ntp-jitter'],'queries'=>[]];
$global=['ntp'=>['method'=>'udp','timeout'=>3,'template_links'=>$ntpSelection], 'syslog'=>['transport'=>'udp'],
    'netflow'=>['collector'=>'','destination_mode'=>'automatic','port'=>2055,'transport'=>'tcp','expected_version'=>10]];
$meta['discovery_network_4']=json_encode(['onboard_type'=>'switch','onboard_protocols'=>['ssh']]);
$graphRules=[1=>['id'=>1,'name'=>'Ports','snmp_query_id'=>7,'enabled'=>'on'],
    2=>['id'=>2,'name'=>'Off','snmp_query_id'=>8,'enabled'=>''],
    3=>['id'=>3,'name'=>'Non-matching','snmp_query_id'=>9,'enabled'=>'on']];
$host=['id'=>8,'hostname'=>'192.0.2.8','poller_id'=>1,'snmp_version'=>3,'snmp_port'=>1161,'snmp_username'=>'verified','host_template_id'=>42];
$before=$host;
icct_nms_automation_host_created($host,4);
$snapshot=icct_nms_onboarding_snapshot(8);
verifyOnboarding(($meta['trap_sender_8'] ?? '') === $host['hostname'], 'Automation binds SNMP Traps to the discovered IP');
verifyOnboarding($sshGraphCalls===[[8,[1,2,3]]],'SSH receives the selected native graph rules before credential approval');
verifyOnboarding($host===$before,'Verified SNMP identity and native device template must survive');
verifyOnboarding($assign['syslog']['transport']==='udp' && $assign['ntp']['timeout']===7,'All automatic protocols saved with type precedence');
verifyOnboarding($assign['netflow']===array_replace($global['netflow'],$type['protocol_settings']['netflow']) &&
    json_decode($meta['netflow_fault_rules_8'],true)===$type['alarms']['netflow_rules'], 'The linked device type supplies NetFlow collector settings, graph selection and exact alarms');
verifyOnboarding($assign['ntp']['method']==='udp' && $assign['ntp']['graphs']===['quality','sync'] &&
    $assign['ntp']['template_links']===$ntpSelection, 'Network onboarding must preserve the preset jitter graph selection with the Direct NTP collector');
verifyOnboarding($assign['neighbours']['interval_seconds']===600 && $assign['neighbours']['methods']===['lldp'],'Neighbour timing and methods match the preset');
verifyOnboarding($assign['diagnostics']['diagnostic_tools']===['ping'],'Diagnostics assigned');
verifyOnboarding($snapshot['type']['protocol_settings']['ssh']['port']===2222 && $snapshot['type']['protocol_settings']['serial']['baud_rate']===19200,'Credential-dependent defaults retained');
verifyOnboarding(json_decode($meta['fault_rules_8'],true)===$type['alarms']['fault_rules'],'Exact preset alarm severities saved');
verifyOnboarding(json_decode($meta['passive_fault_rules_8'],true)===[],'Empty alarm lists saved explicitly');
verifyOnboarding(!icct_backend_protocol_enabled(8,'cdp') && icct_backend_protocol_enabled(8,'lldp'),'Enabled and disabled protocol states persisted');
verifyOnboarding($queries===[7=>300] && $graphs===[1],'Only enabled matching graph rules attach native data queries');
verifyOnboarding($meta['icct_cross_launch_8']==='https://switch.example','Cross launch default saved');
$status=json_decode($meta['automation_onboarding_8'],true);
verifyOnboarding($status['complete'] && array_keys($status['pending'])===['ssh','serial'],'Connection requirements remain explicit');
// A later network/preset edit and repeat hook must not overwrite any device customization.
$catalogue['switch']['protocol_settings']['ntp']['timeout']=20;
$catalogue['switch']['alarms']['fault_rules']=[];
$catalogue['switch']['protocol_settings']['netflow']['port']=9995;
$global['syslog']['transport']='tcp';
$assign['ntp']['timeout']=11; $assign['netflow']['port']=6343; $meta['fault_rules_8']='[]';
icct_backend_protocol_state_write(8,'snmp',false);
$writes=[];
icct_nms_automation_host_created($host,4);
verifyOnboarding($assign['ntp']['timeout']===11 && $assign['netflow']['port']===6343 &&
    $meta['fault_rules_8']==='[]' && !icct_backend_protocol_enabled(8,'snmp'),'Replay preserves edits and switches');
verifyOnboarding(icct_nms_onboarding_snapshot(8)===$snapshot && $graphs===[1],'Replay neither refreshes snapshot nor creates duplicate graphs');
// A failed collector can retry while successful steps and device edits remain intact.
$meta=['discovery_network_4'=>json_encode(['onboard_type'=>'switch'])]; $assign=[]; $queries=[]; $graphs=[]; $failNtp=true;
icct_nms_automation_host_created($host,4);
verifyOnboarding(json_decode($meta['automation_onboarding_8'],true)['errors']===['ntp'],'Partial onboarding is recorded, not silently reported complete');
$assign['syslog']['transport']='both'; $failNtp=false;
icct_nms_automation_host_created($host,4);
verifyOnboarding($assign['syslog']['transport']==='both' && $assign['ntp']['timeout']===20 && $graphs===[1],'Retry only completes failed stages');
$meta=['discovery_network_4'=>json_encode(['onboard_type'=>'switch'])]; $assign=[]; $failNetflow=true;
icct_nms_automation_host_created($host,4);
verifyOnboarding(json_decode($meta['automation_onboarding_8'],true)['errors']===['netflow'],'NetFlow provisioning failures can be retried');
$catalogue['switch']['protocol_settings']['netflow']['port']=4739;
$global['netflow']['expected_version']=0;
$failNetflow=false;
icct_nms_automation_host_created($host,4);
verifyOnboarding($assign['netflow']['port']===9995 && $assign['netflow']['expected_version']===10,
    'NetFlow retries use the original snapshot after preset edits');
// Native and reviewed additions both support network-only neighbour discovery.
foreach ([null, []] as $chosen) {
    $meta=['discovery_network_4'=>json_encode(['onboard_protocols'=>['cdp','lldp']])];
    $assign=[]; $writes=[];
    icct_nms_automation_host_created($host,4,$chosen);
    verifyOnboarding($assign['neighbours']['methods'] === ['cdp','lldp'] && $assign['neighbours']['collection_enabled'],
        'Network neighbour methods apply without a Device Type');
    verifyOnboarding(!isset($meta['fault_rules_8']) && !isset($meta['icct_cross_launch_8']), 'No unrelated device defaults applied');
}
$meta=['discovery_network_4'=>json_encode(['onboard_protocols'=>['cdp','lldp']]), 'device_removed_protocols_8'=>'["cdp"]'];
$assign=['neighbours'=>['methods'=>['arp','fdb'], 'collection_enabled'=>false]];
icct_nms_automation_host_created($host,4);
verifyOnboarding($assign['neighbours']['methods'] === ['arp','fdb','lldp'] && !$assign['neighbours']['collection_enabled'],
    'Preserve other observations, explicit removals and a paused collector');
// The manual discovered-device path uses its chosen type, not an unrelated network preset.
$meta=[]; $assign=[]; $graphs=[]; $queries=[]; $writes=[];
$meta['discovery_network_4']=json_encode(['onboard_type'=>'switch']);
icct_nms_automation_host_created($host,4,['name'=>'Minimal','category_id'=>2,'protocols'=>[], 'configured_protocols'=>[], 'notes'=>'Preset description']);
verifyOnboarding(!$assign && icct_nms_onboarding_snapshot(8)['type']['name']==='Minimal','No unselected Syslog or other collector gets added');
verifyOnboarding(!array_filter($writes, fn($w)=>str_starts_with($w[0], 'UPDATE host SET notes')), 'Manual wizard notes remain device-owned, including an empty value');
icct_nms_onboarding_stage_saved(8,'remove_protocol',['protocol'=>'ntp']);
verifyOnboarding(icct_nms_removed_protocols(8)===['ntp'],'Explicit removal is retained across wizard reloads');
icct_nms_onboarding_stage_saved(8,'ntp',[]);
verifyOnboarding(icct_nms_removed_protocols(8)===[],'Explicit reconfiguration clears removal override');
$meta['automation_onboarding_8']=json_encode(['complete'=>false,'pending'=>['ssh'=>'connection'],'errors'=>['ssh'],'done'=>[]]);
icct_nms_onboarding_stage_saved(8,'ssh',[]);
$status=json_decode($meta['automation_onboarding_8'],true);
verifyOnboarding($status['complete'] && !$status['pending'] && !$status['errors'],'Saving missing settings clears onboarding status');
$meta=[]; $assign=[];
[, $sshOnly, $policy] = icct_nms_automation_selection(['protocols'=>['ssh','snmp'],
    'discovery_methods'=>['lldp','routes']], ['discovery_mode'=>'ssh']);
verifyOnboarding($sshOnly===['ssh'] && !$policy, 'SSH discovery does not turn on SNMP through a mixed preset');
$withTopology=['category_id'=>2,'name'=>'Network','protocols'=>['snmp'],'discovery_methods'=>['lldp','routes']];
icct_nms_automation_host_created($host,0,$withTopology,['snmp','lldp']);
verifyOnboarding($assign['neighbours']['methods']===['lldp','routes'],'Manual preset shares topology assignment');
$meta=['discovery_network_4'=>json_encode(['scan_methods'=>['snmp','routes']])]; $assign=[];
icct_nms_automation_host_created($host,4);
verifyOnboarding($assign['neighbours']['methods']===['routes'],'Range without a type retains route discovery');
$meta=[]; $assign=[];
icct_nms_automation_host_created($host,0,$withTopology,['ssh']);
verifyOnboarding(empty($assign['neighbours']),'SSH only never enables SNMP methods');
$meta=[];
$templateWrites=[];
icct_nms_automation_template_defaults($host,['automation_rule_ids'=>[14,15]]);
verifyOnboarding(!$templateWrites,'Missing device identity must not guess a template');
$identity=['snmp_sysDescr'=>'Switch OS','snmp_sysObjectID'=>'.1.3.6.1.4.1.9','snmp_sysName'=>'lab-switch','host_template_id'=>42];
$matchedRule=['host_template'=>23];
icct_nms_automation_template_defaults($host,['automation_rule_ids'=>[14,15]]);
verifyOnboarding($templateWrites===[[8,23]] && array_slice($ruleMatchArgs,0,2)===[14,15],'Native matching is restricted to selected device rules');
$identity['host_template_id']=23;
icct_nms_automation_template_defaults($host,['automation_rule_ids'=>[14,15]]);
verifyOnboarding(count($templateWrites)===1,'Matching native template does not need reassociation');
foreach ([['ssh'], ['ntp','ssh']] as $subset) {
    $meta = ['discovery_network_4'=>json_encode(['onboard_type'=>'switch','onboard_selection'=>$subset])];
    $assign = $sshGraphCalls = [];
    icct_nms_automation_host_created($host, 4);
    verifyOnboarding(icct_nms_onboarding_snapshot(8)['protocols'] === $subset, 'Freeze only selected network protocols');
    verifyOnboarding(count($sshGraphCalls) === 1 && isset($assign['ntp']) === in_array('ntp', $subset, true)
        && !isset($assign['netflow']) && !isset($assign['syslog']), 'Only selected collectors are provisioned');
}
$meta = ['discovery_network_4'=>json_encode(['onboard_type'=>'switch','onboard_selection'=>['ntp']])];
$assign = $sshGraphCalls = [];
icct_nms_automation_host_created($host, 4, $type, ['ssh']);
verifyOnboarding(icct_nms_onboarding_snapshot(8)['protocols'] === ['ssh'] && !isset($assign['ntp']),
    'An explicit wizard selection takes precedence over the network default');
echo "PASS: multi-protocol onboarding, snapshots, native graph matching, exact alarms, retries and device overrides.\n";
