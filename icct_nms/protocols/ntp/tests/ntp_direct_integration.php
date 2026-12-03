<?php
/** Run only in a marked disposable Cacti database, after the native integration suite. */
$options = getopt('', ['cacti-root:', 'database:']);
$root = realpath($options['cacti-root'] ?? '');
$database = $options['database'] ?? '';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D', $database) ||
    (json_decode(@file_get_contents($root . '/.icct-disposable-qa.json'), true)['database'] ?? '') !== $database) exit(2);
require $root . '/include/cli_check.php';
if (db_fetch_cell('SELECT DATABASE()') !== $database) throw new RuntimeException('Wrong database.');
require_once __DIR__ . '/../../../shared/services/backend.php';
require_once __DIR__ . '/../services/ntp_templates.php';
require_once __DIR__ . '/../services/ntp_direct_migration.php';
function directCheck($ok, $why) { if (!$ok) throw new RuntimeException($why); }
$ids = array_column(db_fetch_assoc('SELECT m.host_id FROM plugin_icct_nms_ntp_monitors m JOIN host h ON h.id=m.host_id WHERE h.deleted=\'\' ORDER BY m.host_id LIMIT 3'), 'host_id');
directCheck(count($ids) === 3, 'Three fixture devices required.');
$before = [];
foreach ($ids as $i => $id) {
    db_execute_prepared('UPDATE plugin_icct_nms_ntp_monitors SET method=? WHERE host_id=?', [['local', 'ssh', 'auto'][$i], $id]);
    db_execute_prepared('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['ntp_server_' . $id, $i === 1 ? '2001:db8::123' : '127.0.0.1']);
    $before[$id] = icct_nms_ntp_binding((int) $id);
}
$history = db_fetch_assoc('SELECT * FROM plugin_icct_nms_ntp_monitor_history ORDER BY id');
$graphs = db_fetch_assoc('SELECT id,host_id,graph_template_id FROM graph_local ORDER BY id');
$alarms = db_fetch_assoc('SELECT * FROM plugin_icct_nms_alarms ORDER BY id');
db_execute_prepared('DELETE FROM plugin_icct_nms_meta WHERE meta_key=?', ['ntp_direct_only_v1']);
icct_nms_ntp_direct_migrate();
foreach ($ids as $i => $id) {
    $device = icct_nms_ntp_assignment((int) $id);
    $binding = icct_nms_ntp_binding((int) $id);
    directCheck($device['method'] === 'udp' && $binding['settings']['method'] === 'udp', 'Legacy method survived');
    directCheck($device['server_address'] === ($i === 1 ? '2001:db8::123' : '127.0.0.1'), 'Target IP changed');
    directCheck($binding['local_data_id'] === $before[$id]['local_data_id'], 'Native data source replaced');
    directCheck(count(json_decode($binding['graph_ids'], true)) === 10, 'Direct NTP must show ten supported graphs');
}
directCheck($history === db_fetch_assoc('SELECT * FROM plugin_icct_nms_ntp_monitor_history ORDER BY id'), 'Observation history changed');
directCheck($graphs === db_fetch_assoc('SELECT id,host_id,graph_template_id FROM graph_local ORDER BY id'), 'Graph identities changed');
directCheck($alarms === db_fetch_assoc('SELECT * FROM plugin_icct_nms_alarms ORDER BY id'), 'Alarm history changed');
$after = db_fetch_assoc('SELECT * FROM plugin_icct_nms_ntp_monitors ORDER BY host_id');
icct_nms_ntp_direct_migrate();
directCheck($after === db_fetch_assoc('SELECT * FROM plugin_icct_nms_ntp_monitors ORDER BY host_id'), 'Migration is not idempotent');
echo "PASS: Local/SSH/auto become Direct NTP; IPv4/IPv6 targets, data sources, graph identities, observations and alarms survive; migration is idempotent.\n";
