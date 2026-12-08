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

require_once $root.'/plugins/icct_nms/protocols/netflow/services/netflow_template_selection.php';
$original=db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['protocol_defaults']);
try {
    $all=icct_nms_netflow_default_selection();
    try { icct_nms_netflow_validate_selection(json_encode(['data'=>[],'graphs'=>$all['graphs'],'queries'=>[]])); throw new RuntimeException('Broken dependency accepted'); } catch (InvalidArgumentException $e) {}
    $cases=[
        'subset'=>['data'=>$all['data'],'graphs'=>[$all['graphs'][0]],'queries'=>$all['queries']],
        'data_only'=>['data'=>$all['data'],'graphs'=>[],'queries'=>[]],
        'no_query'=>['data'=>$all['data'],'graphs'=>[$all['graphs'][1]],'queries'=>[]],
        'none'=>['data'=>[],'graphs'=>[],'queries'=>[]],
    ];
    foreach ($cases as $name=>$selection) {
        $selection=icct_nms_netflow_validate_selection(json_encode($selection));
        $presets=icct_nms_protocol_presets();
        $presets['netflow']['template_links']=$selection;
        db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',['protocol_defaults',json_encode($presets)]);
        $host=db_fetch_row("SELECT * FROM host WHERE deleted='' ORDER BY id LIMIT 1");
        $host['id']=0; $host['description']='QA NetFlow tags '.$name; $host['disabled']=''; $host['snmp_version']=0; $host['status']=3;
        $id=(int)sql_save($host,'host');
        db_execute_prepared('UPDATE host SET hostname=? WHERE id=?',['2001:db8::'.dechex($id),$id]);
        icct_nms_netflow_store_assignment($id,$host,[]);
        $native=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$id]),true);
        presetCheck(count($native['graph_ids'])===count($selection['graphs']),$name.' graph count mismatch');
        presetCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_query WHERE host_id=?',[$id])===count($selection['queries']),$name.' query mismatch');
        if ($selection['data']) {
            presetCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM data_template_rrd WHERE local_data_id=?',[$native['local_data_id']])===10,$name.' must preserve all ten numeric RRD fields');
            presetCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_item WHERE local_data_id=?',[$native['local_data_id']])===1,$name.' missing poller input');
        } else presetCheck($native['local_data_id']===0,'Unexpected data source');
        $presets['netflow']['template_links']=$all;
        db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[json_encode($presets),'protocol_defaults']);
        icct_nms_netflow_native_bind($id);
        $again=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$id]),true);
        presetCheck($again===$native,'Existing device changed after preset edit');
        echo "PASS $name attachment, RRD fields, polling and snapshot preservation\n";
    }
} finally {
    if ($original) db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[$original,'protocol_defaults']);
    else db_execute_prepared('DELETE FROM plugin_icct_nms_meta WHERE meta_key=?',['protocol_defaults']);
}
