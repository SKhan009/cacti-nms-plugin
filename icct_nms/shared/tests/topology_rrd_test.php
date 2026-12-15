<?php
require_once __DIR__ . '/../../dashboard/topology/services/topology_rrd_service.php';
function checkTraffic($ok,$message) { if (!$ok) throw new RuntimeException($message); }
$rows = [
    ['local_data_id'=>292,'snmp_index'=>'2','if_name'=>'Gi0/2','if_descr'=>'uplink'],
    ['local_data_id'=>293,'snmp_index'=>'5','if_name'=>'Gi0/5','if_descr'=>'uplink'],
];
checkTraffic(icct_nms_traffic_candidates($rows, 0, 'Gi0/5') === [$rows[1]], 'Remote port by unique name');
checkTraffic(icct_nms_traffic_candidates($rows, 2, 'ifIndex 2') === [$rows[0]], 'Local by index');
checkTraffic(!icct_nms_traffic_candidates($rows, 2, 'Gi0/5'), 'Conflicting mapping');
checkTraffic(!icct_nms_traffic_candidates($rows, 0, 'uplink'), 'Ambiguous description');
checkTraffic(!icct_nms_traffic_candidates($rows, 0, ''), 'Unmapped port');
$fetch = ['data_source_names'=>['traffic_out','traffic_in'],
    'values'=>[[300=>22,600=>0,900=>'U'],[300=>12,600=>10.5,900=>'U']]];
$s = icct_nms_traffic_sample($fetch, 602, 300);
checkTraffic($s['out_bps'] === 0.0 && $s['in_bps'] === 84.0 && $s['sample_started']===300,'Convert octets once, preserve zero and direction');
checkTraffic(icct_nms_traffic_sample($fetch, 902, 300)===null,'Unknown latest bucket');
$previous = icct_nms_previous_traffic_sample($fetch, 902, 300);
checkTraffic($previous['measurement_state'] === 'previous' && $previous['sample_ended'] === 600 &&
    $previous['out_bps'] === 0.0, 'Label prior complete sample during rollover');
checkTraffic(icct_nms_previous_traffic_sample($fetch, 1200, 300) === null, 'Never carry over multiple missed polls');
$partial = $fetch;
$partial['values'][0][900] = 14;
checkTraffic(icct_nms_previous_traffic_sample($partial, 902, 300) === null, 'Partial data is a gap');
foreach (['U',NAN,-1,INF] as $bad) {
    $fetch['values'][0][600]=$bad;
    checkTraffic(icct_nms_traffic_sample($fetch,602,300)===null,'Invalid rate');
}
$fetch['values']=[[600=>12],[300=>15]];
checkTraffic(icct_nms_traffic_sample($fetch,602,300)===null,'Do not mix timestamps');
$fetch['values']=[[600=>12],[600=>15]];
checkTraffic(icct_nms_traffic_sample($fetch,1201,300)===null,'Expired sample');
$empty=['available'=>false];
checkTraffic(icct_nms_graph_bandwidth(['source_manual'=>true],'source',$empty)===$empty,'Manual text cannot identify a graph');
checkTraffic(icct_nms_graph_bandwidth(['source_identity'=>'old'],'source',$empty)===$empty,'Replaced port cannot inherit graph');
echo "PASS: interface selection, AVERAGE rates, timestamps, stale data, manual and changed ports.\n";

// Verify native RRD selection is scoped to the permitted graph and does not change port health.
function icct_nms_device_graphs($id) { return $GLOBALS['visibleGraphs']; }
function db_fetch_assoc_prepared($sql, $args) {
    checkTraffic($args === [101] && str_contains($sql,'gl.id IN (436)') &&
        str_contains($sql,'d.host_id=gl.host_id'), 'Graph visibility and host scope');
    return [['snmp_index'=>'5','graph_id'=>'436','local_data_id'=>'293','if_name'=>'Gi0/5',
        'if_descr'=>'uplink','high_speed'=>1000,'speed'=>1000000000]];
}
function read_config_option($name,$force=false) { return 300; }
function db_fetch_cell_prepared($sql,$args) { return 300; }
function icct_nms_display_time($value) { return $value; }
function rrdtool_function_fetch($id,$start,$end,$resolution,$unknown,$rra,$cf) {
    checkTraffic($id===293 && $resolution===300 && $unknown && $cf==='AVERAGE','Wrong native fetch');
    return ['data_source_names'=>['traffic_in','traffic_out'],
        'values'=>[[$end-60=>12],[$end-60=>$GLOBALS['testOut']]]];
}
$dir=sys_get_temp_dir().'/lnms-rrd-'.bin2hex(random_bytes(6));
mkdir($dir.'/lib',0700,true);
file_put_contents($dir.'/lib/rrd.php','<?php');
$config=['base_path'=>$dir,'poller_id'=>1];
$link=['source'=>101,'source_port'=>'Gi0/5','source_ifindex'=>5];
$visibleGraphs=[['local_graph_id'=>436]];
$testOut=34;
try {
    $value=icct_nms_graph_bandwidth($link,'source',$empty);
    checkTraffic($value['available'] && $value['in_bps']===96.0 && $value['out_bps']===272.0 &&
        $value['status']==='Unknown' && $value['capacity_bps']==1000000000,'RRD without a discovery snapshot');
    $fallback=['available'=>true,'port'=>'Gi0/5','measurement_state'=>'valid','in_bps'=>4.0,'out_bps'=>6.0,'status'=>'Down'];
    $value=icct_nms_graph_bandwidth($link,'source',$fallback);
    checkTraffic($value['status']==='Down' && $value['in_bps']===96.0,'RRD must preserve port state');
    $testOut='U';
    $GLOBALS['icct_nms_rrd_fetches']=[];
    $gap=icct_nms_graph_bandwidth($link,'source',$fallback);
    checkTraffic($gap['measurement_state']==='waiting_for_graph' && $gap['in_bps']===null &&
        $gap['out_bps']===null && $gap['status']==='Down','Missing RRD sample must not show discovery traffic');
    $visibleGraphs=[];
    checkTraffic(!icct_nms_graph_bandwidth($link,'source',$empty)['available'],'Hidden graphs must not leak readings');
} finally {
    unlink($dir.'/lib/rrd.php');rmdir($dir.'/lib');rmdir($dir);
}
echo "PASS: graph authorization, snapshot independence, health preservation and missing samples.\n";
