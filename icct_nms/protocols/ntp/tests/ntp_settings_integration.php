<?php
// The reused lifecycle fixture enforces the explicit disposable-database marker.
require __DIR__ . '/ntp_native_integration.php';
require_once __DIR__ . '/../../../presets/services/device_type_service.php';
require_once __DIR__ . '/../../../shared/services/bootstrap.php';
$draft=['ntp_method'=>'udp','timeout'=>7,'interval_seconds'=>$cadence,'stale_seconds'=>max(900,$cadence+30),
    'server_address'=>'time.example.test','server_port'=>124,
    'maximum_offset_ms'=>'125','maximum_delay_ms'=>'75','alarm_unsynchronized'=>'0','expected_source'=>'',
    'retention_days'=>90,'ntp_graph_selection'=>1,'graphs'=>['offset','delay']];
$name='NTP shared settings QA '.$id;
icct_nms_ntp_save_preset($draft+['ntp_preset_name'=>$name,'alarm_severity'=>'Major','alarm_email_recipients'=>'qa@example.test','alarm_audio'=>1]);
$named=icct_nms_ntp_preset((int)db_fetch_cell_prepared('SELECT id FROM plugin_icct_nms_ntp_presets WHERE name=?',[$name]));
icct_nms_save_device_type(['action'=>'save_type','type_name'=>$name,'category_id'=>0,'type_protocol_picker'=>1,'type_protocols'=>['ntp'],'type_settings'=>['ntp'=>$draft]]);
$types=icct_nms_device_types();$typeKey=array_key_first(array_filter($types,fn($t)=>$t['name']===$name));$saved=$types[$typeKey]['protocol_settings']['ntp'];
foreach(icct_nms_ntp_setting_fields() as $field)nativeCheck($saved[$field]==$named['settings'][$field],'Preset/type differ: '.$field);
$newHost=db_fetch_row_prepared('SELECT * FROM host WHERE id=?',[$id]);$newHost['id']=0;$newHost['description']=$name;
$newId=(int)sql_save($newHost,'host');nativeCheck($newId>0,'New-device fixture failed');
icct_nms_ntp_store_assignment($newId,$saved);
$device=icct_nms_ntp_binding($newId);
foreach(icct_nms_ntp_setting_fields() as $field)nativeCheck($device['settings'][$field]==$saved[$field],'New device lost field: '.$field);
$beforeRules=db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['fault_rules_'.$newId]);
$edit=array_replace($draft,['maximum_offset_ms'=>'150','maximum_delay_ms'=>'85','alarm_unsynchronized'=>'1','ntp_alarm_controls'=>1]);
icct_nms_ntp_store_assignment($newId,$edit);
$loaded=icct_nms_ntp_binding($newId);nativeCheck($loaded['settings']['maximum_offset_ms']==150 && $loaded['settings']['maximum_delay_ms']==85 && $loaded['settings']['alarm_unsynchronized']==='1','Edited alarm controls were not persisted');
$afterRules=db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['fault_rules_'.$newId]);
icct_nms_ntp_store_assignment($newId,$edit);
nativeCheck(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['fault_rules_'.$newId])===$afterRules,'No-op edit rewrote saved alarm rules');
$assignment=icct_nms_ntp_assignment($newId);
icct_nms_save_device_type(['action'=>'save_type','type_id'=>(string)$typeKey,'type_name'=>$name,'category_id'=>0,'type_protocol_picker'=>1,'type_protocols'=>['ntp'],'type_settings'=>['ntp'=>array_replace($draft,['timeout'=>9])]]);
nativeCheck(icct_nms_ntp_assignment($newId)===$assignment,'Type edit changed an existing device');
// Real shared renderer, all four contexts, with identical settings.
$render=function($mode)use($saved,$newId){$id=$mode==='edit'?$newId:0;$presetMode=in_array($mode,['preset','type'],true);$typeProtocolEditor=$mode==='type';$ntpSaved=$mode==='edit';$ntpLimitMultiple=[];$ntp=$saved;$ntpAssignment=[];ob_start();require __DIR__.'/../templates/settings.php';return ob_get_clean();};
foreach(['preset','type','add','edit'] as $mode){
 $html=$render($mode);
 nativeCheck(!str_contains($html,'ntp_source_addressing') && !str_contains($html,'DHCP'),'Addressing selector remains in '.$mode);
 nativeCheck(str_contains($html,'value="time.example.test"'),'Fixed server lost in '.$mode);
 nativeCheck(!str_contains($html,'name="stale_seconds"'),'Separate stale setting still present in '.$mode);
 nativeCheck(!str_contains($html,'<option value="auto"') && !str_contains($html,'ntp_use_as_default'),'Removed choices still present in '.$mode);
 nativeCheck(str_contains($html,'<select name="ntp_method" required>'),'Method dropdown missing in '.$mode);
 foreach(array_diff_key(icct_nms_ntp_methods(), ['auto'=>true]) as $method=>$label)nativeCheck(str_contains($html,'value="'.$method.'"') && str_contains($html,$label),'Missing method '.$method.' in '.$mode);
 foreach(['ntp_method','timeout','interval_seconds','server_address','server_port','retention_days','ntp_graph_selection'] as $field)
  nativeCheck(str_contains($html,'name="'.$field.'"'),'Missing '.$field.' in '.$mode);
 foreach(['timeout','interval_seconds','server_port','retention_days'] as $field)
  nativeCheck(str_contains($html,'type="hidden" name="'.$field.'"'),'Automatic setting exposed or lost: '.$field.' in '.$mode);
 foreach(['Alarm limits','Alarm notifications','Collection timeout (seconds)','History retention (days)'] as $label)
  nativeCheck(!str_contains($html,$label),'Removed control still shown in '.$mode);
 foreach(['maximum_offset_ms','maximum_delay_ms','alarm_unsynchronized'] as $field)
  nativeCheck(str_contains($html,'name="'.$field.'"')===in_array($mode,['preset','type']), 'Legacy alarm values retained only for preset/type: '.$mode);
}
// A simplified device save must preserve thresholds, custom rules, preset binding and graph IDs.
$beforeBinding=icct_nms_ntp_binding($newId);
$beforeRules=db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['fault_rules_'.$newId]);
$automaticEdit=array_intersect_key($beforeBinding['settings'],array_flip(['method','timeout','interval_seconds','server_address','server_port','expected_source','retention_days','graphs']));
icct_nms_ntp_store_assignment($newId,$automaticEdit);
$afterBinding=icct_nms_ntp_binding($newId);
nativeCheck($beforeRules===db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['fault_rules_'.$newId]), 'Simplified save changed alarm rules');
foreach(['preset_id','local_data_id','graph_ids','settings'] as $key)nativeCheck($beforeBinding[$key]===$afterBinding[$key], 'Simplified save changed '.$key);
echo "PASS: preset/type fields retained; device controls automatic; simplified save preserves settings, alarm rules and graph bindings.\n";

$allGraphInput=$automaticEdit;
$allGraphInput['ntp_graph_selection']='all';
$allGraphInput['graphs']=['sync'];
icct_nms_ntp_store_assignment($newId,$allGraphInput);
$allGraphBinding=icct_nms_ntp_binding($newId);
nativeCheck($allGraphBinding['settings']['graphs']===array_keys(icct_nms_ntp_graph_groups()),'Automatic graph form failed to select every group');
nativeCheck(count(json_decode($allGraphBinding['graph_ids'],true))===count(icct_nms_ntp_supported_metrics('udp')),'Automatic graphs must include every supported metric');
nativeCheck($beforeRules===db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['fault_rules_'.$newId]), 'Automatic graph selection changed alarms');
echo "PASS: automatic graph selection ignores old subsets and preserves alarms/data source.\n";

// Posting the simplified preset form must retain nondefault settings and notification policy.
$presetBefore=icct_nms_ntp_preset((int)$named['id']);
$minimal=array_intersect_key($presetBefore['settings'],array_flip(icct_nms_ntp_setting_fields()));
$minimal['ntp_method']=$minimal['method']; unset($minimal['method']);
icct_nms_ntp_save_preset($minimal+['ntp_preset_id'=>$named['id'],'ntp_preset_name'=>$name,'ntp_preset_description'=>$presetBefore['description']]);
nativeCheck(icct_nms_ntp_preset((int)$named['id'])['settings']===$presetBefore['settings'],'Simplified preset save changed automatic values or alarm policy');
echo "PASS: simplified preset save preserves automatic values and alarm policy.\n";
