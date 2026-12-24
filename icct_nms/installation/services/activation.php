<?php

/** Only a healthy full runner can complete the offline Enable operation. */
function icct_nms_activation_prepared(array $status): bool
{
    return !empty($status['available'])
        && ($status['target']['family'] ?? null) === 'rhel'
        && !empty($status['auto_activation_supported'])
        && !empty($status['https_activation']) && !empty($status['media_available'])
        && empty($status['media_error']);
}

function icct_nms_activation_failure(array $status): string
{
    if (!empty($status['media_error'])) {
        return (string) $status['media_error'];
    }
    if (empty($status['available'])) {
        return !empty($status['message']) ? (string) $status['message'] : 'The local offline package runner is unavailable.';
    }
    if (empty($status['media_available'])) {
        return 'Verified offline installation media is unavailable.';
    }
    if (!icct_nms_activation_prepared($status)) {
        return 'The local package runner does not support full HTTPS and SSH installation.';
    }
    return '';
}

function icct_nms_activation_is_enable(): bool
{
    return PHP_SAPI !== 'cli' && PHP_OS_FAMILY === 'Linux'
        && ($_GET['mode'] ?? '') === 'enable' && ($_GET['id'] ?? '') === 'icct_nms';
}

/** Report privileged installation separately from native Cacti application activation. */
function icct_nms_activation_blocker(array $status, string $plugin): string
{
    $failure = icct_nms_activation_failure($status);
    // The web application can run from a developer-owned checkout. Privileged
    // installation cannot execute code or install RPMs controlled by that account.
    foreach (['setup.php', 'installation/services/checks.php',
        'installation/cli/setup.py', 'shared/services/backend.php'] as $file) {
        for ($path = $plugin . '/' . $file; ; $path = dirname($path)) {
            if (!file_exists($path) || is_link($path) || fileowner($path) !== 0 ||
                (fileperms($path) & 0022) || is_writable($path)) {
                $failure = trim($failure . ' Privileged installer input is not protected: ' . $path);
                break 2;
            }
            if ($path === '/') break;
        }
    }
    if ($failure === '' && ($status['job']['status'] ?? '') === 'running' &&
        ($status['job']['action'] ?? '') !== 'activate') {
        return 'An offline package operation is already running.';
    }
    return $failure;
}

/** Missing OS setup must not prevent a working PHP/database application from enabling. */
function icct_nms_activation_deferred(string $message): bool
{
    cacti_log('ICCT NMS application activation accepted; offline installation not started: ' . $message, false, 'ICCT NMS');
    if (function_exists('raise_message')) {
        raise_message('icct_nms_activation_pending',
            'ICCT NMS application activation accepted. Offline system setup was not completed. ' .
            htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') .
            ' For one-time setup, run Install-ICCT-NMS.py from a trusted, freshly extracted release on the collector desktop.', MESSAGE_LEVEL_WARN);
    }
    return true;
}

/** Create only the fixed application upload/work directories when PHP can do so. */
function icct_nms_activation_runtime_directories(string $plugin): array
{
    $root = realpath($plugin);
    $issues = [];
    foreach (['protocols/snmp/mibs/storage', 'shared/assets/images/device-types/uploads'] as $relative) {
        $path = $plugin . '/' . $relative;
        $parent = realpath(dirname($path));
        if (!$root || !$parent || $parent !== $root . DIRECTORY_SEPARATOR . dirname($relative) || is_link($path)) {
            $issues[] = 'Unsafe runtime directory: ' . $relative;
            continue;
        }
        if (!is_dir($path) && is_writable($parent)) {
            @mkdir($path, 0770);
        }
        clearstatcache(true, $path);
        if (is_dir($path) && !is_link($path) && !is_writable($path) &&
            function_exists('posix_geteuid') && fileowner($path) === posix_geteuid()) {
            @chmod($path, (fileperms($path) & 0777) | 0700);
        }
        clearstatcache(true, $path);
        if (!is_dir($path) || !is_writable($path)) {
            $issues[] = 'Runtime directory is not writable by Cacti: ' . $relative;
        }
    }
    return $issues;
}

/** Cacti writes status=1 only after check_config returns true. */
function icct_nms_schedule_offline_activation(): bool
{
    static $scheduled = false;
    if ($scheduled || !icct_nms_activation_is_enable()) {
        return true;
    }
    require_once __DIR__ . '/package_jobs.php';
    $root = realpath(dirname(__DIR__, 4));
    $plugin = dirname(__DIR__, 2);
    $runtimeIssues = icct_nms_activation_runtime_directories($plugin);
    $status = icct_nms_package_status($root);
    $failure = icct_nms_activation_blocker($status, $plugin);
    if ($failure !== '') {
        return icct_nms_activation_deferred(trim($failure . ' ' . implode(' ', $runtimeIssues)));
    }
    global $config;
    $result = $config['url_path'] . 'plugins/icct_nms/installation/controllers/installation.php?view=activation-result&job=';
    $scheduled = true;
    register_shutdown_function(static function () use ($result): void {
        try {
            if ((int) db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory=?', ['icct_nms'], false) !== 1) {
                return;
            }
            $directory = ICCT_NMS_PACKAGE_STATE . '/requests';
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
                if (!@link($path, $directory . '/activation.json')) {
                    $queued = json_decode((string) @file_get_contents($directory . '/activation.json'), true);
                    if (($queued['action'] ?? '') !== 'activate' || ($queued['target'] ?? '') !== 'all' ||
                        !is_string($queued['id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $queued['id'])) {
                        throw new RuntimeException('Cannot queue offline activation request.');
                    }
                    $id = $queued['id'];
                }
            } finally {
                @unlink($path);
            }
            if (!headers_sent()) header('Location: ' . $result . $id, true, 303);
        } catch (Throwable $error) {
            cacti_log('ICCT NMS offline activation: ' . $error->getMessage(), false, 'ICCT NMS');
            if (!headers_sent()) header('Location: ' . $result . 'submission-failed', true, 303);
        }
    });
    return true;
}
