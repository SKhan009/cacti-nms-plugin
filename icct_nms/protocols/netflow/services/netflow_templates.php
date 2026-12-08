<?php

require_once __DIR__ . '/netflow_metrics.php';

function icct_nms_netflow_template_hash(string $key): string
{
    return md5('icct_nms:netflow:native:v1:' . $key);
}

function icct_nms_netflow_traffic_summary_hash(): string
{
    return icct_nms_netflow_template_hash('graph:traffic_summary');
}

/** Native Cacti XML, stable identities, one multi-output data source shared by every graph. */
function icct_nms_netflow_template_xml(?array $scope = null): string
{
    $metrics = icct_nms_netflow_metrics();
    $command = '<path_php_binary> -q <path_cacti>/plugins/icct_nms/protocols/netflow/metrics.php <host_id>';
    $nameSuffix = '';
    if ($scope !== null) {
        if (!preg_match('/^[a-f0-9]{24}$/D', $scope['id'])) {
            throw new InvalidArgumentException('Invalid scoped NetFlow rule ID.');
        }
        $nameSuffix = ' — ' . $scope['name'];
        $metrics = ['reading' => [$scope['name'], $scope['unit'], 'traffic']];
        $command = '<path_php_binary> -q <path_cacti>/plugins/icct_nms/protocols/netflow/scoped_metric.php <host_id> ' . $scope['id'];
    }
    $namespace = $scope === null ? '' : 'scope:' . (int) $scope['host_id'] . ':' . $scope['id'] . ':';
    $tag = static fn($type, $key) => 'hash_' . $type . '0103' . icct_nms_netflow_template_hash($namespace . $key);
    $node = static fn($key, $value) => '<' . $key . '>' . htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</' . $key . '>';
    $input = $tag('03', 'input');
    $host = $tag('07', 'host');
    $data = $tag('01', 'data');
    $xml = '<?xml version="1.0" encoding="UTF-8"?><cacti><' . $input . '>';
    $xml .= $node('name', 'ICCT NMS - NetFlow Collection' . $nameSuffix) . $node('type_id', 1);
    $xml .= $node('input_string', base64_encode($command));
    $xml .= '<fields><' . $host . '>' . $node('name', 'Cacti Device ID') . $node('data_name', 'host_id') . $node('input_output', 'in') . $node('type_code', 'host_id') . $node('sequence', 1) . '<update_rra/><allow_nulls/>' . $node('regexp_match', '^[1-9][0-9]*$') . '</' . $host . '>';
    $sequence = 1;
    foreach ($metrics as $name => [$label]) {
        $field = $tag('07', 'field:' . $name);
        $xml .= '<' . $field . '>' . $node('name', $label) . $node('data_name', $name) . $node('input_output', 'out') . $node('update_rra', 'on') . $node('sequence', ++$sequence) . '<type_code/><regexp_match/><allow_nulls/></' . $field . '>';
    }
    $xml .= '</fields></' . $input . '><' . $data . '>' . $node('name', 'ICCT NMS - NetFlow Measurements' . $nameSuffix);
    $xml .= '<ds><t_name/>' . $node('name', '|host_description| - NetFlow' . $nameSuffix) . $node('data_input_id', $input) . '<t_active/>' . $node('active', 'on') . '</ds><items>';
    foreach ($metrics as $name => $definition) {
        $item = $tag('08', 'item:' . $name);
        $xml .= '<' . $item . '>' . $node('rrd_minimum', 'U') . $node('rrd_maximum', 'U') . $node('rrd_heartbeat', 600) . $node('data_source_type_id', 1) . $node('data_source_name', $name) . $node('data_input_field_id', $tag('07', 'field:' . $name)) . '</' . $item . '>';
    }
    $xml .= '</items><data><item_000>' . $node('data_input_field_id', $host) . '<t_value/><value/></item_000></data></' . $data . '>';
    $graphs = [];
    foreach ($metrics as $name => [$label, $units]) {
        $graph = $tag('00', 'graph:' . $name);
        $graphs[] = $graph;
        $item = $tag('10', 'line:' . $name);
        $xml .= '<' . $graph . '>' . $node('name', 'ICCT NMS - NetFlow ' . $label) . '<multiple/><test_source/><graph><t_title/>' . $node('title', '|host_description| - NetFlow ' . $label) . $node('vertical_label', $units) . $node('image_format_id', 1) . $node('height', 120) . $node('width', 500) . $node('base_value', 1000) . $node('auto_scale', 'on') . $node('auto_scale_opts', 2) . $node('auto_padding', 'on') . '</graph><items><' . $item . '>' . $node('task_item_id', $tag('08', 'item:' . $name)) . $node('color_id', '006699') . $node('alpha', 'FF') . $node('graph_type_id', 5) . $node('consolidation_function_id', 1) . $node('line_width', 2) . $node('text_format', $label) . $node('sequence', 1) . '</' . $item . '></items><inputs/></' . $graph . '>';
    }
    if ($scope !== null) return $xml . '</cacti>';
    $summary = $tag('00', 'graph:traffic_summary');
    $graphs[] = $summary;
    $xml .= '<' . $summary . '>' . $node('name', 'ICCT NMS - NetFlow Traffic Summary')
        . '<multiple/><test_source/><graph><t_title/>'
        . $node('title', '|host_description| - NetFlow Traffic Summary') . $node('vertical_label', 'Mbps')
        . $node('image_format_id', 1) . $node('height', 140) . $node('width', 500)
        . $node('base_value', 1000) . $node('auto_scale', 'on') . $node('auto_scale_opts', 2)
        . $node('auto_padding', 'on') . '</graph><items>';
    foreach ([
        ['bandwidth', 5, 'Bandwidth', false],
        ['bandwidth', 11, 'Latest (Mbps)', false],
        ['bandwidth', 14, 'Average (Mbps)', false],
        ['bandwidth', 12, 'Peak (Mbps)', true],
        ['packet_rate', 14, 'Average packets/s', false],
        ['flows', 11, 'Latest flow records', true],
    ] as $index => [$metric, $type, $label, $newLine]) {
        $item = $tag('10', 'traffic_summary:' . $index);
        $xml .= '<' . $item . '>' . $node('task_item_id', $tag('08', 'item:' . $metric))
            . $node('graph_type_id', $type) . $node('consolidation_function_id', 1)
            . $node('text_format', $label) . $node('sequence', $index + 1);
        $xml .= $type === 5
            ? $node('color_id', '006699') . $node('alpha', 'FF') . $node('line_width', 2)
            : $node('gprint_id', 'hash_060103304a778405392f878a6db435afffc1e9');
        if ($newLine) $xml .= $node('hard_return', 'on');
        $xml .= '</' . $item . '>';
    }
    $xml .= '</items><inputs/></' . $summary . '>';
    $device = $tag('02', 'device');
    return $xml . '<' . $device . '>' . $node('name', 'ICCT NMS - NetFlow Monitoring') . $node('graph_templates', implode('|', $graphs)) . '<data_queries/></' . $device . '></cacti>';
}

/** Lifecycle only. Do not replace operator edits to previously installed native templates. */
function icct_nms_netflow_install_templates(): void
{
    global $config;
    require_once $config['base_path'] . '/include/global_form.php';
    require_once $config['base_path'] . '/lib/import.php';
    require_once $config['base_path'] . '/lib/utility.php';
    require_once $config['base_path'] . '/lib/template.php';
    $complete = (bool) db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?', [icct_nms_netflow_template_hash('device')]);
    foreach (array_keys(icct_nms_netflow_metrics()) as $metric) {
        $complete = $complete && (bool) db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?', [icct_nms_netflow_template_hash('graph:' . $metric)]);
    }
    foreach (['data_input' => 'input', 'data_template' => 'data'] as $table => $key) {
        $complete = $complete && (bool) db_fetch_cell_prepared('SELECT id FROM ' . $table . ' WHERE hash=?', [icct_nms_netflow_template_hash($key)]);
    }
    if (!$complete) {
        $profile = (int) db_fetch_cell('SELECT id FROM data_source_profiles ORDER BY `default` DESC,id LIMIT 1');
        if (!$profile) throw new RuntimeException('Create a Cacti Data Source Profile before installing NetFlow templates.');
        $xml = icct_nms_netflow_template_xml();
        import_xml_data($xml, false, $profile);
        foreach (['data_input' => 'input', 'data_template' => 'data', 'host_template' => 'device'] as $table => $key) {
            if (!db_fetch_cell_prepared('SELECT id FROM ' . $table . ' WHERE hash=?', [icct_nms_netflow_template_hash($key)])) {
                throw new RuntimeException('Could not import native NetFlow templates. Review the Cacti import log.');
            }
        }
    }
    icct_nms_netflow_install_traffic_summary();
    // Cacti imports the data template before its graph references exist. Refresh its
    // native output mapping after the complete bundle has been installed.
    icct_backend_category_execute('REPLACE INTO poller_data_template_field_mappings
        SELECT dtr.data_template_id,dif.data_name,
        GROUP_CONCAT(DISTINCT dtr.data_source_name ORDER BY dtr.data_source_name),NOW()
        FROM graph_templates_item gti JOIN data_template_rrd dtr ON gti.task_item_id=dtr.id
        JOIN data_input_fields dif ON dtr.data_input_field_id=dif.id
        JOIN data_template dt ON dt.id=dtr.data_template_id
        WHERE dtr.local_data_id=0 AND gti.local_graph_id=0 AND dt.hash=?
        GROUP BY dtr.data_template_id,dif.data_name', [icct_nms_netflow_template_hash('data')]);
    require_once __DIR__ . '/netflow_query.php';
    icct_nms_netflow_install_query();
    require_once __DIR__ . '/netflow_alarm_presets.php';
    icct_nms_netflow_install_alarm_presets();
}

/** Import only the summary on an existing installation, keeping the saved RRD and templates. */
function icct_nms_netflow_install_traffic_summary(): int
{
    global $config;
    require_once $config['base_path'] . '/include/global_form.php';
    require_once $config['base_path'] . '/lib/import.php';

    $hash = icct_nms_netflow_traffic_summary_hash();
    $graph = (int) db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?', [$hash]);
    if (!$graph) {
        $profile = (int) db_fetch_cell('SELECT id FROM data_source_profiles ORDER BY `default` DESC,id LIMIT 1');
        $xml = icct_nms_netflow_template_xml();
        import_xml_data($xml, false, $profile, false, false, [$hash]);
        $graph = (int) db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?', [$hash]);
        if (!$graph) throw new RuntimeException('Could not import the NetFlow Traffic Summary graph.');
    }
    $device = (int) db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?', [icct_nms_netflow_template_hash('device')]);
    if ($device) {
        icct_backend_category_execute('INSERT IGNORE INTO host_template_graph(host_template_id,graph_template_id) VALUES(?,?)', [$device, $graph]);
    }
    return $graph;
}

function icct_nms_netflow_native_profile(): int
{
    $cadence = max(1, (int) read_config_option('poller_interval'));
    $id = (int) db_fetch_cell_prepared('SELECT id FROM data_source_profiles WHERE step=? ORDER BY `default` DESC,id LIMIT 1', [$cadence]);
    if (!$id) throw new RuntimeException('Create a Cacti Data Source Profile with a ' . $cadence . '-second step before enabling native NetFlow collection.');
    return $id;
}

/** Add native associations without replacing a device's existing host template or graphs. */
function icct_nms_netflow_provision(int $id, array $settings): array
{
    global $config;
    require_once $config['base_path'] . '/lib/template.php';
    require_once $config['base_path'] . '/lib/api_data_source.php';
    $dataId = (int) db_fetch_cell_prepared('SELECT id FROM data_template WHERE hash=?', [icct_nms_netflow_template_hash('data')]);
    if (!$dataId) throw new RuntimeException('Upgrade the plugin to install native NetFlow templates.');
    $graphs = [];
    if (isset($settings['data']) && !in_array(icct_nms_netflow_template_hash('data'),$settings['data'],true)) return ['local_data_id'=>0, 'graph_ids'=>[]];
    // The shared data template retains every numeric RRD field; the preset
    // controls which graphs are automatically attached to this device.
    $graphHashes=$settings['graphs'] ?? array_map(static fn($metric)=>icct_nms_netflow_template_hash('graph:'.$metric),array_keys(icct_nms_netflow_metrics()));
    foreach ($graphHashes as $hash) {
        $template = (int) db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?', [$hash]);
        if (!$template) throw new RuntimeException('An assigned NetFlow graph template is missing.');
        icct_backend_category_execute('REPLACE INTO host_graph(host_id,graph_template_id) VALUES(?,?)', [$id, $template]);
        $graph = (int) db_fetch_cell_prepared('SELECT id FROM graph_local WHERE host_id=? AND graph_template_id=? ORDER BY id LIMIT 1', [$id, $template]);
        if (!$graph) {
            $shared = (int) db_fetch_cell_prepared('SELECT id FROM data_local WHERE host_id=? AND data_template_id=? ORDER BY id LIMIT 1', [$id, $dataId]);
            if (!$shared) {
                $suggested = [$template => ['data_template' => [$dataId => ['data_source_profile_id' => icct_nms_netflow_native_profile()]]]];
                $created = create_complete_graph_from_template($template, $id, [], $suggested);
                $graph = (int) ($created['local_graph_id'] ?? 0);
                foreach ($created['local_data_id'] ?? [] as $sourceId) push_out_host($id, $sourceId);
            } else {
                // Cacti's complete-graph helper reuses sources only within the same graph template.
                // Create the graph through its native template API and bind the existing RRD items.
                if (!graph_template_whitelist_check($template)) throw new RuntimeException('NetFlow data input is not whitelisted.');
                $graph = (int) sql_save(['id' => 0, 'host_id' => $id, 'graph_template_id' => $template,
                    'snmp_query_id' => 0, 'snmp_index' => ''], 'graph_local');
                if ($graph) {
                    change_graph_template($graph, $template, true);
                    icct_backend_category_execute('UPDATE graph_templates_item gi JOIN graph_templates_item ti ON ti.id=gi.local_graph_template_item_id JOIN data_template_rrd tr ON tr.id=ti.task_item_id JOIN data_template_rrd r ON r.local_data_id=? AND r.data_source_name=tr.data_source_name SET gi.task_item_id=r.id WHERE gi.local_graph_id=?', [$shared, $graph]);
                    update_graph_title_cache($graph);
                }
            }
            if (!$graph) throw new RuntimeException('Could not create NetFlow graph. Check the Cacti data-input whitelist and graph permissions.');
        }
        $graphs[] = $graph;
    }

    if (!$graphs && !db_fetch_cell_prepared('SELECT id FROM data_local WHERE host_id=? AND data_template_id=?', [$id,$dataId])) {
        require_once $config['base_path'].'/include/global_form.php';
        $source = (int) sql_save(['id'=>0,'host_id'=>$id,'data_template_id'=>$dataId,'snmp_query_id'=>0,'snmp_index'=>''], 'data_local');
        $profile = db_fetch_row_prepared('SELECT * FROM data_source_profiles WHERE id=?', [icct_nms_netflow_native_profile()]);
        change_data_template($source,$dataId,$profile);
        push_out_host($id,$source);
        update_data_source_title_cache($source);
    }
    $sources = db_fetch_assoc_prepared('SELECT id FROM data_local WHERE host_id=? AND data_template_id=? ORDER BY id', [$id, $dataId]);
    if (count($sources) !== 1) throw new RuntimeException('NetFlow requires exactly one shared native data source per device. Review duplicate NetFlow data sources.');
    $source = (int) $sources[0]['id'];
    update_poller_cache($source, true);
    return ['local_data_id' => $source, 'graph_ids' => $graphs];
}
