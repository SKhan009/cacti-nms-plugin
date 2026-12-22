<?php
// Exercise real activation and binding logic with an isolated in-memory DB.
require __DIR__ . '/../../protocols/syslog/services/backend/syslog.php';
require __DIR__ . '/../../protocols/shared/services/backend/protocol_state.php';
require __DIR__ . '/../../protocols/shared/services/protocol_service.php';

$hosts = $bindings = $meta = [];
$settings = ['transport'=>'both', 'severity_codes'=>'[0,1,2,3,4,5,6,7]',
    'facility_codes'=>json_encode(range(0,23)), 'match_strings'=>'[]'];
$meta['protocol_defaults'] = json_encode(['syslog'=>$settings]);
function icct_backend_require_management($realm) {}
function icct_backend_require_device_access($id) {}
function icct_backend_current_user_id() { return 1; }
function icct_backend_inventory_collector_id() { return 1; }
function db_fetch_cell_prepared($sql, $args) {
    if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) return 1;
    return $GLOBALS['meta'][$args[0]] ?? null;
}
function db_fetch_row_prepared($sql, $args) {
    if (str_contains($sql, 'plugin_icct_nms_syslog_devices')) {
        $binding = $GLOBALS['bindings'][$args[0]] ?? [];
        return $binding ? $binding + $GLOBALS['hosts'][$args[0]] : [];
    }
    return [];
}
function db_fetch_assoc_prepared($sql, $args) {
    $rows = [];
    foreach ($GLOBALS['bindings'] as $id=>$binding) {
        $host = $GLOBALS['hosts'][$id];
        if ($binding['enabled'] && $host['hostname'] === $args[0] && $host['poller_id'] === $args[2]) {
            $rows[] = $binding + $host;
        }
    }
    return $rows;
}
function icct_backend_category_execute($sql, $args = []) {
    if (str_contains($sql, 'INSERT INTO plugin_icct_nms_syslog_devices')) {
        $GLOBALS['bindings'][$args[0]] = array_combine(
            ['host_id','enabled','source_address','transport','max_severity','severity_codes','facility_codes','match_strings','updated_by'], $args);
    } elseif (str_contains($sql, 'UPDATE plugin_icct_nms_syslog_devices')) {
        if (isset($GLOBALS['bindings'][$args[2]])) $GLOBALS['bindings'][$args[2]]['enabled'] = $args[0];
    } elseif (str_contains($sql, 'plugin_icct_nms_meta')) {
        $GLOBALS['meta'][$args[0]] = $args[1];
    }
}
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
foreach (['Switch','Router','Firewall','Linux server'] as $index=>$name) {
    $id = $index+1;
    $host = $hosts[$id] = ['id'=>$id,'description'=>$name,'hostname'=>'192.0.2.'.($id+10),'poller_id'=>1];
    if ($index % 2) icct_backend_protocol_state_write($id, 'syslog', false);
    icct_nms_toggle_protocol($id, $host, ['protocol'=>'syslog','enabled'=>'1']);
    check($bindings[$id]['enabled'] === 1 && $bindings[$id]['source_address'] === $host['hostname'], 'Explicit enable must create a real binding');
    check((int) icct_backend_syslog_match_device($host['hostname'], 'untrusted-name')['host_id'] === $id, 'Each sender maps to its own device');
    check(icct_backend_syslog_match_device('192.0.2.250', $host['hostname']) === [], 'Unknown IP must not fall back to hostname');
    $bindings[$id]['transport'] = 'tcp';
    icct_nms_toggle_protocol($id, $host, ['protocol'=>'syslog','enabled'=>'0']);
    check(!$bindings[$id]['enabled'] && !icct_backend_protocol_enabled($id, 'syslog'), 'Disable stops receiver mapping');
    icct_nms_toggle_protocol($id, $host, ['protocol'=>'syslog','enabled'=>'1']);
    check($bindings[$id]['transport'] === 'tcp' && $bindings[$id]['enabled'], 'Re-enable retains custom filter settings');
    $bindings[$id]['enabled'] = 0;
    icct_nms_toggle_protocol($id, $host, ['protocol'=>'syslog','enabled'=>'1']);
    check($bindings[$id]['enabled'] === 1, 'Repeated activation repairs a stale binding flag');
}
echo "Syslog activation, vendor-independent mapping and settings preservation passed\n";
