<?php
// Run only after installing into an explicitly marked disposable Cacti database.
$options=getopt('', ['cacti-root:', 'database:']);
$root=realpath($options['cacti-root']??'');$database=$options['database']??'';
if(!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D',$database))exit(2);
if((json_decode(file_get_contents($root.'/.icct-disposable-qa.json'),true)['database']??'')!==$database)exit(2);
require $root.'/include/cli_check.php';if(db_fetch_cell('SELECT DATABASE()')!==$database)exit(3);
require_once $root.'/plugins/icct_nms/shared/services/bootstrap.php';icct_nms_backend();
require_once $root.'/plugins/icct_nms/inventory/discovery/services/automation_onboarding.php';
require_once $root.'/plugins/icct_nms/fcaps/services/fcaps_service.php';
require_once $root.'/plugins/icct_nms/protocols/ntp/services/ntp_templates.php';
$metric=array_values(array_filter(icct_nms_fault_catalogue(),fn($r)=>$r['protocol']==='ntp' && $r['data_source_name']==='absolute_offset_ms'))[0];
$type=['name'=>'QA installer NTP','category_id'=>0,'protocols'=>['ntp'],'configured_protocols'=>['ntp'],'protocol_settings'=>['ntp'=>['method'=>'udp','timeout'=>7]],'alarms'=>['fault_rules'=>[['source'=>'rrd','template_id'=>(int)$metric['template_id'],'metric_id'=>(int)$metric['metric_id'],'name'=>'QA NTP type offset','parameter'=>'absolute_offset_ms','units'=>'ms','condition'=>'above','maximum'=>37,'scale'=>1,'severity'=>'Major','enabled'=>true,'email'=>false,'audio'=>false]]]];
$types=icct_nms_device_types();$types['qa-installer-ntp']=$type;db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',['device_type_profiles',json_encode($types)]);
$host=db_fetch_row('SELECT * FROM host ORDER BY id LIMIT 1');$host['id']=0;$host['description']='QA installer NTP';$host['hostname']='192.0.2.248';$host['snmp_version']=0;$host['availability_method']=0;$host['disabled']='';$host['id']=(int)sql_save($host,'host');
db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',['discovery_network_99998',json_encode(['onboard_type'=>'qa-installer-ntp'])]);
icct_nms_automation_host_created($host,99998);
$b=icct_nms_ntp_binding($host['id']);
if(!$b['local_data_id'] || count(json_decode($b['graph_ids'],true))!==count(icct_nms_ntp_supported_metrics('udp')) || icct_nms_ntp_assignment($host['id'])['timeout']!=7 || icct_nms_fault_rules($host['id'])[0]['maximum']!=37)throw new RuntimeException('NTP type onboarding failed');
echo "PASS NTP network type settings, native source, method-supported graphs and enabled graph alarm inherited.\n";
$snapshot=function(){return [db_fetch_assoc('SELECT id,host_id,data_template_id FROM data_local ORDER BY id'),db_fetch_assoc('SELECT id,host_id,graph_template_id FROM graph_local ORDER BY id'),db_fetch_assoc("SELECT meta_key,meta_value FROM plugin_icct_nms_meta WHERE meta_key LIKE 'fault_rules_%' OR meta_key LIKE 'netflow_native_%' ORDER BY meta_key"),db_fetch_assoc('SELECT * FROM plugin_icct_nms_ntp_bindings ORDER BY host_id')];};
$before=$snapshot();
if(!api_plugin_check_config('icct_nms'))throw new RuntimeException('Upgrade failed');
if($before!==$snapshot())throw new RuntimeException('Upgrade changed existing source, graph, settings or alarm IDs');
echo "PASS upgrade retains data sources, graph IDs, NTP settings and device alarm rules.\n";
