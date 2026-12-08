<?php
require_once __DIR__.'/netflow_metrics.php';

/** Script outputs, query fields and graph templates share one metric catalogue. */
function icct_nms_netflow_query_xml(): string
{
    $xml = '<interface><name>ICCT NMS NetFlow Measurements</name>' .
        '<script_path>|path_php_binary| -q |path_cacti|/plugins/icct_nms/protocols/netflow/query.php</script_path>' .
        '<arg_prepend>|host_id|</arg_prepend><arg_index>index</arg_index><arg_query>query</arg_query>' .
        '<arg_get>get</arg_get><arg_num_indexes>num_indexes</arg_num_indexes><output_delimiter>!</output_delimiter>' .
        '<index_order>deviceIndex</index_order><index_order_type>numeric</index_order_type>' .
        '<index_title_format>|chosen_order_field|</index_title_format><fields>' .
        '<deviceIndex><name>Device index</name><direction>input</direction><query_name>index</query_name></deviceIndex>' .
        '<deviceDescription><name>Description</name><direction>input</direction><query_name>description</query_name></deviceDescription>';
    foreach (icct_nms_netflow_metrics() as $metric => [$label]) {
        $xml .= '<'.$metric.'><name>'.htmlspecialchars($label,ENT_XML1|ENT_QUOTES,'UTF-8').'</name>' .
            '<direction>output</direction><query_name>'.$metric.'</query_name></'.$metric.'>';
    }
    return $xml.'</fields></interface>';
}

/** Native query discovers the device aggregate; physical ports retain their SNMP query. */
function icct_nms_netflow_install_query(): int
{
    global $config;
    $directory = $config['base_path'].'/resource/script_queries/icct_nms';
    $path = $directory.'/netflow.xml';
    $xml = icct_nms_netflow_query_xml();
    if (!is_dir($directory) && !mkdir($directory,0755,true) && !is_dir($directory)) throw new RuntimeException('Cacti script query resource directory is not writable.');
    if (!is_file($path) || file_get_contents($path) !== $xml) {
        if (file_put_contents($path,$xml,LOCK_EX) !== strlen($xml)) throw new RuntimeException('Could not install NetFlow query XML.');
    }
    $hash = icct_nms_netflow_template_hash('query');
    $query = (int)db_fetch_cell_prepared('SELECT id FROM snmp_query WHERE hash=?', [$hash]);
    if (!$query) {
        $input = (int)db_fetch_cell('SELECT id FROM data_input WHERE type_id=4 ORDER BY id LIMIT 1');
        if (!$input) throw new RuntimeException('Cacti indexed script data input is unavailable.');
        $query = (int)sql_save(['id'=>0, 'hash'=>$hash, 'name'=>'ICCT NMS - NetFlow Measurements',
            'description'=>'Device NetFlow measurements collected by the shared NetFlow script.',
            'xml_path'=>'<path_cacti>/resource/script_queries/icct_nms/netflow.xml', 'data_input_id'=>$input], 'snmp_query');
    }
    if (!$query) throw new RuntimeException('Could not install the NetFlow data query.');
    icct_backend_category_execute('UPDATE snmp_query SET xml_path=? WHERE id=?', ['<path_cacti>/resource/script_queries/icct_nms/netflow.xml',$query]);
    foreach (icct_nms_netflow_metrics() as $metric => [$label]) {
        $template = (int)db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?', [icct_nms_netflow_template_hash('graph:'.$metric)]);
        $mapping = (int)db_fetch_cell_prepared('SELECT id FROM snmp_query_graph WHERE snmp_query_id=? AND graph_template_id=?', [$query, $template]);
        if (!$mapping) $mapping = (int)sql_save(['id'=>0, 'hash'=>icct_nms_netflow_template_hash('query_graph:'.$metric),
            'snmp_query_id'=>$query, 'name'=>$label, 'graph_template_id'=>$template], 'snmp_query_graph');
        $rrd = db_fetch_row_prepared('SELECT r.id,r.data_template_id FROM data_template_rrd r JOIN data_template dt ON dt.id=r.data_template_id WHERE r.local_data_id=0 AND r.data_source_name=? AND dt.hash=?', [$metric, icct_nms_netflow_template_hash('data')]);
        if (!$mapping || !$rrd) throw new RuntimeException('Incomplete NetFlow query mapping: '.$metric);
        icct_backend_category_execute('REPLACE INTO snmp_query_graph_rrd(snmp_query_graph_id,data_template_id,data_template_rrd_id,snmp_field_name) VALUES(?,?,?,?)', [$mapping, $rrd['data_template_id'], $rrd['id'], $metric]);
    }
    $device = (int)db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?', [icct_nms_netflow_template_hash('device')]);
    icct_backend_category_execute('INSERT IGNORE INTO host_template_snmp_query(host_template_id,snmp_query_id) VALUES(?,?)', [$device,$query]);
    return $query;
}

function icct_nms_netflow_bind_query(int $id, array $native): void
{
    global $config;
    require_once $config['base_path'].'/lib/api_device.php';
    require_once $config['base_path'].'/lib/data_query.php';
    $query = icct_nms_netflow_install_query();
    if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_query WHERE host_id=? AND snmp_query_id=?', [$id,$query])) {
        api_device_dq_add($id,$query,2);
    }
    if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_cache WHERE host_id=? AND snmp_query_id=?', [$id,$query])) run_data_query($id,$query);
    foreach ($native['graph_ids'] as $graph) {
        icct_backend_category_execute('UPDATE graph_local gl JOIN snmp_query_graph qg ON qg.graph_template_id=gl.graph_template_id AND qg.snmp_query_id=? SET gl.snmp_query_id=?,gl.snmp_query_graph_id=qg.id,gl.snmp_index=? WHERE gl.id=? AND gl.host_id=?', [$query,$query,(string)$id,$graph,$id]);
    }
    // The existing multi-output input remains the collector. The query supplies discovery
    // and graph associations, avoiding ten independent collection commands per device.
    icct_backend_category_execute('UPDATE data_local SET snmp_query_id=?,snmp_index=? WHERE id=? AND host_id=?', [$query,(string)$id,$native['local_data_id'],$id]);
    update_poller_cache($native['local_data_id'], true);
}
