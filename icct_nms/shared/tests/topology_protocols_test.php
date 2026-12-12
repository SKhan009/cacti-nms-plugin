<?php
require_once __DIR__.'/../../dashboard/topology/services/topology_protocols.php';
require_once __DIR__.'/../../inventory/diagnostics/services/backend/diagnostics.php';
function checkLinkProtocol($ok, $message) { if (!$ok) throw new RuntimeException($message); }
$fetch = ['data_source_names'=>['loss','avg'], 'values'=>[[300=>0,600=>100],[300=>0,600=>'U']]];
$r = icct_nms_link_ping_sample($fetch,['avg','loss'],601,300);
checkLinkProtocol($r['latency_ms'] === null && $r['reachability'] === 'Unreachable', 'No mixing ping samples');
$r = icct_nms_link_ping_sample($fetch,['avg'],601,300);
checkLinkProtocol($r['previous'] && $r['packet_loss'] === null && $r['latency_ms'] === 0.0, 'Allowed graph fields and zero');
checkLinkProtocol(!icct_nms_link_ping_sample($fetch,['avg','loss'],1200,300), 'Expired graph');
checkLinkProtocol(!icct_nms_link_ping_sample($fetch,[],601,300), 'Restricted graph');
$output = ['output'=>"4 packets transmitted, 3 received, 25% packet loss\nrtt min/avg/max/mdev = 0.1/0.25/0.4/0.1 ms"];
$metrics = icct_backend_ping_metrics($output);
checkLinkProtocol($metrics['packet_loss'] === 25.0 && $metrics['latency_ms'] === 0.25, 'Diagnostic ping');
checkLinkProtocol(!icct_backend_ping_metrics($output+['timed_out'=>true]), 'Incomplete diagnostics');
$device = ['diagnostic_measurement'=>$metrics+['state'=>'Current','collected_at'=>date('Y-m-d H:i:s')]];
checkLinkProtocol(icct_nms_link_diagnostics($device,[])['reachability']==='Reachable','Current job');
checkLinkProtocol(icct_nms_link_diagnostics($device+['status'=>'Disabled'],[])['source']==='Disabled','Disabled');
echo "PASS: graph field permissions, timestamps, reachability and diagnostic results.\n";
