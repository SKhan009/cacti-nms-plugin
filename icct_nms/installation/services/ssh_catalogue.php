<?php
require_once __DIR__.'/ssh_interfaces.php';
/** A single parameterized Cacti script input serves all SSH device templates. */
function icct_nms_ssh_health_metrics(): array
{
    return [
        'cpu_percent' => ['CPU Usage', '%', 'above', 90, 'Warning'],
        'memory_percent' => ['Memory Usage', '%', 'above', 90, 'Warning'],
        'uptime_seconds' => ['Uptime', 'seconds', 'below', 600, 'Information'],
    ];
}

function icct_nms_ssh_catalogue_id(string $kind): string
{
    return md5('nms:ssh:health:v1:' . $kind);
}

function icct_nms_ssh_health_query(): int
{
    return (int) db_fetch_cell_prepared('SELECT id FROM snmp_query WHERE xml_path=? AND data_input_id IN
        (SELECT id FROM data_input WHERE type_id=4) ORDER BY id LIMIT 1',
        ['<path_cacti>/resource/script_queries/icct_nms/ssh_health.xml']);
}

function icct_nms_ssh_bind_query(int $host): void
{
    $query = icct_nms_ssh_health_query();
    if (!$query) return;
    icct_backend_category_execute(
        'INSERT IGNORE INTO host_snmp_query(host_id,snmp_query_id,reindex_method) VALUES(?,?,2)', [$host,$query]);
    $interfaces = icct_nms_ssh_interface_query();
    if ($interfaces) {
        icct_backend_category_execute(
            'INSERT IGNORE INTO host_snmp_query(host_id,snmp_query_id,reindex_method) VALUES(?,?,2)', [$host,$interfaces]);
    }
    global $config;
    if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_cache WHERE host_id=? AND snmp_query_id=?',[$host,$query])) {
        require_once $config['base_path'].'/lib/data_query.php';
        run_data_query($host,$query);
    }
    // Map only previously unindexed graphs backed by this query's templates.
    icct_backend_category_execute('UPDATE graph_local g JOIN snmp_query_graph q ON q.graph_template_id=g.graph_template_id
        SET g.snmp_query_id=q.snmp_query_id,g.snmp_query_graph_id=q.id,g.snmp_index=?
        WHERE g.host_id=? AND g.snmp_query_id=0 AND q.snmp_query_id=?',[(string)$host,$host,$query]);
    icct_backend_category_execute('UPDATE data_local d JOIN snmp_query_graph_rrd r ON r.data_template_id=d.data_template_id
        JOIN snmp_query_graph q ON q.id=r.snmp_query_graph_id SET d.snmp_query_id=q.snmp_query_id,d.snmp_index=?
        WHERE d.host_id=? AND d.snmp_query_id=0 AND q.snmp_query_id=?',[(string)$host,$host,$query]);
}
