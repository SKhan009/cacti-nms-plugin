<?php
$options=getopt('', ['cacti-root:', 'database:']);
$root=realpath($options['cacti-root'] ?? ''); $database=$options['database'] ?? '';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D',$database) ||
    (json_decode(@file_get_contents($root.'/.icct-disposable-qa.json'),true)['database'] ?? '') !== $database) exit(2);
require $root.'/include/cli_check.php';
if (db_fetch_cell('SELECT DATABASE()') !== $database) exit(2);
require $root.'/plugins/icct_nms/shared/services/bootstrap.php'; icct_nms_backend();
require $root.'/plugins/icct_nms/protocols/netflow/services/netflow_native.php';
require $root.'/plugins/icct_nms/protocols/netflow/services/netflow_input.php';
require_once $root.'/lib/rrd.php';
function checkSync($ok,$message) { if (!$ok) throw new RuntimeException($message); }
icct_nms_netflow_install_templates();
$host=db_fetch_row("SELECT * FROM host WHERE deleted='' ORDER BY id LIMIT 1");
$host['id']=0; $host['description']='QA NetFlow query and RRD sync'; $host['hostname']='192.0.2.245'; $host['disabled']=''; $host['snmp_version']=0; $host['availability_method']=0;
$id=(int)sql_save($host,'host');
$device=db_fetch_row('SELECT * FROM plugin_icct_nms_netflow_devices ORDER BY host_id LIMIT 1');
$device['host_id']=$id; $device['enabled']=1; $device['exporter_address']='2001:db8::'.dechex($id);
$columns=array_keys($device);
db_execute_prepared('INSERT INTO plugin_icct_nms_netflow_devices (`'.implode('`,`',$columns).'`) VALUES('.implode(',',array_fill(0,count($columns),'?')).')',array_values($device));
$binding=icct_nms_netflow_native_bind($id);
checkSync($binding===icct_nms_netflow_native_bind($id),'Repeated binding changed native objects');
$query=(int)db_fetch_cell_prepared('SELECT id FROM snmp_query WHERE hash=?',[icct_nms_netflow_template_hash('query')]);
checkSync((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_cache WHERE host_id=? AND snmp_query_id=?',[$id,$query])===2,'Query index/description not discovered');
checkSync((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id=? AND snmp_query_id=? AND snmp_index=?',[$id,$query,(string)$id])===count(icct_nms_netflow_metrics()),'Query graphs not linked');
checkSync((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM data_local WHERE host_id=?',[$id])===1,'Duplicate data sources');
checkSync((int)db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_item WHERE local_data_id=?',[$binding['local_data_id']])===1,'Duplicate script polling');
$assignment=icct_nms_netflow_assignment($id);
$step=icct_nms_netflow_sample_interval($id); $at=intdiv(time(),$step)*$step;
$values=array_fill_keys(array_keys(icct_nms_netflow_metrics()),0);
$values['bandwidth']=7; $values['flows']=12; $values['collector_ok']=1;
$path=get_data_source_path($binding['local_data_id'],true);
checkSync(str_starts_with($path,$root.'/'),'RRD outside disposable root');
rrdtool_function_update([$path=>['local_data_id'=>$binding['local_data_id'],'times'=>[$at-3*$step=>$values,$at-2*$step=>$values,$at-$step=>$values,$at=>$values]]]);
db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['netflow_sample_'.$id,json_encode(['configuration'=>icct_nms_netflow_sample_hash($assignment),'observed_epoch'=>time(),'values'=>['bandwidth'=>999], 'health'=>'Receiving'])]);
$current=icct_nms_netflow_native_current($id);
checkSync(($current['source'] ?? '')==='RRD' && abs(($current['values']['bandwidth'] ?? -1)-7)<0.00001,'Current reading did not use RRD');
foreach ($binding['graph_ids'] as $graph) {
    $png=rrdtool_function_graph($graph,0,['image_format'=>'png','graph_start'=>$at-3600,'graph_end'=>$at]);
    checkSync(is_string($png)&&str_starts_with($png,"\x89PNG\r\n\x1a\n"),'Graph failed to render');
}
$summary = icct_nms_netflow_provision($id, ['graphs'=>[icct_nms_netflow_traffic_summary_hash()]]);
checkSync($summary['local_data_id']===$binding['local_data_id'], 'Summary did not reuse the NetFlow RRD');
$graph=(int) $summary['graph_ids'][0];
$items=db_fetch_assoc_prepared(
    'SELECT gi.graph_type_id,r.data_source_name,r.local_data_id FROM graph_templates_item gi
     JOIN data_template_rrd r ON r.id=gi.task_item_id WHERE gi.local_graph_id=? ORDER BY gi.sequence', [$graph]
);
checkSync(array_column($items,'data_source_name')===['bandwidth','bandwidth','bandwidth','bandwidth','packet_rate','flows'],
    'Summary has incorrect metric bindings');
checkSync(array_unique(array_map('intval',array_column($items,'local_data_id')))===[$binding['local_data_id']],
    'Summary added a different data source');
$png=rrdtool_function_graph($graph,0,['image_format'=>'png','graph_start'=>$at-3600,'graph_end'=>$at]);
checkSync(is_string($png)&&str_starts_with($png,"\x89PNG\r\n\x1a\n"),'Traffic Summary failed to render');
checkSync($summary===icct_nms_netflow_provision($id, ['graphs'=>[icct_nms_netflow_traffic_summary_hash()]]),
    'Repeated summary provisioning changed native objects');
echo "PASS native query discovery, linked graphs, one script source, idempotence, RRD-only readings and PNG rendering\n";
