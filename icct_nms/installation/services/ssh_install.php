<?php
require_once __DIR__ . '/ssh_catalogue.php';
require_once __DIR__ . '/../../fcaps/services/graph_alarm_severities.php';

/** Never match on a display label alone. SNMP and local CPU graphs use different collectors. */
function icct_nms_ssh_install_templates(): void
{
    global $config;
    require_once $config['base_path'] . '/include/global_form.php';
    require_once $config['base_path'] . '/lib/import.php';
    require_once $config['base_path'] . '/lib/template.php';
    if ((int)db_fetch_cell("SELECT GET_LOCK('nms_ssh_catalogue',10)") !== 1) throw new RuntimeException('SSH catalogue busy.');
    try {
        $xml = simplexml_load_file(__DIR__.'/../../protocols/ssh/cacti/icct_nms_ssh_health_templates.xml', SimpleXMLElement::class, LIBXML_NONET);
        if (!$xml) throw new RuntimeException('SSH catalogue unavailable.');
        $step = (int)read_config_option('poller_interval');
        $profile = (int)db_fetch_cell_prepared('SELECT id FROM data_source_profiles WHERE step=? ORDER BY `default` DESC,id LIMIT 1', [$step]);
        $replace = $graphs = $data = [];
        $tables = ['03'=>'data_input','01'=>'data_template','00'=>'graph_templates'];
        foreach ($xml->children() as $tag => $node) {
            $kind = substr($tag,5,2);
            $table = $tables[$kind];
            $hash = substr($tag,-32);
            $name = (string)$node->name;
            $original = str_replace('SSH - NMS ', 'ICCT NMS - SSH ', $name);
            $existing = db_fetch_row_prepared("SELECT id,hash,name FROM $table WHERE hash=?",[$hash]);
            if ($kind === '03') {
                $command = base64_decode((string)$node->input_string,true);
                $input = db_fetch_row_prepared('SELECT id,hash,name FROM data_input WHERE input_string=? AND type_id=1 ORDER BY hash=? DESC,id LIMIT 1',[$command,$hash]);
                if ($existing && !$input) throw new RuntimeException('Existing SSH input command was modified.');
                if ($input) {
                    $existing = $input;
                    foreach ($node->fields->children() as $fieldTag=>$field) {
                        $fieldHash = db_fetch_cell_prepared('SELECT hash FROM data_input_fields WHERE data_input_id=? AND data_name=? AND input_output=?',[$input['id'],(string)$field->data_name,(string)$field->input_output]);
                        if (!$fieldHash) throw new RuntimeException('SSH input field is missing.');
                        // Upgrade only the original metric validator. Reusing the input and field IDs
                        // preserves existing template links, local data sources and RRD history.
                        if ((string)$field->data_name === 'metric' && $fieldHash === substr($fieldTag,-32)) {
                            if (!db_execute_prepared('UPDATE data_input_fields SET regexp_match=? WHERE data_input_id=? AND hash=? AND regexp_match=?',
                                [(string)$field->regexp_match,$input['id'],$fieldHash,'^(cpu_percent|memory_percent|uptime_seconds)$'])) {
                                throw new RuntimeException('SSH metric field upgrade failed.');
                            }
                        }
                        $replace[substr($fieldTag,-32)] = $fieldHash;
                    }
                }
                $inputHash = $input['hash'] ?? $hash;
            } elseif ($kind === '01') {
                $item = $node->items->children()[0];
                $metric = (string)$item->data_source_name;
                $item->rrd_heartbeat = 2 * $step;
                $itemHash = substr($item->getName(),-32);
                $match = db_fetch_row_prepared("SELECT t.id,t.name,t.hash,r.hash AS item_hash FROM data_template t
                    JOIN data_template_data d ON d.data_template_id=t.id AND d.local_data_id=0
                    JOIN data_input i ON i.id=d.data_input_id
                    JOIN data_template_rrd r ON r.data_template_id=t.id AND r.local_data_id=0
                    JOIN data_input_data v ON v.data_template_data_id=d.id
                    JOIN data_input_fields f ON f.id=v.data_input_field_id AND f.data_input_id=i.id
                    WHERE i.hash=? AND r.data_source_name=? AND f.data_name='metric' AND v.value=?
                    AND r.data_source_type_id=1 ORDER BY t.hash=? DESC,t.id LIMIT 1",[$inputHash,$metric,$metric,$hash]);
                if ($existing && !$match) throw new RuntimeException('Conflicting SSH data template: '.$metric);
                $existing = $match;
                $replace[$itemHash] = $match['item_hash'] ?? $itemHash;
                $data[$itemHash] = $metric;
            } else {
                $itemHash = substr((string)$node->items->children()[0]->task_item_id,-32);
                $metric = $data[$itemHash];
                $match = db_fetch_row_prepared('SELECT g.id,g.name,g.hash FROM graph_templates g JOIN graph_templates_item i ON i.graph_template_id=g.id AND i.local_graph_id=0 JOIN data_template_rrd r ON r.id=i.task_item_id AND r.local_data_id=0 WHERE r.hash=? ORDER BY g.hash=? DESC,g.id LIMIT 1',[$replace[$itemHash],$hash]);
                if ($existing && !$match) throw new RuntimeException('Conflicting SSH graph: '.$metric);
                $existing = $match;
                $graphs[$metric] = $match['hash'] ?? $hash;
            }
            if ($existing) {
                $replace[$hash] = $existing['hash'];
                if ($existing['hash'] === $hash && $existing['name'] === $original) {
                    icct_backend_category_execute("UPDATE $table SET name=? WHERE hash=? AND name=?",[$name,$hash,$original]);
                }
            } else {
                if (!$profile) throw new RuntimeException('Create a Cacti data source profile matching the polling interval.');
                $fragment = '<cacti>'.strtr($node->asXML(),$replace).'</cacti>';
                import_xml_data($fragment,false,$profile);
                if (!db_fetch_cell_prepared("SELECT id FROM $table WHERE hash=?",[$hash])) throw new RuntimeException('Cacti failed to import '.$name);
            }
        }
        icct_nms_ssh_install_defaults($graphs);
    } finally {
        db_fetch_cell("SELECT RELEASE_LOCK('nms_ssh_catalogue')");
    }
}

function icct_nms_ssh_install_defaults(array $graphs): void
{
    global $config;
    $directory = $config['base_path'].'/resource/script_queries/icct_nms';
    if (!is_dir($directory) && !mkdir($directory,0755,true) && !is_dir($directory)) throw new RuntimeException('Cacti script query directory unavailable.');
    $path = $directory.'/ssh_health.xml';
    $xml = file_get_contents(__DIR__.'/../queries/ssh_health.xml');
    if (!$xml || is_link($path)) throw new RuntimeException('Invalid SSH query resource.');
    if (!is_file($path) || file_get_contents($path) !== $xml) {
        if (file_put_contents($path,$xml,LOCK_EX) !== strlen($xml)) throw new RuntimeException('Could not install the SSH query resource.');
    }
    $ids = $data = $bindings = [];
    foreach (icct_nms_ssh_health_metrics() as $metric=>[$label,$unit,$condition,$limit,$severity]) {
        $row = db_fetch_row_prepared('SELECT g.id,r.id AS metric_id,t.id AS data_id,t.hash AS data_hash FROM graph_templates g
            JOIN graph_templates_item i ON i.graph_template_id=g.id AND i.local_graph_id=0
            JOIN data_template_rrd r ON r.id=i.task_item_id AND r.local_data_id=0
            JOIN data_template t ON t.id=r.data_template_id
            WHERE g.hash=? AND r.data_source_name=? LIMIT 1',[$graphs[$metric],$metric]);
        if (!$row) throw new RuntimeException('Missing SSH graph binding: '.$metric);
        $bindings[$metric] = $row;
        $ids[] = (int)$row['id'];
        $data[] = $row['data_hash'];
        icct_nms_seed_graph_alarm_severities([
            'preset_key'=>hash('sha256','nms:ssh:alarm:v1:'.$metric),'source'=>'rrd',
            'template_id'=>(int)$row['id'],'metric_id'=>(int)$row['metric_id'],'parameter'=>$metric,
            'name'=>'SSH - NMS '.$label,'units'=>$unit,'scale'=>1,'oid'=>'','condition'=>$condition,
            'minimum'=>$condition==='below' ? $limit : null,'maximum'=>$condition==='above' ? $limit : null,
            'severity'=>$severity,'enabled'=>false,'email'=>false,'audio'=>false,'email_recipients'=>'',
            'description'=>'Draft threshold for the SSH health graph.',
            'corrective_action'=>'Check the device and compare with its normal operating range.',
        ]);
    }
    $resource = '<path_cacti>/resource/script_queries/icct_nms/ssh_health.xml';
    icct_backend_category_execute('UPDATE snmp_query SET xml_path=? WHERE hash=? AND xml_path<>?',[$resource,icct_nms_ssh_catalogue_id('query'),$resource]);
    $query = icct_nms_ssh_health_query();
    if (!$query) {
        $indexed = db_fetch_cell("SELECT id FROM data_input WHERE type_id=4 ORDER BY name='Get Script Data (Indexed)' DESC,id LIMIT 1");
        if (!$indexed) throw new RuntimeException('Cacti indexed script input is unavailable.');
        icct_backend_category_execute('INSERT INTO snmp_query(hash,name,description,xml_path,data_input_id) VALUES(?,?,?,?,?)',
            [icct_nms_ssh_catalogue_id('query'),'SSH - NMS Health Metrics','Read device SSH metrics from the collector cache.',
            $resource,$indexed]);
        $query = icct_nms_ssh_health_query();
    }
    foreach ($bindings as $metric=>$binding) {
        $args = [$query,$binding['id']];
        $sql = 'SELECT id FROM snmp_query_graph WHERE snmp_query_id=? AND graph_template_id=?';
        $mapping = db_fetch_cell_prepared($sql,$args);
        if (!$mapping) {
            icct_backend_category_execute('INSERT INTO snmp_query_graph(hash,name,snmp_query_id,graph_template_id) VALUES(?,?,?,?)',
                [icct_nms_ssh_catalogue_id('mapping:'.$metric),'SSH - NMS '.icct_nms_ssh_health_metrics()[$metric][0],...$args]);
            $mapping = db_fetch_cell_prepared($sql,$args);
        }
        if (!$mapping) throw new RuntimeException('Missing SSH query mapping: '.$metric);
        icct_backend_category_execute('INSERT IGNORE INTO snmp_query_graph_rrd(snmp_query_graph_id,data_template_id,data_template_rrd_id,snmp_field_name) VALUES(?,?,?,?)',
            [$mapping,$binding['data_id'],$binding['metric_id'],$metric]);
    }
    $hash = icct_nms_ssh_catalogue_id('device');
    $template = (int)db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?',[$hash]);
    if (!$template) {
        $template = (int)db_fetch_cell_prepared('SELECT h.host_template_id FROM host_template_graph h
            JOIN host_template_snmp_query q ON q.host_template_id=h.host_template_id WHERE q.snmp_query_id=? AND h.graph_template_id IN ('.
            implode(',', $ids).') GROUP BY h.host_template_id HAVING COUNT(DISTINCT h.graph_template_id)=? ORDER BY h.host_template_id LIMIT 1',[$query,count($ids)]);
    }
    if (!$template) {
        icct_backend_category_execute('INSERT INTO host_template(hash,name) VALUES(?,?)',[$hash,'SSH - NMS Device']);
        $template = (int)db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?',[$hash]);
    }
    if (!$template || !$query) throw new RuntimeException('SSH device defaults unavailable.');
    foreach ($ids as $graph) icct_backend_category_execute('INSERT IGNORE INTO host_template_graph(host_template_id,graph_template_id) VALUES(?,?)',[$template,$graph]);
    icct_backend_category_execute('INSERT IGNORE INTO host_template_snmp_query(host_template_id,snmp_query_id) VALUES(?,?)',[$template,$query]);
    $interfaces = icct_nms_install_ssh_interfaces($template, $query);
    $links = [
        'devices'=>[db_fetch_cell_prepared('SELECT hash FROM host_template WHERE id=?',[$template])],
        'data'=>$data, 'graphs'=>array_values($graphs),
        'queries'=>[db_fetch_cell_prepared('SELECT hash FROM snmp_query WHERE id=?',[$query]),
            db_fetch_cell_prepared('SELECT hash FROM snmp_query WHERE id=?',[$interfaces])],
    ];
    icct_backend_category_execute('INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
        ['ssh_health_templates',json_encode($links,JSON_THROW_ON_ERROR)]);
    // Preserve explicit selections and both password/key profiles across upgrades.
    foreach (['protocol_defaults'=>['ssh'], 'protocol_versions'=>['ssh.password','ssh.key']] as $key=>$paths) {
        foreach ($paths as $path) {
            $queryPath = '$.' . $path . '.template_links.queries';
            icct_backend_category_execute(
                'UPDATE plugin_icct_nms_meta SET meta_value=JSON_ARRAY_APPEND(meta_value,?,?),updated_at=NOW()
                 WHERE meta_key=? AND JSON_EXTRACT(meta_value,?)=JSON_ARRAY(?)',
                [$queryPath,$links['queries'][1],$key,$queryPath,$links['queries'][0]]);
            icct_backend_category_execute(
                'UPDATE plugin_icct_nms_meta SET meta_value=JSON_INSERT(meta_value,?,JSON_EXTRACT(?,?) ),updated_at=NOW()
                 WHERE meta_key=? AND JSON_TYPE(JSON_EXTRACT(meta_value,?))=? AND JSON_EXTRACT(meta_value,?) IS NULL',
                ['$.' . $path . '.template_links',json_encode($links,JSON_THROW_ON_ERROR),'$',$key,'$.' . $path,'OBJECT','$.' . $path . '.template_links']);
        }
    }
    foreach (db_fetch_assoc('SELECT d.host_id FROM plugin_icct_nms_ssh_devices d JOIN host h ON h.id=d.host_id WHERE d.monitoring=1') as $device) {
        if (icct_backend_protocol_enabled($device['host_id'],'ssh')) icct_nms_ssh_bind_query((int)$device['host_id']);
    }
}

function icct_nms_install_ssh_interfaces(int $template, int $health): int
{
    global $config;
    $resource = '<path_cacti>/resource/script_queries/icct_nms/ssh_interfaces.xml';
    $path = $config['base_path'].'/resource/script_queries/icct_nms/ssh_interfaces.xml';
    $xml = file_get_contents(__DIR__.'/../queries/ssh_interfaces.xml');
    if (!$xml || is_link($path) || is_link(dirname($path))) throw new RuntimeException('Invalid SSH interface query path.');
    if (!is_file($path) || file_get_contents($path) !== $xml) {
        if (file_put_contents($path,$xml,LOCK_EX) !== strlen($xml)) throw new RuntimeException('Could not install SSH interface XML.');
    }
    $query = icct_nms_ssh_interface_query();
    if (!$query) {
        $input = db_fetch_cell_prepared('SELECT q.data_input_id FROM snmp_query q JOIN data_input i ON i.id=q.data_input_id WHERE q.id=? AND i.type_id=?',
            [$health, DATA_INPUT_TYPE_SCRIPT_QUERY]);
        if (!$input) throw new RuntimeException('Cacti indexed script input missing.');
        icct_backend_category_execute('INSERT INTO snmp_query(hash,name,description,xml_path,data_input_id) VALUES(?,?,?,?,?)',
            [icct_nms_ssh_catalogue_id('interfaces'),'SSH - Interface Statistics','Linux interfaces from the current SSH poll.', $resource,$input]);
        $query = icct_nms_ssh_interface_query();
    }
    if (!$query) throw new RuntimeException('SSH interface query unavailable.');
    icct_backend_category_execute('INSERT IGNORE INTO host_template_snmp_query(host_template_id,snmp_query_id) VALUES(?,?)',[$template,$query]);
    return $query;
}
