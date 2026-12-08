<?php
// This integration test creates devices only in an explicitly marked disposable database.
$options=getopt('', ['cacti-root:', 'database:']);
$root=realpath($options['cacti-root']??'');
$database=$options['database']??'';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D',$database)
    || (json_decode(@file_get_contents($root.'/.icct-disposable-qa.json'),true)['database']??'')!==$database) exit(2);
require $root.'/include/cli_check.php';
if(db_fetch_cell('SELECT DATABASE()')!==$database)exit(3);
set_exception_handler(function($e){fwrite(STDERR,$e."\n");exit(1);});
require_once $root.'/lib/auth.php';api_plugin_load_realms();$_SESSION=['sess_user_id'=>1];
require_once $root.'/plugins/icct_nms/shared/services/bootstrap.php';icct_nms_backend();
require_once $root.'/plugins/icct_nms/inventory/discovery/services/automation_onboarding.php';
require_once $root.'/lib/api_device.php';require_once $root.'/lib/api_automation.php';
function check($ok,$text){if(!$ok)throw new RuntimeException($text);echo "PASS: $text\n";}
$type=['name'=>'QA automated protocols','category_id'=>0,'protocols'=>['snmp','syslog','netflow','ssh','serial','cdp','lldp'],'configured_protocols'=>['snmp','syslog','netflow','ssh','serial','cdp','lldp'],'protocol_settings'=>['netflow'=>['collector'=>'127.0.0.1','port'=>22059,'version'=>10,'sampling_rate'=>20],'ssh'=>['port'=>2222],'serial'=>['baud_rate'=>19200],'lldp'=>['interval_seconds'=>600,'stale_seconds'=>1800,'refresh_seconds'=>45]],'alarms'=>['fault_rules'=>[]],'diagnostics'=>['tools'=>['ping']]];
require_once $root.'/plugins/icct_nms/fcaps/services/fcaps_service.php';
require_once $root.'/plugins/icct_nms/protocols/netflow/services/netflow_native.php';
icct_nms_netflow_install_templates();
$metric=array_values(array_filter(icct_nms_fault_catalogue(),fn($r)=>$r['protocol']==='netflow' && $r['data_source_name']==='bandwidth'))[0];
$type['alarms']['fault_rules']=[['source'=>'rrd','template_id'=>(int)$metric['template_id'],'metric_id'=>(int)$metric['metric_id'],'name'=>'QA inherited NetFlow bandwidth','parameter'=>'bandwidth','units'=>'Mbps','condition'=>'above','maximum'=>17,'scale'=>1,'severity'=>'Major','enabled'=>true,'email'=>false,'audio'=>false]];
$types=icct_nms_device_types();$types['qa-protocol-audit']=$type;
db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',['device_type_profiles',json_encode($types)]);
$simple = array_diff_key(icct_nms_netflow_defaults(), icct_nms_netflow_alarm_ranges(), ['no_flow_timeout'=>true]);
$simple = array_replace($simple, $type['protocol_settings']['netflow']);
icct_nms_save_device_type(['type_id'=>'qa-protocol-audit','type_name'=>$type['name'],'type_settings'=>['netflow'=>$simple]]);
$savedType = icct_nms_device_types()['qa-protocol-audit']['protocol_settings']['netflow'];
foreach ($simple as $field=>$value) check((string)$savedType[$field]===(string)$value, 'Simple device type saves '.$field);
$custom = ['bandwidth_limit_mbps'=>222,'scan_threshold'=>333,'syn_pps_threshold'=>444];
icct_nms_save_device_type(['type_id'=>'qa-protocol-audit','type_name'=>$type['name'],'type_settings'=>['netflow'=>$simple+$custom]]);
icct_nms_save_device_type(['type_id'=>'qa-protocol-audit','type_name'=>$type['name'],'type_settings'=>['netflow'=>$simple]]);
$savedType = icct_nms_device_types()['qa-protocol-audit']['protocol_settings']['netflow'];
foreach ($custom as $field=>$value) check((int)$savedType[$field]===$value, 'Simple type edit preserves '.$field);
try { icct_nms_protocol_preset_validate('netflow', array_diff_key($simple,['port'=>true])); throw new RuntimeException('Missing visible port accepted'); }
catch (InvalidArgumentException $e) { check(str_contains($e->getMessage(),'port'), 'Visible fields still required'); }
db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',['discovery_network_99999',json_encode(['onboard_type'=>'qa-protocol-audit'])]);
db_execute_prepared('REPLACE INTO automation_processes(pid,poller_id,network_id,task,status,heartbeat) VALUES(?,1,99999,?,?,NOW())',[getmypid(),'qa','running']);
try{
$d=['host_template'=>0,'snmp_sysName'=>'QA Auto Protocol Audit '.time(),'hostname'=>'','ip'=>'127.0.1.'.random_int(1,254),'poller_id'=>1,'site_id'=>0,'snmp_community'=>'qa','snmp_version'=>0,'snmp_username'=>'','snmp_password'=>'','snmp_port'=>161,'snmp_timeout'=>100,'snmp_auth_protocol'=>'','snmp_priv_passphrase'=>'','snmp_priv_protocol'=>'','snmp_context'=>'','snmp_engine_id'=>'','availability_method'=>0,'ping_method'=>0,'ping_port'=>0,'ping_timeout'=>100,'ping_retries'=>1];
$id=automation_add_device($d);check($id>0,'Native automation creates host');
$s=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['automation_onboarding_'.$id]),true);
echo json_encode(['host_id'=>$id,'onboarding'=>$s],JSON_PRETTY_PRINT)."\n";
check(!empty($s['complete']),'Native new-device hook completed onboarding');
foreach($type['protocols'] as $p)check(icct_backend_protocol_enabled($id,$p),'Selected '.$p.' enabled');
check((bool)icct_nms_syslog_assignment($id),'Syslog source binding persisted');
check((bool)icct_nms_netflow_assignment($id),'NetFlow exporter binding persisted');
$nf=icct_nms_netflow_assignment($id);check((int)$nf['port']===2055 && (int)$nf['sampling_rate']===1 && $nf['exporter_address']===$d['ip'],'NetFlow automation uses native identity without preset transport overrides');
$nfb=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$id]),true);check($nfb['local_data_id']>0 && count($nfb['graph_ids'])===10,'NetFlow native source and ten graphs auto-provisioned');
check((bool)icct_nms_discovery_assignment($id),'CDP/LLDP assignment persisted');
check(isset($s['pending']['ssh'],$s['pending']['serial']),'SSH and serial honestly pending connection');
$snap=icct_nms_onboarding_snapshot($id);check($snap['type']['protocol_settings']['ssh']['port']===2222 && $snap['type']['protocol_settings']['serial']['baud_rate']===19200,'SSH and serial defaults preserved');
}finally{db_execute_prepared('DELETE FROM automation_processes WHERE pid=? AND network_id=99999',[getmypid()]);}
$host=db_fetch_row_prepared('SELECT * FROM host WHERE id=?',[$id]);icct_nms_automation_host_created($host,99999);check(json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$id]),true)===$nfb,'Repeated onboarding retains one NetFlow data source');

// Manual Add Device saves Basic Information, protocol settings, then any edited alarm forms.
require_once $root.'/plugins/icct_nms/inventory/services/device_service.php';
require_once $root.'/plugins/icct_nms/graphs/services/data_query_service.php';
require_once $root.'/plugins/icct_nms/protocols/serial/services/serial_service.php';
require_once $root.'/plugins/icct_nms/shared/services/forms.php';
require_once $root.'/plugins/icct_nms/inventory/services/inventory.php';
require_once $root.'/plugins/icct_nms/graphs/services/graph_service.php';
$defaults=icct_nms_defaults();
$basic=array_replace($defaults,['description'=>'QA manual NetFlow '.bin2hex(random_bytes(4)),
 'hostname'=>'127.2.'.random_int(1,254).'.'.random_int(1,254),'host_template_id'=>0,'site_id'=>0,'poller_id'=>1,
 'device_threads'=>1,'notes'=>'','enabled'=>1,'short_name'=>'','serial_number'=>'','mac_address'=>'','chassis_id'=>'',
 'category_id'=>0,'device_type'=>$type['name'],'rack_id'=>0,'rack_position'=>'','cross_launch_url'=>'','new_device_protocols'=>'["netflow"]']);
$manual=icct_nms_save_device(0,$defaults,$basic);
$manualHost=icct_nms_device($manual);
check((int)$manualHost['snmp_version']===0 && (int)$manualHost['availability_method']===0,'NetFlow-only manual device is not gated by unconfigured SNMP');
icct_nms_netflow_save($manual,$manualHost,$simple);
foreach ([$id=>'automation',$manual=>'manual'] as $hostId=>$path) {
 $assignment=icct_nms_netflow_assignment($hostId);
 foreach($simple as $field=>$value) check((string)$assignment[$field]===(string)$value,$path.' inherits '.$field);
 $binding=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$hostId]),true);
 check($binding['local_data_id']>0 && count($binding['graph_ids'])===10,$path.' provisions one source and ten graphs');
 check((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_item WHERE local_data_id=?',[$binding['local_data_id']])>0,$path.' registers source with native poller');
 $rules=icct_nms_fault_rules($hostId);
 check(count($rules)===1 && $rules[0]['maximum']==17 && $rules[0]['severity']==='Major' && $rules[0]['enabled'],$path.' inherits enabled type alarm and threshold');
 check((int)$rules[0]['template_id']===(int)$metric['template_id'] && (int)$rules[0]['metric_id']===(int)$metric['metric_id'],$path.' alarm references NetFlow graph metric');
 check((bool)db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['fault_rules_'.$hostId]),$path.' persists device-owned alarm defaults');
 icct_nms_netflow_save($hostId,icct_nms_device($hostId),$simple);
 check(json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$hostId]),true)===$binding,$path.' repeated save does not duplicate graphs/source');
}
icct_nms_save_device($manual,$manualHost,$basic);
check(icct_nms_fault_rules($manual)[0]['maximum']==17,'Editing device retains copied alarm defaults');
$types=icct_nms_device_types();$types['qa-protocol-audit']['alarms']['fault_rules'][0]['maximum']=99;
db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[json_encode($types),'device_type_profiles']);
foreach([$id,$manual] as $hostId) check(icct_nms_fault_rules($hostId)[0]['maximum']==17,'Later type edits do not change existing device alarms');
// Evaluate the inherited rule against the automatically created native source.
require_once $root.'/lib/rrd.php';
require_once $root.'/plugins/icct_nms/alarms/services/alarm_service.php';
set_config_option('path_rrdtool','/usr/bin/rrdtool');set_config_option('rrdtool_version','1.7.0');
foreach ([$id=>'automation',$manual=>'manual'] as $hostId=>$creationPath) {
 $binding=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$hostId]),true);
 $source=(int)$binding['local_data_id'];$path=get_data_source_path($source,true);
 check(str_starts_with(realpath(dirname($path)),realpath($root).'/'),'Alarm fixture remains in disposable root');
 $rule=icct_nms_fault_rules($hostId)[0];$host=icct_nms_device($hostId);
 foreach ([25=>'Major',0=>'Normal'] as $bandwidth=>$expectedState) {
  if(is_file($path))unlink($path);
  $values=array_fill_keys(array_keys(icct_nms_netflow_metrics()),'U');$values['bandwidth']=$bandwidth;
  $at=intdiv(time(),300)*300;
  rrdtool_function_update([$path=>['local_data_id'=>$source,'times'=>[$at-900=>$values,$at-600=>$values,$at-300=>$values,$at=>$values]]]);
  $GLOBALS['icct_nms_rrd_fetches']=[];icct_backend_collect_faults();
  $status=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['fault_status_'.$hostId]),true);
  $result=$status['results'][0]??[];
  check(($result['state']??'')===$expectedState,$creationPath.' inherited graph alarm evaluates '.$expectedState);
  icct_nms_alarm_record($host,$rule,$result);
  $key=icct_nms_alarm_key($host,$rule,$result);
  check(db_fetch_cell_prepared('SELECT state FROM plugin_icct_nms_alarms WHERE alarm_key=?',[$key])===($bandwidth?'Active':'Resolved'),$creationPath.' alarm lifecycle persists');
 }
}
