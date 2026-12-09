<?php

require_once __DIR__ . '/../services/ntp_input.php';
require_once __DIR__ . '/../services/ntp_templates.php';
require_once __DIR__ . '/../../../dashboard/topology/services/backend/topology_config.php';

function checkNative($ok, $message) { if (!$ok) throw new RuntimeException($message); }
function icct_nms_id($value) { return (int) $value; }
function rejectsNative($operation) {
    try { $operation(); } catch (InvalidArgumentException | RuntimeException $expected) { return; }
    throw new LogicException('Invalid native NTP configuration accepted');
}
checkNative(icct_nms_ntp_effective_cadence(60, 300) === 300, 'Existing slower RRD cadence was ignored.');
checkNative(icct_nms_ntp_effective_cadence(300, 60) === 300, 'NTP was scheduled faster than the main poller.');
checkNative(icct_nms_ntp_effective_cadence(60, 90) === 120, 'NTP cadence did not round to a supported poller slot.');
checkNative(icct_nms_ntp_attempt_due(null, 0, 60, 120), 'First attempt must run');
checkNative(!icct_nms_ntp_attempt_due(120, 0, 60, 179), 'Duplicate poll bucket ran');
checkNative(icct_nms_ntp_attempt_due(179, 0, 60, 180), 'Next native poll bucket skipped');
checkNative(icct_nms_ntp_attempt_due(120, 300, 60, 180), 'Legacy interval blocked the next poll');
checkNative(icct_nms_ntp_attempt_due(120, 300, 60, 420), 'Saved interval did not run');
checkNative(icct_nms_ntp_attempt_due(180, 0, 60, 120), 'Clock rollback blocked collection');
checkNative(icct_nms_ntp_attempt_due(302, 300, 300, 601), 'Poller start jitter skipped a graph slot');
checkNative(icct_nms_ntp_attempt_due(302, 600, 300, 601), 'Legacy interval blocked the next poller slot');
checkNative(icct_nms_ntp_attempt_due(302, 600, 300, 901), 'Longer interval skipped its due slot');

$current = ['status' => 'Synchronized', 'attempted_epoch' => time(), 'sample' => [
    'offset_ms' => 0.0, 'synchronized' => true, 'stratum' => 2, 'root_dispersion_ms' => 0.25,
]];
$values = icct_nms_ntp_metric_values($current);
checkNative($values['offset_ms'] === 0.0 && $values['synchronized'] === 1 && $values['jitter_ms'] === null, 'Zero, synchronization or unsupported measurement lost');
$negative = icct_nms_ntp_metric_values(array_replace($current, ['sample' => ['offset_ms' => -3.5, 'synchronized' => true]]));
checkNative($negative['absolute_offset_ms'] === 3.5 && $negative['offset_ms'] === -3.5, 'Signed and absolute measurements mixed');
foreach (['Stale', 'Unavailable'] as $status) {
    $unknown = icct_nms_ntp_metric_values(array_replace($current, ['status' => $status, 'sample' => null]));
    checkNative($unknown['collection_ok'] === 0 && $unknown['synchronized'] === null && $unknown['offset_ms'] === null, 'Missing reading became healthy zero');
}
$reported = icct_nms_ntp_reading_values(array_replace($current, [
    'attempted_epoch' => 100,
    'sample' => ['offset_ms' => -3.5, 'absolute_offset_ms' => -3.5, 'observed_epoch' => 102],
]));
checkNative($reported['absolute_offset_ms'] === 3.5 && $reported['age_seconds'] === 2, 'Device readings differ from the saved graph input metrics');
$output = icct_nms_ntp_output(['offset_ms' => 0, 'jitter_ms' => INF, 'frequency_ppm' => NAN, 'root_delay_ms' => -1.5]);
checkNative(str_contains($output, 'offset_ms:0.000000000') && str_contains($output, 'jitter_ms:U') && str_contains($output, 'frequency_ppm:U') && str_contains($output, 'root_delay_ms:-1.500000000'), 'Invalid native numeric serialization');
checkNative(count(explode(' ', $output)) === 17 && !str_contains($output, "\n"), 'Multi-output script contract changed');
checkNative(!isset(icct_nms_ntp_supported_metrics('udp')['jitter_ms']) && isset(icct_nms_ntp_supported_metrics('udp')['root_dispersion_ms']), 'UDP capabilities fabricated');
rejectsNative(fn() => icct_nms_ntp_options(['retention_days' => 0]));
rejectsNative(fn() => icct_nms_ntp_options(['retention_days' => 3651]));
rejectsNative(fn() => icct_nms_ntp_options(['graphs' => ['arbitrary']]));
rejectsNative(fn() => icct_nms_ntp_options(['ntp_graph_selection' => 1]));
checkNative(icct_nms_ntp_options([], ['retention_days' => 90, 'graphs' => ['sync']]) === ['retention_days' => 90, 'graphs' => ['sync']], 'Saved options did not survive absent fields');
$policySettings = ['method' => 'udp', 'expected_source' => '', 'maximum_offset_ms' => '81', 'maximum_delay_ms' => '19', 'alarm_unsynchronized' => '0'];
$policy = array_column(icct_nms_ntp_preset_rules($policySettings), null, 'parameter');
checkNative($policy['absolute_offset_ms']['maximum'] == 81 && $policy['peer_delay_ms']['maximum'] == 19 && !$policy['synchronized']['enabled'], 'Preset controls and saved policy disagree');
checkNative(isset($policy['jitter_ms']) && !isset($policy['source_matches']), 'Preset must retain locally measurable jitter without inventing source alarms');
$withSource = array_column(icct_nms_ntp_preset_rules(array_replace($policySettings, ['method' => 'local', 'expected_source' => '192.0.2.1']), ['alarm_rules' => array_values($policy)]), null, 'parameter');
checkNative($withSource['source_matches']['expected_source'] === '192.0.2.1', 'New expected-source policy was not added');

$sample = icct_nms_ntp_parse('C0000201,192.0.2.1,2,1700000000,0.001,-0.002,0.003,-1.5,0.2,0.4,0.005,0.006,64,Normal');
checkNative($sample['system_offset_ms'] === 1.0 && $sample['offset_ms'] === -2.0 && $sample['root_dispersion_ms'] === 6.0 && $sample['frequency_ppm'] === -1.5 && $sample['update_interval_s'] === 64.0, 'Chrony units or expanded readings incorrect');
rejectsNative(fn() => icct_nms_ntp_parse('C0000201,192.0.2.1,2,1700000000,0,0,0,0,0,-1,0,0,64,Normal'));

$xml = icct_nms_ntp_template_xml();
$doc = new DOMDocument();
checkNative($doc->loadXML($xml, LIBXML_NONET), 'Native XML invalid');
$xpath = new DOMXPath($doc);
checkNative($xpath->query('//input_output[text()="out"]')->length === 17, 'Missing output fields');
checkNative($xpath->query('//data_source_type_id[text()="1"]')->length === 17, 'Measurements must be GAUGE data sources');
$ids = [];
foreach ($xpath->query('//*[starts-with(name(),"hash_")]') as $element) {
    checkNative(!isset($ids[$element->nodeName]), 'Duplicate native template identity');
    $ids[$element->nodeName] = true;
}
foreach (array_keys(icct_nms_ntp_metrics()) as $name) {
    checkNative(strlen($name) <= 19, 'RRD field name too long');
    checkNative(isset($ids['hash_000103' . icct_nms_ntp_template_hash('graph:' . $name)]), 'Metric graph missing');
}
checkNative(base64_decode($xpath->query('//input_string')->item(0)->textContent) === '<path_php_binary> -q <path_cacti>/plugins/icct_nms/protocols/ntp/metrics.php <host_id>', 'Unsafe or unbound native command');
echo "PASS: NTP native scheduling, unknown/zero semantics, measurement units, presets and complete Cacti XML contract.\n";

checkNative(icct_nms_ntp_options(['ntp_graph_selection'=>'all','graphs'=>['sync']], ['retention_days'=>90,'graphs'=>['sync']]) === ['retention_days'=>90,'graphs'=>array_keys(icct_nms_ntp_graph_groups())], 'Automatic graph selection must override saved or submitted subsets while preserving retention');

$tracking = 'C0000201,192.0.2.1,2,1700000000,0.001,-0.002,0.003,-1.5,0.2,0.4,0.005,0.006,64,Normal';
$udpReply = ['synchronized' => true, 'source_id' => 'C0000201', 'source_address' => null, 'jitter_ms' => null, 'offset_ms' => 0.45];
$readTelemetry = static fn ($kind) => $kind === 'tracking' ? $tracking : '192.0.2.1,9,4,128,0.01,0.02,0.0001,0.003';
$enriched = icct_nms_ntp_local_telemetry($udpReply, $readTelemetry);
checkNative($enriched['source_address'] === '192.0.2.1' && $enriched['jitter_ms'] === 3.0 &&
    $enriched['offset_ms'] === 0.45, 'Telemetry must enrich the matching reply without replacing UDP measurements');
$mismatch = array_replace($udpReply, ['source_id' => 'C0000202']);
checkNative(icct_nms_ntp_local_telemetry($mismatch, $readTelemetry) === $mismatch, 'Unrelated chrony source was attached');
$changed = 0;
$changedTelemetry = static function ($kind) use (&$changed, $tracking, $readTelemetry) {
    if ($kind === 'jitter') return $readTelemetry($kind);
    return ++$changed === 1 ? $tracking : str_replace('1700000000', '1700000001', $tracking);
};
checkNative(icct_nms_ntp_local_telemetry($udpReply, $changedTelemetry) === $udpReply, 'Source rotation mixed NTP readings');
$sparse = icct_nms_ntp_local_telemetry($udpReply, static fn ($kind) => $kind === 'tracking'
    ? $tracking : '192.0.2.1,2,2,128,0.01,0.02,0.0001,0.003');
checkNative($sparse['source_address'] === '192.0.2.1' && $sparse['jitter_ms'] === null, 'Sparse history fabricated jitter or lost a verified source');
echo "PASS: Local source and jitter match the NTP response, and unknown readings stay unknown.\n";
