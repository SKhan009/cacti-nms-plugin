<?php
/** Runs only against an explicitly marked disposable Cacti database. */
$options = getopt('', ['cacti-root:', 'database:']);
$root = realpath($options['cacti-root'] ?? '');
$database = $options['database'] ?? '';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D', $database) ||
    (json_decode(@file_get_contents($root . '/.icct-disposable-qa.json'), true)['database'] ?? '') !== $database) {
    fwrite(STDERR, "An explicit disposable Cacti root/database marker is required.\n"); exit(2);
}
require $root . '/include/cli_check.php';
set_exception_handler(static function (Throwable $error): void { fwrite(STDERR, $error . "\n"); exit(1); });
if (db_fetch_cell('SELECT DATABASE()') !== $database) throw new RuntimeException('Wrong database.');
require_once $config['base_path'] . '/lib/auth.php';
api_plugin_load_realms();
$_SESSION = ['sess_user_id' => 1];
set_config_option('path_php_binary', PHP_BINARY);
set_config_option('script_timeout', 60);
require_once __DIR__ . '/../../../shared/services/schema.php';
icct_nms_schema_install();
echo "PASS: complete plugin schema lifecycle upgrade.\n";
require_once __DIR__ . '/../../../shared/services/backend.php';
require_once __DIR__ . '/../../shared/services/protocol_preset_service.php';
require_once __DIR__ . '/../services/ntp_migration.php';
require_once __DIR__ . '/../services/ntp_input.php';
require_once __DIR__ . '/../../../alarms/services/alarm_service.php';
function nativeCheck($ok, $message) { if (!$ok) throw new RuntimeException($message); }
// Disposable fixture schema. Preserve all rows outside this explicitly disposable database.
$sql = preg_replace('/^--.*$/m', '', file_get_contents(__DIR__ . '/../../../shared/database/schema.sql'));
foreach (explode(';', $sql) as $statement) if (trim($statement) !== '') nativeCheck(db_execute($statement), 'Fixture schema failed');
db_execute("REPLACE INTO plugin_config(directory,name,status,version) VALUES('icct_nms','icct_nms',1,'1.4.40')");
db_execute("REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES('icct_nms_ntp_monitor_schema_version','1',NOW()),('icct_nms_schema_version','1.2.11',NOW())");
$host = db_fetch_row('SELECT * FROM host ORDER BY id LIMIT 1');
$host['id'] = 0; $host['hostname'] = '127.0.0.1'; $host['description'] = 'NTP native migration fixture';
$host['disabled'] = ''; $host['deleted'] = ''; $host['poller_id'] = 1;
foreach (db_fetch_assoc('SHOW COLUMNS FROM host') as $column) {
    if (!isset($host[$column['Field']]) && preg_match('/char|text/', $column['Type'])) $host[$column['Field']] = '';
}
$host['snmp_community'] = null; // Legacy non-SNMP device: cache must accept absent credentials.
$id = (int) sql_save($host, 'host');
nativeCheck($id > 0, 'Fixture host missing');
$cadence = max(60, (int) read_config_option('poller_interval'));
db_execute_prepared('INSERT INTO plugin_icct_nms_ntp_monitors(host_id,method,timeout,interval_seconds,stale_seconds,revision,updated_by,updated_at) VALUES(?,?,?,?,?,1,1,NOW())', [$id, 'udp', 2, 0, max(900, $cadence + 30)]);
db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['ntp_server_' . $id, '127.0.0.1']);
$history = '{"offset_ms":0,"stratum":2,"synchronized":true}';
db_execute_prepared('INSERT INTO plugin_icct_nms_ntp_monitor_history(host_id,status,sample_json,error,observed_at) VALUES(?,?,?,?,NOW())', [$id, 'Synchronized', $history, '']);
$rules = icct_nms_ntp_fault_starters(17);
$rules[0]['description'] = '';
db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['fault_rules_' . $id, json_encode($rules)]);
$host['id'] = $id;
$oldObservation = ['rule' => 0, 'graph_id' => 0, 'graph' => 'NTP clock offset', 'value' => 25, 'sample_time' => time() - 600, 'state' => 'Warning'];
icct_nms_alarm_record($host, $rules[0], $oldObservation);
$alarmKey = icct_nms_alarm_key($host, $rules[0], $oldObservation);
db_execute_prepared('UPDATE plugin_icct_nms_alarms SET acknowledged=1 WHERE alarm_key=?', [$alarmKey]);
$oldAlarm = db_fetch_row_prepared('SELECT * FROM plugin_icct_nms_alarms WHERE alarm_key=?', [$alarmKey]);
$oldAlarmHistory = db_fetch_assoc_prepared('SELECT * FROM plugin_icct_nms_alarm_history WHERE alarm_key=?', [$alarmKey]);
$before = icct_nms_ntp_assignment($id);
db_execute_prepared('INSERT INTO plugin_icct_nms_ntp_monitor_state(host_id,status,sample_json,last_error,config_hash,last_attempt,last_success) VALUES(?,?,?,\'\',?,DATE_SUB(NOW(),INTERVAL 10 MINUTE),DATE_SUB(NOW(),INTERVAL 10 MINUTE))', [$id, 'Synchronized', $history, icct_nms_ntp_hash($before)]);
$oldState = db_fetch_row_prepared('SELECT * FROM plugin_icct_nms_ntp_monitor_state WHERE host_id=?', [$id]);
icct_nms_schema_install();
$binding = icct_nms_ntp_binding($id);
nativeCheck($binding['local_data_id'] > 0, 'No native data source');
nativeCheck(count(json_decode($binding['graph_ids'], true)) === count(icct_nms_ntp_supported_metrics('udp')), 'Missing native graphs');
nativeCheck(icct_nms_ntp_assignment($id) === $before, 'Migration changed existing assignment');
nativeCheck(db_fetch_row_prepared('SELECT * FROM plugin_icct_nms_ntp_monitor_state WHERE host_id=?', [$id]) === $oldState, 'Migration changed current state');
nativeCheck(db_fetch_cell_prepared('SELECT sample_json FROM plugin_icct_nms_ntp_monitor_history WHERE host_id=?', [$id]) === $history, 'History changed');
nativeCheck(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['fault_rules_' . $id]) === json_encode($rules), 'Alarm rules changed');
nativeCheck(db_fetch_row_prepared('SELECT * FROM plugin_icct_nms_alarms WHERE alarm_key=?', [$alarmKey]) === $oldAlarm, 'Existing alarm or acknowledgement changed');
nativeCheck(db_fetch_assoc_prepared('SELECT * FROM plugin_icct_nms_alarm_history WHERE alarm_key=?', [$alarmKey]) === $oldAlarmHistory, 'Alarm journal changed');
icct_nms_ntp_native_migrate();
nativeCheck(icct_nms_ntp_binding($id) === $binding, 'Migration not idempotent');
nativeCheck((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM data_local WHERE host_id=? AND data_template_id=(SELECT id FROM data_template WHERE hash=?)', [$id, icct_nms_ntp_template_hash('data')]) === 1, 'Duplicate data source');
$command = db_fetch_cell_prepared('SELECT arg1 FROM poller_item WHERE local_data_id=? LIMIT 1', [$binding['local_data_id']]);
nativeCheck(str_contains((string) $command, '/protocols/ntp/metrics.php ' . escapeshellarg((string) $id)), 'Native poller command missing host ID: ' . $command);
nativeCheck((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_data_template_field_mappings WHERE data_template_id=(SELECT id FROM data_template WHERE hash=?)', [icct_nms_ntp_template_hash('data')]) === count(icct_nms_ntp_metrics()), 'Native output field mappings missing');
nativeCheck((int) db_fetch_cell_prepared('SELECT rrd_step FROM data_template_data WHERE local_data_id=?', [$binding['local_data_id']]) === (int) read_config_option('poller_interval'), 'Native data source does not follow the poller cadence');
echo "PASS: native template import, method-supported graphs sharing one datasource, poller cache, assignment/history/alarm preservation and idempotent migration.\n";

// Real UDP exchange with a loopback fixture, not an external time service.
function ntpFixture(int $port)
{
    $process = proc_open([PHP_BINARY, __DIR__ . "/udp_fixture.php", (string) $port], [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes);
    if (!is_resource($process) || trim(fgets($pipes[1])) !== "READY") throw new RuntimeException("UDP fixture did not start");
    foreach ($pipes as $pipe) fclose($pipe);
    return $process;
}
$fixturePort = 12300 + $id;
db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['ntp_port_' . $id, (string) $fixturePort]);
$pid = ntpFixture($fixturePort);
$values = icct_nms_ntp_native_input($id);
nativeCheck(proc_close($pid) === 0, 'UDP fixture failed');
nativeCheck(($values['collection_ok'] ?? null) === 1 && $values['synchronized'] === 1 && $values['stratum'] === 2, 'UDP native input did not collect');
nativeCheck($values['offset_ms'] > 0 && $values['root_dispersion_ms'] > 0 && $values['rms_offset_ms'] === null, 'Unsupported or actual UDP fields wrong');
$stored = db_fetch_row_prepared('SELECT * FROM plugin_icct_nms_ntp_monitor_history WHERE host_id=? ORDER BY id DESC LIMIT 1', [$id]);
$sample = json_decode($stored['sample_json'], true);
nativeCheck($sample['host_id'] === $id && $sample['server_address'] === '127.0.0.1' && $sample['schema_version'] === 3, 'Reading provenance missing');
// Use Cacti's real RRD create/update/graph paths, including all fields for future preset changes.
require_once $config['base_path'] . '/lib/rrd.php';
$rrdtool = trim((string) shell_exec('command -v rrdtool'));
nativeCheck($rrdtool !== '', 'Install rrdtool for the native integration test');
set_config_option('path_rrdtool', $rrdtool);
set_config_option('rrdtool_version', '1.7.0');
$source = (int) $binding['local_data_id'];
$path = get_data_source_path($source, true);
$rrdValues = array_map(static fn($v) => $v === null ? 'U' : $v, $values);
$step = (int) read_config_option('poller_interval');
$epoch = intdiv(time(), $step) * $step;
rrdtool_function_update([$path => ['local_data_id' => $source, 'times' => [$epoch - 3 * $step => $rrdValues, $epoch - 2 * $step => $rrdValues, $epoch - $step => $rrdValues]]]);
nativeCheck(is_file($path), 'Native RRD was not created');
$info = shell_exec(escapeshellarg($rrdtool) . ' info ' . escapeshellarg($path));
foreach (array_keys(icct_nms_ntp_metrics()) as $metric) nativeCheck(str_contains($info, 'ds[' . $metric . ']'), 'Native RRD lacks future metric ' . $metric);
$graphIds = json_decode($binding['graph_ids'], true);
$png = rrdtool_function_graph($graphIds[0], 0, ['image_format' => 'png', 'graph_start' => $epoch - 3600, 'graph_end' => $epoch]);
nativeCheck(is_string($png) && str_starts_with($png, "\x89PNG\r\n\x1a\n"), 'Native graph did not render a PNG: ' . substr((string) $png, 0, 200));
file_put_contents($root . '/ntp-native-qa.png', $png);
$allGraphs = db_fetch_assoc_prepared('SELECT DISTINCT gi.local_graph_id FROM graph_templates_item gi JOIN data_template_rrd r ON r.id=gi.task_item_id WHERE r.local_data_id=? AND gi.local_graph_id>0', [$source]);
nativeCheck(count($allGraphs) === count(icct_nms_ntp_metrics()), 'Not every metric has a graph');
foreach ($allGraphs as $row) {
    $rendered = rrdtool_function_graph((int) $row['local_graph_id'], 0, ['image_format' => 'png', 'graph_start' => $epoch - 3600, 'graph_end' => $epoch]);
    nativeCheck(is_string($rendered) && str_starts_with($rendered, "\x89PNG\r\n\x1a\n"), 'Metric graph failed: ' . $row['local_graph_id']);
}
echo "PASS: Cacti RRD creation, numeric updates, all future metric fields and native graph PNG rendering.\n";
require_once __DIR__ . '/../../../graphs/services/graph_service.php';
require_once __DIR__ . '/../services/ntp_graph_view.php';
$archive = icct_nms_ntp_graph_archive($id, $epoch - 3 * $step, $epoch);
$offsetSeries = $archive['offset_ms'] ?? [];
nativeCheck(in_array($offsetSeries['graph_id'] ?? 0, array_map('intval', $graphIds), true),
    'History did not resolve a graph bound to the native NTP data input.');
$offsetPoints = array_filter($offsetSeries['points'] ?? [], static fn ($value) => $value !== null);
nativeCheck($offsetPoints && abs(end($offsetPoints) - $values['offset_ms']) < 0.001,
    'History did not return the real clock offset from the device RRD.');

$count = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_icct_nms_ntp_monitor_history WHERE host_id=?', [$id]);
icct_nms_ntp_native_input($id);
nativeCheck((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_icct_nms_ntp_monitor_history WHERE host_id=?', [$id]) === $count, 'Duplicate collection within native poll cycle');
icct_backend_protocol_state_write($id, 'ntp', false);
nativeCheck(icct_nms_ntp_native_input($id) === [], 'Disabled NTP collected');
icct_backend_protocol_state_write($id, 'ntp', true);
$savedCollector = $config['poller_id']; $config['poller_id'] = 99;
nativeCheck(icct_nms_ntp_native_input($id) === [], 'Wrong collector collected');
$config['poller_id'] = $savedCollector;
db_execute_prepared('UPDATE plugin_icct_nms_ntp_monitor_state SET last_attempt=DATE_SUB(NOW(),INTERVAL 1 DAY) WHERE host_id=?', [$id]);
$stale = icct_nms_ntp_metric_values(icct_nms_ntp_current($id));
nativeCheck($stale['offset_ms'] === null && $stale['collection_ok'] === 0, 'Stale measurement exported');
$latest = icct_nms_ntp_latest($id);
nativeCheck($latest['status'] === 'Synchronized' && $latest['sample']['offset_ms'] !== null,
    'The device view lost its last recorded measurement between polls.');
// Fixture is gone: the timeout must save a failed attempt and expose an availability alarm.
$failed = icct_nms_ntp_native_input($id);
nativeCheck($failed['collection_ok'] === 0 && $failed['synchronized'] === null, 'Timeout became a synchronization measurement');
nativeCheck(icct_nms_ntp_current($id)['status'] === 'Unavailable', 'Failed attempt not saved');
$unknown = icct_nms_ntp_fault_observations($host, $rules)[0];
nativeCheck($unknown['state'] === 'Unknown', 'Missing offset was treated as normal');
icct_nms_alarm_record($host, $rules[0], $unknown);
nativeCheck(db_fetch_cell_prepared('SELECT state FROM plugin_icct_nms_alarms WHERE alarm_key=?', [$alarmKey]) === 'Active', 'Missing data resolved the existing alarm');
$recovered = $sample;
$recovered['offset_ms'] = 0.0;
db_execute_prepared('UPDATE plugin_icct_nms_ntp_monitor_state SET status=?,sample_json=?,last_attempt=NOW(),last_success=NOW() WHERE host_id=?', ['Synchronized', json_encode($recovered), $id]);
$normal = icct_nms_ntp_fault_observations($host, $rules)[0];
nativeCheck($normal['state'] === 'Normal', 'Fresh zero did not recover offset alarm');
icct_nms_alarm_record($host, $rules[0], $normal);
nativeCheck(db_fetch_cell_prepared('SELECT state FROM plugin_icct_nms_alarms WHERE alarm_key=?', [$alarmKey]) === 'Resolved', 'Alarm did not resolve under its original key');
nativeCheck((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_icct_nms_alarms WHERE host_id=?', [$id]) === 1, 'Duplicate alarm owner');
$afterFailure = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_icct_nms_ntp_monitor_history WHERE host_id=?', [$id]);
nativeCheck($afterFailure === $count + 1, 'Failure history missing');
$assignment = icct_nms_ntp_assignment($id);
$presetValues = array_intersect_key($assignment, array_flip(array_merge(icct_nms_ntp_fields(), icct_nms_ntp_optional_fields())));
icct_nms_save_protocol_preset($presetValues + ['preset_protocol'=>'ntp']);
nativeCheck(icct_nms_ntp_assignment($id) === $assignment, 'Saving defaults changed a device');
icct_nms_ntp_store_assignment($id, $presetValues);
nativeCheck(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['fault_rules_' . $id]) === json_encode($rules), 'Ordinary save replaced existing alarms');
nativeCheck(!db_fetch_cell("SHOW TABLES LIKE 'plugin_icct_nms_ntp_presets'"), 'Legacy preset table remains');
nativeCheck(!db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_ntp_bindings LIKE 'preset_id'"), 'Legacy preset column remains');
nativeCheck((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_icct_nms_ntp_monitor_history WHERE host_id=?', [$id]) === $afterFailure, 'Saving assignment removed history');
$beforeRollback = icct_nms_ntp_assignment($id);
$beforeBinding = icct_nms_ntp_binding($id);
try {
    icct_nms_ntp_store_assignment($id, array_replace($presetValues, ['timeout' => 3, 'graphs' => ['frequency']]));
    throw new LogicException('Unsupported UDP graph-only selection was accepted');
} catch (InvalidArgumentException $expected) {}
nativeCheck(icct_nms_ntp_assignment($id) === $beforeRollback && icct_nms_ntp_binding($id) === $beforeBinding, 'Failed save did not roll back assignment and binding');
// Two independent Cacti input processes must share a single physical observation.
$pid = ntpFixture($fixturePort);
$children = [];
for ($n = 0; $n < 2; $n++) {
    $process = proc_open([PHP_BINARY, '-d', 'error_reporting=8191', __DIR__ . '/../metrics.php', (string) $id], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $children[] = [$process, $pipes];
}
foreach ($children as [$process, $pipes]) {
    $out = trim(stream_get_contents($pipes[1]));
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    nativeCheck(proc_close($process) === 0 && preg_match('/^offset_ms:[^ ]+(?: [a-z_]+:(?:U|-?[0-9]+\.[0-9]+)){16}$/D', $out), 'Native CLI numeric output invalid: ' . $out . $err);
    nativeCheck(str_contains($out, 'collection_ok:1.000000000'), 'Concurrent CLI did not return actual reading');
}
nativeCheck(proc_close($pid) === 0, 'Concurrent UDP fixture failed');
nativeCheck((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_icct_nms_ntp_monitor_history WHERE host_id=?', [$id]) === $afterFailure + 1, 'Concurrent native inputs duplicated collection');
echo "PASS: real UDP native collection, provenance, single collection per cycle, disabled/wrong collector, stale data, failure history, protocol defaults isolation and alarm preservation.\n";
echo "PASS: preserved state/acknowledgements/journal, original-key alarm recovery, transactional save rollback and concurrent native CLI inputs.\n";
