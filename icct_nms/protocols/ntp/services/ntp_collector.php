<?php

require_once __DIR__ . '/ntp_service.php';
require_once __DIR__ . '/ntp_details.php';
require_once __DIR__ . '/ntp_udp.php';
require_once __DIR__ . '/ntp_local_telemetry.php';

/** Fixed read-only commands; neither request text nor source addresses become shell commands. */
function icct_nms_ntp_command($kind = 'tracking')
{
    // Pin the Unix socket explicitly; chronyc must never switch to loopback UDP.
    $prefix = ['/usr/bin/sudo', '-n', '-u', 'chrony', '--', '/usr/bin/chronyc', '-n'];
    $commands = [
        'clock' => ['/usr/bin/date', '+%s'],
        'tracking' => array_merge($prefix, ['-c', '-h', '/run/chrony/chronyd.sock', 'tracking']),
        'jitter' => array_merge($prefix, ['-c', '-h', '/run/chrony/chronyd.sock', 'sourcestats']),
        'delay' => array_merge($prefix, ['-h', '/run/chrony/chronyd.sock', 'ntpdata']),
    ];
    if (!isset($commands[$kind])) {
        throw new InvalidArgumentException('Unsupported NTP monitoring command.');
    }
    return $commands[$kind];
}

function icct_nms_ntp_parse($output)
{
    if (!is_string($output) || strlen($output) > 4096 || str_contains(trim($output), "\n")) {
        throw new RuntimeException('Invalid chrony tracking response.');
    }
    $fields = str_getcsv(trim($output), ',', '"', '');
    if (
        count($fields) !== 14 ||
        !preg_match('/^[a-fA-F0-9]{8}$/D', $fields[0]) ||
        ($fields[1] !== '' && !filter_var($fields[1], FILTER_VALIDATE_IP))
    ) {
        throw new RuntimeException('Unsupported or incomplete chrony tracking response.');
    }
    foreach (range(2, 12) as $index) {
        if (!is_numeric($fields[$index]) || !is_finite((float) $fields[$index])) {
            throw new RuntimeException('Invalid numeric chrony tracking field.');
        }
    }
    if (
        !preg_match('/^[0-9]+$/D', $fields[2]) ||
        (int) $fields[2] > 16 ||
        (float) $fields[3] < 0 ||
        (float) $fields[6] < 0 ||
        (float) $fields[9] < 0 ||
        (float) $fields[10] < 0 ||
        (float) $fields[11] < 0 ||
        (float) $fields[12] < 0 ||
        !in_array(
            $fields[13],
            ['Normal', 'Insert second', 'Delete second', 'Not synchronised'],
            true,
        )
    ) {
        throw new RuntimeException('Invalid chrony synchronization state.');
    }
    foreach ([4, 5, 6, 10, 11] as $index) {
        if (!is_finite((float) $fields[$index] * 1000)) {
            throw new RuntimeException(
                'Chrony measurement is outside the supported numeric range.',
            );
        }
    }
    $synchronized =
        $fields[13] !== 'Not synchronised' &&
        (int) $fields[2] > 0 &&
        (int) $fields[2] < 16 &&
        (float) $fields[3] > 0 &&
        strtoupper($fields[0]) !== '00000000';
    $local = strtoupper($fields[0]) === '7F7F0101' || $fields[1] === '127.127.1.1';
    return [
        'synchronized' => $synchronized && !$local,
        'local_reference' => $local,
        'source_id' => strtoupper($fields[0]),
        'source_address' => $fields[1] === '' ? null : $fields[1],
        'stratum' => (int) $fields[2],
        'reference_epoch' => (float) $fields[3],
        'leap_status' => $fields[13],
        'leap_indicator' => array_search($fields[13], ['Normal', 'Insert second', 'Delete second', 'Not synchronised'], true),
        // Chrony CSV reports seconds. RMS offset is not jitter, and root delay is not a device ping.
        'offset_ms' => $synchronized && !$local ? (float) $fields[5] * 1000 : null,
        'rms_offset_ms' => $synchronized && !$local ? (float) $fields[6] * 1000 : null,
        'jitter_ms' => null,
        'peer_delay_ms' => null,
        'root_delay_ms' => $synchronized && !$local ? (float) $fields[10] * 1000 : null,
        'system_offset_ms' => $synchronized && !$local ? (float) $fields[4] * 1000 : null,
        'frequency_ppm' => $synchronized && !$local ? (float) $fields[7] : null,
        'residual_freq_ppm' => $synchronized && !$local ? (float) $fields[8] : null,
        'skew_ppm' => $synchronized && !$local ? (float) $fields[9] : null,
        'root_dispersion_ms' => $synchronized && !$local ? (float) $fields[11] * 1000 : null,
        'update_interval_s' => $synchronized && !$local ? (float) $fields[12] : null,
    ];
}

function icct_nms_ntp_evaluate($sample, $device)
{
    // A local reference can supply time even when the clock has lost its external source.
    if (!$sample['synchronized']) {
        return [
            $sample['local_reference'] ? 'Local reference' : 'Unsynchronized',
            isset($sample['server_address'])
                ? 'The NTP server reports that it is unsynchronized.'
                : 'The device is not synchronized to an external time source.',
        ];
    }
    return ['Synchronized', ''];
}

/** Direct UDP owns clock measurements. Local chrony adds source identity and jitter when applicable. */
function icct_nms_ntp_read($device)
{
    $server = ($device['server_address'] ?? '') ?: $device['hostname'];
    if (!filter_var($server, FILTER_VALIDATE_IP)) {
        throw new RuntimeException('Enter a valid NTP server IPv4 or IPv6 address in NTP settings.');
    }
    $reply = icct_nms_ntp_udp_read($server, (int) $device['timeout'], (int) ($device['server_port'] ?? 123));
    if (icct_nms_ntp_local_telemetry_eligible($device)) {
        $reply = icct_nms_ntp_local_telemetry($reply, 'icct_nms_ntp_local_telemetry_command');
    }
    return $reply + [
        'collection_method' => 'udp', 'measured_host' => $server,
        'collector' => gethostname() ?: 'Assigned collector',
    ];
}

/** Connection-local lock and a fresh configuration check prevent cross-poller or stale writes. */
function icct_nms_ntp_collect($id, $method, bool $native = false)
{
    global $config;
    if (PHP_SAPI !== 'cli' || !api_plugin_is_enabled('icct_nms')) {
        throw new RuntimeException(
            'NTP collection requires an enabled plugin and its CLI collector.',
        );
    }
    $lock = 'icct_ntp_' . (int) $id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,0)', [$lock]) !== 1) {
        return;
    }
    try {
        $device = icct_nms_ntp_assignment($id);
        if (
            !$device ||
            $device['method'] !== $method ||
            $device['disabled'] !== '' ||
            (int) $device['poller_id'] !== (int) $config['poller_id'] ||
            !icct_backend_protocol_enabled($id, 'ntp')
        ) {
            return;
        }
        if ($native) {
            require_once __DIR__ . '/ntp_input.php';
            $previousAttempt = db_fetch_cell_prepared('SELECT UNIX_TIMESTAMP(last_attempt) FROM plugin_icct_nms_ntp_monitor_state WHERE host_id=?', [(int) $id]);
            if (!icct_nms_ntp_attempt_due($previousAttempt ? (int) $previousAttempt : null,
                (int) $device['interval_seconds'], icct_nms_ntp_poll_interval($id), time())) return;
        }
        $sample = null;
        $hash = '';
        $started = time();
        $clock = hrtime(true);
        try {
            $hash = icct_nms_ntp_hash($device);
            $sample = icct_nms_ntp_read($device);
            $sample['schema_version'] = 3;
            $sample['host_id'] = (int) $id;
            $sample['poller_id'] = (int) $device['poller_id'];
            $sample['device_address'] = $device['hostname'];
            $sample['observed_epoch'] = microtime(true);
            $sample['duration_ms'] = (hrtime(true) - $clock) / 1000000;
            [$status, $error] = icct_nms_ntp_evaluate($sample, $device);
        } catch (Throwable $failure) {
            $status = 'Unavailable';
            $prefix = 'Direct NTP unavailable for ' . (($device['server_address'] ?? '') ?: $device['hostname']) . '. ';
            $error = mb_substr($prefix . $failure->getMessage(), 0, 500);
        }
        $now = icct_nms_ntp_assignment($id);
        if (
            !$now ||
            $now['revision'] !== $device['revision'] ||
            $now['hostname'] !== $device['hostname'] ||
            $now['poller_id'] !== $device['poller_id'] ||
            $now['disabled'] !== '' ||
            !icct_backend_protocol_enabled($id, 'ntp')
        ) {
            return;
        }
        if ($sample !== null && !hash_equals($hash, icct_nms_ntp_hash($now))) {
            return;
        }
        $json = $sample === null ? null : json_encode($sample, JSON_THROW_ON_ERROR);
        icct_backend_category_execute('START TRANSACTION');
        try {
            icct_backend_category_execute(
                'INSERT INTO plugin_icct_nms_ntp_monitor_state(host_id,status,last_error,sample_json,config_hash,last_attempt,last_success) ' .
                    'VALUES(?,?,?,?,?,FROM_UNIXTIME(?),IF(? IS NOT NULL,NOW(),NULL)) ON DUPLICATE KEY UPDATE status=VALUES(status),' .
                    'last_error=VALUES(last_error),sample_json=VALUES(sample_json),config_hash=VALUES(config_hash),' .
                    'last_attempt=VALUES(last_attempt),last_success=IF(VALUES(sample_json) IS NOT NULL,NOW(),last_success)',
                [(int) $id, $status, $error, $json, $hash, $started, $json],
            );
            require_once __DIR__ . '/ntp_presets.php';
            $binding = $native ? icct_nms_ntp_binding((int) $id) : [];
            if ($native && isset($sample['jitter_ms'])) {
                icct_nms_ntp_link_jitter_graph((int) $id, $binding);
            }
            $context = icct_nms_ntp_observation_context($device, $binding, $started, (hrtime(true) - $clock) / 1000000);
            icct_backend_category_execute(
                'INSERT INTO plugin_icct_nms_ntp_monitor_history(host_id,status,sample_json,error,observed_at,context_json) VALUES(?,?,?,?,NOW(),?)',
                [(int) $id, $status, $json, $error, json_encode($context, JSON_THROW_ON_ERROR)],
            );
            $retention = (int) ($binding['settings']['retention_days'] ?? 30);
            icct_backend_category_execute(
                'DELETE FROM plugin_icct_nms_ntp_monitor_history WHERE host_id=? AND observed_at<DATE_SUB(NOW(),INTERVAL ? DAY)',
                [(int) $id, $retention],
            );
            icct_backend_category_execute('COMMIT');
        } catch (Throwable $failure) {
            icct_backend_category_execute('ROLLBACK');
            throw $failure;
        }
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

function icct_nms_ntp_observation_context(array $device, array $binding, int $started, ?float $duration): array
{
    return ['schema_version' => 1, 'host_id' => (int) $device['host_id'], 'device_address' => $device['hostname'],
        'poller_id' => (int) $device['poller_id'], 'collector' => gethostname() ?: null,
        'method' => icct_nms_ntp_effective_method($device), 'server_address' => $device['server_address'] ?? '',
        'server_port' => (int) ($device['server_port'] ?? 123),
        'assignment_revision' => (int) $device['revision'], 'preset_id' => $binding['preset_id'] ?? null,
        'preset_revision' => $binding['preset_revision'] ?? null, 'attempted_epoch' => $started,
        'duration_ms' => $duration];
}
