<?php

/** Only the local administrator's runner can declare that full setup was authorized. */
function icct_nms_activation_prepared(array $status): bool
{
    return !empty($status['available'])
        && ($status['target']['family'] ?? null) === 'rhel'
        && !empty($status['auto_activation_supported'])
        && !empty($status['https_activation']) && !empty($status['media_available'])
        && empty($status['media_error']);
}

function icct_nms_activation_notice(string $root): string
{
    if ($root !== '/usr/share/cacti') {
        return 'ICCT NMS needs administrator setup on the collector. Ask the server administrator to provision the full offline installer for this Cacti path.';
    }
    $ip = filter_var($_SERVER['SERVER_ADDR'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
    $collector = $ip && !str_starts_with($ip, '127.') ? 'collector ' . $ip : 'this collector';
    return '<strong>ICCT NMS requires local administrator approval</strong><br>'
        . 'On ' . $collector . ', open Files and press Ctrl+L. Paste the following folder path and press Enter.<br>'
        . '<code>/usr/share/cacti/plugins/icct_nms/</code><br>'
        . 'Open <strong>Prepare ICCT NMS</strong> (Prepare-ICCT-NMS.desktop). '
        . 'Approve the Linux prompt on the collector to install offline packages, configure SSH and allow HTTPS through the firewall. '
        . 'Never enter a Linux password in Cacti. If you are connected remotely, ask the collector administrator to complete this step.';
}

/** Cacti checks configuration before it writes status=1. Queue only after that write. */
function icct_nms_schedule_offline_activation(): void
{
    static $scheduled = false;
    if ($scheduled || PHP_OS_FAMILY !== 'Linux' || PHP_SAPI === 'cli') {
        return;
    }
    $scheduled = true;
    if ((int) db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory=?', ['icct_nms'], false) === 1) {
        return;
    }
    require_once __DIR__ . '/package_jobs.php';
    $base = ICCT_NMS_PACKAGE_STATE;
    $root = realpath(dirname(__DIR__, 4));
    $status = icct_nms_package_status($root);
    // Queue the session dialog before Cacti redirects and closes the session.
    // A legacy packages-only runner cannot provision HTTPS or SSH.
    if (!icct_nms_activation_prepared($status)) {
        if (($_GET['mode'] ?? '') === 'enable' && ($_GET['id'] ?? '') === 'icct_nms'
            && function_exists('raise_message')) {
            raise_message('icct_nms_local_approval', icct_nms_activation_notice($root), MESSAGE_LEVEL_MIXED);
        }
        return;
    }
    register_shutdown_function(static function () use ($base): void {
        try {
            if ((int) db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory=?', ['icct_nms'], false) !== 1) {
                return;
            }
            $directory = $base . '/requests';
            $id = bin2hex(random_bytes(16));
            $path = $directory . '/' . $id . '.tmp';
            $payload = json_encode(['id' => $id, 'action' => 'activate', 'target' => 'all'], JSON_THROW_ON_ERROR);
            $stream = @fopen($path, 'xb');
            if ($stream === false) {
                throw new RuntimeException('Cannot submit offline activation request.');
            }
            try {
                $written = fwrite($stream, $payload);
                fclose($stream);
                if ($written !== strlen($payload)) {
                    throw new RuntimeException('Incomplete offline activation request.');
                }
                // Atomic publication; never overwrite another enable or manual package operation.
                if (!@link($path, $directory . '/activation.json') && !is_file($directory . '/activation.json')) {
                    throw new RuntimeException('Cannot queue offline activation request.');
                }
            } finally {
                @unlink($path);
            }
        } catch (Throwable $error) {
            cacti_log('ICCT NMS offline activation: ' . $error->getMessage(), false, 'ICCT NMS');
        }
    });
}
