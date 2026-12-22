#!/usr/bin/env php
<?php
/** Read-only check of actual received Syslog and per-device binding state. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require __DIR__ . '/../../../../../include/cli_check.php';
require_once __DIR__ . '/../services/backend/syslog.php';
try {
    $expectedPid = (int) (getopt('', ['pid:'])['pid'] ?? 0);
    $pluginStatus = db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory=?', ['icct_nms']);
    echo 'Cacti plugin status: ' . ($pluginStatus === false ? 'unavailable' : $pluginStatus) . PHP_EOL;
    $heartbeat = db_fetch_row_prepared(
        'SELECT meta_value,updated_at,TIMESTAMPDIFF(SECOND,updated_at,NOW()) AS age_seconds FROM plugin_icct_nms_meta WHERE meta_key=?',
        ['syslog_worker_status'],
    );
    echo 'Worker heartbeat: ' . json_encode($heartbeat ?: null, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
    $health = icct_backend_syslog_health($heartbeat, $expectedPid);
    echo 'Worker health: ' . $health['state'] . ' | age (seconds): ' . ($health['age_seconds'] ?? 'unknown') .
        ' | PID: ' . ($health['data']['pid'] ?? 'unknown') . ' | expected PID: ' . ($expectedPid ?: 'not supplied') . PHP_EOL;
    echo 'Cacti poller interval (seconds): ' . (int)read_config_option('poller_interval', true) . PHP_EOL;
    $rows = db_fetch_assoc_prepared(
        "SELECT h.id,h.description,h.hostname,h.poller_id,h.disabled,
          d.enabled AS binding_enabled,d.source_address,d.transport,d.severity_codes,d.facility_codes,d.match_strings,
          m.meta_value AS protocol_disabled,
          COALESCE(e.received_records,0) AS received_records,COALESCE(e.received_messages,0) AS received_messages,
          e.last_received,COALESCE(r.rejected_records,0) AS rejected_records,COALESCE(r.rejected_messages,0) AS rejected_messages,r.last_rejected,COALESCE(e.matched_alarms,0) AS matched_alarms,
          COALESCE(e.pending_messages,0) AS pending_messages
         FROM host h
         LEFT JOIN plugin_icct_nms_syslog_devices d ON d.host_id=h.id
         LEFT JOIN plugin_icct_nms_meta m ON m.meta_key=CONCAT('protocol_disabled_syslog_',h.id)
         LEFT JOIN (
           SELECT host_id,COUNT(*) AS received_records,SUM(repeat_count) AS received_messages,
             MAX(last_seen) AS last_received,COUNT(DISTINCT alarm_key) AS matched_alarms,
             SUM(GREATEST(repeat_count-synced_count,0)) AS pending_messages
           FROM plugin_icct_nms_syslog_events WHERE event_origin='syslog' AND transport IN ('udp','tcp') GROUP BY host_id
         ) e ON e.host_id=h.id
         LEFT JOIN (
           SELECT host_id,COUNT(*) AS rejected_records,SUM(repeat_count) AS rejected_messages,MAX(last_seen) AS last_rejected
           FROM plugin_icct_nms_syslog_events WHERE event_origin='syslog_drop' GROUP BY host_id
         ) r ON r.host_id=h.id
         WHERE h.deleted=''
         ORDER BY h.id",
        [],
    );
    if ($rows === false) throw new RuntimeException('Could not read Syslog device bindings.');
    if (!$rows) echo "No configured Cacti devices.\n";
    foreach ($rows as $row) {
        // The matcher uses the current Cacti IP, not an obsolete saved binding address.
        $row['expected_sender_ip'] = $row['binding_enabled'] === null ? null : icct_backend_syslog_generated_source($row);
        // A quiet device is not a failure. Only actual saved messages prove reception.
        $row['reception'] = match (true) {
            $row['disabled'] !== '' || (string)$row['protocol_disabled'] === '1' => 'Disabled',
            $row['binding_enabled'] === null => 'No receiver binding',
            (int)$row['binding_enabled'] !== 1 => 'Binding disabled',
            $row['expected_sender_ip'] === '' => 'Numeric Cacti device IP required for receiver mapping',
            (int)$row['received_records'] === 0 && (int)$row['rejected_records'] > 0 => 'Observed capture rejections; no accepted Syslog records',
            (int)$row['received_records'] === 0 => 'No received Syslog records',
            default => 'Received Syslog records',
        };
        echo json_encode($row, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
    }
    if ((int) $pluginStatus !== 1 || $health['state'] !== 'running') exit(2);

} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
