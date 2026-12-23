<?php

/**
 * Cacti calls this shared input once per data source as metrics.php <host_id> <metric>.
 * For example, a CPU data template requests cpu_percent and a load template requests load_1m.
 * The first input collects the device. Other graphs reuse that slot's validated sample.
 * Keep stdout to a single numeric reading or U, which RRDtool records as unknown.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}
require_once __DIR__ . '/../../../../include/cli_check.php';
require_once __DIR__ . '/../../shared/services/bootstrap.php';
try {
    icct_nms_backend();
    // The input field and this check accept metric identifiers only. Commands stay in admin files.
    $id = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
    $metric = $argv[2] ?? '';
    if (
        !$id || $id < 1 ||
        !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $metric) ||
        !icct_backend_ssh_enabled()
    ) {
        throw new RuntimeException('Invalid metric request.');
    }
    if (!icct_backend_database_ready()) {
        throw new RuntimeException('Schema unavailable.');
    }
    $native = icct_backend_ssh_config()['native_input'] ?? null;
    if ($native) {
        require_once __DIR__ . '/native_input.php';
        nms_ssh_refresh_input($id, $native);
    }
    // This lookup checks monitoring, host key, endpoint, freshness and the template revision.
    $sample = icct_backend_ssh_current_sample($id);
    if (nms_ssh_profile_selector([$metric]) !== null) $metric = explode('__', $metric, 2)[1];
    // Custom gauges may be negative or exceed 100. Their bounds belong to the template.
    $value = $sample[$metric] ?? null;
    if (
        !is_numeric($value) ||
        !is_finite((float) $value) ||
        ($metric === 'uptime_seconds' && $value < 0) ||
        (in_array($metric, ['cpu_percent','memory_percent'], true) && ($value < 0 || $value > 100))
    ) {
        throw new RuntimeException('Unknown reading.');
    }
    echo sprintf('%.3F', (float) $value), "\n";
} catch (Throwable $e) {
    // A failed poll must leave a gap rather than create a false zero or recovery.
    echo "U\n";
}
