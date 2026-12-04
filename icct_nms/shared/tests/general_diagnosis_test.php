<?php
if (PHP_SAPI !== 'cli') exit(1);
set_error_handler(static function ($n, $m, $f, $l) { throw new ErrorException($m, 0, $n, $f, $l); });
require __DIR__ . '/../../inventory/diagnostics/services/backend/diagnostics.php';
require __DIR__ . '/../../inventory/diagnostics/services/backend/diagnostic_bandwidth.php';
require __DIR__ . '/../../inventory/diagnostics/services/backend/diagnostics_queue.php';
require __DIR__ . '/../../inventory/diagnostics/services/backend/general_diagnosis.php';
function check($ok, $why) { if (!$ok) throw new RuntimeException($why); }
function rejects($fn, $part) {
    try { $fn(); } catch (Throwable $e) { check(str_contains($e->getMessage(), $part), $e->getMessage()); return; }
    throw new RuntimeException('Expected rejection: ' . $part);
}
$enabled = true; $allowed = true; $deviceAllowed = false; $insert = null; $pending = false;
function icct_backend_require_management($realm) { check($GLOBALS['allowed'], 'Management permission denied'); }
function icct_backend_current_user_id() { return 7; }
function icct_backend_inventory_collector_id() { return 1; }
function is_realm_allowed($realm, $user) { return $GLOBALS['allowed']; }
function is_device_allowed($host, $user) { return $GLOBALS['deviceAllowed']; }
function db_fetch_cell_prepared($sql, $args) {
    if (str_contains($sql, 'user_auth')) return $GLOBALS['enabled'] ? 'on' : '';
    if (str_contains($sql, 'plugin_realms')) return 1;
    if (str_contains($sql, 'diagnostic_jobs')) return $GLOBALS['pending'] ? 1 : 0;
    return 1;
}
function db_fetch_row_prepared($sql, $args) {
    if (str_contains($sql, 'plugin_icct_nms_discovery_snapshots')) return $GLOBALS['discoverySnapshot'];
    if (str_contains($sql, 'plugin_icct_nms_meta')) return [
        'meta_value' => json_encode(['tools' => ['ping' => true]]), 'updated_at' => date('Y-m-d H:i:s'),
    ];
    return [];
}
function db_fetch_cell($sql) { return 42; }
function icct_backend_category_execute($sql, $args) { $GLOBALS['insert'] = [$sql, $args]; }

$input = ['address' => ' 192.0.2.10 ', 'diagnostic_tools' => ['ping'], 'ping_count' => 2];
$row = icct_backend_general_diagnosis_context($input, 1);
check($row['hostname'] === '192.0.2.10' && $row['host_id'] === 0 && $row['ping_count'] === 2, 'IPv4 context');
$v6 = icct_backend_general_diagnosis_context(['address' => '2001:0db8::1'] + $input, 1);
check($v6['hostname'] === '2001:db8::1', 'IPv6 canonicalization');
foreach (['', 'host.example', '999.1.1.1', '2001:::1', '127.0.0.1;id', '-6', '192.0.2.1/24', ['127.0.0.1']] as $address) {
    rejects(fn() => icct_backend_general_diagnosis_context(['address' => $address] + $input, 1), 'IPv4 or IPv6');
}
foreach ([[], ['bogus'], [['ping']]] as $methods) {
    rejects(fn() => icct_backend_general_diagnosis_context(['diagnostic_tools' => $methods] + $input, 1), 'diagnostic method');
}
rejects(fn() => icct_backend_general_diagnosis_context(['ping_count' => '2.5'] + $input, 1), 'whole numbers');
rejects(fn() => icct_backend_general_diagnosis_context(['ping_count' => '11'] + $input, 1), '1–10');
rejects(fn() => icct_backend_general_diagnosis_context(['address' => '::1', 'diagnostic_tools' => ['arp']], 1), 'IPv4 only');
[$args] = icct_backend_diag_arguments($v6, 'traceroute', 'traceroute');
check($args[0] === '-6' && end($args) === '2001:db8::1', 'IPv6 UDP traceroute');
[$args] = icct_backend_diag_arguments($row, 'arp', 'ip');
check($args === ['-4', 'neigh', 'show', 'to', '192.0.2.10'], 'General ARP targets the supplied address');
$localAddresses = [
    ['ifname' => 'eno1', 'link_type' => 'ether', 'address' => '02:00:00:00:00:01',
        'addr_info' => [['local' => '192.0.2.10']]],
    ['ifname' => 'lo', 'link_type' => 'loopback', 'address' => '00:00:00:00:00:00',
        'addr_info' => [['local' => '127.0.0.1']]],
];
check(icct_backend_diag_arp_local_interfaces('192.0.2.10', $localAddresses) === [
    ['name' => 'eno1', 'mac' => '02:00:00:00:00:01'],
], 'Collector target returns its assigned interface and MAC');
check(icct_backend_diag_arp_local_interfaces('127.0.0.1', $localAddresses) === [
    ['name' => 'lo', 'mac' => ''],
], 'Loopback has no Ethernet MAC');
check(icct_backend_diag_arp_local_interfaces('192.0.2.20', $localAddresses) === [], 'Remote address remains a cache lookup');
$device = $row; unset($device['scope']); $device['host_id'] = 12;
[$args] = icct_backend_diag_arguments($device, 'arp', 'ip');
check($args === ['-4', 'neigh', 'show'], 'Device ARP retains its existing behaviour');

$job = ['host_id' => 0, 'user_id' => 7, 'poller_id' => 1, 'tool' => 'ping',
    'request_json' => json_encode($row), 'config_hash' => icct_backend_diag_signature($row)];
check(icct_backend_diag_execution_context($job, 1) === $row, 'Validated stored context must round trip');
$tampered = $row; $tampered['hostname'] = '192.0.2.20';
rejects(fn() => icct_backend_diag_execution_context(['request_json' => json_encode($tampered)] + $job, 1), 'changed after submission');
rejects(fn() => icct_backend_diag_execution_context($job, 2), 'changed after submission');
rejects(fn() => icct_backend_diag_authorize_job(['request_json' => null] + $job), 'Invalid general');
rejects(fn() => icct_backend_diag_authorize_job(['host_id' => 12] + $job), 'permission');
$enabled = false;
rejects(fn() => icct_backend_diag_authorize_job($job), 'permission');
$enabled = true; $allowed = false;
rejects(fn() => icct_backend_diag_authorize_job($job), 'permission');
$allowed = true;
check(icct_backend_general_diagnosis_run($input, 'ping') === 42, 'Queue returns job ID');
check(str_contains($insert[0], 'request_json') && $insert[1][0] === 0 && json_decode($insert[1][5], true) === $row, 'Queue stores the immutable ad hoc request');
$pending = true;
rejects(fn() => icct_backend_general_diagnosis_run($input, 'ping'), 'pending diagnostic');
echo "PASS: IPv4/IPv6 validation, method limits, safe arguments, target-specific ARP, queue snapshots, tamper detection and permission checks.\n";

function icct_backend_nd_hosts() { return [['id'=>28, 'hostname'=>'192.0.2.10', 'poller_id'=>1, 'enabled'=>1, 'collection_enabled'=>1]]; }
function icct_backend_nd_hash($host) { return 'current'; }
function icct_backend_nd_host_methods($host) { return ['cdp', 'lldp', 'arp', 'fdb']; }
function icct_backend_protocol_enabled($id, $protocol) { return true; }
function icct_backend_require_device_access($id) { check($GLOBALS['deviceAllowed'], 'Device access denied'); }
$discoverySnapshot = [
    'status'=>'success', 'config_hash'=>'current', 'succeeded_at'=>'2026-12-04 10:00:00',
    'data_json'=>json_encode(['neighbors'=>[
        ['present'=>true, 'remote_name'=>'Peer switch', 'local_port'=>'Gi1', 'remote_port'=>'Gi8'],
        ['present'=>false, 'remote_name'=>'Old peer'],
    ], 'private_metadata'=>'DO NOT EXPOSE']),
];
rejects(fn() => icct_nms_general_discovery_read('192.0.2.10', 'discovery_cdp'), 'accessible device');
$deviceAllowed = true;
$reading = icct_nms_general_discovery_read('192.0.2.10', 'discovery_cdp');
check(count($reading['discovery_table'][2]) === 1 && str_contains($reading['output'], 'Peer switch'), 'Saved CDP reading is displayed');
check(!str_contains($reading['output'], 'Old peer') && !str_contains($reading['output'], 'DO NOT EXPOSE'), 'Only selected evidence is returned');
$discoverySnapshot['config_hash'] = 'changed';
check(icct_nms_general_discovery_read('192.0.2.10', 'discovery_cdp')['discovery_table'][2] === [], 'Different settings suppress old evidence');
echo "PASS: saved discovery readings enforce device permissions and expose selected evidence only.\n";
