<?php
require_once __DIR__.'/../../dashboard/topology/services/topology_view_service.php';
require_once __DIR__.'/../../dashboard/widgets/services/lnms_service.php';
require_once __DIR__.'/../../dashboard/widgets/services/dashboard_service.php';

function checkLnms($ok, $message) {
    if (!$ok) throw new RuntimeException($message);
}
function icct_backend_require_management($realm) {}
function icct_backend_require_device_access($id) {}
function icct_backend_current_user_id() { return 1; }
function icct_backend_topology_integer($value, $min, $max, $label) { return (int)$value; }
function db_fetch_cell_prepared($sql,$args) {
    return str_contains($sql,'meta_value') ? ($GLOBALS['meta'][$args[0]] ?? '') : 1;
}
function icct_backend_category_execute($sql,$args) { $GLOBALS['meta'][$args[0]]=$args[1]; }
$profile = array_key_first(icct_nms_connections());
$input = ['source'=>4,'target'=>2,'profile'=>$profile,'source_ifindex'=>'manual','source_label'=>'Eth 1/2',
    'target_ifindex'=>'manual','target_label'=>'Gi0/1'];
icct_nms_connection_save($input);
$links=icct_nms_manual_links();
$edge=reset($links);
checkLnms($edge['source_manual'] && $edge['source_port']==='Eth 1/2','Manual label lost');
$cache=[];
$readings=icct_nms_link_endpoints($edge,$cache,[]);
checkLnms(!$cache && !$readings[0]['available'] && icct_nms_link_health($readings)==='Unknown','Manual labels must never trigger collection');
foreach (['',str_repeat('a',129),"bad\nport",'Eth 1/2'] as $name) {
    try {
        icct_nms_connection_save(['source_label'=>$name]+$input);
        throw new RuntimeException('Invalid or duplicate manual entry accepted');
    } catch (InvalidArgumentException $expected) {}
}
try {
    icct_nms_save_connection(['action'=>'delete_connection','connection_id'=>$profile]);
    throw new RuntimeException('In-use preset deleted');
} catch (InvalidArgumentException $expected) { checkLnms(str_contains($expected->getMessage(),'in use'),'Unexpected preset error'); }
foreach ([['Up','Up','Up'],['Up',null,'Unknown'],[null,'Down','Down'],['Disabled','Up','Disabled']] as [$a,$b,$result]) {
    checkLnms(icct_nms_link_health([['status'=>$a],['status'=>$b]])===$result,'Incorrect health');
}
checkLnms(icct_nms_lnms_availability(['Up','Down'])==='Degraded','Mixed link health');
checkLnms(icct_nms_lnms_availability([])===null,'No physical evidence');
$nodes=[['id'=>1,'status'=>'Online'],['id'=>2,'status'=>'Online']];
$hosts=[['id'=>4,'poller_id'=>1],['id'=>2,'poller_id'=>2]];
$lines=icct_nms_lnms_links($nodes,$hosts,[$edge+['status'=>'Down','dash'=>'9 5']]);
checkLnms($lines[0]['status']==='Up' && $lines[1]['status']==='Down' && $lines[1]['dash']==='9 5','Collector and physical link must remain separate');
foreach ([4,5,30,3600,3601] as $s) {
    $valid=$s>=5 && $s<=3600;
    try {
        $p=icct_nms_dashboard_validate(['refresh_seconds'=>$s,'selected'=>0,'dashboards'=>[['widgets'=>['topology']]]]);
        checkLnms($valid && $p['refresh_seconds']===$s,'Unexpected interval accepted');
    } catch (InvalidArgumentException $e) { checkLnms(!$valid,'Valid interval rejected'); }
}
echo "PASS: manual ports, presets, link health, LNMS availability and refresh limits.\n";
