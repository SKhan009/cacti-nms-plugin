<?php

/**
 * Shared request helpers and strict integration boundary to the plugin-owned services and Cacti core.
 */

/**
 * Require enabled services and the existing schema; page requests never repair storage.
 */
function icct_nms_backend($lifecycle = false)
{
    global $config;
    if (!$lifecycle && !api_plugin_is_enabled('icct_nms')) {
        throw new RuntimeException('ICCT NMS is disabled. Enable it through Plugin Management.');
    }
    require_once __DIR__ . '/backend.php';
    if (!icct_backend_database_ready()) {
        throw new RuntimeException(
            'Upgrade ICCT NMS through Cacti Plugin Management. Its own schema is not ready.',
        );
    }
}

/**
 * Aim for a start-to-start interval, including the work already done.
 * Services can set ICCT_NMS_WORKER_SECONDS independently in their environment.
 */
function icct_nms_worker_wait(int $started): void
{
    $seconds = filter_var(getenv('ICCT_NMS_WORKER_SECONDS'), FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 3600, 'default' => 5]]);
    $remaining = $seconds * 1000000000 - (hrtime(true) - $started);
    if ($remaining > 0) {
        time_nanosleep(intdiv($remaining, 1000000000), $remaining % 1000000000);
    }
}

/**
 * Escape dynamic values for HTML text and quoted attributes.
 */
function icct_nms_h($value)
{
    return html_escape((string) $value);
}

/** Format a stored timestamp for the operator in IST. Storage and filter values stay unchanged. */
function icct_nms_display_time($value)
{
    if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
        return '—';
    }
    try {
        $timezone = new DateTimeZone('Asia/Kolkata');
        $date = is_int($value) || (is_string($value) && ctype_digit($value))
            ? new DateTimeImmutable('@' . $value)
            : new DateTimeImmutable((string) $value, $timezone);
        return $date->setTimezone($timezone)->format('d-m-Y H:i:s');
    } catch (Throwable $error) {
        return '—';
    }
}

/** Render date and time on separate lines inside a table or record cell. */
function icct_nms_time_cell($value)
{
    $formatted = icct_nms_display_time($value);
    if ($formatted === '—') {
        return '—';
    }
    [$day, $time] = explode(' ', $formatted, 2);
    return '<span class="nms-time-date">' . icct_nms_h($day) .
        '</span><br><span class="nms-time-clock">' . icct_nms_h($time) . '</span>';
}

/**
 * Validate a device identifier against the native supported integer range.
 */
function icct_nms_id($value)
{
    return icct_backend_topology_integer($value, 0, 16777215, 'Device ID');
}

/**
 * Require POST, native management permission and a valid Cacti CSRF token.
 */
function icct_nms_post()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new RuntimeException('POST is required.');
    }
    icct_backend_require_management(3);
    if (!csrf_check_tokens($_POST['__csrf_magic'] ?? '')) {
        throw new RuntimeException('Invalid request token. Reload this page.');
    }
}

/**
 * Render the native CSRF token for an authenticated save form.
 */
function icct_nms_token()
{
    print '<input type="hidden" name="__csrf_magic" value="' . icct_nms_h(csrf_get_tokens()) . '">';
}

/**
 * Redirect after a successful write so refresh does not repeat the POST.
 */
function icct_nms_redirect($url)
{
    global $config;
    if (!preg_match('~^(?:[a-z][a-z0-9+.-]*:|/)~i', $url)) {
        $url = $config['url_path'] . 'plugins/icct_nms/' . $url;
    }
    header('Location: ' . $url, true, 303);
    exit();
}

/**
 * Stop rendering with an escaped backend error rather than substitute data.
 */
function icct_nms_failure(Throwable $error)
{
    http_response_code(503);
    print '<!doctype html><html lang="en"><meta charset="utf-8"><title>Device Mgmt unavailable</title><link rel="stylesheet" href="' .
        icct_nms_h($GLOBALS['config']['url_path'] . 'plugins/icct_nms/shared/css/inventory.css') .
        '"><body class="icct-inventory"><h1>Device Mgmt unavailable</h1><p>' .
        icct_nms_h($error->getMessage()) .
        '</p><p><a href="' .
        icct_nms_h($GLOBALS['config']['url_path'] . 'plugins.php') .
        '">Open Cacti Plugin Management</a></p></body></html>';
    exit();
}

/** Shared device status palette; text remains available alongside colour. */
function icct_nms_status_class($status)
{
    return $status === 'Up'
        ? 'online'
        : ($status === 'Down'
            ? 'offline'
            : ($status === 'Disabled'
                ? 'disabled'
                : 'other'));
}
