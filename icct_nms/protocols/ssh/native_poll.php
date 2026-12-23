<?php
/**
 * One synchronous Cacti input invocation. Only the numeric host ID crosses the
 * account boundary. Connection details and commands come from trusted settings.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
try {
    $line = fgets(STDIN, 24);
    if (!preg_match('/^[1-9][0-9]{0,9}\n$/D', (string)$line)) exit(2);
    $host = (int)$line;
    require_once __DIR__ . '/bootstrap.php';
    require_once __DIR__ . '/runtime.php';
    require_once __DIR__ . '/native_input.php';
    $sshSettings = icct_backend_ssh_config();
    $native = $sshSettings['native_input'] ?? [];
    if (!$native || posix_geteuid() !== fileowner($sshSettings['master_key']) ||
        read_config_option('poller_enabled', true) !== 'on' || !icct_backend_database_ready()) exit(2);

    // Spine can ask for several fields in parallel. Serialize only siblings
    // for the same device and recheck the cycle after acquiring the lock.
    $lock = 'nms_native_ssh_' . $host;
    $wait = max(1, (int)read_config_option('script_timeout') - 3);
    if ((int)db_fetch_cell_prepared('SELECT GET_LOCK(?,?)', [$lock,$wait]) !== 1) exit(2);
    try {
        $device = icct_backend_ssh_device($host);
        if (!(int)$device['monitoring'] || (int)$device['poller_id'] !== (int)$sshSettings['poller_id'] ||
            !$device['host_key'] || $device['endpoint'] !== $device['verified_endpoint']) {
            throw new RuntimeException('SSH device unavailable.');
        }
        if (nms_ssh_cycle_state($host) === 'due') icct_backend_ssh_collect($host);
        $ok = nms_ssh_cycle_state($host) === 'ok';
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
    exit($ok ? 0 : 1);
} catch (Throwable $error) {
    // Device errors are recorded by the collector. Never send raw SSH output to Cacti.
    exit(1);
}
