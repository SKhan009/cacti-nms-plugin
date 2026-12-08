<?php
$options=getopt('', ['cacti-root:', 'database:']);
$root=realpath($options['cacti-root'] ?? ''); $database=$options['database'] ?? '';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D',$database) ||
    (json_decode(@file_get_contents($root.'/.icct-disposable-qa.json'),true)['database'] ?? '') !== $database) exit(2);
require $root.'/include/cli_check.php';
if (db_fetch_cell('SELECT DATABASE()') !== $database) exit(2);
require $root.'/plugins/icct_nms/shared/services/bootstrap.php'; icct_nms_backend();
require $root.'/plugins/icct_nms/protocols/netflow/services/netflow_native.php';
require_once $root.'/plugins/icct_nms/fcaps/services/fcaps_service.php';
function presetCheck($ok,$message) { if (!$ok) throw new RuntimeException($message); }
icct_nms_netflow_install_templates();
$id=(int)db_fetch_cell('SELECT MAX(host_id) FROM plugin_icct_nms_netflow_devices');
presetCheck($id>0,'Run selection integration to create a disposable fixture');
icct_nms_netflow_native_bind($id);
$keys=array_map(fn($name)=>hash('sha256','icct_nms:netflow:alarm:v1:'.$name),['collector_ok','flow_age']);
$health=array_values(array_filter(icct_nms_fault_rules($id),fn($r)=>in_array($r['preset_key'] ?? '',$keys,true)));
presetCheck(count($health)===2,'Health presets not inherited from graph association');
$associated=array_map('intval',array_column(db_fetch_assoc_prepared('SELECT graph_template_id FROM host_graph WHERE host_id=?',[$id]),'graph_template_id'));
$validated=icct_nms_fault_validate($health,icct_nms_fault_catalogue(),$associated);
presetCheck(count($validated)===2 && $validated[0]['enabled'] && $validated[1]['enabled'],'Default graph rules are invalid/disabled');
foreach ($validated as $rule) {
    $bad=$rule['parameter']==='collector_ok' ? 0 : 901;
    $good=$rule['parameter']==='collector_ok' ? 1 : 0;
    presetCheck(icct_nms_fault_state($rule,$bad)===$rule['severity'],'Default alarm did not trigger');
    presetCheck(icct_nms_fault_state($rule,$good)==='Normal','Default alarm did not recover');
    presetCheck(icct_nms_fault_state($rule,null)==='Unknown','Missing RRD data must remain unknown');
}
presetCheck(!$validated[0]['email'] && !$validated[1]['email'],'Must not enable unspecified email delivery');
$thresholdKey='netflow_alarm_thresholds_'.$id;
$thresholds=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',[$thresholdKey]),true);
presetCheck(count($thresholds)===count(icct_nms_netflow_alarm_ranges()),'Missing built-in thresholds');
$thresholds['scan_threshold']=321;
db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[json_encode($thresholds),$thresholdKey]);
$health[0]['enabled']=false;
db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',['fault_rules_'.$id,json_encode([$health[0]])]);
icct_nms_netflow_install_templates(); icct_nms_netflow_native_bind($id);
$effective=array_values(array_filter(icct_nms_fault_rules($id),fn($r)=>in_array($r['preset_key'] ?? '',$keys,true)));
presetCheck(count($effective)===2,'Repeated activation duplicated alarms');
$override=array_values(array_filter($effective,fn($r)=>$r['preset_key']===$health[0]['preset_key']));
presetCheck(!$override[0]['enabled'],'Disabled device override was replaced');
presetCheck(icct_nms_netflow_assignment($id)['scan_threshold']===321,'Custom threshold was replaced');
echo "PASS automatic alarm presets, validation, notification defaults, idempotence and editable overrides\n";
