<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../../inventory/services/backend/identity.php';

function checkNeighbor($actual, $expected, $message) {
    if ($actual !== $expected) throw new RuntimeException($message . ': ' . var_export($actual, true));
}
$header = "Iface Destination Gateway Flags RefCnt Use Metric Mask MTU Window IRTT\n";
$direct = "eth0 0000A8C0 00000000 0001 0 0 100 00FFFFFF 0 0 0\n";
$default = "eth0 00000000 0100A8C0 0003 0 0 100 00000000 0 0 0\n";
$routes = $header . $direct . $default;
$ip = '192.168.0.50';
$mac = '02:34:56:78:9a:bc';
$entry = "$ip 0x1 0x2 $mac * eth0\n";
checkNeighbor(icct_backend_identity_neighbor_mac($routes, $entry, $ip), $mac, 'Exact direct Ethernet neighbor');
checkNeighbor(icct_backend_identity_neighbor_mac($header . $default, $entry, $ip), '', 'Gateway route rejected');
checkNeighbor(icct_backend_identity_neighbor_mac($routes, str_replace('eth0', 'eth1', $entry), $ip), '', 'Wrong interface rejected');
checkNeighbor(icct_backend_identity_neighbor_mac($routes, str_replace('0x2', '0x0', $entry), $ip), '', 'Incomplete ARP rejected');
checkNeighbor(icct_backend_identity_neighbor_mac($routes, str_replace($mac, '00:00:00:00:00:00', $entry), $ip), '', 'Zero MAC rejected');
checkNeighbor(icct_backend_identity_neighbor_mac($routes, str_replace($ip, '192.168.0.1', $entry), $ip), '', 'Gateway MAC never substituted');
checkNeighbor(icct_backend_identity_neighbor_mac($routes . str_replace('eth0', 'eth1', $direct), $entry, $ip), '', 'Ambiguous routes rejected');
checkNeighbor(icct_backend_identity_neighbor_mac($routes, $entry . str_replace($mac, '02:34:56:78:9a:bd', $entry), $ip), '', 'Conflicting neighbor records rejected');
$via = "eth0 3200A8C0 0100A8C0 0003 0 0 10 FFFFFFFF 0 0 0\n";
checkNeighbor(icct_backend_identity_neighbor_mac($routes . $via, $entry, $ip), '', 'More specific gateway route rejected');
echo "PASS: Collector-local MAC fallback rejects unknown, routed, incomplete and ambiguous neighbors.\n";
