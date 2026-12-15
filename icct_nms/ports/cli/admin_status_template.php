<?php
/** Optional native IF-MIB admin graph for installations shipping only operational status. */
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__, 4);
require $root . '/include/cli_check.php';
require_once $root . '/include/global_form.php';
require_once $root . '/lib/api_data_source.php';
require_once $root . '/lib/api_graph.php';
require_once $root . '/lib/data_query.php';
require_once $root . '/lib/template.php';

$query = (int) db_fetch_cell("SELECT id FROM snmp_query WHERE hash='d75e406fdeca4fcef45b8be3a9a63cbc'");
$schema = $query ? get_data_query_array($query) : [];
if (($schema['fields']['ifAdminStatus']['direction'] ?? '') !== 'input-output') {
    throw new RuntimeException('The Cacti interface query must support ifAdminStatus output.');
}
if (!db_fetch_cell("SELECT GET_LOCK('icct_admin_status_template',5)")) throw new RuntimeException('Template busy.');
try {
    $lookup = "SELECT g.graph_template_id,g.id,r.data_template_id FROM snmp_query_graph g
        JOIN snmp_query_graph_rrd r ON r.snmp_query_graph_id=g.id WHERE g.snmp_query_id=? AND r.snmp_field_name=?";
    if (db_fetch_row_prepared($lookup, [$query, 'ifAdminStatus'])) {
        echo "Administrative status already available.\n";
        return;
    }
    if (!db_execute('START TRANSACTION')) throw new RuntimeException('Could not start template transaction.');
    $base = db_fetch_row_prepared($lookup, [$query, 'ifOperStatus']);
    if (!$base || db_fetch_cell_prepared('SELECT COUNT(*) FROM snmp_query_graph WHERE graph_template_id=?',
        [$base['graph_template_id']]) != 1) throw new RuntimeException('Expected one native status template.');
    $title = 'Interface - Administrative Status';
    $data = (int) api_duplicate_data_source(0, $base['data_template_id'], $title);
    $graph = (int) api_duplicate_graph(0, $base['graph_template_id'], $title, true);
    if (!$data || !$graph) throw new RuntimeException('Cacti could not copy status templates.');
    $rrds = db_fetch_assoc_prepared('SELECT id FROM data_template_rrd WHERE local_data_id=0 AND data_template_id=?', [$data]);
    $type = (int) db_fetch_cell_prepared('SELECT id FROM snmp_query_graph WHERE graph_template_id=? AND snmp_query_id=?', [$graph,$query]);
    if (!$type || count($rrds) !== 1) throw new RuntimeException('Unexpected status template structure.');
    $rrd = (int) $rrds[0]['id'];
    $updates = [
        ["UPDATE data_template_rrd SET data_source_name='admin_status' WHERE id=?", [$rrd]],
        ["UPDATE data_template_data SET name='|host_description| - Admin Status' WHERE data_template_id=? AND local_data_id=0", [$data]],
        ["UPDATE graph_templates_graph SET title='|host_description| - Admin Status' WHERE graph_template_id=? AND local_graph_id=0", [$graph]],
        ['UPDATE graph_templates_item SET task_item_id=? WHERE graph_template_id=? AND local_graph_id=0 AND task_item_id>0', [$rrd,$graph]],
        ["UPDATE snmp_query_graph_rrd SET snmp_field_name='ifAdminStatus',data_template_id=?,data_template_rrd_id=? WHERE snmp_query_graph_id=?", [$data,$rrd,$type]],
        ["UPDATE snmp_query_graph_rrd_sv SET data_template_id=?,text=REPLACE(text,'Status','Admin Status') WHERE snmp_query_graph_id=?", [$data,$type]],
        ["UPDATE snmp_query_graph_sv SET text=REPLACE(text,'Status','Admin Status') WHERE snmp_query_graph_id=?", [$type]],
    ];
    foreach ($updates as [$sql,$args]) {
        if (!db_execute_prepared($sql,$args)) throw new RuntimeException('Template update failed.');
    }
    if (!db_fetch_row_prepared($lookup, [$query,'ifAdminStatus'])) throw new RuntimeException('Binding missing.');
    db_execute('COMMIT');
    echo "Added query $query, graph template $graph, query type $type.\n";
} catch (Throwable $failure) {
    db_execute('ROLLBACK');
    throw $failure;
} finally {
    db_fetch_cell("SELECT RELEASE_LOCK('icct_admin_status_template')");
}
