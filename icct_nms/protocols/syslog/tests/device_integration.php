<?php
// Exercises Cacti's device API and plugin hooks. Only run on a marked disposable installation.
if (PHP_SAPI !== 'cli') exit(1);
$options = getopt('', ['cacti-root:', 'database:']);
$root = realpath($options['cacti-root'] ?? '');
$database = $options['database'] ?? '';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D', $database)
    || (json_decode(@file_get_contents($root . '/.icct-disposable-qa.json'), true)['database'] ?? '') !== $database) exit(2);
require $root . '/include/cli_check.php';
if (db_fetch_cell('SELECT DATABASE()') !== $database) exit(3);
require_once $root . '/lib/auth.php';
require_once $root . '/lib/api_device.php';
require_once $root . '/lib/api_automation.php';
api_plugin_load_realms();
$_SESSION = ['sess_user_id' => 1];
$plugin = $root . '/plugins/icct_nms';
require_once $plugin . '/shared/services/bootstrap.php';
icct_nms_backend();
require_once $plugin . '/shared/services/forms.php';
require_once $plugin . '/inventory/services/inventory.php';
require_once $plugin . '/inventory/services/device_service.php';
require_once $plugin . '/inventory/discovery/services/automation_onboarding.php';
require_once $plugin . '/graphs/services/data_query_service.php';
require_once $plugin . '/graphs/services/graph_service.php';
require_once $plugin . '/protocols/serial/services/serial_service.php';
require_once $plugin . '/fcaps/services/fcaps_service.php';

function checkSyslog($ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: $message\n";
}

$tag = bin2hex(random_bytes(4));
$typeName = 'Syslog QA ' . $tag;
$autoSettings = ['transport'=>'tcp', 'severity_codes'=>'[3]', 'facility_codes'=>'[16]', 'match_strings'=>'["link"]'];
$manualSettings = ['transport'=>'udp', 'severity_codes'=>'[4]', 'facility_codes'=>'[17]', 'match_strings'=>'["power"]'];
icct_nms_save_device_type([
    'type_name'=>$typeName, 'type_protocol_picker'=>1, 'type_protocols'=>['syslog'],
    'type_settings'=>['syslog'=>$autoSettings],
]);
$typeKey = array_key_first(array_filter(icct_nms_device_types(), static fn($type) => $type['name'] === $typeName));
checkSyslog($typeKey !== null, 'Device Type with Syslog was saved');
$subnet = '127.' . random_int(1, 254) . '.' . random_int(1, 254) . '.';
$autoIp = $subnet . '11';
$manualIp = $subnet . '12';
icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
    ['discovery_network_99999', json_encode(['onboard_type'=>$typeKey])]);
icct_backend_category_execute('REPLACE INTO automation_processes(pid,poller_id,network_id,task,status,heartbeat) VALUES(?,1,99999,?,?,NOW())',
    [getmypid(), 'qa', 'running']);
try {
    $auto = automation_add_device([
        'host_template'=>0, 'snmp_sysName'=>'Auto ' . $tag, 'hostname'=>'', 'ip'=>$autoIp,
        'poller_id'=>1, 'site_id'=>0, 'snmp_community'=>'', 'snmp_version'=>0, 'snmp_username'=>'',
        'snmp_password'=>'', 'snmp_port'=>161, 'snmp_timeout'=>100, 'snmp_auth_protocol'=>'',
        'snmp_priv_passphrase'=>'', 'snmp_priv_protocol'=>'', 'snmp_context'=>'', 'snmp_engine_id'=>'',
        'availability_method'=>0, 'ping_method'=>0, 'ping_port'=>0, 'ping_timeout'=>100, 'ping_retries'=>1,
    ]);
} finally {
    db_execute_prepared('DELETE FROM automation_processes WHERE pid=? AND network_id=99999', [getmypid()]);
}
checkSyslog($auto && icct_nms_syslog_assignment($auto), 'Native automation creates a Syslog binding through the new-host hook');
$defaults = icct_nms_defaults();
$basic = array_replace($defaults, [
    'description'=>'Manual ' . $tag, 'hostname'=>$manualIp, 'host_template_id'=>0, 'site_id'=>0,
    'poller_id'=>1, 'device_threads'=>1, 'notes'=>'', 'enabled'=>1, 'short_name'=>'', 'serial_number'=>'',
    'mac_address'=>'', 'chassis_id'=>'', 'category_id'=>0, 'device_type'=>$typeName, 'rack_id'=>0,
    'rack_position'=>'', 'cross_launch_url'=>'', 'new_device_protocols'=>'["syslog"]',
]);
try {
    icct_nms_save_device(0, $defaults, ['hostname'=>'syslog.invalid'] + $basic);
    throw new RuntimeException('Invalid sender accepted');
} catch (InvalidArgumentException $error) {
    checkSyslog(str_contains($error->getMessage(), 'Syslog') &&
        !db_fetch_cell_prepared('SELECT id FROM host WHERE description=?', [$basic['description']]),
        'A non-IP sender is rejected before creating a partial device');
}
$manual = icct_nms_save_device(0, $defaults, $basic);
$manualHost = icct_nms_device($manual);
icct_backend_require_protocol_write($manual, 'syslog', $manualSettings);
icct_nms_save_syslog($manual, $manualHost, $manualSettings + ['source_address'=>$autoIp]);
icct_nms_protocol_record_overrides($manual, 'syslog', $manualSettings);
foreach ([[$auto, $autoIp, $autoSettings], [$manual, $manualIp, $manualSettings]] as [$id, $ip, $policy]) {
    $binding = icct_nms_syslog_assignment($id);
    checkSyslog($binding['enabled'] && $binding['source_address'] === $ip && !array_diff_assoc($policy, $binding),
        "Device $id uses its inventory address, transport and filters");
}
checkSyslog((int) $manualHost['snmp_version'] === 0 && (int) $manualHost['availability_method'] === 0,
    'Syslog alone does not enable unconfigured SNMP polling');

$base = ['timestamp'=>gmdate('Y-m-d\TH:i:s\Z'), 'program'=>'syslog-qa'];
// Deliberately report the other device's name. Only the transport peer identifies the sender.
$tcp = $base + ['source_ip'=>$autoIp, 'hostname'=>$manualIp, 'input_name'=>'icct-tcp',
    'severity_code'=>3, 'facility_code'=>16, 'message'=>'LINK down'];
$udp = $base + ['source_ip'=>$manualIp, 'hostname'=>$autoIp, 'input_name'=>'icct-udp',
    'severity_code'=>4, 'facility_code'=>17, 'message'=>'Power restored'];
$records = [
    $tcp, $udp, $tcp,
    ['input_name'=>'icct-udp'] + $tcp,
    ['severity_code'=>4] + $tcp,
    ['facility_code'=>16] + $udp,
    ['message'=>'unrelated'] + $udp,
    ['source_ip'=>$subnet . '13'] + $udp,
];
$spool = tempnam(sys_get_temp_dir(), 'syslog-qa-');
try {
    foreach ($records as $record) {
        file_put_contents($spool, json_encode($record, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
    }
    $result = icct_backend_syslog_import_spool_once($spool);
    checkSyslog($result['inserted'] === 2 && $result['repeated'] === 1 && !$result['errors'] &&
        $result['drop_reasons'] === ['transport-filtered'=>1, 'severity-filtered'=>1,
            'facility-filtered'=>1, 'keyword-filtered'=>1, 'unmapped-source'=>1],
        'The worker filters each device independently and counts a duplicate');
} finally {
    unlink($spool);
}
foreach ([[$auto, $tcp, 2], [$manual, $udp, 1]] as [$id, $record, $count]) {
    $events = icct_backend_syslog_events([$id], ['host_id'=>$id], 10, 0, $total, false);
    checkSyslog($total === 1 && $events[0]['message'] === $record['message'] &&
        $events[0]['source_ip'] === $record['source_ip'] && (int) $events[0]['repeat_count'] === $count,
        "History for device $id only contains its own messages");
}
icct_nms_toggle_protocol($auto, icct_nms_device($auto), ['protocol'=>'syslog', 'enabled'=>'0']);
icct_nms_automation_host_created(icct_nms_device($auto), 99999);
checkSyslog(icct_backend_syslog_ingest($tcp, $reason) === 'dropped' && $reason === 'unmapped-source'
    && icct_backend_syslog_ingest($udp, $reason) === 'repeated', 'Automation retries respect a per-device disable');
icct_nms_toggle_protocol($auto, icct_nms_device($auto), ['protocol'=>'syslog', 'enabled'=>'1']);
checkSyslog(icct_backend_syslog_ingest($tcp, $reason) === 'repeated', 'Re-enabling restores reception');

icct_backend_category_execute('UPDATE host SET hostname=? WHERE id=?', [$autoIp, $manual]);
$sharedUdp = ['source_ip'=>$autoIp] + $udp;
checkSyslog(icct_backend_syslog_ingest($sharedUdp, $reason) === 'inserted' &&
    icct_backend_syslog_ingest($tcp, $reason) === 'repeated' &&
    (int) db_fetch_cell_prepared('SELECT host_id FROM plugin_icct_nms_syslog_events WHERE source_ip=? AND transport=?',
        [$autoIp, 'udp']) === $manual, 'Distinct filters separate two devices sharing one sender IP');

$newIp = $subnet . '14';
icct_backend_category_execute('UPDATE host SET hostname=? WHERE id=?', [$newIp, $manual]);
checkSyslog(icct_backend_syslog_ingest($udp, $reason) === 'dropped' &&
    icct_backend_syslog_ingest(['source_ip'=>$newIp] + $udp, $reason) === 'inserted' &&
    icct_nms_syslog_assignment($manual)['source_address'] === $newIp, 'Native address changes move the sender mapping');
// Availability uses the native alarm journal, independent of the Syslog binding.
icct_backend_category_execute("UPDATE host SET status=?,last_updated=NOW() WHERE id=?", [HOST_DOWN,$manual]);
icct_backend_syslog_collect_availability_events();
checkSyslog((string) db_fetch_cell_prepared("SELECT state FROM plugin_icct_nms_alarms WHERE host_id=? AND source='Availability' ORDER BY first_seen DESC LIMIT 1",[$manual]) === 'Active',
    'Cacti down status creates a native availability alarm');
icct_backend_category_execute("UPDATE host SET status=?,last_updated=NOW() WHERE id=?", [HOST_UP,$manual]);
icct_backend_syslog_collect_availability_events();
checkSyslog((string) db_fetch_cell_prepared("SELECT state FROM plugin_icct_nms_alarms WHERE host_id=? AND source='Availability' ORDER BY first_seen DESC LIMIT 1",[$manual]) === 'Resolved',
    'Cacti up status clears the availability alarm');
icct_backend_category_execute("UPDATE host SET disabled='on' WHERE id=?", [$manual]);
$events = icct_backend_syslog_events([$manual], ['origin'=>'availability'], 10, 0, $total, false);
checkSyslog($total === 0 && icct_backend_syslog_ingest(['source_ip'=>$newIp] + $udp, $reason) === 'dropped',
    'No new internal availability records are stored as Syslog, and a disabled device stops receiving');

require_once $plugin . '/inventory/discovery/services/discovery_workflow.php';
require_once $plugin . '/inventory/discovery/services/discovery_selection.php';
icct_backend_category_execute("INSERT INTO plugin_icct_nms_scan_jobs
    (poller_id,network_id,name,config_json,state,requested_by,created_at) VALUES(1,99999,?,'{}','complete',1,NOW())", [$typeName]);
$job = db_fetch_insert_id();
foreach ([15=>true, 16=>false] as $suffix=>$enabled) {
    $ip = $subnet . $suffix;
    icct_backend_category_execute("INSERT INTO plugin_icct_nms_scan_results(job_id,address,state,evidence_json)
        VALUES(?,?,'observed',?)", [$job, $ip, json_encode(['reachable'=>true])]);
    $input = icct_nms_discovery_selection_values(db_fetch_insert_id());
    // A bulk addition inherits the preset. An interactive review can turn Syslog off.
    if (!$enabled) $input['new_device_protocols'] = '[]';
    $id = icct_nms_scan_wizard_save($input);
    checkSyslog(icct_backend_protocol_enabled($id, 'syslog') === $enabled &&
        (bool) icct_nms_syslog_assignment($id) === $enabled &&
        icct_backend_syslog_ingest(['source_ip'=>$ip] + $tcp, $reason) === ($enabled ? 'inserted' : 'dropped'),
        $enabled ? 'Bulk discovery inherits Syslog' : 'Reviewed discovery respects the device opt-out');
}

icct_backend_category_execute('UPDATE host SET hostname=? WHERE id=?', ['::ffff:' . $autoIp, $auto]);
checkSyslog(icct_backend_syslog_ingest($tcp, $reason) === 'repeated', 'IPv4-mapped inventory IP matches the IPv4 peer');
$ipv6 = '2001:db8:' . substr($tag, 0, 4) . '::1';
icct_backend_category_execute('UPDATE host SET hostname=? WHERE id=?', [$ipv6, $auto]);
checkSyslog(icct_backend_syslog_ingest(['source_ip'=>inet_ntop(inet_pton($ipv6))] + $tcp, $reason) === 'inserted',
    'IPv6 sender reaches its device');
icct_backend_category_execute('UPDATE host SET poller_id=99999 WHERE id=?', [$auto]);
checkSyslog(icct_backend_syslog_ingest(['source_ip'=>$ipv6] + $tcp, $reason) === 'dropped',
    'Messages for a different poller are rejected');
