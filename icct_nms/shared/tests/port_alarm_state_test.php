<?php
/** Port state, severity and evidence regressions; no live devices or database. */
require_once __DIR__ . '/../../ports/services/backend/ports.php';
require_once __DIR__ . '/../../ports/services/port_monitoring_service.php';
require_once __DIR__ . '/../../ports/services/port_history_service.php';
require_once __DIR__ . '/../../protocols/netflow/services/netflow_automatic.php';
set_error_handler(static function ($n, $m, $f, $l) { throw new ErrorException($m, 0, $n, $f, $l); });
$failures = [];
function checkPortAlarm($ok, $message) {
    if (!$ok) $GLOBALS['failures'][] = $message;
}
$rule = ['name'=>'eth0', 'alarm'=>true, 'cnms'=>false, 'oper_severity'=>'Major', 'admin_severity'=>'Information'];
foreach ([
    [1, 1, 'Normal'], [1, 2, 'Major'], [1, 7, 'Major'],
    [2, 2, 'Information'], [2, 1, 'Information'], [2, null, 'Information'],
    [null, 2, 'Major'], [null, 7, 'Major'], [3, 2, 'Unknown'],
    [1, null, 'Unknown'], [1, 3, 'Unknown'], [1, 4, 'Unknown'],
    [1, 5, 'Unknown'], [1, 6, 'Unknown'], [null, 1, 'Unknown'],
] as [$admin, $oper, $expected]) {
    $port = ['admin'=>$admin, 'oper'=>$oper];
    checkPortAlarm(icct_nms_port_fault_state($port, $rule, true) === $expected,
        'Wrong severity for admin=' . var_export($admin, true) . ', oper=' . var_export($oper, true));
    checkPortAlarm(icct_nms_port_fault_state($port, $rule, false) === 'Unknown', 'Stale status raised or cleared an alarm');
}
foreach (['Information', 'Warning', 'Minor', 'Major', 'Critical'] as $severity) {
    $custom = array_replace($rule, ['admin_severity'=>$severity, 'oper_severity'=>$severity]);
    foreach ([[1, 2], [2, 2]] as [$admin, $oper]) {
        checkPortAlarm(icct_nms_port_fault_state(['admin'=>$admin, 'oper'=>$oper], $custom, true) === $severity,
            'Selected severity was not applied: ' . $severity);
    }
}
checkPortAlarm(icct_nms_port_fault_state(['hardware'=>true, 'admin'=>null, 'oper'=>2], $rule, true) === 'Major', 'Hardware must not require admin status');
checkPortAlarm(icct_nms_port_fault_state(['hardware'=>true, 'admin'=>null, 'oper'=>1], $rule, true) === 'Normal', 'Hardware recovery failed');

$meta = [];
$events = [];
function db_fetch_cell_prepared($sql, $args) {
    if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) return 1;
    return $GLOBALS['meta'][$args[0]] ?? '';
}
function db_fetch_row_prepared($sql, $args) {
    return str_contains($sql, 'FROM host ') ? $GLOBALS['host'] : [];
}
function db_fetch_assoc_prepared($sql, $args) { return []; }
function icct_backend_category_execute($sql, $args) {
    if (str_starts_with($sql, 'INSERT INTO plugin_icct_nms_meta')) $GLOBALS['meta'][$args[0]] = $args[1];
    if (str_starts_with($sql, 'INSERT INTO plugin_icct_nms_port_alarm_events')) $GLOBALS['events'][] = $args;
}
function read_config_option($key) { return 300; }
function icct_backend_protocol_enabled($id, $protocol) { return true; }
$host = ['id'=>7, 'hostname'=>'192.0.2.7', 'poller_id'=>1, 'disabled'=>'', 'snmp_version'=>2];
$settings = ['enabled'=>true, 'ports'=>[2=>$rule]];
$meta['port_monitoring_7'] = json_encode($settings);
$time = time() - 100;
function observePort($admin, $oper, $fresh = true) {
    global $host, $settings, $view, $time;
    $view = ['fresh'=>$fresh, 'collected'=>++$time, 'source'=>'SNMP IF-MIB / IF-X-MIB',
        'ports'=>[['index'=>2, 'name'=>'eth0', 'type'=>6, 'admin'=>$admin, 'oper'=>$oper]]];
    $GLOBALS['meta']['ports_snapshot_7'] = json_encode($view + [
        'signature'=>icct_backend_ports_signature($host), 'time'=>$time, 'error'=>$fresh ? '' : 'Collection failed',
    ]);
    icct_nms_record_port_alarms($host, $view, $settings);
    return icct_nms_port_alarm_snapshot(7)['ports'][2];
}
// A legacy one-letter ifName must match the physically reported name at the same index.
$aliasPort = icct_backend_ports_normalize_name(['index'=>2,'name'=>'a','description'=>'GigabitEthernet1/0/2','admin'=>1,'oper'=>2]);
checkPortAlarm($aliasPort['name'] === 'GigabitEthernet1/0/2' && $aliasPort['reported_name'] === 'a', 'SNMP one-letter alias masks physical name');
checkPortAlarm(icct_nms_port_rule_name_matches($aliasPort, 'a'), 'Legacy alias lost its interface identity');
checkPortAlarm(icct_nms_port_rule_name_matches($aliasPort, 'GigabitEthernet1/0/2'), 'Physical name must still match');
checkPortAlarm(!icct_nms_port_rule_name_matches($aliasPort, 'GigabitEthernet1/0/3'), 'Unrelated interface inherited an alarm');
checkPortAlarm(!icct_nms_port_rule_name_matches(['hardware'=>true] + $aliasPort, 'a'), 'Hardware must match its canonical name');
observePort(1, 1);
$down = observePort(1, 2);
checkPortAlarm($down['active'] === 'Major' && str_contains($down['details']['issue'], 'operational link DOWN'), 'Unplugged link must raise operational severity');
$incident = $down['details']['incident_key'];
$disabled = observePort(2, 2);
checkPortAlarm($disabled['active'] === 'Information' && str_contains($disabled['details']['issue'], 'administratively DOWN'), 'Admin-down transition must update both severity and explanation');
$conflict = observePort(2, 1);
checkPortAlarm($conflict['state'] === 'Information' && $conflict['active'] === 'Information', 'Fresh administrative DOWN must raise or retain the admin severity despite operational UP');
$unknown = observePort(null, 2);
checkPortAlarm($unknown['state'] === 'Unknown' && $unknown['active'] === 'Information', 'Partial poll must retain the active severity without reclassifying it');
checkPortAlarm($unknown['details']['issue'] === $disabled['details']['issue'], 'Partial poll rewrote the incident cause');
checkPortAlarm(icct_nms_port_faults($host)[0]['state'] === 'Information', 'FCAPS lost retained severity during partial collection');
checkPortAlarm(icct_nms_port_faults($host, true)[0]['state'] === 'Unknown', 'The collector must not write a retained alarm as a fresh observation');
checkPortAlarm(icct_nms_netflow_port_monitoring(7)[2]['alarm'] === 'Information', 'NetFlow must use the same retained port severity');
$reenabled = observePort(1, 2);
checkPortAlarm($reenabled['active'] === 'Major' && str_contains($reenabled['details']['issue'], 'operational link DOWN'), 'Re-enabled disconnected port must switch to operational severity and explanation');
checkPortAlarm($reenabled['details']['incident_key'] === $incident, 'Changing down reason must preserve the ongoing incident');
$stale = observePort(1, 1, false);
checkPortAlarm($stale['active'] === 'Major' && $stale['details']['recovered_at'] === null, 'Stale UP must not clear an incident');
$recovered = observePort(1, 1);
checkPortAlarm($recovered['active'] === '' && $recovered['details']['recovered_at'] === $time, 'Fresh UP must clear the incident');
checkPortAlarm(icct_nms_port_faults($host)[0]['state'] === 'Normal', 'FCAPS recovery failed');
$partialFirst = observePort(null, 2);
checkPortAlarm($partialFirst['active'] === 'Major' && str_contains($partialFirst['details']['issue'], 'administrative status'), 'A newly enabled down link must raise when the first admin sample is unavailable');
checkPortAlarm(icct_nms_port_faults($host, true)[0]['state'] === 'Major', 'A newly raised partial down incident must reach the journal');
observePort(1, 1);
checkPortAlarm(end($events)[3] === 'Cleared', 'Recovery history event missing');
$netflow = icct_nms_netflow_port_monitoring(7)[2];
checkPortAlarm($netflow['alarm'] === 'Normal' && $netflow['status'] === 'In use' && $netflow['utilization_alarm'] === null,
    'An UP interface without flow events must stay healthy in NetFlow');

// Equal severities must still update the explanation when the down reason changes.
$settings['ports'][2]['admin_severity'] = 'Major';
observePort(2, 2);
$changed = observePort(1, 7);
checkPortAlarm(end($events)[3] === 'Interface state changed' && str_contains($changed['details']['issue'], 'lower-layer'), 'Equal severities concealed the changed down reason');
$event = end($events);
checkPortAlarm(str_contains(icct_nms_port_history_story(
    ['event'=>$event[3], 'state_after'=>$event[5], 'admin_status'=>$event[8], 'oper_status'=>$event[9]],
    json_decode($event[12], true),
), 'lower-layer'), 'History explanation did not follow the observed state');

// SSH/Linux flags describe configuration; operstate describes the actual link.
foreach ([
    [['UP'], 'DOWN', 'Major'], [[], 'DOWN', 'Information'],
    [['UP', 'LOWER_UP'], 'UP', 'Normal'],
] as [$flags, $operstate, $expected]) {
    $port = icct_backend_ports_linux_parse(json_encode([
        ['ifindex'=>2, 'ifname'=>'eth0', 'link_type'=>'ether', 'flags'=>$flags, 'operstate'=>$operstate],
    ]))[0];
    checkPortAlarm(icct_nms_port_fault_state($port, $rule, true) === $expected, 'SSH/Linux admin and operational statuses were confused');
}
if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "PASS: port severity matrix, partial/stale observations, history transitions, recovery, hardware, SSH and shared NetFlow states.\n";

checkPortAlarm(icct_nms_port_rule_name_matches(
    ['index'=>2, 'name'=>'GigabitEthernet1/0/2','reported_name'=>'a','description'=>'GigabitEthernet1/0/2'], 'a'
), 'Existing ifName alias must match the same observed index');
checkPortAlarm(!icct_nms_port_rule_name_matches(['index'=>2,'name'=>'eth0','description'=>'eth0'], 'eth1'), 'Do not match a different port');
$partial = icct_backend_ports_read_status_columns(static fn($root) => [],
    [2], static fn($oid) => str_contains($oid, '.1.7.') ? 'up(1)' : 'down(2)', microtime(true)+5);
checkPortAlarm($partial['admin'][2] === 'up(1)' && $partial['oper'][2] === 'down(2)', 'Retry missing configured interface state only');
