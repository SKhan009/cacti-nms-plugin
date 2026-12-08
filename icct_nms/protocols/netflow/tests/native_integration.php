<?php
$options = getopt('', ['cacti-root:', 'database:']);
$root = realpath($options['cacti-root'] ?? '');
$expected = $options['database'] ?? '';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D', $expected) ||
    (json_decode(@file_get_contents($root.'/.icct-disposable-qa.json'),true)['database']??'')!==$expected) exit(2);
require $root.'/include/cli_check.php';
set_exception_handler(static function(Throwable $e):void {fwrite(STDERR, $e."\n");exit(1);});
if(db_fetch_cell('SELECT DATABASE()')!==$expected)exit(2);
require_once $root.'/lib/auth.php';api_plugin_load_realms();$_SESSION=['sess_user_id'=>1];
require_once $root.'/plugins/icct_nms/shared/services/bootstrap.php';icct_nms_backend();
require_once $root.'/plugins/icct_nms/protocols/netflow/services/netflow_native.php';
require_once $root.'/plugins/icct_nms/protocols/netflow/services/netflow_input.php';
require_once $root.'/plugins/icct_nms/fcaps/services/fcaps_service.php';
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
require_once $root.'/plugins/icct_nms/setup.php';icct_nms_setup_registration();
icct_nms_netflow_native_migrate();
$h=db_fetch_row('SELECT * FROM host ORDER BY id LIMIT 1');$h['id']=0;$h['description']='QA NetFlow native data chain';$h['hostname']='192.0.2.249';$h['disabled']='';$h['deleted']='';$h['snmp_version']=0;$h['availability_method']=0;
$id=(int)sql_save($h,'host');check($id>0,'Host creation failed');
$exporter='2001:db8::'.dechex($id);
icct_nms_netflow_store_assignment($id,$h,['collector'=>'127.0.0.1','exporter_address'=>$exporter]+array_diff_key(icct_nms_netflow_defaults(),icct_nms_netflow_alarm_ranges(),['no_flow_timeout'=>true]));
$original = icct_nms_netflow_assignment($id);
$simple = array_diff_key(icct_nms_netflow_defaults(), icct_nms_netflow_alarm_ranges(), ['no_flow_timeout'=>true]);
$simple = array_replace($simple, ['collector'=>'127.0.0.1','exporter_address'=>$exporter,'version'=>10,'port'=>22059,'active_timeout'=>120,'inactive_timeout'=>30,'sampling_rate'=>20,'lan_cidrs'=>'10.0.0.0/8','wan_interfaces'=>'2,3']);
icct_nms_netflow_store_assignment($id,$h,$simple);
$edited = icct_nms_netflow_assignment($id);
foreach(['collector','exporter_address','port','sampling_rate','lan_cidrs','wan_interfaces'] as $field) check($edited[$field]===$original[$field],'Manual override changed native '.$field);
foreach(icct_nms_netflow_alarm_ranges() as $field=>$range) check($edited[$field]===$original[$field],'Simple device save changed '.$field);
icct_nms_netflow_store_assignment($id,$h,$original);
echo "PASS compact device form round trip and preserved alarms\n";
foreach ([true,false] as $presetMode) {
    $netflow = $original;
    ob_start(); require $root.'/plugins/icct_nms/protocols/netflow/templates/settings.php'; $html = ob_get_clean();
    preg_match_all('/<(?:input|select)\b[^>]*\bname="([^"]+)"/', $html, $matches);
    check(!array_intersect($matches[1], ['collector','port','exporter_address','version','sampling_rate','active_timeout','inactive_timeout','lan_cidrs','wan_interfaces']), 'Automatic settings must not expose manual transport overrides');
}
echo "PASS shared device/type form exposes only simple fields\n";
$b=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$id]),true);
check(count($b['graph_ids'])===10 && $b['local_data_id']>0,'Native binding failed');
icct_nms_netflow_native_bind($id);
check((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM data_local WHERE host_id=? AND data_template_id=(SELECT id FROM data_template WHERE hash=?)',[$id,icct_nms_netflow_template_hash('data')])===1,'Duplicate source');
check((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id=?',[$id])===count(icct_nms_netflow_metrics()),'Duplicate graph');
$command=db_fetch_cell_prepared('SELECT arg1 FROM poller_item WHERE local_data_id=? LIMIT 1',[$b['local_data_id']]);check(str_contains((string)$command,'/protocols/netflow/metrics.php'),'Missing poller command');
$catalogue=array_values(array_filter(icct_nms_fault_catalogue(),fn($r)=>$r['protocol']==='netflow'));
check(count($catalogue)===count(icct_nms_netflow_metrics()),'NetFlow graph alarm catalogue incomplete');
$values=icct_nms_netflow_native_input($id);check(!isset($values['bandwidth']),'No traffic must be unknown');
echo json_encode(['host'=>$id,'source'=>$b['local_data_id'],'graphs'=>count($b['graph_ids']),'catalogue'=>count($catalogue),'output'=>icct_nms_netflow_output($values)]),"\nPASS native provisioning, idempotence, poller mapping and alarm catalogue\n";

// Seed a decoded flow at the receiver/storage boundary; all subsequent paths are real Cacti APIs.
icct_backend_protocol_state_write($id,'netflow',true);
$worker=['heartbeat'=>time(),'listener_bindings'=>[2055=>'0.0.0.0'],'failed_ports'=>[]];
db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',['netflow_worker_'.$config['poller_id'],json_encode($worker)]);
db_execute_prepared("REPLACE INTO plugin_icct_nms_netflow_state(host_id,status,last_data_at,top_json,updated_at) VALUES(?,'ok',NOW(),'{}',NOW())",[$id]);
db_execute_prepared("INSERT INTO plugin_icct_nms_netflow_flows(host_id,capture_key,record_number,version,src_addr,dst_addr,src_port,dst_port,protocol,tcp_flags,input_if,output_if,bytes,packets,first_seen,last_seen,application,application_basis,sampled,traffic_scope,received_at) VALUES(?,?,1,9,'10.0.0.1','10.0.0.2',5000,443,6,'S',1,2,37500000,300,NOW(),NOW(),'HTTPS','port',0,'LAN',NOW())",[$id,hash('sha256','native fixture '.$id)]);
$values=icct_nms_netflow_native_input($id);
check($values['collector_ok']===1 && abs($values['bandwidth']-1)<0.00001 && $values['packet_rate']===1.0,'Decoded traffic units incorrect');
require_once $root.'/lib/rrd.php';
set_config_option('path_rrdtool','/usr/bin/rrdtool');set_config_option('rrdtool_version','1.7.0');
$source=(int)$b['local_data_id'];$path=get_data_source_path($source,true);$step=300;
$writeFixture=function($bandwidth)use($path,$source,$values,$step,$root){
 check(str_starts_with(realpath(dirname($path)),realpath($root).'/'),'RRD outside disposable root');
 if(is_file($path))unlink($path);
 $sample=[];foreach(icct_nms_netflow_metrics() as $name=>$def)$sample[$name]=$values[$name]??'U';
 $sample['bandwidth']=$bandwidth;$at=intdiv(time(),$step)*$step;
 rrdtool_function_update([$path=>['local_data_id'=>$source,'times'=>[$at-3*$step=>$sample,$at-2*$step=>$sample,$at-$step=>$sample,$at=>$sample]]]);
};
$writeFixture($values['bandwidth']);
$current=icct_nms_netflow_native_current($id);
check(abs($current['values']['bandwidth']-$values['bandwidth'])<0.00001 && $current['observed_epoch']>0,'Device readings differ from Cacti input');
$report=icct_nms_netflow_read($id,['live'=>'1','hours'=>'24']);
check($report['live_readings']['observed_epoch']===$current['observed_epoch'],'API report timestamp differs from poller sample');
check((int)$report['rows'][0]['received_epoch']>0,'History report lacks collection timestamp');
db_execute_prepared("UPDATE plugin_icct_nms_netflow_state SET status='error' WHERE host_id=?", [$id]);
$withError = icct_nms_netflow_native_input($id);
check($withError['collector_ok'] === 0 && $withError['flows'] === 1 &&
    abs($withError['bandwidth'] - $values['bandwidth']) < 0.00001, 'Import error discarded already stored traffic');
db_execute_prepared("UPDATE plugin_icct_nms_netflow_state SET status='ok' WHERE host_id=?", [$id]);
icct_nms_netflow_native_input($id);

$sampleKey='netflow_sample_'.$id;
$raw=db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',[$sampleKey]);
$sample=json_decode($raw,true);$sample['observed_epoch']=time()-100;
db_execute_prepared('UPDATE data_template_data SET rrd_step=30 WHERE local_data_id=?',[$b['local_data_id']]);
db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[json_encode($sample),$sampleKey]);
check(icct_nms_netflow_native_current($id)['health']==='Stale','Freshness ignored native source interval');
db_execute_prepared('UPDATE data_template_data SET rrd_step=300 WHERE local_data_id=?',[$b['local_data_id']]);
check(icct_nms_netflow_native_current($id)['health']==='Receiving','Freshness did not follow changed interval');
$sample['observed_epoch']=time()-900;
db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[json_encode($sample),$sampleKey]);
check((float)icct_nms_netflow_native_current($id, false)['flows'] === 1.0, 'NetFlow display lost the latest archived reading');
db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[$raw,$sampleKey]);
$before=icct_nms_netflow_assignment($id);icct_nms_netflow_native_migrate();
check(icct_nms_netflow_assignment($id)===$before,'Migration changed exporter settings');
check((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_icct_nms_netflow_flows WHERE host_id=?',[$id])===1,'Migration lost traffic history');
$writeFixture(25);check(is_file($path),'RRD not created');
foreach($b['graph_ids'] as $graph){
 $png=rrdtool_function_graph($graph,0,['image_format'=>'png','graph_start'=>time()-3600,'graph_end'=>time()]);
 check(is_string($png)&&str_starts_with($png,"\x89PNG\r\n\x1a\n"),'Native graph failed');
}
require_once $root.'/plugins/icct_nms/alarms/services/alarm_service.php';
$metric=array_values(array_filter($catalogue,fn($r)=>$r['data_source_name']==='bandwidth'))[0];
$rule=['source'=>'rrd','template_id'=>(int)$metric['template_id'],'metric_id'=>(int)$metric['metric_id'],'name'=>'QA NetFlow bandwidth','parameter'=>'bandwidth','units'=>'Mbps','condition'=>'above','maximum'=>10,'scale'=>1,'severity'=>'Warning','enabled'=>true,'email'=>false,'audio'=>false];
icct_nms_save_faults($id,['fault_source'=>'rrd','fault_rules'=>json_encode([$rule])]);
$rules=icct_nms_fault_rules($id);$index=array_search('QA NetFlow bandwidth',array_column($rules,'name'),true);check($index!==false,'Saved test alarm is missing');$rule=$rules[$index];
$host=db_fetch_row_prepared('SELECT * FROM host WHERE id=?',[$id]);
$observe=function()use($id,$index){
 $GLOBALS['icct_nms_rrd_fetches']=[];icct_backend_collect_faults();
 $s=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['fault_status_'.$id]),true);
 return array_values(array_filter($s['results']??[],fn($r)=>(int)$r['rule']===$index))[0]??[];
};
$high=$observe();check(($high['state']??'')==='Warning','Graph threshold did not raise');
icct_nms_alarm_record($host,$rule,$high);$key=icct_nms_alarm_key($host,$rule,$high);
$writeFixture('U');$unknown=$observe();check($unknown['state']==='Unknown','Absent sample became zero');
icct_nms_alarm_record($host,$rule,$unknown);check(db_fetch_cell_prepared('SELECT state FROM plugin_icct_nms_alarms WHERE alarm_key=?',[$key])==='Active','Unknown resolved alarm');
$writeFixture(0);$healthy=$observe();check($healthy['state']==='Normal','Real zero did not recover');
icct_nms_alarm_record($host,$rule,$healthy);check(db_fetch_cell_prepared('SELECT state FROM plugin_icct_nms_alarms WHERE alarm_key=?',[$key])==='Resolved','Alarm recovery failed');
icct_backend_protocol_state_write($id,'netflow',false);check(icct_nms_netflow_native_input($id)===[],'Disabled input collected');
icct_backend_protocol_state_write($id,'netflow',true);$poller=$config['poller_id'];$config['poller_id']=999;check(icct_nms_netflow_native_input($id)===[],'Wrong poller collected');$config['poller_id']=$poller;
echo "PASS decoded traffic, shared current readings, cadence-derived freshness, preserved settings/history, all graph PNGs, shared alarm raise/unknown/recovery, disabled and wrong-poller guards\n";

$hook=db_fetch_row("SELECT * FROM plugin_hooks WHERE name='icct_nms' AND hook='add_graph_template_to_host'");
check($hook['function']==='icct_nms_protocol_template_associated','Shared native hook missing');
api_plugin_hook_function('add_graph_template_to_host',['host_id'=>$id,'graph_template_id'=>$metric['template_id']]);
check(json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$id]),true)===$b,'Template hook duplicated NetFlow objects');
$ntpHost=(int)db_fetch_cell("SELECT host_id FROM plugin_icct_nms_ntp_monitors ORDER BY host_id LIMIT 1");
if($ntpHost){
 require_once $root.'/plugins/icct_nms/protocols/ntp/services/ntp_template_lifecycle.php';
 $ntpBefore=icct_nms_ntp_binding($ntpHost);
 api_plugin_hook_function('add_graph_template_to_host',['host_id'=>$ntpHost,'graph_template_id'=>(int)db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?',[icct_nms_ntp_template_hash('graph:offset_ms')])]);
 check(icct_nms_ntp_binding($ntpHost)===$ntpBefore,'Shared hook changed existing NTP binding');
}
echo "PASS shared native template hook handles both NTP and NetFlow\n";
