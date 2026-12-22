<?php
require_once __DIR__ . '/../../ports/services/backend/ports.php';
require_once __DIR__ . '/../../ports/services/port_monitoring_service.php';
require_once __DIR__ . '/../../dashboard/topology/services/topology_link_service.php';

function assertQueryPort($ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function queryPortSample($field, $raw) {
    return icct_nms_port_rrd_sample(['data_source_names'=>['other','ds'],
        'values'=>[[],[600=>1,900=>$raw,1200=>2]]], 'ds', $field, 930, 300);
}
assertQueryPort(queryPortSample('ifHCInOctets',12.5) === ['value'=>100.0,'time'=>900], 'Incorrect octet conversion');
assertQueryPort(queryPortSample('ifOutDiscards',0)['value'] === 0.0, 'Zero is a valid rate');
assertQueryPort(queryPortSample('ifInErrors',0.2)['value'] === 0.2, 'Counter rate changed');
foreach (['U',null,NAN,INF,-1,0,1.02,8] as $bad) {
    assertQueryPort(queryPortSample('ifOperStatus',$bad) === null, 'Invalid status or fallback to previous sample');
}
assertQueryPort(queryPortSample('ifAdminStatus',4) === null, 'Invalid admin enumeration');
foreach ([[600=>1],[1200=>1],[300=>1,900=>1]] as $series) {
    assertQueryPort(icct_nms_port_rrd_sample(['data_source_names'=>['ds'],'values'=>[$series]],
        'ds','ifOperStatus',930,300) === null, 'Stale, future or consolidated sample');
}
assertQueryPort(icct_nms_port_graph_metrics([['if_name'=>'other','if_descr'=>'other']], 'Gi0/2',930,300) === [],
    'A reused interface index cannot inherit a different name');
$port = ['index'=>2,'name'=>'Gi0/2','oper'=>1,'admin'=>1,'last_reported'=>['admin'=>1,'oper'=>1]];
$rule = ['oper_severity'=>'Major','admin_severity'=>'Minor','alarm'=>true,'name'=>'Gi0/2'];
foreach ([[1,1,900,'Normal','Up'],[1,2,900,'Major','Down'],[2,2,900,'Minor','Disabled'],
    // Administrative DOWN raises the configured alarm. Conflicting link evidence stays unknown in topology.
    [2,1,900,'Minor','Unknown'],[1,null,null,'Unknown','Unknown'],[1,2,600,'Unknown','Unknown']] as [$admin,$oper,$time,$severity,$link]) {
    $metrics = ['ifAdminStatus'=>['value'=>$admin,'time'=>900], 'ifOperStatus'=>['value'=>$oper,'time'=>$time]];
    $p = icct_nms_apply_port_graphs($port,$metrics,true,930);
    assertQueryPort(icct_nms_port_fault_state($p,$rule,$p['fresh']) === $severity,'Graph alarm state');
    if (!$p['fresh']) assertQueryPort($p['display_state']['tone']==='unknown', 'Stale green indicator');
    $cache = [1=>['available'=>false]];
    $edge = ['source'=>1,'source_port'=>'Gi0/2','source_ifindex'=>2,'target'=>2];
    $devices = [1=>['ports'=>['items'=>[$p]]]];
    assertQueryPort(icct_nms_link_endpoints($edge,$cache,[],$devices)[0]['status']===$link,'Topology state');
    foreach ([['source_manual'=>true],['source_identity'=>'changed']] as $guard) {
        assertQueryPort(!isset(icct_nms_link_endpoints($edge+$guard,$cache,[],$devices)[0]['status']), 'Manual or replaced port inherited state');
    }
}
echo "PASS: indexed RRD samples, gaps, status alignment, port alarms and topology.\n";
