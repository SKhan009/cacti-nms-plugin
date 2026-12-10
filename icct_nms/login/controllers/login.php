<?php
/** Main entry point; native Cacti owns authentication, cookies and password transitions. */
header_register_callback(static function () {
    global $config;
    foreach (headers_list() as $header) {
        if (preg_match('/^Location: (auth_login|index|graph_view)\.php(.*)$/i', $header, $match)) {
            $path =
                $match[1] === 'auth_login'
                    ? 'plugins/icct_nms/login/controllers/login.php'
                    : $match[1] . '.php';
            header('Location: ' . $config['url_path'] . $path . $match[2]);
        }
    }
});
require dirname(__DIR__, 2) . '/shared/services/auth.php';
// Already signed in (including remembered sessions): honor the native login policy.
$loginUser = db_fetch_row_prepared('SELECT login_opts FROM user_auth WHERE id=?', [
    (int) $_SESSION['sess_user_id'],
]);
$loginGroup = db_fetch_cell_prepared(
    "SELECT MAX(g.login_opts) FROM user_auth_group g INNER JOIN user_auth_group_members m ON g.id=m.group_id WHERE m.user_id=? AND g.enabled='on' AND g.login_opts<>4",
    [(int) $_SESSION['sess_user_id']],
);
$loginOption = $loginGroup ?: $loginUser['login_opts'] ?? 5;
// A login URL is not a usable landing page for the browser-referrer option.
auth_login_redirect((int) $loginOption === 1 ? 5 : $loginOption);
exit();
