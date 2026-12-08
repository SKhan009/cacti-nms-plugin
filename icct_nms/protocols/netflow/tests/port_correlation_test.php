<?php
require __DIR__.'/../services/netflow_detection.php';
function verifyPort($ok, $why) { if (!$ok) throw new RuntimeException($why); }
$port=['index'=>2,'name'=>'eth0','measurement_state'=>'valid','high_speed_mbps'=>100,'in_bps'=>90000000,'out_bps'=>1000000,'sample_started'=>100,'sample_ended'=>200];
verifyPort(icct_nms_netflow_port_utilization($port)===90.0,'Directional utilization must use max, not sum');
foreach ([['measurement_state'=>'reset'],['in_bps'=>null],['out_bps'=>-1],['sample_ended'=>0],['high_speed_mbps'=>0]] as $bad) verifyPort(icct_nms_netflow_port_utilization(array_replace($port,$bad))===null,'Invalid or stale evidence accepted');
function icct_nms_link_snapshot($id) { return $GLOBALS['snapshot']; }
function icct_nms_port_monitoring($id) { return $GLOBALS['monitor']; }
function icct_nms_netflow_physical_port($port) { return $port['index']===2; }
function db_fetch_assoc_prepared($sql,$args) { verifyPort($args===[2,2,2,100,200],'Flow contributors must use same device, interface and sample window'); return [['src_addr'=>'192.0.2.1','bytes'=>1000]]; }
$GLOBALS['snapshot']=['available'=>true,'interfaces'=>[$port]];
$GLOBALS['monitor']=['enabled'=>true,'ports'=>[2=>['name'=>'eth0','alarm'=>true]]];
$evaluated=[];$findings=icct_nms_netflow_port_findings(2,['port_utilization_percent'=>90],$evaluated);
verifyPort(count($findings)===1 && count($evaluated)===1 && str_contains(array_values($findings)[0][1],'192.0.2.1'),'Port alarm did not locate contributor');
$GLOBALS['snapshot']['interfaces'][0]['in_bps']=100;
verifyPort(icct_nms_netflow_port_findings(2,['port_utilization_percent'=>90],$evaluated)===[] && count($evaluated)===1,'Healthy sample must permit recovery');
$GLOBALS['snapshot']['available']=false;
verifyPort(icct_nms_netflow_port_findings(2,[],$evaluated)===[] && $evaluated===[],'Missing snapshot must not permit recovery');
$GLOBALS['snapshot']['available']=true;$GLOBALS['monitor']['ports'][2]['name']='old';
verifyPort(icct_nms_netflow_port_findings(2,[],$evaluated)===[] && $evaluated===[],'Reused port identity must not permit recovery');
echo "PASS: port capacity, directional rates, matching flow window, recovery and stale/changed identities.\n";
