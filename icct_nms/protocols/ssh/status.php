<?php
/** Read-only local diagnostic. Never print credentials, host keys or raw remote errors. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../../../../include/cli_check.php';
require_once __DIR__ . '/../../shared/services/bootstrap.php';
require_once __DIR__ . '/../../installation/services/ssh_catalogue.php';

try {
    icct_nms_backend();
    if (!icct_backend_database_ready() || !icct_backend_ssh_enabled()) {
        fwrite(STDERR, "Check ICCT NMS activation and database setup.\n");
        exit(2);
    }
    $collector = (int) $config['poller_id'];
    if (!empty(icct_backend_ssh_config()['native_input'])) {
        fwrite(STDERR, sprintf("Cacti poller %d | interval %ds | native Script/Command input\n",
            $collector, icct_nms_poller_seconds()));
    } else {
        $published = json_decode((string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['poll_cycle_' . $collector]
        ), true);
        $taken = db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['poll_taken_' . $collector]
        );
        $seconds = icct_nms_poller_seconds();
        $state = 'awaiting_cacti';
        if (isset($published['start'], $published['seconds'], $published['expires'])) {
            $state = $taken === $published['seconds'] . ':' . $published['start'] ? 'claimed' : 'pending';
            if ($published['expires'] < time() || $published['seconds'] !== $seconds) $state = 'expired';
        }
        fwrite(STDERR, sprintf("Cacti poller %d | interval %ds | cycle %s | started %s\n",
            $collector, $seconds, $state, isset($published['start']) ? date('c', $published['start']) : '-'));
    }
    $rows = db_fetch_assoc("SELECT d.host_id, s.status, s.last_attempt, s.last_success
        FROM plugin_icct_nms_ssh_devices d JOIN host h ON h.id=d.host_id
        LEFT JOIN plugin_icct_nms_ssh_state s ON s.host_id=d.host_id
        WHERE h.deleted='' ORDER BY d.host_id");
    if (!is_array($rows)) throw new RuntimeException();
    if (!$rows) {
        fwrite(STDERR, "No SSH assignments. Add SSH to a device in ICCT NMS.\n");
        exit(1);
    }
    $failed = false;
    foreach ($rows as $row) {
        $id = (int) $row['host_id'];
        $report = ['host_id' => $id, 'last_attempt' => $row['last_attempt'],
            'last_success' => $row['last_success'], 'state' => 'unavailable'];
        try {
            $device = icct_backend_ssh_device($id, false);
            $report['endpoint'] = $device['endpoint'];
            $report['poller_id'] = (int) $device['poller_id'];
            if ($device['disabled'] !== '' || !$device['enabled'] || !icct_backend_protocol_enabled($id, 'ssh')) {
                $report['state'] = 'disabled';
            } elseif (!$device['monitoring']) {
                $report['state'] = 'monitoring_off';
            } elseif (!$device['host_key'] || $device['verified_endpoint'] !== $device['endpoint']) {
                $report['state'] = 'verify_host_key';
            } elseif ($device['profile_id'] !== 'linux-health-v1') {
                $report['state'] = 'unsupported_profile';
            } else {
                $report['state'] = match ($row['status']) {
                    null => 'awaiting_first_poll',
                    'failed' => 'failed',
                    'collecting' => 'collecting_without_fresh_sample',
                    default => 'stale_or_invalid'
                };
                $sample = icct_backend_ssh_current_sample($id);
                $values = [];
                foreach (icct_nms_ssh_health_metrics() as $field => $definition) {
                    $value = $sample[$field] ?? null;
                    if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 ||
                        ($definition[1] === '%' && $value > 100)) {
                        throw new RuntimeException();
                    }
                    $values[$field] = (float) $value;
                }
                $report['state'] = $row['status'] === 'collecting' ? 'refreshing' : 'ok';
                $report += $values;
            }
        } catch (Throwable $e) {
            // Keep the diagnostic state and continue with other hosts.
        }
        if (!in_array($report['state'], ['ok', 'refreshing', 'disabled', 'monitoring_off'], true)) {
            $failed = true;
        }
        echo json_encode($report, JSON_THROW_ON_ERROR), PHP_EOL;
    }
    exit($failed ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "Unable to read SSH status. Check the Cacti database and plugin schema.\n");
    exit(2);
}
