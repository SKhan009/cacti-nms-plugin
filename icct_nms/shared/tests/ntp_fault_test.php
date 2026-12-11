<?php

require __DIR__ . '/../../fcaps/services/fcaps_service.php';
function ntpFaultCheck($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function icct_nms_id($value)
{
    return (int) $value;
}
$sample = [
    'synchronized' => true,
    'stratum' => 2,
    'offset_ms' => 0.0,
    'rms_offset_ms' => 3.0,
    'root_delay_ms' => 4.0,
    'jitter_ms' => 0.25,
    'peer_delay_ms' => 3.5,
];
$current = ['status' => 'Synchronized', 'attempted_epoch' => time() - 2, 'sample' => $sample];
$values = icct_nms_ntp_fault_values($current);
ntpFaultCheck(
    $values['absolute_offset_ms'] === 0.0 &&
        $values['synchronized'] === 1 &&
        $values['collection_available'] === 1,
    'Actual zero or synchronization lost.',
);
foreach (['Not configured', 'Not collected', 'Disabled', 'Settings changed'] as $status) {
    $missing = icct_nms_ntp_fault_values(
        array_replace($current, ['status' => $status, 'sample' => null]),
    );
    ntpFaultCheck(
        count(array_filter($missing, fn($v) => $v !== null)) === 0,
        'Invalidated observation reused.',
    );
}
foreach (['Stale', 'Unavailable'] as $status) {
    $missing = icct_nms_ntp_fault_values(
        array_replace($current, ['status' => $status, 'sample' => null]),
    );
    ntpFaultCheck(
        $missing['collection_available'] === 0 &&
            $missing['offset_ms'] === null &&
            $missing['synchronized'] === null,
        'Missing clock data replaced.',
    );
}
ntpFaultCheck(
    $values['jitter_ms'] === 0.25 && $values['peer_delay_ms'] === 3.5,
    'Actual jitter/delay not exposed to FCAPS.',
);
$legacy = $current;
unset($legacy['sample']['jitter_ms'], $legacy['sample']['peer_delay_ms']);
$legacyValues = icct_nms_ntp_fault_values($legacy);
ntpFaultCheck(
    $legacyValues['jitter_ms'] === null &&
        $legacyValues['peer_delay_ms'] === null &&
        $legacyValues['offset_ms'] === 0.0,
    'Older observations were backfilled with substitute measurements.',
);
$rules = icct_nms_fault_validate(icct_nms_ntp_fault_starters(), [], []);
$preset = icct_nms_ntp_fault_default_preset();
$direct = icct_nms_ntp_fault_parameters('udp');
ntpFaultCheck(
    !isset($direct['jitter_ms'], $direct['source_frequency_ppm']) &&
        isset($direct['root_dispersion_ms'], $direct['response_time_ms'], $direct['ntp_version']) &&
        !array_diff(array_keys($direct), array_keys($preset)),
    'Direct NTP exposed chrony-only measurements.',
);
ntpFaultCheck(
    $preset['absolute_offset_ms']['maximum'] === 50 && $preset['offset_ms']['minimum'] === -50 &&
        $preset['rms_offset_ms']['maximum'] === 25 && $preset['jitter_ms']['maximum'] === 20 &&
        $preset['root_delay_ms']['maximum'] === 100 && $preset['age_seconds']['maximum'] === 900,
    'Starter thresholds changed.',
);
$failed = icct_nms_ntp_fault_values(array_replace($current, ['status' => 'Unavailable', 'sample' => null]));
$unsynchronized = icct_nms_ntp_fault_values(array_replace($current, [
    'status' => 'Unsynchronized', 'sample' => array_replace($sample, ['synchronized' => false]),
]));
ntpFaultCheck(
    icct_nms_fault_state($preset['collection_available'], $failed['collection_available']) === 'Warning' &&
        icct_nms_fault_state($preset['synchronized'], $failed['synchronized']) === 'Unknown' &&
        icct_nms_fault_state($preset['collection_available'], $unsynchronized['collection_available']) === 'Normal' &&
        icct_nms_fault_state($preset['synchronized'], $unsynchronized['synchronized']) === 'Warning',
    'Collection failure and unsynchronized clock alarms overlapped.',
);
foreach (['Information', 'Minor', 'Warning', 'Major', 'Critical'] as $severity) {
    $rule = array_replace($rules[0], ['severity' => $severity, 'maximum' => 5]);
    ntpFaultCheck(icct_nms_fault_state($rule, 6) === $severity, 'Configured severity ignored.');
    ntpFaultCheck(icct_nms_fault_state($rule, null) === 'Unknown', 'Unknown threshold fabricated.');
    ntpFaultCheck(icct_nms_fault_state($rule, 5) === 'Normal', 'Strict comparison changed.');
}
$multiple = icct_nms_fault_validate([
    array_replace($rules[0], ['name' => 'Warning threshold', 'severity' => 'Warning']),
    array_replace($rules[0], ['name' => 'Critical threshold', 'severity' => 'Critical']),
], [], []);
ntpFaultCheck(count($multiple) === 2, 'Independent named alarms on one measurement were lost.');
foreach (
    [
        [$rules[0], $rules[0]],
        [array_replace($rules[0], ['parameter' => 'arbitrary'])],
        [
            array_replace($rules[0], [
                'parameter' => 'source_matches',
                'expected_source' => 'invalid',
            ]),
        ],
    ]
    as $invalid
) {
    try {
        icct_nms_fault_validate($invalid, [], []);
        throw new LogicException('Invalid NTP policy accepted.');
    } catch (InvalidArgumentException $expected) {
    }
}
echo "PASS: NTP actual zero, unknown/stale/invalidated samples, configurable severity, bounds, source validation and duplicate prevention.\n";
