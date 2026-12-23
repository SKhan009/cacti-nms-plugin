<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../../inventory/discovery/services/ssh_graph_sync.php';
const AUTOMATION_RULE_TYPE_GRAPH_MATCH=1;
$enabled=true; $automatic='on'; $created=[]; $links=[]; $pushed=[]; $subset=false;
function icct_backend_protocol_enabled($id,$p){return $GLOBALS['enabled'] && $p==='ssh';}
function read_config_option($key){return $GLOBALS['automatic'];}
function db_fetch_row_prepared($sql,$args){return ['id'=>$args[0],'enabled'=>$args[0]===7?'':'on'];}
function get_matching_hosts($rule,$type,$filter){return $rule['id']===8 && $filter==='h.id=45' ? [['host_id'=>45]] : [];}
function db_fetch_assoc_prepared($sql,$args){
    if (str_contains($sql,'HAVING MIN')) return [];
    if (str_contains($sql,'DISTINCT r.data_template_id')) return [['data_template_id'=>9]];
    if (array_shift($args)!==45 || count(array_unique($args))!==3) throw new Exception('Wrong catalogue');
    return array_map(fn($id)=>['id'=>$id,'assigned'=>$GLOBALS['subset'] && $id===41 ? $id:null],[41,42,43]);
}
function db_fetch_cell_prepared($sql,$args){
    if (str_contains($sql,'meta_value') || str_contains($sql,'xml_path')) return null;
    if (str_contains($sql,'r.data_template_id')) return 9;
    if (str_contains($sql,'data_source_profiles')) return 4;
    if (str_contains($sql,'LOCK(')) return 1;
    return $GLOBALS['created'][$args[1]] ?? null;
}
function icct_nms_indexed_graph_is_suppressed($id,$template){return false;}
function icct_backend_category_execute($sql,$args){$GLOBALS['links'][$args[1]]=true;}
function create_complete_graph_from_template($template,$id,$query,&$suggested){
    if ($suggested[$template]['data_template'][9]['data_source_profile_id'] !== 4) throw new Exception('Profile');
    if ($query || $id!==45 || isset($GLOBALS['created'][$template])) throw new Exception('Unexpected graph');
    $GLOBALS['created'][$template]=$template+100;
    return ['local_graph_id'=>$template+100,'local_data_id'=>[$template+200]];
}
function push_out_host($id,$source){$GLOBALS['pushed'][]=$source;}
function checkSync($condition){if (!$condition) throw new Exception('Unexpected SSH automation selection');}
icct_nms_sync_ssh_graphs(45,['graph_rule_ids'=>[7,9]]);
$enabled=false;icct_nms_sync_ssh_graphs(45,[]);
$enabled=true;$automatic='';icct_nms_sync_ssh_graphs(45,[]);
checkSync(!$links);
$automatic='on';$subset=true;
icct_nms_sync_ssh_graphs(45,['graph_rule_ids'=>[7,8]]);
checkSync(array_keys($links)===[41]);
$subset=false;icct_nms_sync_ssh_graphs(45,[]);icct_nms_sync_ssh_graphs(45,[]);
checkSync($pushed===[241,242,243]);
echo "PASS: SSH native rule matches, template subsets, disabled automation, poller propagation and replay.\n";
