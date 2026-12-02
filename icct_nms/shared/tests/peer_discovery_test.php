<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../../dashboard/widgets/services/peer_discovery.php';
function peerCheck($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
$valid = '=;eth0;IPv4;Peer;_icct-nms._tcp;local;peer.local;192.0.2.10;80;';
$output = implode("\n", [$valid, $valid,
    str_replace('192.0.2.10', '192.0.2.2', $valid),
    str_replace('IPv4', 'IPv6', $valid),
    str_replace('_icct-nms._tcp', '_ssh._tcp', $valid),
    str_replace('192.0.2.10', '999.1.1.1', $valid),
    '+;eth0;IPv4;Pending;_icct-nms._tcp;local', 'invalid',
]);
peerCheck(icct_nms_peer_discovery_parse($output) === [
    ['address'=>'192.0.2.2'], ['address'=>'192.0.2.10'],
], 'Only resolved ICCT IPv4 services should be returned, sorted and deduplicated.');
peerCheck(icct_nms_peer_discovery_parse('') === [], 'No advertisements is a successful empty result.');
$many = [];
for ($n=1; $n<=150; $n++) $many[] = str_replace('192.0.2.10', '192.0.2.'.$n, $valid);
peerCheck(count(icct_nms_peer_discovery_parse(implode("\n", $many))) === 100, 'Limit peer results.');
echo "PASS: Peer service filtering, malformed input, deduplication, ordering, empty results and result limit.\n";
