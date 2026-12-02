<?php
/** Fresh install + native template/device/protocol flow in the explicit disposable fixture. */
require __DIR__ . '/ntp_native_integration.php';
require_once __DIR__ . '/../services/ntp_default_catalogue.php';
require_once __DIR__ . '/../../../inventory/discovery/services/automation_onboarding.php';
require_once $config['base_path'].'/lib/api_device.php';
$default=icct_nms_ntp_default_preset();
nativeCheck($default && $default['name']==='Direct NTP Server','Fresh install must select a saved default preset');
$factorySettings=$default['settings'];
foreach(icct_nms_ntp_setting_fields() as $field) nativeCheck(array_key_exists($field,$factorySettings),'Default field missing: '.$field);
nativeCheck($factorySettings['server_port']===123 && $factorySettings['server_address']==='' && $factorySettings['timeout']===5 && $factorySettings['retention_days']===30,'Wrong portable endpoint/timeout/retention defaults');
nativeCheck($factorySettings['graphs']===array_keys(icct_nms_ntp_graph_groups()),'All default graph groups must be selected');
foreach(['Automatic NTP'=>'auto','Direct NTP Server'=>'udp','Local Chrony'=>'local','Linux SSH Chrony'=>'ssh'] as $name=>$method){
 $p=icct_nms_ntp_preset((int)db_fetch_cell_prepared('SELECT id FROM plugin_icct_nms_ntp_presets WHERE name=?',[$name]));
 nativeCheck($p['settings']['method']===$method,'Factory method preset missing');
}
$links=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['ntp_device_defaults_v1']),true);
$type=icct_nms_device_types()[$links['device_type_id']];
nativeCheck(in_array($links['device_rule_id'],$type['automation_rule_ids'],true),'NTP starter rule not linked');
nativeCheck($type['protocols']===['ntp'] && (int)$type['protocol_settings']['ntp']['ntp_preset_id']===(int)$default['id'],'Fresh NTP Server type must select NTP and its saved preset');
nativeCheck(count($links['graph_template_ids'])===17 && !in_array(0,$links['graph_template_ids'],true),'Native template links incomplete');
nativeCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM host_template_graph WHERE host_template_id=?',[$links['device_template_id']])===17,'Native device template is missing graph associations');
$beforeTypes=icct_nms_device_types();$beforePresets=icct_nms_ntp_presets();$beforeRules=db_fetch_assoc('SELECT * FROM automation_templates ORDER BY id');
icct_nms_schema_install();
nativeCheck(icct_nms_device_types()===$beforeTypes && icct_nms_ntp_presets()===$beforePresets && db_fetch_assoc('SELECT * FROM automation_templates ORDER BY id')===$beforeRules,'Repeat install changed saved defaults or duplicated rules');
echo "PASS: installed four saved method presets, complete native template links, default NTP Server rule/type and idempotent lifecycle.\n";
// Native device save, with Cacti graph automation enabled, then the same protocol service as the wizard.
require_once $config['base_path'].'/plugins/icct_nms/setup.php';
nativeCheck(api_plugin_check_config('icct_nms'),'Native plugin lifecycle registration failed');
set_config_option('automation_graphs_enabled','on');
$newId=(int)api_device_save(0,$links['device_template_id'],'NTP defaults QA '.bin2hex(random_bytes(4)),'127.0.0.1','',0,'','',161,500,'',0,1,0,400,1,'','[None]','','[None]','','',10,1,1,0);
nativeCheck($newId>0,'Native device creation failed');
icct_nms_ntp_store_assignment($newId,[]);
$b=icct_nms_ntp_binding($newId);
nativeCheck((int)$b['preset_id']===(int)$default['id'],'Protocol-only save did not bind the saved default');
nativeCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM data_local WHERE host_id=? AND data_template_id=?',[$newId,$links['data_template_id']])===1,'Template/device save created duplicate NTP sources');
nativeCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id=?',[$newId])===17,'Protocol save did not link all 17 graphs');
nativeCheck(count(json_decode($b['graph_ids'],true))===10,'Direct NTP should show only its 10 supported graphs');
icct_nms_ntp_store_assignment($newId,[]);
nativeCheck(icct_nms_ntp_binding($newId)['local_data_id']===$b['local_data_id'],'Repeated protocol save replaced the source');
$beforeAssignment=icct_nms_ntp_assignment($newId);$beforeBinding=icct_nms_ntp_binding($newId);
// A separate saved default changes future drafts, never existing device snapshots.
$custom=$factorySettings+['ntp_preset_name'=>'QA selectable default '.$newId,'ntp_use_as_default'=>1];$custom['timeout']=7;
icct_nms_ntp_save_preset($custom);
$customPreset=icct_nms_ntp_default_preset();
nativeCheck($customPreset['settings']['timeout']===7 && icct_nms_ntp_new_device_defaults()['ntp_preset_id']===(int)$customPreset['id'],'Default selection was not saved');
nativeCheck(icct_nms_ntp_assignment($newId)===$beforeAssignment && icct_nms_ntp_binding($newId)===$beforeBinding,'Default change modified an existing device');
$another=db_fetch_row_prepared('SELECT * FROM host WHERE id=?',[$newId]);$another['id']=0;$another['description']='NTP preset-only QA '.$newId;
$anotherId=(int)sql_save($another,'host');icct_nms_ntp_store_assignment($anotherId,['ntp_preset_id'=>$customPreset['id']]);
nativeCheck(icct_nms_ntp_assignment($anotherId)['timeout']==7,'Preset-only save did not resolve parameter values');
try{icct_nms_ntp_store_assignment($anotherId,['ntp_graph_selection'=>1]);throw new RuntimeException('Empty graph selection was silently repopulated');}catch(InvalidArgumentException $expected){}
// Restore only the default pointer in the disposable database for repeatability.
db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[(string)$default['id'],'ntp_default_preset_id']);
echo "PASS: native device/template save plus NTP selection provisions one shared source and 17 graphs; repeated saves reuse IDs; saved default and preset-only input work; existing settings remain independent.\n";
require_once __DIR__.'/../../../shared/services/bootstrap.php';
require_once __DIR__.'/../../../shared/services/forms.php';
require_once __DIR__.'/../../../inventory/services/inventory.php';
require_once __DIR__.'/../../../inventory/services/device_service.php';
require_once __DIR__.'/../../../graphs/services/graph_service.php';
require_once __DIR__.'/../../../graphs/services/data_query_service.php';
require_once __DIR__.'/../../serial/services/serial_service.php';
$basicDefaults=icct_nms_defaults();
$basicInput=array_replace($basicDefaults,['description'=>'NTP single protocol QA '.bin2hex(random_bytes(4)),'hostname'=>'127.0.0.1',
    'host_template_id'=>0,'site_id'=>0,'poller_id'=>1,'device_threads'=>1,'notes'=>'','enabled'=>1,
    'short_name'=>'','serial_number'=>'','mac_address'=>'','chassis_id'=>'','category_id'=>0,'device_type'=>'',
    'rack_id'=>0,'rack_position'=>'','cross_launch_url'=>'','new_device_protocols'=>'["ntp"]']);
$singleId=icct_nms_save_device(0,$basicDefaults,$basicInput);
$singleHost=icct_nms_device($singleId);
nativeCheck((int)$singleHost['snmp_version']===0 && (int)$singleHost['availability_method']===0,'NTP-only device incorrectly gated by an unconfigured SNMP check');
icct_nms_ntp_save($singleId,[]);
$singleBinding=icct_nms_ntp_binding($singleId);
nativeCheck($singleBinding['local_data_id']>0 && count(json_decode($singleBinding['graph_ids'],true))===10,'Single-device protocol flow did not create graphs');
echo "PASS: actual Basic Information service plus NTP protocol save creates a pollable NTP-only device with native graphs.\n";
// Legacy empty authentication selectors must not block v1/v2 or protocol removal.
$snmpFixture=icct_nms_device($singleId);
$snmpFixture['snmp_auth_protocol']='';$snmpFixture['snmp_priv_protocol']='';
foreach([1,2] as $version){
 icct_nms_save_snmp($singleId,$snmpFixture,array_replace($snmpFixture,['snmp_version'=>$version]));
 nativeCheck((int)icct_nms_device($singleId)['snmp_version']===$version,'SNMP v1/v2 rejected unused empty v3 authentication fields');
}
icct_nms_remove_protocol($singleId,$snmpFixture,['protocol'=>'snmp']);
nativeCheck((int)icct_nms_device($singleId)['snmp_version']===0,'Legacy SNMP removal failed');
try{
 icct_nms_save_snmp($singleId,$snmpFixture,array_replace($snmpFixture,['snmp_version'=>3,'snmp_security_level'=>'authPriv']));
 throw new RuntimeException('SNMP v3 accepted missing authentication selectors');
}catch(InvalidArgumentException $expected){}
echo "PASS: SNMP v1/v2 save and removal accept unused legacy fields; SNMP v3 authentication remains validated.\n";
