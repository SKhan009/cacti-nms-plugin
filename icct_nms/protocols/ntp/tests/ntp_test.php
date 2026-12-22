<?php

require_once __DIR__ . '/../services/ntp_collector.php';
require_once __DIR__ . '/../../../dashboard/topology/services/backend/topology_config.php';

function read_config_option($key)
{
    return 60;
}
function icct_backend_inventory_collector_id()
{
    return 1;
}
function checkNtp($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
function rejectsNtp($operation)
{
    try {
        $operation();
    } catch (InvalidArgumentException | RuntimeException $error) {
        return;
    }
    throw new LogicException('Invalid NTP input was accepted.');
}

$values = [
    'method' => 'udp',
    'server_address' => '192.0.2.10',
    'timeout' => 5,
    'interval_seconds' => 60,
    'stale_seconds' => 180,
];
checkNtp(icct_nms_ntp_validate($values)['timeout'] === 5, 'Collection settings conversion failed.');
checkNtp(icct_nms_ntp_validate(array_diff_key($values, ['stale_seconds' => true]))['stale_seconds'] === 125, 'Stale timing must be derived without a submitted setting.');
checkNtp(icct_nms_ntp_validate(array_replace($values, ['interval_seconds' => 999]))['stale_seconds'] === 125, 'Legacy stale override must be ignored.');
checkNtp(icct_nms_ntp_stale_window(['interval_seconds'=>0, 'timeout'=>5], 300) === 605, 'Native 300 second data source cadence ignored.');
checkNtp(icct_nms_ntp_stale_window(['interval_seconds'=>600, 'timeout'=>5], 300) === 605, 'Legacy collection override must not extend freshness.');
$perPoll = icct_nms_ntp_validate(array_replace($values, [
    'method' => 'udp', 'interval_seconds' => 0, 'server_address' => '2001:db8::123', 'maximum_delay_ms' => '35',
]));
checkNtp($perPoll['interval_seconds'] === 60 && $perPoll['maximum_delay_ms'] === '35' &&
    icct_nms_ntp_effective_method($perPoll + ['hostname' => '127.0.0.1']) === 'udp',
    'A configured server must take precedence over collector chrony in automatic mode.');
checkNtp(icct_nms_ntp_effective_method(['method' => 'ssh', 'hostname' => '127.0.0.1']) === 'udp',
    'Legacy settings must use direct UDP without SSH.');
rejectsNtp(fn() => icct_nms_ntp_validate(array_replace($values, ['server_address' => 'udp://10.0.0.1'])));
$posted = array_diff_key($values, ['method' => true]) + ['ntp_method' => 'udp'];
require_once __DIR__ . '/../../shared/services/protocol_preset_service.php';
checkNtp(
    icct_nms_protocol_preset_validate('ntp', $posted)['method'] === 'udp',
    'Protocol presets must accept the safe NTP form field.',
);
checkNtp(
    icct_nms_ntp_validate($posted)['method'] === 'udp',
    'NTP form alias must retain the native stored field.',
);
rejectsNtp(fn() => icct_nms_ntp_validate(array_replace($posted, ['ntp_method' => []])));
checkNtp(
    icct_nms_ntp_form_values($posted)['method'] === 'udp',
    'Failed form redisplay must retain collection method.',
);

foreach (
    [
        'method' => 'invalid',
        'timeout' => 0,
    ]
    as $field => $invalid
) {
    rejectsNtp(fn() => icct_nms_ntp_validate(array_replace($values, [$field => $invalid])));
}
rejectsNtp(fn() => icct_nms_ntp_validate(array_diff_key($values, ['method' => true])));
rejectsNtp(fn() => icct_nms_ntp_validate(array_replace($values, ['timeout' => []])));
checkNtp(icct_nms_ntp_local_device(['hostname' => '::1']), 'IPv6 localhost rejected.');
$collector = ['hostname' => gethostname(), 'poller_id' => 1];
checkNtp(icct_nms_ntp_local_device($collector), 'Collector hostname rejected.');
checkNtp(
    !icct_nms_ntp_local_device(array_replace($collector, ['poller_id' => 2])),
    'Collector hostname accepted for a different poller.',
);
checkNtp(
    !icct_nms_ntp_local_device(['hostname' => '192.0.2.4']),
    'Remote clock relabelled as collector.',
);

$staticCollector = ['hostname' => '192.0.2.10', 'poller_id' => 1];
checkNtp(icct_nms_ntp_local_device($staticCollector, true), 'Configured static collector address rejected during save.');
checkNtp(icct_nms_ntp_local_device($staticCollector), 'Configured static collector address rejected during collection.');
$remoteCollector = ['hostname' => '2001:db8:0:0:0:0:0:2', 'poller_id' => 2];
checkNtp(icct_nms_ntp_local_device($remoteCollector, true), 'Canonical static IPv6 address rejected on the central web server.');
checkNtp(!icct_nms_ntp_local_device($remoteCollector), 'Local read allowed on the wrong collector.');
checkNtp(!icct_nms_ntp_local_device(array_replace($staticCollector, ['hostname' => '192.0.2.4']), true),
    'Unrelated IP accepted as the collector.');

foreach (['udp'] as $method) {
    checkNtp(
        icct_nms_ntp_validate(array_replace($values, ['method' => $method]))['method'] === $method,
        'Direct monitoring method was rejected.',
    );
}
$sent = 2085978495.875; // The response crosses the 2036 NTP timestamp rollover.
$origin = icct_nms_ntp_timestamp($sent);
$reply =
    "\x24\x02" .
    str_repeat("\0", 10) .
    "GPS\0" .
    icct_nms_ntp_timestamp($sent - 1) .
    $origin .
    icct_nms_ntp_timestamp($sent + 0.25) .
    icct_nms_ntp_timestamp($sent + 0.375);
$direct = icct_nms_ntp_udp_sample($reply, $origin, $sent, $sent + 0.5, 'ntp.lan');
checkNtp(
    $direct['synchronized'] &&
        $direct['offset_ms'] === 62.5 &&
        $direct['peer_delay_ms'] === 375.0 &&
        $direct['server_address'] === 'ntp.lan' &&
        $direct['source_address'] === null &&
        $direct['jitter_ms'] === null,
    'Direct NTP timestamps or source semantics are incorrect.',
);
$unsynced = icct_nms_ntp_udp_sample(
    "\xe4" . substr($reply, 1),
    $origin,
    $sent,
    $sent + 0.5,
    'ntp.lan',
);
checkNtp(
    !$unsynced['synchronized'] && $unsynced['offset_ms'] === null &&
        $unsynced['server_sent_epoch'] === $direct['server_sent_epoch'],
    'Unsynchronized reply produced a clock offset.',
);
rejectsNtp(
    fn() => icct_nms_ntp_udp_sample($reply, str_repeat("\0", 8), $sent, $sent + 0.5, 'ntp.lan'),
);
rejectsNtp(
    fn() => icct_nms_ntp_udp_sample(substr($reply, 0, 47), $origin, $sent, $sent + 0.5, 'ntp.lan'),
);

$csv = 'C0000201,192.0.2.1,2,1793799702.492115327,0.0001,-0.002,0.003,1,0,2,0.004,0.005,64,Normal';
$sample = icct_nms_ntp_parse($csv);
checkNtp(
    $sample['offset_ms'] === -2.0 &&
        $sample['root_delay_ms'] === 4.0 &&
        $sample['rms_offset_ms'] === 3.0 &&
        $sample['synchronized'],
    'Unit conversion or synchronization failed.',
);
checkNtp(
    icct_nms_ntp_evaluate($sample, $values)[0] === 'Synchronized',
    'Valid measurement rejected.',
);
$zero = icct_nms_ntp_parse(str_replace('-0.002', '0', $csv));
checkNtp($zero['offset_ms'] === 0.0, 'Measured zero became missing.');
$unsynchronized = icct_nms_ntp_parse('00000000,,0,0,0,0,0,0,0,0,0,0,0,Not synchronised');
checkNtp(
    !$unsynchronized['synchronized'] && $unsynchronized['offset_ms'] === null,
    'Unsynchronized zero presented as measured offset.',
);
$local = icct_nms_ntp_parse(
    str_replace(['C0000201', '192.0.2.1'], ['7F7F0101', '127.127.1.1'], $csv),
);
checkNtp(
    !$local['synchronized'] && $local['local_reference'] && $local['offset_ms'] === null,
    'Local reference falsely marked synchronized.',
);
foreach (
    [
        '',
        '506 Cannot talk to daemon',
        $csv . "\n" . $csv,
        str_replace('-0.002', 'INF', $csv),
        str_replace('-0.002', '1e308', $csv),
        str_replace(',2,179379', ',17,179379', $csv),
        str_replace(',Normal', ',Unknown', $csv),
    ]
    as $bad
) {
    rejectsNtp(fn() => icct_nms_ntp_parse($bad));
}
checkNtp(
    icct_nms_ntp_command() === [
        '/usr/bin/sudo',
        '-n',
        '-u',
        'chrony',
        '--',
        '/usr/bin/chronyc',
        '-n',
        '-c',
        '-h',
        '/run/chrony/chronyd.sock',
        'tracking',
    ],
    'Clock-control command exposed.',
);
require_once __DIR__ . '/../services/ntp_history.php';
$filter = icct_nms_ntp_history_filter(2, ['ntp_from' => '2026-11-04', 'ntp_to' => '2026-11-04']);
checkNtp(
    $filter['args'] === [2, '2026-11-04 00:00:00', '2026-11-04 23:59:59'],
    'History filter must include the whole selected day.',
);
rejectsNtp(fn() => icct_nms_ntp_history_filter(2, ['ntp_from' => '2026-02-29']));
rejectsNtp(
    fn() => icct_nms_ntp_history_filter(2, ['ntp_from' => '2026-11-05', 'ntp_to' => '2026-11-04']),
);
$statusFilter = icct_nms_ntp_history_filter(2, [
    'ntp_from' => '2026-11-04',
    'ntp_status' => 'Unavailable',
]);
checkNtp(
    $statusFilter['where'] === 'host_id=? AND observed_at>=? AND status=?' &&
        $statusFilter['args'] === [2, '2026-11-04 00:00:00', 'Unavailable'] &&
        $statusFilter['params'] === ['ntp_from' => '2026-11-04', 'ntp_status' => 'Unavailable'],
    'History status must be bound with the selected date and preserved in pagination and export.',
);
rejectsNtp(fn() => icct_nms_ntp_history_filter(2, ['ntp_status' => ['Unavailable']]));
$rows = [
    ['observed_at' => '2026-11-04 12:00:00', 'sample' => ['jitter_ms' => 0.0]],
    ['observed_at' => '2026-11-04 12:05:00', 'sample' => null],
    ['observed_at' => '2026-11-04 12:10:00', 'sample' => ['jitter_ms' => 5.0]],
    ['observed_at' => '2026-11-04 12:30:00', 'sample' => ['jitter_ms' => 6.0]],
    ['observed_at' => '2026-11-04 12:20:00', 'sample' => ['jitter_ms' => 2.0]],
];
$trend = icct_nms_ntp_history_trend($rows, 'jitter_ms', 300);
checkNtp(
    $trend['min'] === 0.0 && array_values(array_map('count', $trend['segments'])) === [1, 1, 1, 1],
    'The trend must show real zero and break at unknown readings, missed cycles and backward clock steps.',
);
echo "PASS: NTP parsing, read-only commands, date filters and trend gaps.\n";

function icct_nms_h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
function db_fetch_assoc($sql) { return []; }
function db_fetch_cell_prepared($sql, $args)
{
    return str_contains($sql, 'SELECT hostname FROM poller') ? ([1 => '192.0.2.10', 2 => '2001:db8::2'][$args[0]] ?? false) : false;
}
$renderSettings = static function (bool $saved, bool $preset, string $method = 'udp', array $context = []): string {
    $id = 0;
    $presetMode = $preset;
    $ntpSaved = $saved;
    $ntpLimitMultiple = [];
    $ntpAssignment = $context;
    $ntp = ['method' => $method, 'timeout' => 5, 'interval_seconds' => 300,
        'stale_seconds' => 900, 'maximum_offset_ms' => 125, 'maximum_delay_ms' => 75];
    $ntpPreset = $ntp;
    ob_start();
    require __DIR__ . '/../templates/settings.php';
    return ob_get_clean();
};
$presetHtml = $renderSettings(false, true);
$deviceHtml = $renderSettings(true, false);
foreach ([$presetHtml, $deviceHtml] as $html) {
    checkNtp(!str_contains($html, 'ntp_source_addressing') && !str_contains($html, 'DHCP'), 'NTP form must only use a fixed server');
}
foreach (['NTP server IP address (IPv4 or IPv6)'] as $label) {
    checkNtp(str_contains($presetHtml, $label), 'Preset must retain ' . $label);
}
foreach (['data-ntp-preset-picker', 'name="maximum_offset_ms"', 'name="maximum_delay_ms"',
    'name="alarm_unsynchronized"', 'name="ntp_alarm_controls"', 'name="apply_ntp_alarm_preset"',
    'data-ntp-source-summary'] as $control) {
    checkNtp(!str_contains($deviceHtml, $control), 'Device must not duplicate preset/alarm controls: ' . $control);
}
checkNtp(str_contains($deviceHtml, 'name="ntp_method" value="udp"'), 'Saved collection method must be retained.');
checkNtp(str_contains($renderSettings(false, false), 'name="ntp_method" value="udp"'), 'New device must use the explicit preset method.');
// Submit the actual hidden field through the same options parser as the device save.
checkNtp(str_contains($deviceHtml, 'name="timeout" value="5"'), 'Saved timeout must be preserved.');
checkNtp(preg_match('/type="hidden" name="graphs" value="([^"]+)"/', $deviceHtml, $graphField) === 1,
    'Device must submit the selected graph groups.');
$submitted = icct_nms_ntp_options(['graphs' => html_entity_decode($graphField[1], ENT_QUOTES, 'UTF-8')]);
checkNtp($submitted['graphs'] === array_keys(icct_nms_ntp_graph_groups()), 'Automatic selection must include every graph group.');
echo "PASS: Automatic device NTP controls preserve presets and delegate alarms to Alarms.\n";

foreach ([$presetHtml,$deviceHtml,$renderSettings(false,false)] as $html) {
 checkNtp(substr_count($html,'name="ntp_method"')===1 && !str_contains($html,'<select name="ntp_method"') && str_contains($html,'readonly aria-readonly="true"'),'Each form needs a read-only method and hidden UDP value');
 foreach (['udp'=>'Direct NTP (UDP 123)'] as $value=>$label) checkNtp(str_contains($html,'value="'.$value.'"') && str_contains($html,$label),'Missing method '.$value);
}

foreach ([$presetHtml, $deviceHtml, $renderSettings(false, false)] as $html) {
    checkNtp(!str_contains($html, 'name="stale_seconds"'), 'Stale setting must not be submitted by any editor.');
    foreach (['Alarm limits', 'Maximum clock offset (ms)', 'Maximum round-trip delay (ms)',
        'Alarm when unsynchronized', 'Collection timeout (seconds)', 'Collection interval (seconds)',
        'Stale after (seconds)', 'NTP server UDP port', 'History retention (days)',
        'Alarm notifications', 'Alarm severity', 'Alarm email recipients', 'Enable alarm audio'] as $label) {
        checkNtp(!str_contains($html, $label), 'Removed NTP control still visible: ' . $label);
    }
    foreach (['timeout', 'interval_seconds', 'server_port', 'retention_days'] as $field) {
        checkNtp(str_contains($html, 'type="hidden" name="' . $field . '"'), 'Automatic value missing: ' . $field);
    }
}

foreach ([$presetHtml, $deviceHtml] as $html) {
    checkNtp(!str_contains($html, '<option value="auto"'), 'Automatic option must be removed.');
    checkNtp(!str_contains($html, 'ntp_use_as_default'), 'Default checkbox must be removed.');
}
checkNtp(str_contains($renderSettings(true, false, 'auto', ['hostname'=>'127.0.0.1']), 'name="ntp_method" value="udp"'), 'Editor must offer Direct NTP for legacy settings.');
checkNtp(str_contains($renderSettings(true, false, 'auto', ['hostname'=>'remote.example.test']), 'name="ntp_method" value="udp"'), 'Legacy remote Automatic device must display Direct NTP.');

foreach (['ssh', 'local', 'auto', 'invalid'] as $method) {
    rejectsNtp(fn() => icct_nms_ntp_validate(array_replace($values, ['method' => $method])));
    rejectsNtp(fn() => icct_nms_ntp_validate(array_replace($posted, ['ntp_method' => $method])));
}
foreach (['', 'time.example.test', '999.1.1.1', '127.0.0.1;id', '2001:::1'] as $address) {
    rejectsNtp(fn() => icct_nms_ntp_validate(array_replace($values, ['server_address' => $address])));
}
checkNtp(icct_nms_ntp_validate(array_replace($values, ['server_address' => '2001:0db8::123']))['server_address'] === '2001:db8::123', 'IPv6 normalization failed');
echo "PASS: Direct-only validation, IPv4/IPv6 input and read-only method across every shared editor.\n";
