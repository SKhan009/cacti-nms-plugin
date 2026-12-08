<?php
/** Repeat the real Cacti plugin lifecycle only in an explicitly marked disposable database. */
$options = getopt('', ['cacti-root:', 'database:']);
$root = realpath($options['cacti-root'] ?? '');
$database = $options['database'] ?? '';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D', $database) ||
    (json_decode(@file_get_contents($root . '/.icct-disposable-qa.json'), true)['database'] ?? '') !== $database) {
    exit(2);
}
require $root . '/include/cli_check.php';
if (db_fetch_cell('SELECT DATABASE()') !== $database) exit(3);

$plugin = $root . '/plugins/icct_nms';
require_once $plugin . '/setup.php';
require_once $plugin . '/shared/services/bootstrap.php';
icct_nms_backend(true);

function verifyReinstall(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

verifyReinstall(plugin_icct_nms_install(), 'Initial install failed.');
require_once $plugin . '/protocols/ntp/services/ntp_template_selection.php';
$presets = icct_nms_protocol_presets();
$ntp = icct_nms_ntp_default_selection();
$ntp['graphs'] = array_slice($ntp['graphs'], 0, 1);
$netflow = icct_nms_netflow_default_selection();
$netflow['graphs'] = array_slice($netflow['graphs'], 0, 1);
$storedNtp = ['server_address'=>'192.0.2.19', 'timeout'=>7, 'template_links'=>$ntp, 'alarm_rules'=>[]];
$storedNetflow = ['template_links'=>$netflow, 'collector'=>'192.0.2.21', 'port'=>22777,
    'transport'=>'tcp', 'expected_version'=>10, 'destination_mode'=>'manual', 'bandwidth_limit_mbps'=>137];
$presets['ntp'] = array_replace($presets['ntp'], $storedNtp);
$presets['netflow'] = array_replace($presets['netflow'], $storedNetflow);
icct_backend_category_execute('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',
    [json_encode($presets, JSON_THROW_ON_ERROR), 'protocol_defaults']);

$graphPresets = [
    icct_nms_ntp_template_hash('graph:offset_ms') => [],
    icct_nms_netflow_template_hash('graph:bandwidth') => null,
];
foreach ($graphPresets as $hash => $replacement) {
    $graph = (int) db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?', [$hash]);
    verifyReinstall($graph > 0, 'Fixture Graph Template is missing.');
    $key = 'graph_fault_presets_' . $graph;
    if ($replacement === null) {
        $rules = json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]), true, 32, JSON_THROW_ON_ERROR);
        $replacement = [array_replace($rules[0], ['maximum'=>137, 'name'=>'QA saved bandwidth threshold'])];
    }
    icct_backend_category_execute('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',
        [json_encode($replacement, JSON_THROW_ON_ERROR), $key]);
}

// A legacy catalogue can have saved rule choices without the newer starter marker.
$types = icct_nms_device_types();
foreach ($types as &$type) {
    if (($type['seed_key'] ?? '') !== 'inventory:ntp-server') continue;
    $type['automation_rule_id'] = 0;
    $type['automation_rule_ids'] = [];
}
unset($type);
icct_backend_category_execute('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?',
    [json_encode($types, JSON_THROW_ON_ERROR), 'device_type_profiles']);
icct_backend_category_execute('DELETE FROM plugin_icct_nms_meta WHERE meta_key=?', ['ntp_device_defaults_v1']);

$snapshot = static fn() => [
    db_fetch_assoc("SELECT meta_key,meta_value,updated_at FROM plugin_icct_nms_meta
                   WHERE meta_key IN ('protocol_defaults','protocol_versions','device_type_profiles','rack_profiles')
                   OR meta_key LIKE 'graph_fault_presets_%' ORDER BY meta_key"),
    db_fetch_assoc('SELECT * FROM plugin_icct_nms_categories ORDER BY id'),
    db_fetch_assoc('SELECT * FROM automation_templates ORDER BY id'),
    db_fetch_assoc('SELECT * FROM automation_graph_rules ORDER BY id'),
];
$before = $snapshot();
verifyReinstall(plugin_icct_nms_install(), 'Repeat install failed.');
verifyReinstall($before === $snapshot(), 'Repeat installation changed preset entries or rule IDs.');
$saved = icct_nms_protocol_presets();
foreach (['ntp'=>$storedNtp, 'netflow'=>$storedNetflow] as $protocol => $expected) {
    foreach ($expected as $key => $value) {
        verifyReinstall(($saved[$protocol][$key] ?? null) === $value, "Saved $protocol $key did not survive installation.");
    }
}
verifyReinstall(plugin_icct_nms_upgrade(), 'Repeat upgrade failed.');
verifyReinstall($before === $snapshot(), 'Upgrade changed preset entries or rule IDs.');
echo "PASS: install and upgrade preserve saved protocol presets, removed severity choices, Device Types, segments and native rules.\n";
