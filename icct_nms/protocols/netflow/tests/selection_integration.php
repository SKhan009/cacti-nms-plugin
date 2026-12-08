<?php
$options=getopt('', ['cacti-root:', 'database:']);
$root=realpath($options['cacti-root'] ?? ''); $database=$options['database'] ?? '';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D',$database) ||
    (json_decode(@file_get_contents($root.'/.icct-disposable-qa.json'),true)['database'] ?? '') !== $database) exit(2);
require $root.'/include/cli_check.php';
if (db_fetch_cell('SELECT DATABASE()') !== $database) exit(2);
require $root.'/plugins/icct_nms/shared/services/bootstrap.php'; icct_nms_backend();
require $root.'/plugins/icct_nms/protocols/netflow/services/netflow_template_lifecycle.php';
require $root.'/plugins/icct_nms/graphs/services/graph_service.php';
require_once $root.'/lib/api_device.php';
require_once $root.'/lib/data_query.php';
function selectionCheck($ok,$message) { if (!$ok) throw new RuntimeException($message); }
function icct_nms_setup_selection_hooks() {
api_plugin_register_hook('icct_nms','run_data_query','icct_nms_protocol_query_changed','protocols/shared/services/query_lifecycle.php');
api_plugin_register_hook('icct_nms','add_graph_template_to_host','icct_nms_netflow_template_associated','protocols/netflow/services/netflow_template_lifecycle.php');
api_plugin_register_hook('icct_nms','create_complete_graph_from_template','icct_nms_netflow_template_associated','protocols/netflow/services/netflow_template_lifecycle.php');
api_plugin_enable_hooks('icct_nms');
}
icct_nms_setup_selection_hooks();
icct_nms_netflow_install_templates();
$query=icct_nms_netflow_install_query();
$template=(int)db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?',[icct_nms_netflow_template_hash('graph:bandwidth')]);
foreach (['graph','query'] as $mode) {
    $host=db_fetch_row("SELECT * FROM host WHERE deleted='' ORDER BY id LIMIT 1");
    $host['id']=0; $host['description']='QA NetFlow '.$mode.' selection'; $host['hostname']='192.0.2.250'; $host['disabled']=''; $host['snmp_version']=0; $host['availability_method']=0; $host['status']=3;
    $id=(int)sql_save($host,'host');
    db_execute_prepared('UPDATE host SET hostname=? WHERE id=?',['2001:db8::'.dechex($id),$id]);
    selectionCheck(in_array($template,array_map('intval',array_column(icct_nms_available_graph_templates($id),'id')),true),'NetFlow graph unavailable for direct selection');
    if ($mode==='graph') api_plugin_hook_function('add_graph_template_to_host',['host_id'=>$id,'graph_template_id'=>$template]);
    else api_device_dq_add($id,$query,2);
    $assignment=icct_nms_netflow_assignment($id);
    selectionCheck(!empty($assignment['enabled']),'Selection did not register an enabled exporter');
    selectionCheck($assignment['exporter_address']==='2001:db8::'.dechex($id),'Exporter is not derived from this device');
    $binding=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['netflow_native_'.$id]),true);
    selectionCheck(count($binding['graph_ids'] ?? [])===10,'Missing graphs');
    selectionCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_item WHERE local_data_id=?',[$binding['local_data_id']])===1,'Missing or duplicate script poller entry');
    icct_nms_netflow_activate_selection($id);
    selectionCheck((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM data_local WHERE host_id=?',[$id])===1,'Repeated selection duplicated data source');
    db_execute_prepared('UPDATE plugin_icct_nms_netflow_devices SET enabled=0 WHERE host_id=?',[$id]);
    icct_nms_netflow_activate_selection($id);
    selectionCheck((int)db_fetch_cell_prepared('SELECT enabled FROM plugin_icct_nms_netflow_devices WHERE host_id=?',[$id])===0,'Selection overwrote explicit disabled state');
    echo "PASS $mode selection: exporter defaults, query/graphs, script polling, idempotence and disabled-state preservation\n";
}
