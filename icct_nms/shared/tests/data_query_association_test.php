<?php
/** Standalone regression test: no live devices or database. */
if (PHP_SAPI !== 'cli') exit(1);
function icct_backend_require_management($realm) {}
function icct_backend_require_device_access($id) {}
function icct_nms_id($id) { return (int)$id; }
function db_fetch_cell_prepared($sql,$args) { return $GLOBALS['associated']; }
function db_fetch_row_prepared($sql,$args) {
    return $args === [7] ? ['id'=>7,'type_id'=>3] : [];
}
function db_fetch_assoc_prepared($sql,$args) {
    if (!str_contains($sql,'di.type_id != 3')) throw new RuntimeException('Must filter by native input type');
    return [];
}
function api_device_dq_add($id,$qid,$method) { $GLOBALS['calls'][] = ['add',$id,$qid,$method]; }
function api_device_dq_change($id,$qid,$method) { $GLOBALS['calls'][] = ['change',$id,$qid,$method]; }
require __DIR__.'/../../graphs/services/data_query_service.php';
$root = sys_get_temp_dir().'/icct-query-test-'.bin2hex(random_bytes(8));
mkdir($root.'/lib',0700,true);
foreach (['api_device','data_query'] as $file) file_put_contents($root.'/lib/'.$file.'.php','<?php');
$config = ['base_path'=>$root];
$reindex_types = [0=>'None',1=>'Uptime',2=>'Index Count',3=>'Verify All'];
$input = ['action'=>'add_data_query','snmp_query_id'=>'7','reindex_method'=>'1'];
$calls = [];
try {
    $associated = false;
    icct_nms_save_data_query(37,['snmp_version'=>2],$input);
    $associated = true;
    icct_nms_save_data_query(37,['snmp_version'=>2],$input);
    if ($calls !== [['add',37,7,1],['change',37,7,1]]) throw new RuntimeException('Fresh and repeated add did not use expected native APIs.');
    $associated = false;
    foreach ([
        [['snmp_version'=>0],$input,'Enable SNMP'],
        [['snmp_version'=>2],array_replace($input,['snmp_query_id'=>'999']),'Choose an available data query'],
    ] as [$host,$request,$expected]) {
        try {
            icct_nms_save_data_query(37,$host,$request);
            throw new RuntimeException('Unexpected acceptance of invalid query.');
        } catch (InvalidArgumentException $error) {
            if (!str_contains($error->getMessage(),$expected)) throw $error;
        }
    }
    icct_nms_available_data_queries(37,['snmp_version'=>0]);
    echo "PASS: query association, stale association, missing query and disabled SNMP.\n";
} finally {
    foreach (['api_device','data_query'] as $file) unlink($root.'/lib/'.$file.'.php');
    rmdir($root.'/lib');
    rmdir($root);
}
