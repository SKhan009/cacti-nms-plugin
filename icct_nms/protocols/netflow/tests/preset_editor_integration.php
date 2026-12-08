<?php
$options=getopt('', ['cacti-root:', 'database:']);
$root=realpath($options['cacti-root'] ?? ''); $database=$options['database'] ?? '';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D',$database) ||
    (json_decode(@file_get_contents($root.'/.icct-disposable-qa.json'),true)['database'] ?? '') !== $database) exit(2);
require $root.'/include/cli_check.php';
if (db_fetch_cell('SELECT DATABASE()') !== $database) exit(2);
require $root.'/plugins/icct_nms/shared/services/bootstrap.php'; icct_nms_backend();
require_once $root.'/plugins/icct_nms/protocols/shared/services/protocol_preset_service.php';
require_once $root.'/plugins/icct_nms/protocols/netflow/services/netflow_service.php';
function presetCheck($ok,$message) { if (!$ok) throw new RuntimeException($message); }
$input=['netflow_version'=>'10','netflow_transport'=>'tcp','netflow_destination'=>'receiver.example.test','netflow_destination_port'=>'4739'];
$preset=icct_nms_protocol_preset_validate('netflow',$input,['scan_threshold'=>321]);
presetCheck($preset['expected_version']===10 && $preset['port']===4739 && $preset['scan_threshold']===321,'Preset validation lost settings');
$automatic=icct_nms_protocol_preset_validate('netflow',array_replace($input,['netflow_destination'=>'']));
presetCheck($automatic['destination_mode']==='automatic','Blank destination must use assigned collector');
try { icct_nms_protocol_preset_validate('netflow',array_replace($input,['netflow_version'=>'5'])); throw new RuntimeException('Invalid TCP format accepted'); } catch (InvalidArgumentException $e) {}
$original=db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['protocol_defaults']);
try {
    $presets=icct_nms_protocol_presets(); $presets['netflow']=$preset;
    db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',['protocol_defaults',json_encode($presets)]);
    $host=db_fetch_row("SELECT * FROM host WHERE deleted='' ORDER BY id LIMIT 1");
    $host['id']=0; $host['description']='QA NetFlow preset inheritance'; $host['disabled']=''; $host['snmp_version']=0; $host['status']=3;
    $id=(int)sql_save($host,'host');
    db_execute_prepared('UPDATE host SET hostname=? WHERE id=?',['2001:db8::'.dechex($id),$id]);
    icct_nms_netflow_store_assignment($id,$host,[]);
    $saved=icct_nms_netflow_assignment($id);
    foreach (['expected_version','transport','collector','port'] as $key) presetCheck((string)$saved[$key]===(string)$preset[$key],'New device did not inherit '.$key);
    $presets['netflow']=$automatic;
    db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[json_encode($presets),'protocol_defaults']);
    icct_nms_netflow_store_assignment($id,$host,[]);
    presetCheck(icct_nms_netflow_assignment($id)['collector']===$preset['collector'],'Existing device override overwritten');
    $presetMode=true; $netflow=$preset; $failedProtocol='';
    ob_start(); require $root.'/plugins/icct_nms/protocols/netflow/templates/settings.php'; $html=ob_get_clean();
    presetCheck(strpos($html,'name="netflow_destination"')!==false,'Missing input');
    presetCheck(substr_count($html,'class="syslog-keyword-chip"')===12,'Expected ten graphs, one data template and one query');
    presetCheck(strpos($html,'data-netflow-template-editor')!==false,'Missing tag editor');
    presetCheck(strpos($html,'host_templates.php?action=edit')===false,'Device template link should be hidden');
    presetCheck(strpos($html,'Physical ports')===false,'Preset should not show device ports');
    echo "PASS preset validation, TCP validation, inheritance, override preservation and template links\n";
} finally {
    if ($original) db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[$original,'protocol_defaults']);
    else db_execute_prepared('DELETE FROM plugin_icct_nms_meta WHERE meta_key=?',['protocol_defaults']);
}
