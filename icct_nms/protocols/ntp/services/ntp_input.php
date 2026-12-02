<?php

require_once __DIR__ . '/ntp_collector.php';
require_once __DIR__ . '/ntp_metrics.php';
require_once __DIR__ . '/ntp_presets.php';

function icct_nms_ntp_attempt_due(?int $attempt, int $interval, int $cadence, int $now): bool
{
    if ($attempt === null || $attempt > $now) return true;
    // Poller processes can start a few seconds earlier or later each cycle.
    // Count scheduled slots so that this jitter cannot skip an entire graph interval.
    $slots = max(1, (int) ceil($interval / $cadence));
    return intdiv($now, $cadence) - intdiv($attempt, $cadence) >= $slots;
}

/** Cacti owns scheduling; the credential broker performs SSH only on this explicit request. */
function icct_nms_ntp_native_input(int $id): array
{
    $lock = 'icct_ntp_input_' . $id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,5)', [$lock]) !== 1) return [];
    try {
        return icct_nms_ntp_native_read($id);
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

function icct_nms_ntp_native_read(int $id): array
{
    global $config;
    $device = icct_nms_ntp_assignment($id);
    if (!$device || $device['disabled'] !== '' || !icct_backend_protocol_enabled($id, 'ntp') ||
        (int) $device['poller_id'] !== (int) $config['poller_id'] || !icct_nms_ntp_binding($id)) return [];
    $cadence = max(1, (int) read_config_option('poller_interval'));
    $started = time();
    $current = icct_nms_ntp_current($id);
    if (icct_nms_ntp_attempt_due($current['attempted_epoch'], (int) $device['interval_seconds'], $cadence, $started)) {
        $budget = max(1, (int) read_config_option('script_timeout') - 10);
        if ((int) $device['timeout'] > $budget) {
            icct_nms_ntp_input_failure($device, $started, 'Increase Cacti Script Timeout above the saved NTP timeout plus 10 seconds.');
        } elseif (icct_nms_ntp_effective_method($device) === 'ssh') {
            // A short-lived DB nonce scopes the broker request to this collector/device. No secrets leave the service.
            $nonce = bin2hex(random_bytes(24));
            icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['ntp_request_' . $id, $nonce]);
            try {
                icct_backend_ssh_rpc(['ntp_collect' => $id, 'nonce' => $nonce], min(40, $budget));
            } catch (Throwable $error) {
                icct_nms_ntp_input_failure($device, $started, $error->getMessage());
            } finally {
                icct_backend_category_execute('DELETE FROM plugin_icct_nms_meta WHERE meta_key=? AND meta_value=?', ['ntp_request_' . $id, $nonce]);
            }
        } else {
            icct_nms_ntp_collect($id, $device['method'], true);
        }
    }
    $current = icct_nms_ntp_current($id);
    $values = icct_nms_ntp_metric_values($current);
    // A slower assignment must not repeat its previous physical reading into later RRD slots.
    if (($current['attempted_epoch'] ?? 0) < intdiv($started, $cadence) * $cadence) {
        foreach ($values as $key => $unused) {
            if (!in_array($key, ['age_seconds', 'collection_ok'], true)) $values[$key] = null;
        }
    }
    return $values;
}

/** Broker failure is a real failed attempt, never a fabricated synchronization measurement. */
function icct_nms_ntp_input_failure(array $device, int $started, string $message): void
{
    $id = (int) $device['host_id'];
    $lock = 'icct_ntp_' . $id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,1)', [$lock]) !== 1) return;
    try {
        $now = icct_nms_ntp_assignment($id);
        if (!$now || $now['revision'] !== $device['revision'] || $now['poller_id'] !== $device['poller_id'] ||
            $now['hostname'] !== $device['hostname'] || $now['disabled'] !== '' || !icct_backend_protocol_enabled($id, 'ntp')) return;
        $last = (int) db_fetch_cell_prepared('SELECT UNIX_TIMESTAMP(last_attempt) FROM plugin_icct_nms_ntp_monitor_state WHERE host_id=?', [$id]);
        if ($last >= $started) return;
        $hash = icct_nms_ntp_hash($now);
        $message = mb_substr('NTP collection unavailable: ' . $message, 0, 500);
        icct_backend_category_execute('START TRANSACTION');
        try {
            icct_backend_category_execute('INSERT INTO plugin_icct_nms_ntp_monitor_state(host_id,status,last_error,sample_json,config_hash,last_attempt) VALUES(?,?,?,NULL,?,FROM_UNIXTIME(?)) ON DUPLICATE KEY UPDATE status=VALUES(status),last_error=VALUES(last_error),sample_json=NULL,config_hash=VALUES(config_hash),last_attempt=VALUES(last_attempt)', [$id, 'Unavailable', $message, $hash, $started]);
            $context = icct_nms_ntp_observation_context($now, icct_nms_ntp_binding($id), $started, null);
            icct_backend_category_execute('INSERT INTO plugin_icct_nms_ntp_monitor_history(host_id,status,sample_json,error,observed_at,context_json) VALUES(?,?,NULL,?,NOW(),?)', [$id, 'Unavailable', $message, json_encode($context, JSON_THROW_ON_ERROR)]);
            icct_backend_category_execute('COMMIT');
        } catch (Throwable $e) { icct_backend_category_execute('ROLLBACK'); throw $e; }
        $retention = (int) (icct_nms_ntp_binding($id)['settings']['retention_days'] ?? 30);
        icct_backend_category_execute('DELETE FROM plugin_icct_nms_ntp_monitor_history WHERE host_id=? AND observed_at<DATE_SUB(NOW(),INTERVAL ? DAY)', [$id, $retention]);
    } finally { db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]); }
}
