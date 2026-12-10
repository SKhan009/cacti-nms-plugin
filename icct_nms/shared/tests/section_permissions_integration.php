<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}
set_exception_handler(static function (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
});
chdir($argv[1] ?? '');
require 'include/cli_check.php';
require_once __DIR__ . '/../services/bootstrap.php';
icct_nms_backend();
require_once __DIR__ . '/../services/permissions.php';
require_once __DIR__ . '/../services/backend_access.php';
require_once __DIR__ . '/../../users/services/shared.php';
foreach (['metadata', 'repository', 'mutations', 'view'] as $service) {
    require_once __DIR__ . '/../../users/services/' . $service . '.php';
}
function permission_check($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}
$_SESSION['sess_user_id'] = 0;
$ids = icct_nms_permission_ids();
permission_check(
    count($ids) === count(icct_nms_permission_sections()),
    'Every section has registered permissions',
);
$catalog = icct_groups_realms();
foreach (icct_nms_permission_sections() as $section => $label) {
    permission_check(
        isset(
            $catalog['ICCT NMS — ' . $label][$ids[$section]['view']],
            $catalog['ICCT NMS — ' . $label][$ids[$section]['edit']],
        ),
        "$label appears in shared user/group catalog",
    );
}
db_execute('START TRANSACTION');
try {
    $name = 'PermQa' . bin2hex(random_bytes(4));
    $password = 'Qa!' . bin2hex(random_bytes(16)) . '9';
    $user = icct_users_save_general(0, [
        'username' => $name,
        'realm' => 0,
        'login_opts' => 1,
        'password' => $password,
        'password_confirm' => $password,
    ]);
    $group = icct_groups_save_general(0, [
        'name' => $name,
        'enabled' => 'on',
        'login_opts' => 4,
        'show_tree' => 1,
        'show_list' => 1,
        'show_preview' => 1,
    ]);
    $view = $ids['devices']['view'];
    $edit = $ids['devices']['edit'];
    icct_users_save_step($user, 'realms', ['realms' => [$view]]);
    permission_check(
        is_realm_allowed($view, $user) && !is_realm_allowed($edit, $user),
        'Native direct View grant does not grant Edit',
    );
    icct_groups_save_step($group, 'realms', ['realms' => [$edit]]);
    icct_users_save_step($user, 'members', ['operation' => 'add', 'selected' => [$group]]);
    permission_check(is_realm_allowed($edit, $user), 'Native enabled group grants Edit');
    db_execute_prepared('UPDATE user_auth_group SET enabled=? WHERE id=?', ['', $group]);
    permission_check(!is_realm_allowed($edit, $user), 'Disabled groups do not grant Edit');
    permission_check(is_realm_allowed($view, $user), 'Direct View survives disabled group');
    $backend = (int) db_fetch_cell("SELECT id + 100 FROM plugin_realms WHERE plugin='icct_nms' AND file='icct_backend_view.php'");
    permission_check(isset($catalog['Plugin Permissions'][$backend]), 'Backend visibility appears in shared user/group catalog');
    icct_users_save_step($user, 'realms', ['realms' => [$backend]]);
    permission_check(icct_nms_backend_access_granted($user), 'User backend access grant persists');
    icct_users_save_step($user, 'realms', ['realms' => []]);
    permission_check(!icct_nms_backend_access_granted($user), 'Direct backend requests denied after grant removed');
    icct_groups_save_step($group, 'realms', ['realms' => [$backend]]);
    db_execute_prepared('UPDATE user_auth_group SET enabled=? WHERE id=?', ['on', $group]);
    permission_check(icct_nms_backend_access_granted($user), 'Enabled group grants backend access');
    db_execute_prepared('UPDATE user_auth_group SET enabled=? WHERE id=?', ['', $group]);
    permission_check(!icct_nms_backend_access_granted($user), 'Disabled group cannot grant backend access');
} finally {
    db_execute('ROLLBACK');
}
echo "PASS all test account changes rolled back\n";
