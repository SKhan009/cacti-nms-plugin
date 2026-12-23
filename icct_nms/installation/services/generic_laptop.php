<?php
require_once dirname(__DIR__, 2) . '/fcaps/services/query_graph_presets.php';

/** Reuse installed Cacti objects. Only an explicit CLI installation may register the named preset. */
function icct_install_generic_laptop(bool $install = false): int
{
    global $config;
    if (PHP_SAPI !== 'cli' || (int) ($config['poller_id'] ?? 1) > 1) return 0;
    $graphs = [];
    // Package hashes identify Cacti definitions even after a local rename.
    foreach ([
        'cd8d52f25b080c482485b61b236a433f'=>'Device - Polling Time',
        'ab37cbed8610deeffbb20dc1fe57b330'=>'Device - Uptime',
        'cf96dfb22b58e08bf101ca825377fa4b'=>'Unix - Ping Latency',
        '010b90500e1fc6a05abfd542940584d0'=>'SNMP - Generic OID Template',
    ] as $key=>$label) {
        $rows = db_fetch_assoc_prepared('SELECT id FROM graph_templates WHERE hash=?', [$key]);
        if (!$rows) $rows = db_fetch_assoc_prepared('SELECT id FROM graph_templates WHERE name=?', [$label]);
        if (count($rows) > 1) throw new RuntimeException('Ambiguous graph preset: ' . $label);
        if (!$rows) {
            echo "Unavailable in Cacti: $label" . PHP_EOL;
            continue;
        }
        $graphs[] = (int) $rows[0]['id'];
    }
    $queries = array_column(db_fetch_assoc_prepared(
        'SELECT q.id FROM snmp_query q JOIN data_input d ON d.id=q.data_input_id
         WHERE (q.hash=? OR q.name=?) AND d.type_id=3
         AND EXISTS (SELECT 1 FROM snmp_query_graph s WHERE s.snmp_query_id=q.id)',
        ['d75e406fdeca4fcef45b8be3a9a63cbc', 'SNMP - Interface Statistics']
    ), 'id');
    if (!$graphs || count($queries) !== 1) {
        throw new RuntimeException('Check the installed Cacti graph presets and indexed SNMP - Interface Statistics query. No changes made.');
    }

    $name = 'Generic Laptop - NMS';
    $hash = substr(hash('sha256', 'icct_nms:host_template:generic_laptop'), 0, 32);
    if (!db_fetch_cell("SELECT GET_LOCK('icct_generic_laptop',10)")) {
        throw new RuntimeException('Laptop template installation busy.');
    }
    try {
        if (!db_execute('START TRANSACTION')) throw new RuntimeException('Cannot start laptop installation.');
        $matches = db_fetch_assoc_prepared('SELECT id,hash FROM host_template WHERE hash=? OR name=? FOR UPDATE', [$hash, $name]);
        if (count($matches) > 1) {
            throw new RuntimeException('Conflicting device template identity for ' . $name);
        }
        if (!$matches && !$install) {
            throw new RuntimeException('Generic Laptop - NMS is missing. Use --install only to register this preset explicitly.');
        }
        $id = (int) ($matches[0]['id'] ?? sql_save([
            'id'=>0, 'hash'=>$hash, 'name'=>$name, 'class'=>'general',
        ], 'host_template'));
        if (!$id) throw new RuntimeException('Cannot register ' . $name);
        foreach ($graphs as $graph) {
            if (!db_execute_prepared('INSERT IGNORE INTO host_template_graph(host_template_id,graph_template_id) VALUES(?,?)', [$id,$graph])) {
                throw new RuntimeException('Cannot associate a laptop graph.');
            }
        }
        $query = (int) $queries[0];
        if (!db_execute_prepared('INSERT IGNORE INTO host_template_snmp_query(host_template_id,snmp_query_id) VALUES(?,?)', [$id,$query])) {
            throw new RuntimeException('Cannot associate the laptop interface query.');
        }
        // Repair only hosts already assigned this preset. No graph instances or automation hooks.
        foreach ($graphs as $graph) {
            if (!db_execute_prepared("INSERT IGNORE INTO host_graph(host_id,graph_template_id)
                SELECT id,? FROM host WHERE host_template_id=? AND deleted=''", [$graph,$id])) {
                throw new RuntimeException('Could not link the existing laptop graph preset.');
            }
        }
        if (!db_execute_prepared("INSERT IGNORE INTO host_snmp_query(host_id,snmp_query_id,reindex_method)
            SELECT id,?,? FROM host WHERE host_template_id=? AND deleted='' AND snmp_version>0",
            [$query,(int) read_config_option('reindex_method'),$id])) {
            throw new RuntimeException('Could not link the existing laptop interface query.');
        }
        $interfaceGraphs = array_column(db_fetch_assoc_prepared(
            'SELECT DISTINCT graph_template_id FROM snmp_query_graph WHERE snmp_query_id=?', [$query]
        ), 'graph_template_id');
        foreach (array_unique(array_merge($graphs, $interfaceGraphs)) as $graph) {
            icct_nms_seed_query_graph_presets((int) $graph);
        }
        if (!db_execute('COMMIT')) throw new RuntimeException('Cannot commit laptop template.');
        return $id;
    } catch (Throwable $e) {
        db_execute('ROLLBACK');
        throw $e;
    } finally {
        db_fetch_cell("SELECT RELEASE_LOCK('icct_generic_laptop')");
    }
}
