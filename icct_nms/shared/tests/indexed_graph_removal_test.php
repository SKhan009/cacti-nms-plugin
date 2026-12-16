<?php
/** Verify device scope, permission-filtered IDs, non-destructive deletion and suppression. */
if (PHP_SAPI !== 'cli') exit(1);
function check($ok,$message) { if (!$ok) throw new RuntimeException($message); }
$rows = [37=>[16=>[71,72],17=>[74]],38=>[16=>[73],17=>[75]]];
$associations = [37=>[17],38=>[17]];
$meta = [];
$deleted = [];
$released = 0;
function db_fetch_assoc_prepared($sql,$args) {
    check(str_contains($sql,'host_id=? AND graph_template_id=?'),'Scoped graph selection');
    if ($args[1] === 16) check(str_contains($sql,'snmp_query_id>0'),'Indexed selection remains limited');
    return array_map(static fn($id)=>['id'=>$id],$GLOBALS['rows'][$args[0]][$args[1]] ?? []);
}
function db_fetch_cell_prepared($sql,$args) {
    if (str_contains($sql,'GET_LOCK')) return 1;
    if (str_contains($sql,'RELEASE_LOCK')) { $GLOBALS['released']++; return 1; }
    if (str_contains($sql,'FROM plugin_icct_nms_meta')) return isset($GLOBALS['meta'][$args[0]]) ? 1 : 0;
    if (str_contains($sql,'FROM host_graph')) return in_array($args[1],$GLOBALS['associations'][$args[0]] ?? [],true) ? 1 : 0;
    throw new RuntimeException('Unexpected SQL '.$sql);
}
function db_execute_prepared($sql,$args) {
    if (str_starts_with($sql,'INSERT INTO plugin_icct_nms_meta')) $GLOBALS['meta'][$args[0]]=$args[1];
    elseif (str_starts_with($sql,'DELETE FROM plugin_icct_nms_meta')) unset($GLOBALS['meta'][$args[0]]);
    else throw new RuntimeException('Unexpected SQL '.$sql);
    return true;
}
function api_delete_graphs(&$ids,$mode) {
    check($mode==='1','Must preserve all data sources and historical readings');
    $GLOBALS['deleted']=$ids;
    foreach ($GLOBALS['rows'][37] as &$group) $group=array_values(array_diff($group,$ids));
    unset($group);
}
function api_device_gt_remove($id,$template) {
    $GLOBALS['associations'][$id]=array_values(array_diff($GLOBALS['associations'][$id],[$template]));
}
require __DIR__.'/../../graphs/services/indexed_graph_removal.php';
$root=sys_get_temp_dir().'/icct-graph-remove-'.bin2hex(random_bytes(8));
mkdir($root.'/lib',0700,true);
foreach (['api_aggregate','api_data_source','api_graph','utility'] as $lib) file_put_contents($root.'/lib/'.$lib.'.php','<?php');
$config=['base_path'=>$root];
try {
    try { icct_nms_remove_indexed_graphs(37,16,[71]); throw new LogicException('Partial access accepted'); }
    catch (RuntimeException $e) { check(str_contains($e->getMessage(),'access'),'Expected permission failure'); }
    check(!$deleted && !$meta,'No mutation on denied removal');
    icct_nms_remove_indexed_graphs(37,16,[71,72,73]);
    check($deleted===[71,72] && $rows[38][16]===[73],'Only selected device indexed graphs removed');
    check(icct_nms_indexed_graph_is_suppressed(37,16) && !icct_nms_indexed_graph_is_suppressed(38,16),'Host-specific suppression');
    icct_nms_clear_indexed_graph_suppression(37,16);
    check(!icct_nms_indexed_graph_is_suppressed(37,16) && $released===2,'Re-add clears suppression and locks released');
    icct_nms_remove_indexed_graphs(37,17,[74,75],true);
    check($deleted===[74] && $rows[38][17]===[75],'Only inherited graph of selected host removed');
    check(!in_array(17,$associations[37],true) && in_array(17,$associations[38],true),'No shared template or other device modification');
    icct_nms_remove_indexed_graphs(37,17,[],true);
    check(icct_nms_indexed_graph_is_suppressed(37,17),'Removal also supports a preview without a generated graph');
    echo "PASS: indexed and inherited graph deletion scope, permission checks, history retention and re-add.\n";
} finally {
    foreach(glob($root.'/lib/*.php') as $f) unlink($f);
    rmdir($root.'/lib'); rmdir($root);
}
