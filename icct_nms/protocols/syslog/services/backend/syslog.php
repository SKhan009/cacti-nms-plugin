<?php

/**
 * Syslog ingestion, normalization and event-console services.
 *
 * The network receiver is deliberately external (rsyslog on RHEL). It writes newline-delimited
 * JSON into a protected spool. This plugin's CLI worker imports only messages that map to a
 * Cacti host with Syslog enabled in plugin_icct_nms_syslog_devices. Cacti remains authoritative
 * for device identity and access control; this table only stores the Syslog-specific binding.
 */

require_once __DIR__ . '/../syslog_normalize.php';

class IcctSyslogStorageException extends RuntimeException {}
function icct_backend_syslog_execute($sql, $parameters)
{
    if (db_execute_prepared($sql, $parameters) === false) {
        throw new IcctSyslogStorageException(
            'Syslog database write failed; the spool cursor was retained.',
        );
    }
}

function icct_backend_syslog_severity_labels()
{
    return [
        0 => 'Emergency',
        1 => 'Alert',
        2 => 'Critical',
        3 => 'Error',
        4 => 'Warning',
        5 => 'Notice',
        6 => 'Informational',
        7 => 'Debug',
    ];
}

function icct_backend_syslog_nms_severity($severity)
{
    $severity = (int) $severity;
    if ($severity <= 2) {
        return 'critical';
    }
    if ($severity === 3) {
        return 'major';
    }
    if ($severity === 4) {
        return 'warning';
    }
    if ($severity <= 6) {
        return 'info';
    }
    return 'debug';
}

function icct_backend_syslog_facility_labels()
{
    return [
        'Kernel',
        'User',
        'Mail',
        'System daemon',
        'Security/authentication',
        'Syslog',
        'Line printer',
        'Network news',
        'UUCP',
        'Clock daemon',
        'Security/authentication',
        'FTP',
        'NTP',
        'Log audit',
        'Log alert',
        'Clock daemon',
        'Local 0',
        'Local 1',
        'Local 2',
        'Local 3',
        'Local 4',
        'Local 5',
        'Local 6',
        'Local 7',
    ];
}

/** Shared validation for presets and device overrides. Empty selections accept no messages. */
function icct_backend_syslog_filters(array $input)
{
    $out = [];
    foreach (
        ['severity_codes' => 7, 'facility_codes' => 23, 'match_strings' => null]
        as $field => $maximum
    ) {
        $default =
            $field === 'severity_codes'
                ? range(0, (int) ($input['max_severity'] ?? 6))
                : ($field === 'facility_codes'
                    ? range(0, 23)
                    : []);
        $raw = $input[$field] ?? null;
        $values =
            $raw === null || $raw === ''
                ? $default
                : (is_array($raw)
                    ? $raw
                    : json_decode((string) $raw, true, 8, JSON_THROW_ON_ERROR));
        if (!is_array($values) || $values !== array_values($values) || count($values) > 32) {
            throw new InvalidArgumentException('Invalid Syslog filter selection.');
        }
        if ($maximum !== null) {
            foreach ($values as &$value) {
                $valid = filter_var($value, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 0, 'max_range' => $maximum],
                ]);
                if ($valid === false) {
                    throw new InvalidArgumentException('Invalid Syslog code.');
                }
                $value = $valid;
            }
            unset($value);
            $values = array_values(array_unique($values));
            sort($values);
        } else {
            foreach ($values as &$value) {
                if (!is_string($value)) {
                    throw new InvalidArgumentException('Invalid Syslog match string.');
                }
                $value = trim($value);
                if ($value === '' || preg_match('/[\x00-\x1F]/', $value)) {
                    throw new InvalidArgumentException('Enter valid match strings.');
                }
            }
            unset($value);
            $values = array_values(array_unique($values));
            if (mb_strlen(implode(', ', $values)) > 148) {
                throw new InvalidArgumentException(
                    'Match strings must total no more than 148 characters.',
                );
            }
        }
        $out[$field] = $values;
    }
    return $out;
}

/** Resolve older bindings from the saved preset in both collection and display. */
function icct_backend_syslog_effective_filters(array $binding)
{
    // Legacy bindings inherit newly introduced parameters until explicitly saved.
    if (!isset($binding['severity_codes'], $binding['facility_codes'], $binding['match_strings'])) {
        $presetJson = db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
            ['protocol_defaults'],
        );
        $presetValues = $presetJson ? json_decode($presetJson, true, 32, JSON_THROW_ON_ERROR) : [];
        foreach (['severity_codes', 'facility_codes', 'match_strings'] as $field) {
            if (!isset($binding[$field]) && isset($presetValues['syslog'][$field])) {
                $binding[$field] = $presetValues['syslog'][$field];
            }
        }
    }
    return icct_backend_syslog_filters($binding);
}

function icct_backend_syslog_assignment($host_id)
{
    $binding = db_fetch_row_prepared(
        'SELECT d.*,h.description,h.hostname FROM plugin_icct_nms_syslog_devices d INNER JOIN ' .
            'host h ON h.id=d.host_id WHERE d.host_id=? AND h.deleted=\'\'',
        [(int) $host_id],
    );
    // Native Cacti edits can change the device IP without rewriting the plugin row.
    if ($binding) {
        $binding['source_address'] = icct_backend_syslog_generated_source($binding);
    }
    return $binding;
}

function icct_backend_syslog_match_device($source_ip, $source_host, ?array $record = null)
{
    $source_ip = icct_nms_syslog_ip($source_ip);
    // MariaDB stores IPv4 and its IPv4-mapped IPv6 spelling at different binary lengths.
    $mapped = str_contains($source_ip, ':') ? null : '::ffff:' . $source_ip;
    $rows = db_fetch_assoc_prepared(
        'SELECT d.*,h.description,h.hostname,h.poller_id FROM plugin_icct_nms_syslog_devices d ' .
            "JOIN host h ON h.id=d.host_id WHERE h.deleted='' AND h.disabled='' AND d.enabled=1 " .
            'AND INET6_ATON(h.hostname) IN (INET6_ATON(?),INET6_ATON(?)) AND h.poller_id=? ORDER BY h.id',
        [$source_ip, $mapped, icct_backend_inventory_collector_id()],
    );
    if ($rows === false) {
        throw new IcctSyslogStorageException(
            'Syslog binding lookup failed; the spool cursor was retained.',
        );
    }
    $matches = array_values(
        array_filter(
            $rows,
            static fn($row) => icct_backend_protocol_enabled((int) $row['host_id'], 'syslog') &&
                icct_nms_syslog_ip($row['hostname']) === $source_ip,
        ),
    );
    // A sender-controlled hostname is display data, never authorization to claim another device.
    // One owner per received event. Existing filters can distinguish logical devices;
    // overlapping filters deterministically retain the oldest eligible native device.
    usort($matches, static fn($a, $b) => (int) $a['host_id'] <=> (int) $b['host_id']);
    foreach ($matches as $match) {
        if ($record === null || icct_backend_syslog_filter_reason($match, $record) === '') {
            return $match;
        }
    }
    // Preserve the specific rejection reason when all mapped devices filter the event.
    return $matches[0] ?? [];
}

function icct_backend_syslog_filter_reason(array $assignment, array $record)
{
    $severity_code = $record['severity_code'];
    $filters = icct_backend_syslog_effective_filters($assignment);
    if (!in_array($severity_code, $filters['severity_codes'], true)) {
        return 'severity-filtered';
    }

    $transport = $record['transport'];
    $expected = (string) $assignment['transport'];
    if ($transport === 'unknown' || ($expected !== 'both' && $transport !== $expected)) {
        return 'transport-filtered';
    }

    $facility_code = $record['facility_code'];
    if (!in_array($facility_code, $filters['facility_codes'], true)) {
        return 'facility-filtered';
    }
    $message = $record['message'];
    if ($filters['match_strings']) {
        $matched = false;
        foreach ($filters['match_strings'] as $keyword) {
            if (mb_stripos($message, $keyword) !== false) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            return 'keyword-filtered';
        }
    }
    return '';
}

function icct_backend_syslog_transport($input_name)
{
    return [
        'icct-udp' => 'udp',
        'imudp' => 'udp',
        'udp' => 'udp',
        'icct-tcp' => 'tcp',
        'imtcp' => 'tcp',
        'imptcp' => 'tcp',
        'tcp' => 'tcp',
    ][$input_name] ?? 'unknown';
}

/**
 * Normalize and store one structured rsyslog record.
 * Returns one of: inserted, repeated, dropped.
 */
function icct_backend_syslog_ingest(array $record, &$reason = null)
{
    $reason = '';
    try {
        $normalized = icct_nms_syslog_normalize($record);
    } catch (Exception $error) {
        $reason = 'invalid-record: ' . $error->getMessage();
        return 'dropped';
    }
    $source_ip = $normalized['source_ip'];
    $source_host = $normalized['hostname'];
    $assignment = icct_backend_syslog_match_device($source_ip, $source_host, $normalized);
    if (!$assignment) {
        // Production default: do not persist arbitrary/unmanaged senders.
        $reason = 'unmapped-source';
        return 'dropped';
    }

    $reason = icct_backend_syslog_filter_reason($assignment, $normalized);
    $rejected = $reason !== '';
    $severity_code = $normalized['severity_code'];
    $facility_code = $normalized['facility_code'];
    $transport = $normalized['transport'];
    $facility = icct_backend_syslog_facility_labels()[$facility_code];
    $severity = icct_backend_syslog_severity_labels()[$severity_code];
    // Keep rejection metadata, not the rejected payload. This is capture history,
    // not a device alarm, and only applies to an matched inventory binding.
    $program = $rejected ? '' : $normalized['program'];
    $message = $rejected ? 'Capture rejected: ' . $reason : $normalized['message'];
    $event_time = $normalized['event_time'];
    $now = date('Y-m-d H:i:s');
    $nms_severity = icct_backend_syslog_nms_severity($severity_code);
    $fingerprint = hash(
        'sha256',
        implode('|', [
            (int) $assignment['host_id'],
            $source_ip,
            $facility_code,
            $severity_code,
            strtolower($program),
            $message,
            ...($rejected ? ['syslog_drop', $transport] : []),
        ]),
    );

    $storageReason = '';
    $result = icct_backend_store_received_event(
        [
            (int) $assignment['host_id'],
            $rejected ? 'syslog_drop' : 'syslog',
            $event_time,
            $now,
            $now,
            $source_ip,
            substr($source_host, 0, 255),
            $transport,
            $facility_code,
            $facility,
            $severity_code,
            $severity,
            $nms_severity,
            $program,
            $message,
            $fingerprint,
            $normalized['timestamp_kind'],
            $normalized['receiver_time'],
            $rejected ? '' : $normalized['raw_message'],
        ],
        $storageReason,
    );
    if ($rejected) {
        return 'dropped';
    }
    $reason = $storageReason;
    return $result;
}

/** Shared durable storage for notifications from either authenticated receiver. */
function icct_backend_store_received_event(array $fields, &$reason)
{
    [$hostId, , , $now] = $fields;
    $fingerprint = $fields[15];
    $saved = db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
        ['syslog_dedupe_seconds'],
    );
    if (!is_scalar($saved) || !preg_match('/^[0-9]+$/D', (string) $saved) || (int) $saved > 3600) {
        throw new IcctSyslogStorageException(
            'Saved Syslog deduplication policy is missing or invalid. Run the plugin upgrade.',
        );
    }
    $window = (int) $saved;
    $threshold = date('Y-m-d H:i:s', time() - $window);

    if ($window > 0) {
        $existing = db_fetch_row_prepared(
            'SELECT id FROM plugin_icct_nms_syslog_events WHERE host_id=? AND fingerprint=? AND last_seen>=? ORDER BY id DESC LIMIT 1 FOR UPDATE',
            [$hostId, $fingerprint, $threshold],
        );
        if ($existing) {
            icct_backend_syslog_execute(
                'UPDATE plugin_icct_nms_syslog_events SET repeat_count=repeat_count+1,last_seen=?,received_at=? WHERE id=?',
                [$now, $now, (int) $existing['id']],
            );
            $reason = 'deduplicated';
            return 'repeated';
        }
    }

    icct_backend_syslog_execute(
        "INSERT INTO plugin_icct_nms_syslog_events\n        (host_id,event_origin,event_time," .
            'received_at,last_seen,source_ip,source_host,transport,facility_code,facility,' .
            "severity_code,severity,nms_severity,program,message,fingerprint,timestamp_kind,receiver_time,raw_message)\n        VALUES(?,?,?,?," .
            '?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        $fields,
    );
    $reason = 'stored';
    return 'inserted';
}

/** Return the normalized availability state for transition comparison. */
function icct_backend_syslog_availability_state_name($status, $disabled)
{
    if ((int) $disabled === 1) {
        return 'Disabled';
    }
    return icct_backend_host_status_name((int) $status);
}

/** Pure transition policy; returns null when no operator-relevant availability change occurred. */
function icct_backend_syslog_availability_transition(
    $oldStatus,
    $oldDisabled,
    $newStatus,
    $newDisabled,
) {
    $oldName = icct_backend_syslog_availability_state_name($oldStatus, $oldDisabled);
    $newName = icct_backend_syslog_availability_state_name($newStatus, $newDisabled);
    if ($oldName === $newName) {
        return null;
    }

    $severity = 6; // informational
    if ($newName === 'Down' || $newName === 'Error') {
        $severity = 3;
    } elseif ($newName === 'Recovering' || $newName === 'Unknown') {
        $severity = 4;
    } elseif ($newName === 'Disabled') {
        $severity = 5;
    } elseif (
        $newName === 'Up' &&
        in_array($oldName, ['Down', 'Error', 'Recovering', 'Unknown'], true)
    ) {
        $severity = 5;
    }

    return [
        'old' => $oldName,
        'new' => $newName,
        'severity_code' => $severity,
        'message' => 'Device availability changed from ' . $oldName . ' to ' . $newName . '.',
    ];
}

function icct_backend_syslog_generated_source(array $row)
{
    $ip = $row['hostname'] ?? '';
    return filter_var($ip, FILTER_VALIDATE_IP) ? icct_nms_syslog_ip($ip) : '';
}

/** Store a system-generated availability event in the same searchable event console without pretending it was wire Syslog. */
function icct_backend_syslog_store_availability_event(array $row, array $transition)
{
    $hostId = (int) $row['host_id'];
    $severityCode = (int) $transition['severity_code'];
    $labels = icct_backend_syslog_severity_labels();
    $severity = strtolower((string) ($labels[$severityCode] ?? 'Informational'));
    $nmsSeverity = icct_backend_syslog_nms_severity($severityCode);
    $now = date('Y-m-d H:i:s');
    $sourceIp = icct_backend_syslog_generated_source($row);
    $sourceHost = substr(trim((string) ($row['hostname'] ?? '')), 0, 255);
    $message = (string) $transition['message'];
    $fingerprint = hash(
        'sha256',
        implode('|', [$hostId, 'availability', $transition['old'], $transition['new']]),
    );
    icct_backend_syslog_execute(
        "INSERT INTO plugin_icct_nms_syslog_events\n        (host_id,event_origin,event_time," .
            'received_at,last_seen,source_ip,source_host,transport,facility_code,facility,' .
            "severity_code,severity,nms_severity,program,message,fingerprint)\n        VALUES(?,?,?,?," .
            '?,?,?,?,?,?,?,?,?,?,?,?)',
        [
            $hostId,
            'availability',
            $now,
            $now,
            $now,
            $sourceIp,
            $sourceHost,
            'internal',
            3,
            'System daemon',
            $severityCode,
            $severity,
            $nmsSeverity,
            'ICCT_AVAILABILITY',
            $message,
            $fingerprint,
        ],
    );
}

/**
 * Correlate Cacti's authoritative host status into the Syslog/Event console.
 * This is intentionally not called "received Syslog": a powered-off device cannot transmit a packet.
 * The poller hook records the transition after Cacti changes host.status.
 */
function icct_backend_syslog_collect_availability_events()
{
    $summary = [
        'checked' => 0,
        'initialized' => 0,
        'events' => 0,
        'unchanged' => 0,
        'skipped' => 0,
    ];
    $lock =
        'icct_syslog_availability_' .
        substr(hash('sha256', (string) db_fetch_cell('SELECT DATABASE()')), 0, 32);
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,0)', [$lock]) !== 1) {
        $summary['skipped'] = 1;
        return $summary;
    }
    try {
        icct_backend_syslog_execute('START TRANSACTION', []);
        $rows = db_fetch_assoc(
            'SELECT h.id AS host_id,h.description,h.hostname,h.status,h.disabled,' .
                "h.status_event_count,h.status_fail_date,h.status_rec_date\n             FROM host h INNER " .
                "JOIN plugin_icct_nms_syslog_devices d ON d.host_id=h.id AND d.enabled=1\n             " .
                "WHERE h.deleted='' ORDER BY h.id",
        );
        if ($rows === false) {
            throw new IcctSyslogStorageException('Availability device lookup failed.');
        }
        foreach ((array) $rows as $row) {
            $hostId = (int) $row['host_id'];
            if ($hostId < 1 || !icct_backend_protocol_enabled($hostId, 'syslog')) {
                continue;
            }
            $summary['checked']++;
            $newStatus = (int) $row['status'];
            $newDisabled = trim((string) ($row['disabled'] ?? '')) !== '' ? 1 : 0;
            $state = db_fetch_row_prepared(
                'SELECT * FROM plugin_icct_nms_syslog_availability_state WHERE host_id=? FOR UPDATE',
                [$hostId],
            );
            if ($state === false) {
                throw new IcctSyslogStorageException('Availability state lookup failed.');
            }
            if (!$state) {
                icct_backend_syslog_execute(
                    'INSERT INTO ' .
                        'plugin_icct_nms_syslog_availability_state(host_id,last_status,last_disabled,initialized_at,last_changed_at,updated_at) ' .
                        'VALUES(?,?,?,NOW(),NULL,NOW())',
                    [$hostId, $newStatus, $newDisabled],
                );
                $summary['initialized']++;
                // Start with a baseline; installing this feature must not fabricate historical events.
                continue;
            }
            $transition = icct_backend_syslog_availability_transition(
                (int) $state['last_status'],
                (int) $state['last_disabled'],
                $newStatus,
                $newDisabled,
            );
            if (!$transition) {
                $summary['unchanged']++;
                continue;
            }
            icct_backend_syslog_store_availability_event($row, $transition);
            icct_backend_syslog_execute(
                'UPDATE plugin_icct_nms_syslog_availability_state SET last_status=?,last_disabled=?,last_changed_at=NOW(),updated_at=NOW() WHERE host_id=?',
                [$newStatus, $newDisabled, $hostId],
            );
            $summary['events']++;
        }
        icct_backend_syslog_execute('COMMIT', []);
    } catch (Throwable $error) {
        db_execute_prepared('ROLLBACK', []);
        throw $error;
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
    return $summary;
}

function icct_backend_syslog_worker_state($source_path)
{
    $key = hash('sha256', (string) $source_path);
    $row = db_fetch_row_prepared(
        'SELECT * FROM plugin_icct_nms_syslog_ingest_state WHERE source_key=?',
        [$key],
    );
    return [$key, is_array($row) ? $row : []];
}

function icct_backend_syslog_worker_state_save(
    $key,
    $path,
    $inode,
    $offset,
    $last_record,
    $ingested,
    $dropped,
    $errors,
) {
    icct_backend_syslog_execute(
        "INSERT INTO plugin_icct_nms_syslog_ingest_state\n        (source_key,source_path," .
            'source_inode,source_offset,last_record_at,records_ingested,records_dropped,errors,' .
            "updated_at)\n        VALUES(?,?,?,?,?,?,?,?,NOW())\n        ON DUPLICATE KEY UPDATE " .
            'source_path=VALUES(source_path),source_inode=VALUES(source_inode),' .
            "source_offset=VALUES(source_offset),\n        last_record_at=VALUES(last_record_at)," .
            'records_ingested=VALUES(records_ingested),records_dropped=VALUES(records_dropped),' .
            'errors=VALUES(errors),updated_at=NOW()',
        [
            $key,
            $path,
            (string) $inode,
            (int) $offset,
            $last_record ?: null,
            (int) $ingested,
            (int) $dropped,
            (int) $errors,
        ],
    );
}

function icct_backend_syslog_ingest_line($line, &$reason)
{
    $record = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($record) || $record === array_values($record)) {
        throw new RuntimeException('Syslog record must be a JSON object.');
    }
    return icct_backend_syslog_ingest($record, $reason);
}

/** One CLI-only reader serves both bounded imports and the daemon; cursor and events commit together. */
function icct_backend_syslog_import_spool_once(
    $file,
    $max_records = 2000,
    ?callable $ingestLine = null,
) {
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException('Syslog ingestion requires the CLI worker.');
    }
    if (!is_string($file) || !is_file($file) || !is_readable($file)) {
        throw new RuntimeException('Syslog spool is missing or unreadable.');
    }
    $lock = 'icct_syslog_' . substr(hash('sha256', $file), 0, 40);
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,0)', [$lock]) !== 1) {
        throw new IcctSyslogStorageException('Another Syslog worker owns this spool.');
    }
    $handle = null;
    try {
        icct_backend_syslog_execute('START TRANSACTION', []);
        [$key, $state] = icct_backend_syslog_worker_state($file);
        $handle = fopen($file, 'rb');
        $stat = fstat($handle);
        if (!$stat || !isset($stat['ino'], $stat['size'])) {
            throw new RuntimeException('Unable to identify the Syslog spool.');
        }
        $inode = (string) $stat['ino'];
        $offset = (int) ($state['source_offset'] ?? 0);
        $savedInode = (string) ($state['source_inode'] ?? $inode);
        if ($savedInode !== $inode && is_readable($file . '.1')) {
            // Drain the prior generation before moving the cursor to the newly opened file.
            $previous = fopen($file . '.1', 'rb');
            if ($previous) {
                $previousStat = fstat($previous);
                if (
                    $previousStat &&
                    (string) $previousStat['ino'] === $savedInode &&
                    $previousStat['size'] > $offset
                ) {
                    fclose($handle);
                    $handle = $previous;
                    $previous = null;
                    $stat = $previousStat;
                    $inode = $savedInode;
                }
                if ($previous) {
                    fclose($previous);
                }
            }
        }
        if ($savedInode !== $inode || $stat['size'] < $offset) {
            $offset = 0;
        }
        if (fseek($handle, $offset, SEEK_SET) !== 0) {
            throw new RuntimeException('Unable to seek to the saved Syslog cursor.');
        }
        $summary = [
            'processed' => 0,
            'inserted' => 0,
            'repeated' => 0,
            'dropped' => 0,
            'errors' => 0,
            'drop_reasons' => [],
            'error_messages' => [],
        ];
        $last = $state['last_record_at'] ?? null;
        while (!feof($handle) && $summary['processed'] < max(1, min(20000, (int) $max_records))) {
            $start = ftell($handle);
            $line = fgets($handle, 262145);
            if ($line === false) {
                break;
            }
            if (!str_ends_with($line, "\n")) {
                if (feof($handle)) {
                    fseek($handle, $start);
                    break;
                }
                throw new RuntimeException(
                    'Syslog spool record exceeds 256 KiB; inspect the spool before resuming.',
                );
            }
            $line = preg_replace('/^\xEF\xBB\xBF/', '', trim($line));
            if ($line !== '') {
                try {
                    $result = $ingestLine
                        ? $ingestLine($line, $reason)
                        : icct_backend_syslog_ingest_line($line, $reason);
                    $summary[$result]++;
                    if ($result === 'dropped') {
                        $summary['drop_reasons'][$reason] =
                            ($summary['drop_reasons'][$reason] ?? 0) + 1;
                    } else {
                        $last = date('Y-m-d H:i:s');
                    }
                } catch (IcctSyslogStorageException $error) {
                    throw $error;
                } catch (Throwable $error) {
                    $summary['errors']++;
                    if (count($summary['error_messages']) < 3) {
                        $summary['error_messages'][] = mb_substr($error->getMessage(), 0, 180);
                    }
                }
                $summary['processed']++;
            }
        }
        $offset = ftell($handle);
        icct_backend_syslog_worker_state_save(
            $key,
            $file,
            $inode,
            $offset,
            $last,
            (int) ($state['records_ingested'] ?? 0) + $summary['inserted'] + $summary['repeated'],
            (int) ($state['records_dropped'] ?? 0) + $summary['dropped'],
            (int) ($state['errors'] ?? 0) + $summary['errors'],
        );
        icct_backend_syslog_execute('COMMIT', []);
        $summary['offset'] = $offset;
        return $summary;
    } catch (Throwable $error) {
        db_execute_prepared('ROLLBACK', []);
        throw $error;
    } finally {
        if (is_resource($handle)) {
            fclose($handle);
        }
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

/** Retain the latest ingestion problem across idle batches for operator diagnosis. */
function icct_backend_syslog_worker_diagnostics(array $previous, ?array $result): array
{
    $diagnostics = array_intersect_key($previous, array_flip([
        'last_drop_reasons', 'last_drop_at', 'last_error', 'last_error_at',
    ]));
    if (!empty($result['drop_reasons'])) {
        $diagnostics['last_drop_reasons'] = $result['drop_reasons'];
        $diagnostics['last_drop_at'] = date('Y-m-d H:i:s');
    }
    if (!empty($result['error_messages'])) {
        $diagnostics['last_error'] = implode('; ', $result['error_messages']);
        $diagnostics['last_error_at'] = date('Y-m-d H:i:s');
    }
    return $diagnostics + [
        'last_drop_reasons' => [],
        'last_drop_at' => null,
        'last_error' => '',
        'last_error_at' => null,
    ];
}

function icct_backend_syslog_heartbeat($payload, $key = 'syslog_worker_status')
{
    icct_backend_syslog_execute(
        'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
            'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
        [$key, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)],
    );
}

function icct_backend_syslog_events(
    array $allowed_host_ids,
    array $filters,
    $limit,
    $offset,
    &$total,
    bool $include_alarm_details = true,
    bool $console = false,
    bool $include_capture_rejections = false,
) {
    $allowed_host_ids = array_values(array_unique(array_map('intval', $allowed_host_ids)));
    if (!$allowed_host_ids) {
        $total = 0;
        return [];
    }
    $where = ['e.host_id IN (' . implode(',', array_fill(0, count($allowed_host_ids), '?')) . ')'];
    $params = $allowed_host_ids;

    if (!empty($filters['host_id'])) {
        $where[] = 'e.host_id=?';
        $params[] = (int) $filters['host_id'];
    }
    if (!empty($filters['host_ids'])) {
        $ids = array_map('intval', $filters['host_ids']);
        $where[] = 'e.host_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        array_push($params, ...$ids);
    }
    if (!empty($filters['severity_codes'])) {
        $codes = icct_backend_syslog_filters(['severity_codes' => $filters['severity_codes']])[
            'severity_codes'
        ];
        $where[] = 'e.severity_code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')';
        array_push($params, ...$codes);
    }
    if (!empty($filters['facility_codes'])) {
        $codes = icct_backend_syslog_filters(['facility_codes' => $filters['facility_codes']])[
            'facility_codes'
        ];
        $where[] = 'e.facility_code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')';
        array_push($params, ...$codes);
    }
    if (!empty($filters['severity'])) {
        $where[] = 'e.nms_severity=?';
        $params[] = (string) $filters['severity'];
    }
    if (!empty($filters['origin'])) {
        $where[] = 'e.event_origin=?';
        $params[] = (string) $filters['origin'];
    } else {
        $where[] = $include_capture_rejections
            ? "e.event_origin IN ('syslog','availability','syslog_drop')"
            : "e.event_origin IN ('syslog','availability')";
    }
    if ($include_alarm_details && isset($filters['alarm_key'])) {
        $where[] = 'e.alarm_key=?';
        $params[] = $filters['alarm_key'];
    }
    if ($include_alarm_details && ($filters['ack'] ?? '') === 'yes') {
        $where[] = 'COALESCE(a.acknowledged,e.acknowledged)=1';
    } elseif ($include_alarm_details && ($filters['ack'] ?? '') === 'no') {
        $where[] = 'COALESCE(a.acknowledged,e.acknowledged)=0';
    }
    if (($filters['search'] ?? '') !== '') {
        $fields = $console
            ? ['e.message', 'e.program', 'e.facility', 'e.source_ip', 'h.description', 'h.hostname']
            : ($include_alarm_details
            ? ['e.message', 'e.program', 'e.source_ip', 'h.description', 'h.hostname']
            : ['e.message', 'e.source_ip']);
        $where[] = '(' . implode(' LIKE ? OR ', $fields) . ' LIKE ?)';
        array_push($params, ...array_fill(0, count($fields), '%' . $filters['search'] . '%'));
    }
    if (!empty($filters['since'])) {
        $where[] = 'e.event_time>=?';
        $params[] = (string) $filters['since'];
    }

    if (!empty($filters['until'])) {
        $where[] = 'e.event_time<=?';
        $params[] = $filters['until'];
    }
    $where_sql = ' WHERE ' . implode(' AND ', $where);
    $from = ' FROM plugin_icct_nms_syslog_events e INNER JOIN host h ON h.id=e.host_id';
    $alarmJoin = $include_alarm_details
        ? ' LEFT JOIN plugin_icct_nms_alarms a ON a.alarm_key=e.alarm_key'
        : '';
    $total = (int) db_fetch_cell_prepared(
        'SELECT COUNT(*)' . $from . $alarmJoin . $where_sql,
        $params,
    );
    $fields = $include_alarm_details
        ? 'e.*,COALESCE(a.acknowledged,e.acknowledged) AS acknowledged,a.state AS alarm_state,h.description,h.hostname,u.username AS ack_username'
        : 'e.id,e.event_origin,e.event_time,e.last_seen,e.source_ip,e.transport,e.repeat_count,e.program,e.facility_code,e.facility,e.message,e.timestamp_kind,e.severity_code,e.fingerprint,e.raw_message,e.alarm_key';
    $userJoin = $include_alarm_details ? ' LEFT JOIN user_auth u ON u.id=e.acknowledged_by' : '';
    if ($console) {
        $fields .= ',e.host_id';
    }
    $direction = $console && !empty($filters['oldest_first']) ? 'ASC' : 'DESC';
    $sql =
        "SELECT {$fields}{$from}{$alarmJoin}{$userJoin}
            {$where_sql}
            ORDER BY e.event_time {$direction},e.id {$direction}
            LIMIT " .
        (int) $offset .
        ',' .
        (int) $limit;
    return db_fetch_assoc_prepared($sql, $params);
}
