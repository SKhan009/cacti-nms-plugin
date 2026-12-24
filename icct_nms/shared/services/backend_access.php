<?php
/** Gate core browser pages before their controllers execute; keep core authorization intact. */
function icct_nms_is_backend_page(string $script, string $root): bool
{
    $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
    $script = str_replace('\\', '/', $script);
    if (!str_starts_with($script, $root)) {
        return false;
    }
    $relative = substr($script, strlen($root));
    if (str_starts_with($relative, 'plugins/') || str_starts_with($relative, 'cli/')) {
        return false;
    }
    // Self-service and graph data keep their native account/object authorization.
    return !in_array($relative, [
        'auth_login.php', 'logout.php', 'auth_changepassword.php', 'auth_profile.php',
        'graph_image.php', 'graph_json.php', 'graph_xport.php', 'remote_agent.php',
    ], true) && str_ends_with($relative, '.php');
}

function icct_nms_backend_access_granted(int $userId): bool
{
    if ($userId < 1) {
        return false;
    }
    $realm = (int) db_fetch_cell("SELECT id + 100 FROM plugin_realms WHERE plugin='icct_nms' AND file='icct_backend_view.php'");
    // Explicit user lookup avoids stale session grants and permission-refresh AJAX markers.
    return $realm > 0 && is_realm_allowed($realm, $userId);
}

function icct_nms_backend_guard(): void
{
    global $config;
    if (PHP_SAPI === 'cli' || !icct_nms_is_backend_page($_SERVER['SCRIPT_FILENAME'] ?? '', $config['base_path'])) {
        return;
    }
    $userId = (int) ($_SESSION['sess_user_id'] ?? 0);
    if (icct_nms_backend_access_granted($userId)) {
        if (basename($_SERVER['SCRIPT_FILENAME']) === 'plugins.php' &&
            ($_GET['mode'] ?? '') === 'disable' && ($_GET['id'] ?? '') === 'icct_nms') {
            require_once __DIR__ . '/../../installation/services/activation.php';
            register_shutdown_function(static function (): void {
                if (!icct_nms_activation_enabled()) {
                    icct_nms_activation_clear();
                }
            });
        }
        return;
    }
    header('Cache-Control: no-store');
    if (!$userId && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        // Authenticate first; do not let remember-me/basic-auth establish a session after this gate.
        header('Location: ' . $config['url_path'] . 'plugins/icct_nms/login/controllers/login.php', true, 303);
        exit();
    }
    http_response_code(403);
    header('Content-Type: text/html; charset=UTF-8');
    $home = htmlspecialchars($config['url_path'] . 'plugins/icct_nms/dashboard/controllers/topology.php', ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Access denied</title><h1>Cacti Backend access denied</h1><p>Your account does not have View Cacti Backend permission.</p><p><a href="' . $home . '">Return to plugin dashboard</a></p></html>';
    exit();
}
