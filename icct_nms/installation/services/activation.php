<?php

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
    register_shutdown_function(static function (): void {
        try {
            if ((int) db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory=?', ['icct_nms'], false) !== 1) {
                return;
            }
            $base = '/var/lib/icct-nms-package-runner';
            $status = json_decode((string) @file_get_contents($base . '/public/status.json'), true);
            $root = realpath(dirname(__DIR__, 4));
            if (!is_array($status) || ($status['root'] ?? null) !== $root ||
                ($status['target']['family'] ?? null) !== 'rhel' ||
                empty($status['auto_activation_supported'])) {
                cacti_log('ICCT NMS enabled; offline setup requires administrator preparation. On a fresh standard RHEL desktop, open Prepare ICCT NMS locally, then disable and enable the plugin.', false, 'ICCT NMS');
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
