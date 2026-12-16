#!/usr/bin/env php
<?php
/** Read-only post-install check; failures must not be reported as a successful upgrade. */
if (PHP_SAPI !== 'cli') exit(1);
try {
    require dirname(__DIR__, 4) . '/include/cli_check.php';
    if ((int) db_fetch_cell("SELECT status FROM plugin_config WHERE directory='icct_nms'") !== 1) {
        throw new RuntimeException('ICCT NMS is not enabled. Review the Cacti installation log.');
    }
    if (!db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_netflow_files LIKE 'payload_key'") ||
        !db_fetch_cell("SHOW INDEX FROM plugin_icct_nms_netflow_files WHERE Key_name='capture_payload' AND Non_unique=0 AND Column_name='payload_key'")) {
        throw new RuntimeException('NetFlow capture schema upgrade is incomplete. Check the Cacti database log for the migration error.');
    }
    foreach (['ntp', 'netflow'] as $protocol) {
        require_once dirname(__DIR__, 2) . '/protocols/' . $protocol . '/services/' . $protocol . '_templates.php';
        $hash = 'icct_nms_' . $protocol . '_template_hash';
        $metrics = 'icct_nms_' . $protocol . '_metrics';
        $ids = [];
        foreach (['data_input'=>'input', 'data_template'=>'data', 'host_template'=>'device'] as $table=>$key) {
            $rows = db_fetch_assoc_prepared('SELECT id FROM ' . $table . ' WHERE hash=?', [$hash($key)]);
            if (count($rows) !== 1) throw new RuntimeException($protocol . ': missing or duplicate ' . $table);
            $ids[$key] = (int) $rows[0]['id'];
        }
        $command = db_fetch_cell_prepared('SELECT input_string FROM data_input WHERE id=?', [$ids['input']]);
        if ($command !== '<path_php_binary> -q <path_cacti>/plugins/icct_nms/protocols/' . $protocol . '/metrics.php <host_id>') {
            throw new RuntimeException($protocol . ': data input command does not match the installed collector');
        }
        foreach (array_keys($metrics()) as $metric) {
            $graph = (int) db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?', [$hash('graph:' . $metric)]);
            $output = (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM data_template_rrd r JOIN data_input_fields f ON f.id=r.data_input_field_id WHERE r.data_template_id=? AND r.local_data_id=0 AND r.data_source_name=? AND f.data_input_id=? AND f.data_name=?", [$ids['data'], $metric, $ids['input'], $metric]);
            $linked = $graph && db_fetch_cell_prepared('SELECT graph_template_id FROM host_template_graph WHERE host_template_id=? AND graph_template_id=?', [$ids['device'], $graph]);
            $mapping = db_fetch_cell_prepared('SELECT data_name FROM poller_data_template_field_mappings WHERE data_template_id=? AND data_name=?', [$ids['data'], $metric]);
            if (!$linked || $output !== 1 || !$mapping) throw new RuntimeException($protocol . ': incomplete graph/output/poller mapping for ' . $metric);
        }
        echo strtoupper($protocol) . ': native input, shared data template, ' . count($metrics()) . " graphs and poller mappings verified.\n";
    }
    if ((int)($config['poller_id'] ?? 1) === 1) {
        require_once dirname(__DIR__,2).'/protocols/snmp/services/ups_core.php';
        require_once $config['base_path'].'/lib/data_query.php';
        require_once dirname(__DIR__,2).'/protocols/snmp/services/cisco_core.php';
        foreach (icct_cisco_core_templates() as $hash=>$template) {
            $cisco = (int) db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=? AND name=?', [$hash,$template['name']]);
            if (!$cisco) throw new RuntimeException('Missing device template: '.$template['name']);
            foreach (icct_cisco_sensors() as $name=>[$table,$fields]) {
                $query = db_fetch_cell_prepared('SELECT q.id FROM host_template_snmp_query h JOIN snmp_query q ON q.id=h.snmp_query_id WHERE h.host_template_id=? AND q.hash=?', [$cisco,icct_cisco_hash('query:'.$name)]);
                if (!$query || array_diff_key($fields,get_data_query_array($query)['fields'] ?? [])) {
                    throw new RuntimeException($template['name'].': missing or unreadable '.$name.' query.');
                }
            }
            echo $template['name']." installed and environmental queries verified.\n";
        }
        $ups = (int)db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?',[icct_ups_hash('host')]);
        if (!$ups) throw new RuntimeException('Missing device template: UPS - SNMP Core');
        $fields = icct_ups_scalars();
        foreach (icct_ups_lines() as $name=>[$table,$lineFields]) {
            $query = db_fetch_cell_prepared('SELECT q.id FROM host_template_snmp_query h JOIN snmp_query q ON q.id=h.snmp_query_id
                WHERE h.host_template_id=? AND q.hash=?',[$ups,icct_ups_hash('query:'.$name)]);
            if (!$query || array_diff_key($lineFields,get_data_query_array($query)['fields'] ?? [])) {
                throw new RuntimeException("UPS $name line query is missing or unreadable.");
            }
            $fields += $lineFields;
        }
        $scalar = icct_ups_scalars();
        foreach ($fields as $field=>$spec) {
            $graph = db_fetch_cell_prepared("SELECT g.id FROM graph_templates g JOIN plugin_icct_nms_meta m
                ON m.meta_key=CONCAT('graph_fault_presets_',g.id) WHERE g.hash=?",[icct_ups_hash('graph:'.$field)]);
            if (!$graph || (isset($scalar[$field]) && !db_fetch_cell_prepared(
                'SELECT graph_template_id FROM host_template_graph WHERE host_template_id=? AND graph_template_id=?',[$ups,$graph]))) {
                throw new RuntimeException("Missing UPS association or preset for $field.");
            }
        }
        echo 'UPS: '.count($fields)." graph templates with alarm presets and three line queries verified.\n";
    }
    $legacyNetflow = db_fetch_assoc_prepared(
        "SELECT dl.host_id,dl.id FROM data_local dl
         JOIN data_template dt ON dt.id=dl.data_template_id
         JOIN host h ON h.id=dl.host_id AND h.deleted=''
         LEFT JOIN data_template_rrd r ON r.local_data_id=dl.id
         WHERE dt.hash=? GROUP BY dl.host_id,dl.id
         HAVING COUNT(DISTINCT r.data_source_name) < ?",
        [icct_nms_netflow_template_hash('data'), count(icct_nms_netflow_metrics())],
    );
    if ($legacyNetflow) {
        echo 'NetFlow: ' . count($legacyNetflow) . " existing data source(s) need maintenance migration. Run protocols/netflow/cli/migrate_graphs.php for a dry run.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
