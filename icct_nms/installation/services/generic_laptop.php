<?php
require_once dirname(__DIR__, 2) . '/fcaps/services/query_graph_presets.php';

/** Derive the laptop from the local Cacti package. No changes to shared definitions or devices. */
function icct_install_generic_laptop(bool $required = false): int
{
    global $config;
    if ((int) ($config['poller_id'] ?? 1) > 1) return 0;

    // Portable Cacti package identities survive renames and local ID changes.
    $sources = db_fetch_assoc_prepared(
        'SELECT id FROM host_template WHERE hash=? OR name=?',
        ['4855b0e3e553085ed57219690285f91f', 'Generic SNMP Device']
    );
    $graphs = $queries = [];
    if (count($sources) === 1) {
        $source = (int) $sources[0]['id'];
        $graphs = array_column(db_fetch_assoc_prepared(
            'SELECT g.id FROM host_template_graph h JOIN graph_templates g ON g.id=h.graph_template_id
             WHERE h.host_template_id=?', [$source]
        ), 'id');
        $queries = array_column(db_fetch_assoc_prepared(
            'SELECT q.id FROM host_template_snmp_query h JOIN snmp_query q ON q.id=h.snmp_query_id
             JOIN data_input d ON d.id=q.data_input_id
             WHERE h.host_template_id=? AND (q.hash=? OR q.name=?) AND d.type_id=3
             AND EXISTS (SELECT 1 FROM snmp_query_graph s WHERE s.snmp_query_id=q.id)',
            [$source, 'd75e406fdeca4fcef45b8be3a9a63cbc', 'SNMP - Interface Statistics']
        ), 'id');
    }
    if (!$graphs || count($queries) !== 1) {
        $message = 'Generic Laptop - NMS requires one Cacti Generic SNMP Device with linked graphs and indexed SNMP - Interface Statistics. Check the package and rerun installation/cli/generic_laptop.php.';
        if ($required) throw new RuntimeException($message);
        cacti_log($message, false, 'ICCT NMS');
        return 0;
    }

    $name = 'Generic Laptop - NMS';
    $hash = substr(hash('sha256', 'icct_nms:host_template:generic_laptop'), 0, 32);
    if (!db_fetch_cell("SELECT GET_LOCK('icct_generic_laptop',10)")) {
        throw new RuntimeException('Laptop template installation busy.');
    }
    try {
        if (!db_execute('START TRANSACTION')) throw new RuntimeException('Cannot start laptop installation.');
        $matches = db_fetch_assoc_prepared('SELECT id,hash FROM host_template WHERE hash=? OR name=? FOR UPDATE', [$hash, $name]);
        if (count($matches) > 1 || ($matches && $matches[0]['hash'] !== $hash)) {
            throw new RuntimeException('Conflicting device template identity for ' . $name);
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
