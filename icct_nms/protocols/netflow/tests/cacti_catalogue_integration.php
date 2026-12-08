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

require_once $root.'/plugins/icct_nms/protocols/ntp/services/ntp_service.php';
require_once $root.'/plugins/icct_nms/protocols/ntp/services/ntp_templates.php';
$original=db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['protocol_defaults']);
try {
    $fixtureHash=md5('qa-catalogue-graph');
    $graph=['id'=>(int)db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?',[$fixtureHash]),'hash'=>$fixtureHash];
    if (!$graph['id']) $graph['id']=(int)sql_save(['id'=>0,'hash'=>$fixtureHash,'name'=>'QA Additional Cacti Graph'],'graph_templates');
    $query=db_fetch_row('SELECT * FROM snmp_query ORDER BY id LIMIT 1');
    $query['id']=0; $query['hash']=md5('qa-catalogue-query'); $query['name']='QA Additional Cacti Query';
    $existing=(int)db_fetch_cell_prepared('SELECT id FROM snmp_query WHERE hash=?',[$query['hash']]);
    $query['id']=$existing ?: (int)sql_save($query,'snmp_query');
    $catalogue=icct_nms_protocol_template_catalogue();
    presetCheck(count($catalogue['graphs'])>20 && count($catalogue['queries'])>1,'Catalogue is still restricted');
    foreach (['netflow','ntp'] as $protocol) {
        $selection=icct_nms_protocol_default_template_selection($protocol);
        $selection['graphs']=[$selection['graphs'][0],$graph['hash']];
        $selection['data']=array_values(array_unique(array_merge($selection['data'],$catalogue['graphs'][$graph['hash']]['requires'])));
        $selection['queries'][]=$query['hash'];
        $selection=icct_nms_protocol_validate_template_selection(json_encode($selection));
        $presets=icct_nms_protocol_presets(); $presets[$protocol]['template_links']=$selection;
        db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',['protocol_defaults',json_encode($presets)]);
        $host=db_fetch_row("SELECT * FROM host WHERE deleted='' ORDER BY id LIMIT 1");
        $host['id']=0; $host['description']='QA Cacti catalogue '.$protocol; $host['disabled']=''; $host['snmp_version']=0; $host['status']=3;
        $id=(int)sql_save($host,'host');
        db_execute_prepared('UPDATE host SET hostname=? WHERE id=?',['2001:db8::'.dechex($id),$id]);
        if ($protocol==='netflow') icct_nms_netflow_store_assignment($id,$host,[]);
        else icct_nms_ntp_store_assignment($id,['method'=>'udp','server_address'=>'127.0.0.1'],false);
        presetCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM host_graph WHERE host_id=? AND graph_template_id=?',[$id,$graph['id']])===1,'Extra graph not associated');
        presetCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_query WHERE host_id=? AND snmp_query_id=?',[$id,$query['id']])===1,'Extra query not associated');
        $before=db_fetch_assoc_prepared('SELECT * FROM host_graph WHERE host_id=? ORDER BY graph_template_id',[$id]);
        if ($protocol==='netflow') icct_nms_netflow_store_assignment($id,$host,[]); else icct_nms_ntp_store_assignment($id,[],false);
        presetCheck($before===db_fetch_assoc_prepared('SELECT * FROM host_graph WHERE host_id=? ORDER BY graph_template_id',[$id]),'Repeated setup duplicated association');
        echo "PASS $protocol full catalogue, dependencies, extra graph/query attachment and idempotence\n";
    }
} finally {
    if ($original) db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',[$original,'protocol_defaults']);
}
