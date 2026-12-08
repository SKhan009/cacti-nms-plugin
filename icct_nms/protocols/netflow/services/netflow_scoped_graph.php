<?php

require_once __DIR__ . '/netflow_templates.php';
require_once __DIR__ . '/netflow_rules.php';

/** Provision a scoped graph and return the rule to use when cutting over this device. */
function icct_nms_netflow_provision_scoped_graph(int $hostId, array $rule): array
{
    global $config;
    require_once $config['base_path'] . '/include/global_form.php';
    require_once $config['base_path'] . '/lib/import.php';
    require_once $config['base_path'] . '/lib/template.php';
    require_once $config['base_path'] . '/lib/api_data_source.php';

    $metrics = icct_nms_netflow_rule_metrics();
    if (!isset($metrics[$rule['metric']]) || !preg_match('/^[a-f0-9]{24}$/D', $rule['id'])) {
        throw new InvalidArgumentException('Invalid scoped NetFlow rule.');
    }
    $unit = $metrics[$rule['metric']][1];
    $prefix = 'scope:' . $hostId . ':' . $rule['id'] . ':';
    $profile = icct_nms_netflow_native_profile();
    $graphHash = icct_nms_netflow_template_hash($prefix . 'graph:reading');
    $template = (int) db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?', [$graphHash]);
    if (!$template) {
        $xml = icct_nms_netflow_template_xml(array_replace($rule, ['host_id' => $hostId, 'unit' => $unit]));
        import_xml_data($xml, false, $profile);
        $template = (int) db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?', [$graphHash]);
    }
    $dataTemplate = (int) db_fetch_cell_prepared('SELECT id FROM data_template WHERE hash=?', [icct_nms_netflow_template_hash($prefix . 'data')]);
    $metric = (int) db_fetch_cell_prepared('SELECT id FROM data_template_rrd WHERE data_template_id=? AND local_data_id=0 AND data_source_name=?', [$dataTemplate, 'reading']);
    if (!$template || !$dataTemplate || !$metric) {
        throw new RuntimeException('Could not import the scoped NetFlow graph and data template.');
    }

    $graph = (int) db_fetch_cell_prepared('SELECT id FROM graph_local WHERE host_id=? AND graph_template_id=? ORDER BY id LIMIT 1', [$hostId, $template]);
    if (!$graph) {
        $suggested = [
            $template => ['data_template' => [$dataTemplate => ['data_source_profile_id' => $profile]]],
        ];
        $created = create_complete_graph_from_template($template, $hostId, [], $suggested);
        $graph = (int) ($created['local_graph_id'] ?? 0);
        if (!$graph) {
            throw new RuntimeException('Could not create the scoped NetFlow graph. Check the Cacti data input whitelist.');
        }
        foreach ($created['local_data_id'] ?? [] as $source) {
            push_out_host($hostId, $source);
            update_poller_cache($source, true);
        }
    }
    icct_backend_category_execute('INSERT IGNORE INTO host_graph(host_id,graph_template_id) VALUES(?,?)', [$hostId, $template]);

    return [
        'graph_id' => $graph,
        'rule' => [
            'id' => $rule['id'],
            'source' => 'rrd',
            'template_id' => $template,
            'metric_id' => $metric,
            'parameter' => 'reading',
            'name' => $rule['name'],
            'units' => $unit,
            'oid' => '',
            'scale' => 1,
            'condition' => 'at_or_above',
            'minimum' => null,
            'maximum' => $rule['threshold'],
            'severity' => $rule['severity'],
            'enabled' => $rule['enabled'],
            'email' => false,
            'audio' => false,
        ],
    ];
}
