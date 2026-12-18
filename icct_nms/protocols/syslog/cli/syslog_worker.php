#!/usr/bin/env php
<?php
/** Receive only from the configured rsyslog spool; faults reuse the common alarm journal. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require __DIR__ . '/../../../../../include/cli_check.php';
require_once __DIR__ . '/../../../shared/services/bootstrap.php';
require_once __DIR__ . '/../services/syslog_faults.php';
$options = getopt('', ['file:', 'traps', 'once', 'follow', 'sleep::']);
$file = $options['file'] ?? '';
$sleep = filter_var($options['sleep'] ?? 0.5, FILTER_VALIDATE_FLOAT);
if (!is_string($file) || $file === '' || $sleep === false || $sleep < 0.1 || $sleep > 10) {
    fwrite(STDERR, "Supply --file and a sleep interval between 0.1 and 10 seconds.\n");
    exit(2);
}
$traps = isset($options['traps']);
$ingestLine = $traps ? 'icct_nms_trap_ingest_line' : null;
$once = isset($options['once']) || !isset($options['follow']);
try {
    $initialized = false;
    $diagnostics = [];
    do {
        if (
            (int) db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory=?', [
                'icct_nms',
            ]) !== 1
        ) {
            if ($once) {
                break;
            }
            // Keep the systemd service alive across a Cacti plugin disable/re-enable.
            sleep(2);
            continue;
        }
        if (!$initialized) {
            icct_nms_backend();
            $heartbeatKey = $traps
                ? 'trap_worker_status_' . icct_backend_inventory_collector_id()
                : 'syslog_worker_status';
            $previous = json_decode((string) db_fetch_cell_prepared(
                'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
                [$heartbeatKey],
            ), true);
            $diagnostics = icct_backend_syslog_worker_diagnostics(
                is_array($previous) && ($previous['file'] ?? '') === $file ? $previous : [],
                null,
            );
            $initialized = true;
        }
        clearstatcache(true, $file);
        $result = null;
        $faults = 0;
        $retryErrors = [];
        // Import and projection are independent durable stages. A temporarily busy
        // alarm journal cannot prevent the receiver spool from being consumed.
        try {
            if (is_file($file) && is_readable($file)) {
                $result = icct_backend_syslog_import_spool_once($file, 2000, $ingestLine);
            }
        } catch (Throwable $error) {
            if ($once) throw $error;
            $retryErrors[] = 'Ingestion: ' . $error->getMessage();
        }
        try {
            // Always drain persisted events, even when no new packets arrive.
            $faults = icct_backend_syslog_sync_faults();
        } catch (Throwable $error) {
            if ($once) throw $error;
            $retryErrors[] = 'Alarm sync: ' . $error->getMessage();
        }
        if ($retryErrors) {
            $message = implode('; ', $retryErrors);
            // Avoid flooding the Cacti log on a persistent failure.
            if (($diagnostics['last_error'] ?? '') !== $message ||
                time() - (int) strtotime((string) ($diagnostics['last_error_at'] ?? '')) >= 60) {
                cacti_log('ICCT NMS Syslog worker: ' . $message, false, 'ICCT NMS');
            }
        }
        [, $state] = icct_backend_syslog_worker_state($file);
        $diagnostics = icct_backend_syslog_worker_diagnostics($diagnostics, $result);
        if ($retryErrors && (($diagnostics['last_error'] ?? '') !== $message ||
            time() - (int) strtotime((string) ($diagnostics['last_error_at'] ?? '')) >= 60)) {
            $diagnostics['last_error'] = $message;
            $diagnostics['last_error_at'] = date('Y-m-d H:i:s');
        }
        icct_backend_syslog_heartbeat(
            [
                'pid' => getmypid(),
                'file' => $file,
                'status' => $retryErrors ? 'retrying' : ($result === null ? 'waiting-for-spool' : 'running'),
                'offset' => (int) ($state['source_offset'] ?? 0),
                'ingested' => (int) ($state['records_ingested'] ?? 0),
                'dropped' => (int) ($state['records_dropped'] ?? 0),
                'errors' => (int) ($state['errors'] ?? 0),
                'faults_normalized' => $faults,
                'last_record_at' => $state['last_record_at'] ?? null,
                'drop_reasons' => $result['drop_reasons'] ?? [],
            ] + $diagnostics,
            $heartbeatKey,
        );
        if (!$once && ($retryErrors || (($result['processed'] ?? 0) < 2000 && $faults < 200))) {
            usleep((int) ($sleep * 1000000));
        }
    } while (!$once);
} catch (Throwable $error) {
    cacti_log('ICCT NMS Syslog worker: ' . $error->getMessage(), false, 'ICCT NMS');
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
