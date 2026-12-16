<?php
/** Mock native APIs; check that single-instance removal cannot touch neighboring graphs. */
if (PHP_SAPI !== 'cli') exit(1);
function expect_single($ok,$message) { if (!$ok) throw new RuntimeException($message); }
$graphs=[
    71=>['id'=>71,'host_id'=>38,'graph_template_id'=>21,'snmp_query_id'=>7,'snmp_query_graph_id'=>9,'snmp_index'=>'1'],
    72=>['id'=>72,'host_id'=>38,'graph_template_id'=>21,'snmp_query_id'=>7,'snmp_query_graph_id'=>9,'snmp_index'=>'2'],
    73=>['id'=>73,'host_id'=>39,'graph_template_id'=>21,'snmp_query_id'=>7,'snmp_query_graph_id'=>9,'snmp_index'=>'1'],
];
$meta=[];
function db_fetch_row_prepared($sql,$args) {
    $row=$GLOBALS['graphs'][$args[0]]??[];
    return $row && $row['host_id']===$args[1] && $row['graph_template_id']===$args[2] ? $row : [];
}
function db_fetch_cell_prepared($sql,$args) {
    if (str_contains($sql,'GET_LOCK')||str_contains($sql,'RELEASE_LOCK')) return 1;
    if (str_contains($sql,'plugin_icct_nms_meta')) return isset($GLOBALS['meta'][$args[0]])?1:0;
    if (str_contains($sql,'FROM graph_local')) return db_fetch_row_prepared($sql,$args)?1:0;
    throw new RuntimeException('Unexpected SQL '.$sql);
}
function db_execute_prepared($sql,$args) {
    if (str_starts_with($sql,'INSERT')) $GLOBALS['meta'][$args[0]]=$args[1];
    elseif (str_starts_with($sql,'DELETE')) unset($GLOBALS['meta'][$args[0]]);
    else throw new RuntimeException('Unexpected SQL '.$sql);
    return true;
}
function api_delete_graphs(&$ids,$mode) {
    expect_single(count($ids)===1 && $mode==='1','Delete one graph, preserve data sources');
    unset($GLOBALS['graphs'][$ids[0]]);
}
require_once __DIR__.'/../../graphs/services/indexed_graph_removal.php';
$root=sys_get_temp_dir().'/icct-individual-graph-'.bin2hex(random_bytes(8));
mkdir($root.'/lib',0700,true);
foreach (['api_aggregate','api_data_source','api_graph','utility'] as $lib) file_put_contents($root.'/lib/'.$lib.'.php','<?php');
$config=['base_path'=>$root];
try {
    $denied=false;
    try { icct_nms_remove_graph_instance(38,21,71,[72]); } catch (RuntimeException $e) { $denied=true; }
    expect_single($denied && count($graphs)===3 && !$meta,'No action without graph permission');
    $denied=false;
    try { icct_nms_remove_graph_instance(38,21,73,[73]); } catch (InvalidArgumentException $e) { $denied=true; }
    expect_single($denied && count($graphs)===3 && !$meta,'No cross-device removal');
    icct_nms_remove_graph_instance(38,21,71,[71,72]);
    expect_single(array_keys($graphs)===[72,73],'Neighbor fan and other device retained');
    expect_single(icct_nms_instance_is_suppressed(38,21,7,9,'1') && !icct_nms_instance_is_suppressed(38,21,7,9,'2'),'Suppression applies to one index');
    icct_nms_clear_instance_suppression(38,21,7,9,'1');
    expect_single(!$meta,'Explicit creation clears only its exclusion');
    echo "PASS: independent graph deletion, ACL, device scope, data retention and restore.\n";
} finally {
    foreach(glob($root.'/lib/*.php') as $f) unlink($f);
    rmdir($root.'/lib'); rmdir($root);
}
