<?php
$options=getopt('', ['cacti-root:', 'database:']);
$root=realpath($options['cacti-root'] ?? ''); $database=$options['database'] ?? '';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D',$database) ||
    (json_decode(@file_get_contents($root.'/.icct-disposable-qa.json'),true)['database'] ?? '') !== $database) exit(2);
require $root.'/include/cli_check.php';
if (db_fetch_cell('SELECT DATABASE()') !== $database) exit(2);
require $root.'/plugins/icct_nms/shared/services/bootstrap.php'; icct_nms_backend();
require_once $root.'/plugins/icct_nms/protocols/shared/services/protocol_preset_service.php';
require_once $root.'/plugins/icct_nms/protocols/ntp/services/ntp_service.php';
function presetCheck($ok,$message) { if (!$ok) throw new RuntimeException($message); }

require_once $root.'/plugins/icct_nms/protocols/ntp/services/ntp_template_selection.php';

require_once $root.'/plugins/icct_nms/protocols/ntp/services/ntp_service.php';
require_once $root.'/plugins/icct_nms/protocols/ntp/services/ntp_templates.php';
$original=db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['protocol_defaults']);
try {
    $bad=md5('qa-catalogue-graph');
    if (!db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?',[$bad])) sql_save(['id'=>0,'hash'=>$bad,'name'=>'QA Unrelated Graph'],'graph_templates');
    $catalogue=icct_nms_ntp_template_catalogue();
    $defaults=icct_nms_ntp_default_selection();
    presetCheck(icct_nms_ntp_validate_selection(json_encode($defaults))['devices']===$defaults['devices'],'Native default invalid');
    $bad=md5('qa-catalogue-graph');
    presetCheck(isset($catalogue['graphs'][$bad]) && !$catalogue['graphs'][$bad]['compatible'],'Unrelated graph enabled');
    foreach (['incompatible','multiple'] as $case) {
        $selection=$defaults;
        if ($case==='incompatible') $selection['graphs'][]=$bad;
        else $selection['devices'][]=$selection['devices'][0];
        $rejected=false;
        try { icct_nms_ntp_validate_selection(json_encode($selection)); } catch (InvalidArgumentException $e) { $rejected=true; }
        presetCheck($rejected,'Invalid selection accepted: '.$case);
    }
    $originalGraph=$catalogue['graphs'][$defaults['graphs'][0]]['id'];
    $copyHash=md5('qa-compatible-ntp-custom-graph');
    $copy=(int)db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?',[$copyHash]);
    if (!$copy) {
        $row=db_fetch_row_prepared('SELECT * FROM graph_templates WHERE id=?',[$originalGraph]);
        $row['id']=0; $row['hash']=$copyHash; $row['name']='QA Compatible NTP Graph'; $copy=(int)sql_save($row,'graph_templates');
        foreach (['graph_templates_graph','graph_templates_item'] as $table) foreach (db_fetch_assoc_prepared('SELECT * FROM '.$table.' WHERE graph_template_id=? AND local_graph_id=0',[$originalGraph]) as $row) {
            $row['id']=0; $row['graph_template_id']=$copy; sql_save($row,$table);
        }
    }
    $catalogue=icct_nms_ntp_template_catalogue();
    presetCheck($catalogue['graphs'][$copyHash]['compatible'],'Custom compatible graph disabled');
    $selection=$defaults; $selection['graphs']=[$defaults['graphs'][0],$copyHash];
    $selection=icct_nms_ntp_validate_selection(json_encode($selection));
    $presets=icct_nms_protocol_presets(); $presets['ntp']['template_links']=$selection;
    db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',['protocol_defaults',json_encode($presets)]);
    $host=db_fetch_row("SELECT * FROM host WHERE deleted='' ORDER BY id LIMIT 1");
    $host['id']=0; $host['description']='QA compatible NTP selection'; $host['disabled']=''; $host['snmp_version']=0; $host['status']=3;
    $id=(int)sql_save($host,'host');
    db_execute_prepared('UPDATE host SET hostname=? WHERE id=?',['2001:db8::'.dechex($id),$id]);
    icct_nms_ntp_store_assignment($id,['method'=>'udp','server_address'=>'127.0.0.1'],false);
    $assignedTemplate = (int) db_fetch_cell_prepared('SELECT host_template_id FROM host WHERE id=?', [$id]);
    $templateGraphs = static fn ($template) => array_column(db_fetch_assoc_prepared(
        'SELECT graph_template_id FROM host_template_graph WHERE host_template_id=?', [$template]), 'graph_template_id');
    presetCheck($assignedTemplate > 0 && !array_diff(
        array_merge($templateGraphs((int) $host['host_template_id']), [$originalGraph, $copy]),
        $templateGraphs($assignedTemplate)
    ), 'Device Template must retain existing associations and include the selected graphs');
    presetCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id=?',[$id])===2,'Selected graphs not created');
    presetCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM data_local WHERE host_id=?',[$id])===1,'Shared data source duplicated');
    presetCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_query WHERE host_id=?',[$id])===0,'Incompatible query attached');
    presetCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_templates_item gi JOIN graph_local gl ON gl.id=gi.local_graph_id JOIN data_template_rrd r ON r.id=gi.task_item_id JOIN data_local dl ON dl.id=r.local_data_id WHERE gl.host_id=? AND gl.graph_template_id=? AND dl.host_id=?',[$id,$copy,$id])>0,'Custom graph not linked to device RRD');
    icct_nms_ntp_store_assignment($id,['method'=>'udp','server_address'=>'127.0.0.1'],false);
    presetCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id=?',[$id])===2,'Repeated save duplicated graphs');
    echo "PASS: single device template, incompatible rejection, compatible custom graph, shared RRD, disabled unrelated queries and repeated save\n";
} finally {
    if ($original) db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[$original,'protocol_defaults']);
}
