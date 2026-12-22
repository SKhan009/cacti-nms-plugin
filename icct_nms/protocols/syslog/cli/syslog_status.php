#!/usr/bin/env php
<?php
/** Read-only check of actual received Syslog and per-device binding state. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require __DIR__ . '/../../../../../include/cli_check.php';
try {
    $heartbeat = db_fetch_row_prepared(
        'SELECT meta_value,updated_at FROM plugin_icct_nms_meta WHERE meta_key=?',
        ['syslog_worker_status'],
    );
    echo 'Worker heartbeat: ' . json_encode($heartbeat ?: null, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
    $rows = db_fetch_assoc_prepared(
        "SELECT h.id,h.description,h.hostname,h.poller_id,h.disabled,
          d.enabled AS binding_enabled,d.transport,d.severity_codes,d.facility_codes,d.match_strings,
          m.meta_value AS protocol_disabled,
          (SELECT COUNT(*) FROM plugin_icct_nms_syslog_events e WHERE e.host_id=h.id AND e.event_origin='syslog') AS received_records,
          (SELECT MAX(e.last_seen) FROM plugin_icct_nms_syslog_events e WHERE e.host_id=h.id AND e.event_origin='syslog') AS last_received
         FROM host h
         LEFT JOIN plugin_icct_nms_syslog_devices d ON d.host_id=h.id
         LEFT JOIN plugin_icct_nms_meta m ON m.meta_key=CONCAT('protocol_disabled_syslog_',h.id)
         WHERE h.deleted='' AND (d.host_id IS NOT NULL OR m.meta_key IS NOT NULL)
         ORDER BY h.id",
        [],
    );
    if ($rows === false) throw new RuntimeException('Could not read Syslog device bindings.');
    if (!$rows) echo "No stored Syslog bindings or explicit protocol states.\n";
    foreach ($rows as $row) echo json_encode($row, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
