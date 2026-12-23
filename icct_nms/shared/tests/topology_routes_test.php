<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../../protocols/shared/services/backend/discovery_neighbors.php';
require __DIR__ . '/../../dashboard/topology/services/topology_view_service.php';
require __DIR__ . '/../../protocols/snmp/services/backend/discovery_routes.php';
require __DIR__ . '/../../protocols/shared/services/backend/discovery.php';
function icct_nms_display_time($time) { return $time; }
function assertRoute($result, $reason) { if (!$result) throw new RuntimeException($reason); }

$base = '1.4.0.0.0.0.0.2.0.0.';
$v4 = $base . '1.4.192.0.2.2';
$v6 = $base . '2.16.32.1.13.184.0.0.0.0.0.0.0.0.0.0.0.2';
assertRoute(icct_nms_route_index_hop($v6) === '2001:db8::2', 'IPv6 next hop');
assertRoute(icct_nms_route_index_hop($base . '1.4.300.2.1.1') === null, 'Malformed index');
$rows = icct_nms_route_rows([$v4=>4,$v6=>4], [$v4=>6,$v6=>7], null, [6=>['name'=>'Gi0/6']]);
assertRoute(count($rows) === 2 && reset($rows)['local_port'] === 'Gi0/6', 'Remote routes retain interface');
$legacy = icct_nms_route_rows([4,4,3,4,4], [6,6,6,6,0],
    ['192.0.2.2','192.0.2.2','192.0.2.3','0.0.0.0','192.0.2.7'], []);
assertRoute(count($legacy) === 1, 'Group repeated gateways and omit local or invalid paths');
$reports = [5=>['rows'=>icct_backend_nd_observation_history([], $rows, time()), 'observed'=>'now']];
$devices = [['id'=>5,'name'=>'Core','address'=>'192.0.2.1'], ['id'=>2,'name'=>'Edge','address'=>'192.0.2.2']];
$links = icct_nms_topology_routes($devices, $reports);
assertRoute(count($links) === 1 && $links[0]['source'] === 5 && $links[0]['target'] === 2, 'Direction and inventory scope');
require_once __DIR__.'/../../protocols/ssh/topology.php';
$paths = [['dev'=>'bond7','gateway'=>'192.0.2.2'], ['dev'=>'bond7','gateway'=>'192.0.2.2'],
    ['dev'=>'removed','gateway'=>'192.0.2.2'], ['dev'=>'bond7','gateway'=>'fe80::1']];
$peer = ['name'=>'bond7','via'=>'LLDP','chassis'=>[['name'=>[['value'=>'Edge']],
    'mgmt-ip'=>[['value'=>'192.0.2.2']]]],'port'=>[['id'=>[['value'=>'Gi2']]]]];
$ssh = icct_nms_ssh_topology([['index'=>88,'name'=>'bond7']],$paths,['lldp'=>[['interface'=>[$peer]]]]);
assertRoute(count($ssh['routes'])===1 && $ssh['lldp'][0]['local_ifindex']===88 &&
    $ssh['lldp'][0]['remote_port']==='Gi2' && $ssh['lldp'][0]['management_addresses']===['192.0.2.2'], 'SSH neighbour normalization');
$via = icct_nms_topology_routes($devices,[5=>['observed'=>'now','rows'=>$ssh['routes']]]);
assertRoute(count($via)===1 && $via[0]['source_ifindex']===88 && $via[0]['target']===2,'Shared SSH route resolver');
assertRoute(icct_nms_ssh_topology([],[],[])===['routes'=>[],'lldp'=>[]], 'No inferred SSH links');
$devices[] = ['id'=>3,'name'=>'Other','address'=>'192.0.2.2'];
assertRoute(!icct_nms_topology_routes($devices, $reports), 'Ambiguous IP');
array_pop($devices);
$reports[5]['rows'] = icct_backend_nd_observation_history($reports[5]['rows'], [], time());
assertRoute(!icct_nms_topology_routes($devices, $reports), 'Withdrawn routes disappear');
$host = ['snmp_version'=>2, 'protocol'=>'routes','collection_enabled'=>1,'enabled'=>1,'interval_seconds'=>60];
$snapshot = ['protocol'=>'routes','status'=>'success','succeeded_at'=>date('Y-m-d H:i:s'),'config_hash'=>icct_backend_nd_hash($host)];
assertRoute(icct_nms_discovery_observed($snapshot, $host), 'Fresh route');
foreach (['status'=>'failed','config_hash'=>'old','succeeded_at'=>date('Y-m-d H:i:s',time()-181)] as $key=>$value) {
    assertRoute(!icct_nms_discovery_observed(array_replace($snapshot,[$key=>$value]), $host), 'Ignore invalid route evidence');
}
assertRoute(icct_nms_discovery_due(null, 300, 900), 'First poll');
assertRoute(icct_nms_discovery_due(date('Y-m-d H:i:s', 608), 300, 902), 'New poll with scheduling jitter');
assertRoute(!icct_nms_discovery_due(date('Y-m-d H:i:s', 901), 300, 1199), 'Duplicate poll in same slot');
assertRoute(icct_nms_discovery_due(date('Y-m-d H:i:s', 1200), 300, 900), 'Clock adjustment');
echo "PASS: IPv4/IPv6 routing, interface mapping, direction, scope, duplicates, withdrawal and freshness.\n";
