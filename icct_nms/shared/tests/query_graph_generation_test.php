<?php
/** Standalone regression test with mocked Cacti core APIs; never contacts a device or DB. */
if (PHP_SAPI !== 'cli') exit(1);
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function icct_backend_require_management($realm) { check($realm === 3, 'Management required'); }
function icct_backend_require_device_access($id) { check($id === 35, 'Device access required'); }
function icct_backend_protocol_enabled($id, $protocol) { return $GLOBALS['snmpEnabled']; }
function icct_nms_id($id) { return (int) $id; }
function db_fetch_assoc_prepared($sql, $args) {
    if (str_contains($sql, 'FROM snmp_query_graph sqg')) return [
        ['id'=>10,'graph_template_id'=>50,'name'=>'Errors'],
        ['id'=>11,'graph_template_id'=>51,'name'=>'Temperature'],
    ];
    if (str_contains($sql, 'FROM host_snmp_cache')) return [
        ['snmp_index'=>'1','label'=>'Port 1'], ['snmp_index'=>'9.2','label'=>'Indexed sensor']
    ];
    if (str_contains($sql, 'gt.hash AS graph_hash')) return $GLOBALS['presetRows'] ?? [];
    if (str_contains($sql, 'FROM graph_local gl LEFT JOIN')) return [];
    if (str_contains($sql, 'JOIN data_template_rrd origin')) {
        return $args[0] === 100 ? [['graph_id'=>101,'local_data_id'=>201]] : [];
    }
    throw new RuntimeException('Unexpected query: '.$sql);
}
function db_fetch_cell_prepared($sql, $args) {
    if (str_contains($sql, 'FROM plugin_icct_nms_meta')) return $GLOBALS['presetExists'] ?? 0;
    if (str_contains($sql, 'GET_LOCK')) return $GLOBALS['lockAvailable'] ? 1 : 0;
    if (str_contains($sql, 'RELEASE_LOCK')) { $GLOBALS['released']++; return 1; }
    if (str_contains($sql, 'FROM host_snmp_query')) return $args === [35,7] ? 1 : 0;
    if (str_contains($sql, 'SELECT di.type_id')) return 3;
    if (str_contains($sql, 'SELECT id FROM graph_local')) return $GLOBALS['graphs'][implode(':',$args)] ?? 0;
    if (str_contains($sql, 'dtr.local_data_id>0')) return $GLOBALS['graphBound'] ?? 1;
    throw new RuntimeException('Unexpected query: '.$sql);
}
function db_execute_prepared($sql,$args) { $GLOBALS['presetInsert'] = $args; return true; }
function get_best_data_query_index_type($id, $qid) { return 'ifIndex'; }
function test_data_sources($tpl, $host, $query, $index) {
    check(in_array(realpath($GLOBALS['fakeRoot'].'/lib/api_automation_tools.php'), get_included_files(), true), 'Native helper library loaded before source validation');
    return $GLOBALS['dataValid'];
}
function create_complete_graph_from_template($tpl, $host, $query, &$suggested) {
    check($query['snmp_index_on'] === 'ifIndex', 'Native index field');
    check($query['snmp_query_id'] === 7 && $host === 35, 'Native query ownership');
    $id = 100 + count($GLOBALS['graphs']) + 1;
    $GLOBALS['graphs'][implode(':',[$host,$query['snmp_query_id'],$query['snmp_query_graph_id'],$query['snmp_index']])] = $id;
    $GLOBALS['created'][] = [$tpl,$query['snmp_index']];
    return ['local_graph_id'=>$id, 'local_data_id'=>[$id+1000]];
}
function push_out_host($id, $dataId) { $GLOBALS['pushed'][] = [$id,$dataId]; }
function cacti_log(...$args) {}
function rejected($fn) {
    try { $fn(); } catch (InvalidArgumentException | RuntimeException $e) { return; }
    throw new RuntimeException('Expected request to be rejected');
}
$graphs = $created = $pushed = [];
$released = 0;
$lockAvailable = $dataValid = $snmpEnabled = true;
$fakeRoot = sys_get_temp_dir() . '/icct-query-test-' . bin2hex(random_bytes(8));
mkdir($fakeRoot . '/lib', 0700, true);
foreach (['api_automation','api_automation_tools','snmp','api_data_source','api_graph','template','poller','utility','data_query'] as $file)
    file_put_contents($fakeRoot.'/lib/'.$file.'.php', '<?php');
$config = ['base_path'=>$fakeRoot];
try {
    require __DIR__.'/../../graphs/services/data_query_service.php';
    require __DIR__.'/../../fcaps/services/graph_alarm_binding.php';
    $host = ['id'=>35,'disabled'=>'','snmp_version'=>2];
    $post = ['snmp_query_id'=>'7','query_graph_type_ids'=>['10','11'],'query_indexes'=>['1','9.2']];
    $msg = icct_nms_generate_query_graphs(35,$host,$post);
    check(count($created)===4 && count($pushed)===4 && str_contains($msg,'4 graphs created'), 'Create all selected native graph/index pairs');
    $msg=icct_nms_generate_query_graphs(35,$host,$post);
    check(count($created)===4 && str_contains($msg,'4 already existed'), 'Repeat must not duplicate graphs');
    rejected(fn()=>icct_nms_generate_query_graphs(35,$host,array_replace($post,['query_graph_type_ids'=>['99']])));
    rejected(fn()=>icct_nms_generate_query_graphs(35,$host,array_replace($post,['query_indexes'=>['2']])));
    rejected(fn()=>icct_nms_generate_query_graphs(35,$host,array_replace($post,['snmp_query_id'=>'8'])));
    rejected(fn()=>icct_nms_generate_query_graphs(35,$host,array_replace($post,['query_indexes'=>array_fill(0,51,'1')])));
    $snmpEnabled=false;
    rejected(fn()=>icct_nms_generate_query_graphs(35,$host,$post));
    $snmpEnabled=true;
    $lockAvailable=false;
    rejected(fn()=>icct_nms_generate_query_graphs(35,$host,$post));
    $lockAvailable=true;
    $graphs=[];
    $dataValid=false;
    $msg=icct_nms_generate_query_graphs(35,$host,$post);
    check(str_contains($msg,'4 not completed') && str_contains($msg,'Index 1: Cacti rejected the data source') && !$graphs && $released===3,'Native source test failures reported per index, lock released');
    $r = [
        ['enabled'=>true,'source'=>'rrd','name'=>'Inbound interface errors','template_id'=>50,'metric_id'=>100],
        ['enabled'=>true,'source'=>'rrd','name'=>'Temperature critical','template_id'=>51,'metric_id'=>101],
        ['enabled'=>false,'source'=>'rrd','name'=>'Disabled','template_id'=>51,'metric_id'=>101],
    ];
    $state=icct_nms_fault_graph_readiness(35,$r,[]);
    check($state['missing']===['Temperature critical'] && $state['awaiting']===1 && $state['active']===0,'Missing graph separated from waiting for RRD');
    $state=icct_nms_fault_graph_readiness(35,$r,[['rule'=>0,'graph_id'=>101,'value'=>0,'sample_time'=>123]]);
    check($state['active']===1 && $state['awaiting']===0,'Zero is a valid RRD reading');
    $graphs = $created = $pushed = [];
    $dataValid = true;
    $msg = icct_nms_add_indexed_graph_template(35, $host, [
        ['id'=>10,'snmp_query_id'=>7], ['id'=>11,'snmp_query_id'=>7]
    ]);
    check(count($created)===2 && count($pushed)===2 && str_contains($msg,'2 graphs created'),
        'Step 4 Add Graph uses all discovered indexes, one native option per query');
    $msg = icct_nms_add_indexed_graph_template(35, $host, [['id'=>10,'snmp_query_id'=>7]]);
    check(count($created)===2 && str_contains($msg,'2 already existed'), 'Step 4 repeated add is safe');
    $manifest = json_decode(file_get_contents(__DIR__.'/../../fcaps/services/query_graph_presets.json'), true, 64, JSON_THROW_ON_ERROR);
    $metric = current(array_filter($manifest, static fn($m) => $m['data_source_name'] === 'errors_in'));
    $presetRows = [['graph_hash'=>$metric['graph_hash'],'metric_hash'=>$metric['metric_hash'],'metric_id'=>123,'data_source_name'=>'errors_in']];
    check(icct_nms_seed_query_graph_presets(50)===1, 'Seed a known missing preset');
    $seed = json_decode($presetInsert[1], true, 64, JSON_THROW_ON_ERROR)[0];
    check($seed['maximum']===0 && $seed['condition']==='above' && !$seed['enabled'] && $seed['metric_id']===123, 'Actual error rate threshold, draft only, native metric');
    $presetExists=1;
    check(icct_nms_seed_query_graph_presets(50)===0, 'Preserve administrator preset list');
    $presetExists=0;
    $presetRows[0]['metric_hash']='unrecognized';
    check(icct_nms_seed_query_graph_presets(50)===1, 'Unknown metric gets a disabled configuration draft');
    $draft = json_decode($presetInsert[1], true, 64, JSON_THROW_ON_ERROR)[0];
    check(!$draft['enabled'] && $draft['minimum'] === null && $draft['maximum'] === null, 'No inferred numerical threshold');
    $broadcast = current(array_filter($manifest, static fn($m) => $m['graph_hash']==='ed3f434a9ebd2f23ab9bc173d608b3d7'));
    $presetRows = [['graph_hash'=>$broadcast['graph_hash'],'metric_hash'=>$broadcast['metric_hash'],'metric_id'=>321,'data_source_name'=>$broadcast['data_source_name']]];
    $rules = icct_nms_query_graph_preset_candidates(52);
    check(count($rules)===1 && $rules[0]['maximum']===null && !$rules[0]['enabled'] && $rules[0]['metric_id']===321,
        'Broadcast draft is bound to native metric, disabled until an approved threshold is entered');
    $graphBound=0;
    $summary=null;
    $before=count($created);
    $msg=icct_nms_generate_query_graphs(35,$host,[
        'snmp_query_id'=>'7','query_graph_type_ids'=>['10'],'query_indexes'=>['1','9.2']
    ],$summary);
    check($summary['incomplete']===2 && $summary['failed']===2 && count($created)===$before &&
        str_contains($msg,'no bound data source'), 'Incomplete graph verification must not duplicate or delete graph records');
    echo "Native indexed graph, preset and RRD alarm binding tests passed.\n";
} finally {
    foreach(glob($fakeRoot.'/lib/*.php') as $f) unlink($f);
    rmdir($fakeRoot.'/lib'); rmdir($fakeRoot);
}
