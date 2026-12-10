<?php
/** Adapt Cacti's AJAX-only permission refresh responses for full-document plugin pages. */
function icct_nms_auth_response(string $output): string
{
    global $config;
    $refresh = '<span style="display:none;">cactiRedirect</span>';
    $suspended = '<span style="display:none;">cactiLoginSuspend</span>';
    if (trim($output) !== $refresh && trim($output) !== $suspended) {
        return $output;
    }
    $base = $config['url_path'];
    $destination = $_SERVER['REQUEST_URI'] ?? '';
    if (trim($output) === $suspended || !str_starts_with($destination, $base . 'plugins/icct_nms/') || preg_match('/[\\\\\x00-\x20]/', $destination)) {
        $destination = $base . 'plugins/icct_nms/login/controllers/login.php';
    }
    // Cacti has already invalidated its caches and updated the permission key.
    // Re-enter its authorization checks with GET, never replay a stale POST.
    header('Location: ' . $destination, true, 303);
    return '';
}
ob_start('icct_nms_auth_response');
require dirname(__DIR__, 4) . '/include/auth.php';
ob_end_flush();

require_once __DIR__ . '/permissions.php';
icct_nms_enforce_section();
