<?php
/** Exercise interval changes within one worker process; no Cacti or devices. */
require_once __DIR__ . '/../services/polling_cadence.php';
require_once __DIR__ . '/../../protocols/ssh/services/backend/ssh.php';
require_once __DIR__ . '/../../protocols/netflow/services/netflow_service.php';
require_once __DIR__ . '/../../protocols/netflow/services/netflow_rrd.php';
require_once __DIR__ . '/../../protocols/ntp/services/ntp_service.php';
require_once __DIR__ . '/../../configuration/services/backend/configuration_monitoring.php';
set_error_handler(static function ($n, $m, $f, $l) { throw new ErrorException($m, 0, $n, $f, $l); });
$current = 300;
$cached = 300;
$step = 60;
$serialReads = 0;
function read_config_option($name, $force = false) {
    if ($force) $GLOBALS['cached'] = $GLOBALS['current'];
    return $GLOBALS['cached'];
}
function checkCadence($ok, $message) { if (!$ok) throw new RuntimeException($message); }
function db_fetch_cell_prepared($sql, $args) {
    if (str_contains($sql, 'netflow_native_') || str_starts_with((string) ($args[0] ?? ''), 'netflow_native_')) return '{"local_data_id":17}';
    if (str_contains($sql, 'rrd_step')) return $GLOBALS['step'];
    if (str_contains($sql, 'FROM data_local')) return 17;
    return '';
}
function db_fetch_assoc_prepared($sql, $args) {
    if (str_contains($sql, 'plugin_icct_nms_ssh_devices')) {
        checkCadence($args[0] === 7 && !str_contains($sql, '>=d.interval_seconds'), 'SSH must keep collector scope and use current timing');
        checkCadence(!str_contains($sql, 'LIMIT 4'), 'A cycle must include all assigned hosts');
        return 880 < $args[1] ? [['host_id'=>9]] : [];
    }
    if (str_contains($sql, 'plugin_icct_nms_config_devices')) return [['host_id'=>9, 'updated_by'=>1]];
    return [];
}
function db_fetch_row_prepared($sql, $args) {
    if (str_contains($sql, 'plugin_icct_nms_ssh_devices')) return [
        'deleted'=>'', 'hostname'=>'192.0.2.9', 'port'=>22, 'interval_seconds'=>999,
    ];
    return ['signature'=>'same', 'status'=>'ok', 'age_seconds'=>90, 'value_json'=>'1'];
}
function icct_backend_config_job_authorize($job) {}
function icct_backend_serial_mutation($work) { return $work(); }
function icct_backend_config_target($id) {
    return ['host'=>['id'=>$id, 'poller_id'=>7], 'serial'=>false, 'signature'=>'same',
        'profile'=>['id'=>1, 'protocol'=>'snmp'], 'fields'=>['temperature'=>[]]];
}
function icct_backend_config_snmp_execute($target, $field, $action) {
    $GLOBALS['serialReads']++;
    return ['status'=>'read', 'value'=>1];
}
function icct_backend_category_execute($sql, $args) {}

foreach ([[10,60,60], [60,60,60], [300,60,300], [60,300,300], [60,90,120], [600,300,600]] as [$base, $step, $expected]) {
    $current = $base;
    checkCadence(icct_nms_ntp_poll_interval(9) === $expected, 'NTP effective timing differs');
    checkCadence(icct_nms_netflow_poll_interval(9) === $expected, 'NetFlow effective timing differs');
    checkCadence(icct_nms_netflow_sample_interval(9) === $step, 'Native RRD resolution must remain intact');
    checkCadence(icct_backend_ssh_device(9, false)['interval_seconds'] === $base, 'SSH freshness uses the saved assignment interval');
}
foreach ([60, 300, 60] as $current) {
    checkCadence(count(icct_backend_ssh_due_devices(7, 1000 - $current)) === ($current === 60 ? 1 : 0), 'SSH failed to respect cycle start');
    $before = $serialReads;
    icct_backend_config_monitor_once(7);
    checkCadence($serialReads - $before === ($current === 60 ? 1 : 0), 'Serial worker retained a cached interval');
}
$seen = [];
$before = $serialReads;
icct_backend_config_monitor_once(7, $seen);
icct_backend_config_monitor_once(7, $seen);
checkCadence($serialReads === $before + 1, 'A serial field was read twice in the same Cacti cycle');
$current = 0;
try { icct_nms_poller_seconds(); throw new LogicException('Invalid interval accepted'); }
catch (RuntimeException $expected) {}

// The RRD reader uses native resolution but allows for the actual poll schedule.
$fixture = sys_get_temp_dir() . '/icct-cadence-' . bin2hex(random_bytes(6));
mkdir($fixture . '/lib', 0700, true);
file_put_contents($fixture . '/lib/rrd.php', '<?php');
$config = ['base_path'=>$fixture, 'poller_id'=>7];
function rrdtool_function_fetch($id, $start, $end, $resolution, $unknown, $rra, $cf) {
    $GLOBALS['fetchArgs'] = [$id, $start, $end, $resolution];
    return ['data_source_names'=>['collector_ok'], 'values'=>[[$end - 200=>1]]];
}
try {
    $current = 300;
    $reading = icct_nms_netflow_rrd_current(9, 60);
    checkCadence($reading['values']['collector_ok'] === 1.0, 'A healthy slow poller was marked stale');
    checkCadence($fetchArgs[3] === 60 && $fetchArgs[2] - $fetchArgs[1] === 1200, 'RRD resolution or effective lookback is wrong');
    $current = 60;
    checkCadence(icct_nms_netflow_rrd_current(9, 60)['values'] === [], 'Freshness did not shorten with the poller interval');
} finally {
    unlink($fixture . '/lib/rrd.php'); rmdir($fixture . '/lib'); rmdir($fixture);
}
echo "PASS: dynamic NTP/NetFlow cadence, RRD resolution, SSH scheduling, serial cache refresh and invalid settings.\n";
