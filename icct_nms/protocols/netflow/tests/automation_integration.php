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
$type=['name'=>'QA automated protocols','category_id'=>1,'protocols'=>['snmp','syslog','netflow','ssh','serial','cdp','lldp'],'configured_protocols'=>['snmp','syslog','netflow','ssh','serial','cdp','lldp'],'protocol_settings'=>['netflow'=>['collector'=>'127.0.0.1','port'=>22059,'version'=>10,'sampling_rate'=>20],'ssh'=>['port'=>2222],'serial'=>['baud_rate'=>19200],'lldp'=>['interval_seconds'=>600,'stale_seconds'=>1800,'refresh_seconds'=>45]],'alarms'=>['fault_rules'=>[]],'diagnostics'=>['tools'=>['ping']]];
$types=icct_nms_device_types();$types['qa-protocol-audit']=$type;
db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',['device_type_profiles',json_encode($types)]);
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
$nf=icct_nms_netflow_assignment($id);check((int)$nf['port']===22059 && (int)$nf['version']===10 && (int)$nf['sampling_rate']===20,'NetFlow device type settings inherited through network automation');
$nfb=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$id]),true);check($nfb['local_data_id']>0 && count($nfb['graph_ids'])===10,'NetFlow native source and ten graphs auto-provisioned');
check((bool)icct_nms_discovery_assignment($id),'CDP/LLDP assignment persisted');
check(isset($s['pending']['ssh'],$s['pending']['serial']),'SSH and serial honestly pending connection');
$snap=icct_nms_onboarding_snapshot($id);check($snap['type']['protocol_settings']['ssh']['port']===2222 && $snap['type']['protocol_settings']['serial']['baud_rate']===19200,'SSH and serial defaults preserved');
}finally{db_execute_prepared('DELETE FROM automation_processes WHERE pid=? AND network_id=99999',[getmypid()]);}
$host=db_fetch_row_prepared('SELECT * FROM host WHERE id=?',[$id]);icct_nms_automation_host_created($host,99999);check(json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$id]),true)===$nfb,'Repeated onboarding retains one NetFlow data source');
