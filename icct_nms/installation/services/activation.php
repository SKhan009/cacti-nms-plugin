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
function icct_nms_activation_blocker(array $status, string $plugin, bool $submit = false): string
{
    $failure = icct_nms_activation_failure($status);
    // A full runner checks its protected catalog and each byte before replacement.
    // Older update-capable dispatchers can load this worker only if their own
    // service inputs and Python files are already protected.
    $repair = $submit && $failure === '' && !empty($status['permission_repair']);
    $upgrade = $submit && $failure === '' && !empty($status['runner_updates']) &&
        in_array($status['runner_version'] ?? '', ['1.4.134','1.4.135'], true);
    // The web application can run from a developer-owned checkout. Privileged
    // installation cannot execute code or install RPMs controlled by that account.
    foreach (['installation/runner-release.json', 'setup.php', 'installation/services/checks.php',
        'installation/cli/setup.py', 'shared/services/backend.php'] as $file) {
        for ($path = $plugin . '/' . $file; ; $path = dirname($path)) {
            if (!file_exists($path) || is_link($path) || fileowner($path) !== 0 ||
                (fileperms($path) & 0022) || is_writable($path)) {
                if ($path === $plugin . '/' . $file && $file !== 'installation/runner-release.json' &&
                    ($repair || $upgrade) && ($file !== 'installation/cli/setup.py' || !empty($status['dispatcher_repairs'])) &&
                    is_file($path) && !is_link($path)) {
                    continue; // The file can be restored. Its parent must still be checked.
                }
                $failure = trim($failure . ' Privileged installer input is not protected: ' . $path);
                break 2;
            }
            if ($path === '/') break;
        }
    }
    if ($failure === '' && ($status['job']['status'] ?? '') === 'running') {
        return 'An offline package operation is already running.';
    }
    return $failure;
}

/** Missing OS setup must not prevent a working PHP/database application from enabling. */
function icct_nms_activation_deferred(string $message): bool
{
    cacti_log('ICCT NMS application activation accepted; offline installation not started: ' . $message, false, 'ICCT NMS');
    // Cacti renders every error-level message as "Action failed" even when
    // it has enabled the plugin. Show the pending system checks in context.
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
    $running = $status['job'] ?? [];
    if (!empty($status['available']) && ($running['action'] ?? '') === 'activate'
        && ($running['status'] ?? '') === 'running' && preg_match('/^[a-f0-9]{32}$/D', $running['id'] ?? '')) {
        $scheduled = true;
        global $config;
        $url = $config['url_path'] . 'plugins/icct_nms/installation/controllers/installation.php?view=activation-result&job=' . $running['id'];
        register_shutdown_function(static function () use ($url, $running): void {
            if (icct_nms_activation_enabled()) {
                icct_nms_activation_clear();
                icct_nms_activation_track($running['id']);
                if (!headers_sent()) header('Location: ' . $url, true, 303);
            }
        });
        return true;
    }
    $failure = icct_nms_activation_blocker($status, $plugin, true);
    global $config;
    $checks = $config['url_path'] . 'plugins/icct_nms/installation/controllers/installation.php';
    if ($failure !== '') {
        $scheduled = true;
        register_shutdown_function(static function () use ($checks): void {
            try {
                if (icct_nms_activation_enabled()) {
                    icct_nms_activation_remember();
                    if (!headers_sent()) header('Location: ' . $checks, true, 303);
                }
            } catch (Throwable $error) {
                cacti_log('ICCT NMS could not save Enable request: ' . $error->getMessage(), false, 'ICCT NMS');
            }
        });
        return icct_nms_activation_deferred(trim($failure . ' ' . implode(' ', $runtimeIssues)));
    }
    $result = $checks . '?view=activation-result&job=';
    $scheduled = true;
    register_shutdown_function(static function () use ($result): void {
        try {
            if (!icct_nms_activation_enabled()) {
                return;
            }
            icct_nms_activation_clear();
            try {
                $id = icct_nms_activation_submit(ICCT_NMS_PACKAGE_STATE . '/requests', bin2hex(random_bytes(16)));
            } catch (Throwable $submissionError) {
                icct_nms_activation_remember();
                throw $submissionError;
            }
            icct_nms_activation_track($id);
            if (!headers_sent()) header('Location: ' . $result . $id, true, 303);
        } catch (Throwable $error) {
            cacti_log('ICCT NMS offline activation: ' . $error->getMessage(), false, 'ICCT NMS');
            if (!headers_sent()) header('Location: ' . $result . 'submission-failed', true, 303);
        }
    });
    return true;
}

function icct_nms_activation_submit(string $directory, string $id): string
{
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
    return $id;
}

function icct_nms_activation_enabled(): bool
{
    return (int) db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory=?', ['icct_nms'], false) === 1;
}

// Scope the intent to this installation. Never store commands, paths or credentials in the request.
function icct_nms_activation_key(): string
{
    return 'enable_' . substr(hash('sha256', gethostname() . '|' . __DIR__), 0, 40);
}

function icct_nms_activation_clear(): void
{
    db_execute_prepared('DELETE FROM plugin_icct_nms_meta WHERE meta_key=?', [icct_nms_activation_key()]);
}

function icct_nms_activation_version(): string
{
    $version = trim((string) (parse_ini_file(dirname(__DIR__, 2) . '/INFO', false, INI_SCANNER_RAW)['version'] ?? ''));
    if ($version === '') throw new RuntimeException('Missing plugin release version.');
    return $version;
}

function icct_nms_activation_remember(): void
{
    $value = json_encode(['id'=>bin2hex(random_bytes(16)), 'version'=>icct_nms_activation_version(),
        'expires'=>time()+86400], JSON_THROW_ON_ERROR);
    if (!db_execute_prepared('INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
        [icct_nms_activation_key(), $value])) {
        throw new RuntimeException('Cannot persist offline Enable request.');
    }
}

function icct_nms_activation_pending(): string
{
    $raw = (string) db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [icct_nms_activation_key()]);
    $data = json_decode($raw, true);
    if (!is_string($data['id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $data['id']) ||
        !is_int($data['expires'] ?? null) || $data['expires'] <= time() ||
        ($data['version'] ?? '') !== icct_nms_activation_version()) {
        return '';
    }
    return $raw;
}

// Retry only the submission. The runner owns execution and failed jobs are never replayed.
function icct_nms_activation_resume(): void
{
    try {
        if (PHP_OS_FAMILY !== 'Linux' || icct_nms_activation_is_enable() ||
            in_array($_GET['mode'] ?? '', ['disable','uninstall'], true)) return;
        $raw = icct_nms_activation_pending();
        if ($raw === '' || !icct_nms_activation_enabled()) return;
        require_once __DIR__ . '/package_jobs.php';
        $status = icct_nms_package_status(dirname(__DIR__, 4));
        if (($status['job']['status'] ?? '') === 'running' ||
            icct_nms_activation_blocker($status, dirname(__DIR__, 2), true) !== '') return;
        $directory = ICCT_NMS_PACKAGE_STATE . '/requests';
        if (file_exists($directory . '/activation.json')) return;
        // A poller and several console requests can observe the same intent.
        icct_nms_activation_dispatch($directory, $raw);
    } catch (Throwable $error) {
        cacti_log('ICCT NMS Enable retry: ' . $error->getMessage(), false, 'ICCT NMS');
    }
}

function icct_nms_activation_dispatch(string $directory, string $raw): void
{
    $key = icct_nms_activation_key();
    $claim = 'claimed-' . bin2hex(random_bytes(16));
    if (!db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=? AND meta_value=?', [$claim,$key,$raw]) ||
        db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]) !== $claim) return;
    if (!icct_nms_activation_enabled()) return;
    try {
        $id = icct_nms_activation_submit($directory, json_decode($raw,true)['id']);
    } catch (Throwable $error) {
        db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=? AND meta_value=?', [$raw,$key,$claim]);
        throw $error;
    }
    db_execute_prepared('DELETE FROM plugin_icct_nms_meta WHERE meta_key=? AND meta_value=?', [$key,$claim]);
    icct_nms_activation_track($id);
    cacti_log('ICCT NMS submitted pending offline Enable job ' . $id, false, 'ICCT NMS');
}

function icct_nms_activation_track(string $id): void
{
    db_execute_prepared('INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
        [icct_nms_activation_key().'_last', icct_nms_activation_version().'/'.$id]);
}

function icct_nms_activation_summary(array $runner, string $blocker, bool $waiting, string $last): array
{
    if ($waiting) {
        return ['Pending', 'Plugin enabled. Offline setup will retry for up to 24 hours. ' . $blocker];
    }
    $job = $runner['job'] ?? [];
    if (($job['action'] ?? '') === 'activate' && preg_match('/^[a-f0-9]{32}$/D', $job['id'] ?? '') &&
        $last === icct_nms_activation_version().'/'.$job['id']) {
        if (($job['status'] ?? '') === 'failed') {
            $steps = $job['steps'] ?? [];
            return ['Failed', 'Plugin enabled. Offline setup stopped. ' . (end($steps) ?: $blocker)];
        }
        if (($job['status'] ?? '') === 'running' && !empty($runner['available'])) {
            return ['Installing', 'Plugin enabled. Offline setup is running.'];
        }
        if ($blocker === '' && ($job['status'] ?? '') === 'complete' &&
            ($job['verified_setup'] ?? false) === true && icct_nms_activation_prepared($runner)) {
            return ['Ready', 'All done. The last Enable verified offline packages, SSH, Guacamole and HTTPS access.'];
        }
    }
    if ($blocker !== '') return ['Needs setup', $blocker];
    return ['Unconfirmed', 'The runner is available. No verified setup result for this release.'];
}
