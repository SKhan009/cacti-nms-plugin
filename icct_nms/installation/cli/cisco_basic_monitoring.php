<?php
// Opt-in cleanup of one router. Use a Cacti database and RRD backup before --apply.
if (PHP_SAPI !== 'cli') exit(1);
$options = getopt('', ['host:', 'manifest:', 'apply']);
$address = $options['host'] ?? '';
$manifestFile = $options['manifest'] ?? (__DIR__ . '/cisco_basic_manifest.json');
$apply = array_key_exists('apply', $options);
try {
    if (!filter_var($address, FILTER_VALIDATE_IP) || !is_readable($manifestFile)) {
        throw new RuntimeException('Usage: --host=IP [--manifest=/path/Alarm_Presets.json] [--apply]. Manifest must be readable.');
    }
    $root = dirname(__DIR__, 4);
    require $root . '/include/cli_check.php';
    if ((int) ($config['poller_id'] ?? 1) > 1) throw new RuntimeException('Run on the main Cacti server.');
    require_once $root . '/lib/api_automation_tools.php';
    require_once $root . '/lib/data_query.php';
    require_once $root . '/lib/poller.php';
    require_once $root . '/lib/utility.php';
    require_once $root . '/lib/api_device.php';
    require_once $root . '/lib/api_graph.php';
    require_once $root . '/lib/api_data_source.php';
    require_once dirname(__DIR__, 2) . '/fcaps/services/type_alarm_defaults.php';
    $hosts = db_fetch_assoc_prepared("SELECT id,hostname,poller_id FROM host WHERE hostname=? AND deleted=''", [$address]);
    if (count($hosts) !== 1 || (int) $hosts[0]['poller_id'] > 1) throw new RuntimeException('Exactly one local-poller host is required.');
    $id = (int) $hosts[0]['id'];
    $manifest = json_decode(file_get_contents($manifestFile), true, 64, JSON_THROW_ON_ERROR);
    if (($manifest['device_name'] ?? '') !== 'Cisco Router - LNMS Core Reuse') throw new RuntimeException('Use the Core Reuse package manifest.');
    $prefix = 'Cisco Router - LNMS - ';
    $names = ['Device - Uptime','Device - Polling Time','Interface - Traffic (bytes/sec)','Interface - Errors/Discards','Interface - Status',
        $prefix.'Interface Administrative Status',$prefix.'Temperature',$prefix.'Temperature Status',$prefix.'Voltage',$prefix.'Voltage Status',$prefix.'Fan Status',$prefix.'Power Supply Status'];
    $health = [$prefix.'Temperature Status'=>'Temperature',$prefix.'Voltage Status'=>'Voltage',$prefix.'Fan Status'=>'Fan',$prefix.'Power Supply Status'=>'Power supply'];
    $rules = []; $ids = []; $presetLists = [];
    $meta = static fn($key) => db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]);
    $decode = static fn($value) => $value ? json_decode($value, true, 64, JSON_THROW_ON_ERROR) : [];
    $stored = $meta('fault_rules_'.$id);
    $original = $stored !== null && $stored !== false && $stored !== '' ? $decode($stored) : icct_nms_type_alarm_defaults($id, 'fault_rules');
    $existing = array_column($original, null, 'preset_key');
    foreach ($manifest['metrics'] as $metric) {
        $name = $metric['graph_name'];
        if (!in_array($name, $names, true)) continue;
        $rows = db_fetch_assoc_prepared('SELECT id,name FROM graph_templates WHERE hash=?', [$metric['graph_hash']]);
        if (count($rows)!==1 || $rows[0]['name']!==$name) throw new RuntimeException('Missing verified template: '.$name);
        $graphId = (int)$rows[0]['id']; $ids[$name] = $graphId;
        if (!isset($presetLists[$graphId])) $presetLists[$graphId] = array_column($decode($meta('graph_fault_presets_'.$graphId)), null, 'preset_key');
        foreach ($metric['rules'] as $candidate) {
            $label = '';
            if ($name === 'Interface - Errors/Discards') {
                $labels = ['errors_in'=>'Inbound interface errors','errors_out'=>'Outbound interface errors','discards_in'=>'Inbound packet discards','discards_out'=>'Outbound packet discards'];
                $label = $labels[$metric['data_source_name']] ?? '';
            } elseif ($name === 'Interface - Status' && $candidate['condition']==='equals' && (int)$candidate['maximum']===2) {
                $label = 'Interface link down';
            } elseif (isset($health[$name]) && $candidate['condition']==='equals') {
                $states = [3=>'critical',4=>'shutdown',6=>'failure'];
                $code = (int)$candidate['maximum'];
                if (isset($states[$code])) $label = $health[$name].' '.$states[$code];
            }
            if ($label === '') continue;
            $key = $candidate['preset_key'];
            $metricId = (int)db_fetch_cell_prepared('SELECT id FROM data_template_rrd WHERE hash=? AND local_data_id=0', [$metric['metric_hash']]);
            if (!$metricId) throw new RuntimeException('Missing data source: '.$label);
            $rule = $existing[$key] ?? $presetLists[$graphId][$key] ?? array_merge($candidate, ['template_id'=>$graphId, 'metric_id'=>$metricId]);
            if ((int)$rule['template_id'] !== $graphId || (int)$rule['metric_id'] !== $metricId) throw new RuntimeException('Wrong preset binding: '.$label);
            $rule['name'] = $label;
            $rules[$key] = $rule;
        }
    }
    if (count($ids)!==count($names) || count($rules)!==17) throw new RuntimeException('Expected 12 graph templates and 17 installed basic presets; no changes made.');
    $requiredQueries = array_merge([['hash'=>$manifest['core_query_hash'],'name'=>$manifest['core_query_name']]], $manifest['queries']);
    $addQueries = [];
    foreach ($requiredQueries as $query) {
        $queryRows = db_fetch_assoc_prepared('SELECT id,name FROM snmp_query WHERE hash=?', [$query['hash']]);
        if (count($queryRows)!==1 || $queryRows[0]['name']!==$query['name']) throw new RuntimeException('Missing query: '.$query['name']);
        $qid = (int)$queryRows[0]['id'];
        if (!(int)db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_query WHERE host_id=? AND snmp_query_id=?', [$id,$qid])) $addQueries[$qid]=$query['name'];
    }
    $profile = ['graph_ids'=>array_values($ids),'preset_keys'=>array_keys($rules)];
    // Keep manually authored rules on retained graphs and non-graph protocols.
    $saved = array_values(array_filter($original, static fn($r) => ($r['source'] ?? 'rrd') !== 'rrd' ||
        (empty($r['preset_key']) && in_array((int)($r['template_id'] ?? 0), $profile['graph_ids'], true))));
    $saved = array_merge($saved, array_values($rules));
    $isUnwanted = static fn($row) => !in_array((int)$row['graph_template_id'], $profile['graph_ids'], true) &&
        (strpos($row['name'], 'Cisco Router - LNMS - ')===0 || strpos($row['name'], 'Cisco - ')===0 || strpos($row['name'], 'Interface - ')===0);
    $graphs = array_values(array_filter(db_fetch_assoc_prepared('SELECT gl.id,gl.graph_template_id,gt.name FROM graph_local gl JOIN graph_templates gt ON gt.id=gl.graph_template_id WHERE gl.host_id=?', [$id]), $isUnwanted));
    $links = array_values(array_filter(db_fetch_assoc_prepared('SELECT hg.graph_template_id,gt.name FROM host_graph hg JOIN graph_templates gt ON gt.id=hg.graph_template_id WHERE hg.host_id=?', [$id]), $isUnwanted));
    $queryLinks = db_fetch_assoc_prepared("SELECT sq.id,sq.name FROM host_snmp_query h JOIN snmp_query sq ON sq.id=h.snmp_query_id WHERE h.host_id=? AND sq.name IN ('Cisco - BGP peer status','Cisco - HSRP State','Cisco Router - LNMS - Interface Statistics')", [$id]);
    $graphIds = array_map('intval', array_column($graphs,'id'));
    echo "Device #$id ($address)\nKeep 12 basic graph templates, 17 generated presets (plus retained custom/basic and passive rules).\n";
    foreach ($graphs as $graph) echo 'Remove graph #'.$graph['id'].' '.$graph['name'].PHP_EOL;
    foreach ($links as $link) echo 'Detach graph template: '.$link['name'].PHP_EOL;
    foreach ($queryLinks as $link) echo 'Detach query: '.$link['name'].PHP_EOL;
    foreach ($addQueries as $qid=>$name) echo 'Associate query: '.$name.PHP_EOL;
    echo 'Saved rules before: '.count($original).'; after: '.count($saved).PHP_EOL;
    if (!$apply) { echo "Preview only. Rerun with --apply to permanently remove the listed graphs and unshared data sources.\n"; exit(0); }
    // Never delete shared template definitions. Cacti removes graphs and unshared data sources through its native API.
    foreach ($links as $link) api_device_gt_remove($id, (int)$link['graph_template_id']);
    foreach ($queryLinks as $link) api_device_dq_remove($id, (int)$link['id']);
    foreach ($addQueries as $qid=>$name) api_device_dq_add($id, (int)$qid, 1);
    if ($graphIds) api_delete_graphs($graphIds, '2');
    foreach (['fault_basic_profile_'.$id=>$profile,'fault_rules_'.$id=>$saved] as $key=>$value) {
        if (!db_execute_prepared('INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()', [$key,json_encode($value,JSON_THROW_ON_ERROR)])) throw new RuntimeException('Metadata write failed: '.$key);
    }
    echo "Basic router monitoring applied. Shared templates and other hosts were not deleted. Existing retained graphs are unchanged; create missing basic graph instances in Cacti.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: '.$e->getMessage().PHP_EOL);
    exit(1);
}
