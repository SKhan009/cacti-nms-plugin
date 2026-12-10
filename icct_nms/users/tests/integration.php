<?php
/** CLI-only integration checks; all writes are rolled back. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}
chdir($argv[1] ?? '');
require 'include/cli_check.php';
require_once __DIR__ . '/../../shared/services/bootstrap.php';
icct_nms_backend();
foreach (['shared', 'metadata', 'repository', 'mutations', 'view'] as $service) {
    require_once __DIR__ . '/../services/' . $service . '.php';
}
function user_test($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}
$_SESSION['sess_user_id'] = 0;
$failure = null;
db_execute('START TRANSACTION');
try {
    $name = 'ICCTqa' . bin2hex(random_bytes(4));
    $input = [
        'username' => $name,
        'full_name' => 'Rollback test',
        'realm' => 0,
        'login_opts' => 1,
        'password' => 'Qa!' . bin2hex(random_bytes(16)) . '9',
    ];
    $input['password_confirm'] = $input['password'];
    $id = icct_users_save_general(0, $input);
    user_test($id > 0 && icct_users_get($id)['enabled'] === '', 'Create disabled local user');
    user_test(
        compat_password_verify($input['password'], icct_users_get($id)['password']),
        'Password stored as a compatible hash',
    );
    db_execute_prepared("UPDATE user_auth SET locked = 'on', failed_attempts = 5 WHERE id = ?", [
        $id,
    ]);
    $listed = array_column(icct_users_rows('list', ['id' => 0]), null, 'id');
    user_test($listed[$id]['locked'] === 'on', 'List exposes locked account state');
    icct_users_bulk(['operation' => 'unlock', 'selected' => [$id]]);
    $unlocked = icct_users_get($id);
    user_test(
        $unlocked['locked'] === '' && (int) $unlocked['failed_attempts'] === 0,
        'Unlock clears lock and failed attempts',
    );
    user_test(
        $unlocked['enabled'] === '' &&
            compat_password_verify($input['password'], $unlocked['password']),
        'Unlock preserves disabled status and password',
    );
    $input['login_opts'] = 5;
    icct_users_save_general($id, $input);
    user_test((int) icct_users_get($id)['login_opts'] === 5, 'Save plugin dashboard login option');
    $input['login_opts'] = 1;
    $hash = icct_users_get($id)['password'];
    $input['password'] = $input['password_confirm'] = '';
    icct_users_save_general($id, $input);
    user_test(icct_users_get($id)['password'] === $hash, 'Blank password preserves current hash');
    try {
        icct_users_save_general(0, $input);
        throw new RuntimeException('Duplicate accepted');
    } catch (InvalidArgumentException $expected) {
        user_test(true, 'Reject duplicate login and realm');
    }
    try {
        icct_users_save_general(
            $id,
            array_replace($input, ['password' => 'wrong', 'password_confirm' => 'different']),
        );
        throw new RuntimeException('Mismatch accepted');
    } catch (InvalidArgumentException $expected) {
        user_test(true, 'Reject mismatched passwords');
    }
    $group = icct_groups_save_general(0, [
        'name' => substr($name, 0, 20),
        'login_opts' => 1,
        'show_tree' => 1,
        'show_list' => 1,
        'show_preview' => 1,
    ]);
    icct_users_save_step($id, 'members', ['operation' => 'add', 'selected' => [$group]]);
    user_test(
        in_array($group, icct_users_ids('user_auth_group_members', $id, 'group_id')),
        'Add group membership',
    );
    icct_users_save_step($id, 'members', ['operation' => 'remove', 'selected' => [$group]]);
    user_test(
        !in_array($group, icct_users_ids('user_auth_group_members', $id, 'group_id')),
        'Remove group membership',
    );
    icct_users_save_step($id, 'realms', ['realms' => [8]]);
    user_test(
        in_array(8, icct_users_ids('user_auth_realm', $id, 'realm_id')),
        'Save direct permissions',
    );
    foreach (icct_users_objects() as $step => $object) {
        $item = (int) db_fetch_cell('SELECT id FROM ' . $object['table'] . ' LIMIT 1');
        if (!$item) {
            continue;
        }
        foreach ([1, 2] as $policy) {
            icct_users_save_step($id, $step, ['operation' => 'policy', 'policy' => $policy]);
            foreach (['grant', 'revoke', 'default'] as $operation) {
                icct_users_save_step($id, $step, [
                    'operation' => $operation,
                    'selected' => [$item],
                ]);
                $found = (bool) db_fetch_cell_prepared(
                    'SELECT item_id FROM user_auth_perms WHERE user_id=? AND type=? AND item_id=?',
                    [$id, $object['type'], $item],
                );
                user_test(
                    $found ===
                        (($operation === 'grant' && $policy === 2) ||
                            ($operation === 'revoke' && $policy === 1)),
                    "$step policy $policy $operation semantics",
                );
            }
        }
    }
    icct_users_save_step($id, 'settings', ['show_graph_title' => 'on']);
    foreach (array_merge(['list'], array_keys(icct_users_steps())) as $step) {
        $view = icct_users_view($id, $step, []);
        user_test(isset($view['table']['count']), "$step view renders");
        if ($step === 'general') {
            user_test(
                isset($view['fields']['User Details']['password_confirm']),
                'All account fields available',
            );
        }
    }
    $copy = user_copy($name, $name . 'copy', 0, 0, false);
    user_test(
        $copy > 0 && icct_users_get($copy)['password'] !== $hash,
        'Native copy does not reuse password',
    );
    icct_users_bulk(['operation' => 'delete', 'selected' => [$copy]]);
    user_test(
        !db_fetch_cell_prepared('SELECT id FROM user_auth WHERE id=?', [$copy]),
        'Delete copied account',
    );
    $newName = $name . 'native';
    icct_users_bulk([
        'operation' => 'copy',
        'selected' => [$id],
        'prefix' => $newName,
        'new_realm' => 0,
    ]);
    $copyId = (int) db_fetch_cell_prepared(
        'SELECT id FROM user_auth WHERE username=? AND realm=0',
        [$newName],
    );
    user_test($copyId > 0, 'Copy action creates a separate account');
    icct_users_bulk(['operation' => 'batch_copy', 'selected' => [$copyId], 'template_user' => $id]);
    user_test(
        in_array(8, icct_users_ids('user_auth_realm', $copyId, 'realm_id')),
        'Copy permissions action retains native realm IDs',
    );
    user_test(
        count(icct_users_rows('list', ['id' => 0], ['realm_filter' => 0])) >= 1,
        'Realm filter includes local users',
    );
    user_test(
        icct_users_login_matches('N/A', 'never') && !icct_users_login_matches('N/A', 'week'),
        'Last-login filter handles never logged in',
    );
    $_SESSION['sess_user_id'] = $id;
    try {
        icct_users_bulk(['operation' => 'disable', 'selected' => [$id]]);
        throw new RuntimeException('Self disable accepted');
    } catch (InvalidArgumentException $expected) {
        user_test(true, 'Protect current account');
    }
} catch (Throwable $error) {
    $failure = $error;
} finally {
    db_execute('ROLLBACK');
}
if ($failure) {
    fwrite(STDERR, $failure->getMessage() . "\n" . $failure->getTraceAsString() . "\n");
    exit(1);
}
echo "PASS all writes rolled back\n";
