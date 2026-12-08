<?php

require_once __DIR__ . '/netflow_templates.php';
require_once __DIR__ . '/netflow_alarm_presets.php';

/**
 * Bind the expanded templates after the RRD has been extended in a maintenance window.
 * Existing Cacti data sources, graph IDs and historical samples are retained.
 */
function icct_nms_netflow_bind_expanded_graphs(int $hostId): array
{
    global $config;
    require_once $config['base_path'] . '/lib/utility.php';
    require_once $config['base_path'] . '/lib/api_data_source.php';

    $sources = db_fetch_assoc_prepared(
        'SELECT dl.id, dl.data_template_id FROM data_local dl
         JOIN data_template dt ON dt.id=dl.data_template_id WHERE dl.host_id=? AND dt.hash=?',
        [$hostId, icct_nms_netflow_template_hash('data')],
    );
    if (count($sources) !== 1) {
        throw new RuntimeException('Expected one existing NetFlow RRD data source for this device.');
    }
    $source = (int) $sources[0]['id'];
    $dataTemplate = (int) $sources[0]['data_template_id'];
    $path = get_data_source_path($source, true);
    if (!is_file($path)) {
        throw new RuntimeException('NetFlow RRD file is missing.');
    }
    $rrdtool = read_config_option('path_rrdtool');
    $output = [];
    exec(escapeshellarg($rrdtool) . ' info ' . escapeshellarg($path), $output, $exitCode);
    if ($exitCode !== 0) {
        throw new RuntimeException('Unable to inspect the existing NetFlow RRD.');
    }
    preg_match_all('/^ds\[([^\]]+)\]\.type = /m', implode("\n", $output), $matches);
    $missing = array_diff(array_keys(icct_nms_netflow_metrics()), $matches[1]);
    if ($missing) {
        throw new RuntimeException('Extend the existing NetFlow RRD first: ' . implode(', ', $missing));
    }

    $fields = [];
    foreach (db_fetch_assoc_prepared(
        'SELECT * FROM data_template_rrd WHERE data_template_id=? AND local_data_id=0',
        [$dataTemplate],
    ) as $field) {
        $fields[$field['data_source_name']] = $field;
    }

    $graphs = [];
    foreach (icct_nms_netflow_alarm_preset_definitions() as $metric => $unused) {
        $templateHash = icct_nms_netflow_template_hash('graph:' . $metric);
        if (!isset($fields[$metric]) || !db_fetch_cell_prepared(
            'SELECT id FROM graph_templates WHERE hash=?', [$templateHash],
        )) {
            throw new RuntimeException('Missing Cacti template for ' . $metric);
        }
        $graphs[] = $templateHash;
    }

    foreach ($fields as $metric => $field) {
        if (!in_array($metric, $matches[1], true) || db_fetch_cell_prepared(
            'SELECT id FROM data_template_rrd WHERE local_data_id=? AND data_source_name=?',
            [$source, $metric],
        )) {
            continue;
        }
        $field['local_data_template_rrd_id'] = (int) $field['id'];
        $field['local_data_id'] = $source;
        $field['id'] = 0;
        $field['hash'] = '';
        if (!sql_save($field, 'data_template_rrd')) {
            throw new RuntimeException('Unable to link the local NetFlow RRD field ' . $metric);
        }
    }

    $binding = icct_nms_netflow_provision($hostId, [
        'data' => [icct_nms_netflow_template_hash('data')],
        'graphs' => $graphs,
    ]);
    if ($binding['local_data_id'] !== $source || count($binding['graph_ids']) !== count($graphs)) {
        throw new RuntimeException('Expanded NetFlow graph binding is incomplete.');
    }
    return $binding;
}
