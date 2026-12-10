<?php
/** CLI only. Creates a disabled fixture account and removes it in finally. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}
set_exception_handler(function ($e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
});
chdir($argv[1] ?? '');
require 'include/cli_check.php';
require_once __DIR__ . '/../../shared/services/bootstrap.php';
icct_nms_backend();
require_once __DIR__ . '/../services/profile.php';
function profile_check($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}
$id = (int) sql_save(
    [
        'id' => 0,
        'username' => 'profileqa' . bin2hex(random_bytes(5)),
        'full_name' => 'Profile fixture',
        'enabled' => '',
        'realm' => 0,
        'graph_settings' => 'on',
        'show_tree' => 'on',
    ],
    'user_auth',
);
if (!$id) {
    throw new RuntimeException('Cannot create fixture');
}
try {
    db_execute_prepared('INSERT INTO user_auth_realm (realm_id,user_id) VALUES (20,?)', [$id]);
    $_SESSION['sess_user_id'] = $id;
    $account = icct_profile_account();
    $input = [
        'full_name' => 'Updated profile',
        'email_address' => 'profile@example.test',
        'revision' => icct_profile_revision($account),
        'id' => 1,
        'enabled' => 'on',
        'password' => 'ignored',
    ];
    $before = db_fetch_row_prepared('SELECT enabled,password FROM user_auth WHERE id=?', [$id]);
    foreach (icct_profile_fields() as $fields) {
        foreach ($fields as $name => $field) {
            $input[$name] = $field['default'] ?? '';
        };
    }
    icct_profile_save($input);
    profile_check(
        icct_profile_account()['full_name'] === 'Updated profile',
        'Save own profile with tampered target ID ignored',
    );
    profile_check(
        db_fetch_row_prepared('SELECT enabled,password FROM user_auth WHERE id=?', [$id]) ===
            $before,
        'Preserve account permissions and password',
    );
    profile_check(count(icct_users_settings($id)) > 0, 'Save personal display settings');
    try {
        icct_profile_save($input);
        throw new RuntimeException('Stale revision accepted');
    } catch (InvalidArgumentException $e) {
        profile_check(
            str_contains($e->getMessage(), 'another session'),
            'Reject stale profile update',
        );
    }
    $input['revision'] = icct_profile_revision(icct_profile_account());
    $input['email_address'] = 'invalid';
    try {
        icct_profile_save($input);
        throw new RuntimeException('Invalid email accepted');
    } catch (InvalidArgumentException $e) {
        profile_check(true, 'Reject invalid email');
    }
    db_execute_prepared("UPDATE user_auth SET graph_settings='' WHERE id=?", [$id]);
    profile_check(icct_profile_fields() === [], 'Respect custom settings permission');
    $settings = icct_users_settings($id);
    $input['email_address'] = 'profile@example.test';
    $input['revision'] = icct_profile_revision(icct_profile_account());
    $input['default_view_mode'] = 3;
    icct_profile_save($input);
    profile_check(icct_users_settings($id) === $settings, 'Ignore unauthorized settings changes');
} finally {
    db_execute_prepared('DELETE FROM settings_user WHERE user_id=?', [$id]);
    db_execute_prepared('DELETE FROM user_auth_realm WHERE user_id=?', [$id]);
    db_execute_prepared('DELETE FROM user_auth WHERE id=?', [$id]);
}
