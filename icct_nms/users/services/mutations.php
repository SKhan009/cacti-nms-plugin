<?php
function icct_users_save_step(int $id, string $step, array $input): int
{
    if ($step === 'general') {
        return icct_users_save_general($id, $input);
    }
    $group = icct_users_get($id);
    if (!$id) {
        throw new InvalidArgumentException('Create the user before configuring other steps.');
    }
    $action = $input['operation'] ?? '';
    if ($step === 'members') {
        if (!in_array($action, ['add', 'remove'], true)) {
            throw new InvalidArgumentException('Choose a membership action.');
        }
        foreach (icct_users_selection($input['selected'] ?? []) as $memberGroup) {
            if (
                !db_fetch_cell_prepared('SELECT id FROM user_auth_group WHERE id = ?', [
                    $memberGroup,
                ])
            ) {
                throw new InvalidArgumentException('A selected group no longer exists.');
            }
            if ($action === 'add') {
                icct_users_execute(
                    'REPLACE INTO user_auth_group_members (user_id, group_id) VALUES (?, ?)',
                    [$id, $memberGroup],
                );
            } else {
                icct_users_execute(
                    'DELETE FROM user_auth_group_members WHERE user_id = ? AND group_id = ?',
                    [$id, $memberGroup],
                );
            }
        }
    } elseif ($step === 'realms') {
        $catalog = [];
        foreach (icct_users_realms() as $realms) {
            $catalog += $realms;
        }
        $selected = icct_users_selection($input['realms'] ?? []);
        if (array_diff($selected, array_keys($catalog))) {
            throw new InvalidArgumentException('Unknown permission selected.');
        }
        // Only replace known realms. Disabled/uninstalled extension data is retained.
        foreach ($catalog as $realm => $label) {
            icct_users_execute('DELETE FROM user_auth_realm WHERE user_id = ? AND realm_id = ?', [
                $id,
                $realm,
            ]);
            if (in_array((int) $realm, $selected, true)) {
                icct_users_execute(
                    'INSERT INTO user_auth_realm (user_id, realm_id) VALUES (?, ?)',
                    [$id, $realm],
                );
            }
        }
    } elseif ($step === 'settings') {
        foreach (icct_users_settings_fields() as $fields) {
            foreach (icct_users_validate_fields($fields, $input) as $name => $value) {
                icct_users_execute(
                    'REPLACE INTO settings_user (user_id, name, value) VALUES (?, ?, ?)',
                    [$id, $name, $value],
                );
            }
        }
    } else {
        $definition = icct_users_objects()[$step] ?? null;
        if (!$definition) {
            throw new InvalidArgumentException('Unknown permission step.');
        }
        if ($action === 'policy') {
            $policy = $input['policy'] ?? '';
            if (!in_array((string) $policy, ['1', '2'], true)) {
                throw new InvalidArgumentException('Choose Allow or Deny.');
            }
            icct_users_execute(
                'UPDATE user_auth SET ' . $definition['policy'] . ' = ? WHERE id = ?',
                [$policy, $id],
            );
        } else {
            if (!in_array($action, ['grant', 'revoke', 'default'], true)) {
                throw new InvalidArgumentException('Choose a permission action.');
            }
            foreach (icct_users_selection($input['selected'] ?? []) as $item) {
                if (
                    !db_fetch_cell_prepared(
                        'SELECT id FROM ' . $definition['table'] . ' WHERE id = ?',
                        [$item],
                    )
                ) {
                    throw new InvalidArgumentException('A selected item no longer exists.');
                }
                icct_users_execute(
                    'DELETE FROM user_auth_perms WHERE user_id = ? AND type = ? AND item_id = ?',
                    [$id, $definition['type'], $item],
                );
                $exception =
                    ($action === 'grant' && (int) $group[$definition['policy']] === 2) ||
                    ($action === 'revoke' && (int) $group[$definition['policy']] === 1);
                if ($exception) {
                    icct_users_execute(
                        'INSERT INTO user_auth_perms (user_id, type, item_id) VALUES (?, ?, ?)',
                        [$id, $definition['type'], $item],
                    );
                }
            }
        }
    }
    return $id;
}

function icct_users_save_general(int $id, array $input): int
{
    $fields = icct_users_general_fields();
    unset($fields['password'], $fields['password_confirm']);
    $values = icct_users_validate_fields($fields, $input);
    $name = trim($values['username'] ?? '');
    if ($name === '' || !preg_match('/^[A-Za-z0-9._\\\\@ -]+$/D', $name)) {
        throw new InvalidArgumentException(
            'Enter a valid login name using letters, numbers, spaces, . _ @ - or backslash.',
        );
    }
    $values['username'] = $name;
    $realm = (int) ($values['realm'] ?? 0);
    if (
        db_fetch_cell_prepared(
            'SELECT id FROM user_auth WHERE username = ? AND realm = ? AND id <> ?',
            [$name, $realm, $id],
        )
    ) {
        throw new InvalidArgumentException('A user with this login name and realm already exists.');
    }
    if (
        !empty($values['email_address']) &&
        !filter_var($values['email_address'], FILTER_VALIDATE_EMAIL)
    ) {
        throw new InvalidArgumentException('Enter a valid email address.');
    }
    $old = $id ? icct_users_get($id) : [];
    foreach (['password', 'password_confirm'] as $key) {
        if (!is_string($input[$key] ?? '')) {
            throw new InvalidArgumentException('Invalid password.');
        }
    }
    $password = $input['password'] ?? '';
    if (strlen($password) > 255) {
        throw new InvalidArgumentException('Password must be at most 255 characters.');
    }
    if ($password !== ($input['password_confirm'] ?? '')) {
        throw new InvalidArgumentException('Passwords do not match.');
    }
    if (!$id && $realm === 0 && $password === '') {
        throw new InvalidArgumentException('Enter a password for the new local account.');
    }
    if ($password !== '') {
        if ($realm !== 0) {
            throw new InvalidArgumentException(
                'Passwords for external accounts are managed by their authentication provider.',
            );
        }
        $check = secpass_check_pass($password);
        if ($check !== 'ok') {
            throw new InvalidArgumentException(strip_tags($check));
        }
        $values['password'] = compat_password_hash($password, PASSWORD_DEFAULT);
    } elseif (!$id) {
        $values['password'] = compat_password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
    }
    if (!empty($values['must_change_password']) && empty($values['password_change'])) {
        throw new InvalidArgumentException(
            'Allow password changes before requiring a password change at next login.',
        );
    }
    if ($id && $id === (int) read_config_option('admin_user')) {
        $values['enabled'] = 'on';
    } elseif ($id && is_template_account($id)) {
        $values['enabled'] = '';
        $values['realm'] = 0;
    }
    if (
        $id &&
        $id === (int) ($_SESSION['sess_user_id'] ?? 0) &&
        (empty($values['enabled']) || !empty($values['locked']) || $realm !== (int) $old['realm'])
    ) {
        throw new InvalidArgumentException(
            'You cannot disable, lock, or change the realm of your current login account.',
        );
    }
    if (empty($values['locked'])) {
        $values['failed_attempts'] = 0;
    }
    $values['id'] = $id;
    if (!$id) {
        $values += [
            'policy_graphs' => 1,
            'policy_hosts' => 1,
            'policy_graph_templates' => 1,
            'policy_trees' => 1,
        ];
    }
    $values = api_plugin_hook_function('user_admin_setup_sql_save', $values);
    $saved = (int) sql_save($values, 'user_auth');
    if (!$saved) {
        throw new RuntimeException('Cacti could not save this user.');
    }
    if (
        $id &&
        ($password !== '' ||
            !empty($values['must_change_password']) ||
            empty($values['enabled']) ||
            !empty($values['locked']) ||
            $realm !== (int) $old['realm'])
    ) {
        icct_users_execute('DELETE FROM user_auth_cache WHERE user_id = ?', [$id]);
        icct_users_execute('DELETE FROM sessions WHERE user_id = ?', [$id]);
    }
    return $saved;
}

function icct_users_bulk(array $input): void
{
    $ids = icct_users_selection($input['selected'] ?? []);
    $operation = $input['operation'] ?? '';
    if (
        !$ids ||
        !in_array($operation, ['enable', 'disable', 'unlock', 'delete', 'copy', 'batch_copy'], true)
    ) {
        throw new InvalidArgumentException('Choose a user and an action.');
    }
    foreach ($ids as $id) {
        $user = icct_users_get($id);
        if (
            in_array($operation, ['delete', 'disable', 'batch_copy'], true) &&
            ($id === (int) ($_SESSION['sess_user_id'] ?? 0) ||
                $id === (int) read_config_option('admin_user'))
        ) {
            throw new InvalidArgumentException(
                'This action is not allowed on the current login or administrator account.',
            );
        }
        if (
            in_array($operation, ['delete', 'enable', 'batch_copy'], true) &&
            (is_template_account($id) || $id === (int) get_guest_account())
        ) {
            throw new InvalidArgumentException(
                'This action is not allowed on a guest or template account.',
            );
        }
        if ($operation === 'copy') {
            $name = trim((string) ($input['prefix'] ?? ''));
            if (
                $name === '' ||
                strlen($name) > 255 ||
                !preg_match('/^[A-Za-z0-9._\\\\@ -]+$/D', $name)
            ) {
                throw new InvalidArgumentException('Enter a valid new user name.');
            }
            $realm = filter_var($input['new_realm'] ?? $user['realm'], FILTER_VALIDATE_INT);
            if ($realm === false || !array_key_exists($realm, get_auth_realms())) {
                throw new InvalidArgumentException('Choose a valid authentication realm.');
            }
            if (
                db_fetch_cell_prepared(
                    'SELECT id FROM user_auth WHERE username = ? AND realm = ?',
                    [$name, $realm],
                )
            ) {
                throw new InvalidArgumentException('That user name and realm already exist.');
            }
            if (
                !user_copy($user['username'], $name, $user['realm'], $realm, false, [
                    'full_name' => (string) ($input['new_fullname'] ?? ''),
                ])
            ) {
                throw new RuntimeException('Cacti could not copy this user.');
            }
        } elseif ($operation === 'batch_copy') {
            $source = icct_users_get((int) ($input['template_user'] ?? 0));
            if (empty($source['id']) || (int) $source['id'] === $id) {
                throw new InvalidArgumentException('Choose a different template user.');
            }
            if (
                !user_copy(
                    $source['username'],
                    $user['username'],
                    $source['realm'],
                    $user['realm'],
                    true,
                )
            ) {
                throw new RuntimeException('Cacti could not copy user permissions.');
            }
        } elseif ($operation === 'delete') {
            user_remove($id);
            if (db_fetch_cell_prepared('SELECT id FROM user_auth WHERE id = ?', [$id])) {
                throw new RuntimeException('Cacti did not delete this user.');
            }
        } elseif ($operation === 'unlock') {
            // Match Cacti's account editor: unlocking also clears failed login attempts.
            icct_users_execute(
                "UPDATE user_auth SET locked = '', failed_attempts = 0 WHERE id = ?",
                [$id],
            );
        } elseif ($operation === 'enable') {
            user_enable($id);
        } else {
            user_disable($id);
        }
    }
}

function icct_users_mutate(int $id, string $step, array $input): int
{
    icct_users_execute('START TRANSACTION');
    try {
        if ($id) {
            db_fetch_row_prepared('SELECT id FROM user_auth WHERE id = ? FOR UPDATE', [$id]);
            if (
                !is_string($input['revision'] ?? null) ||
                !hash_equals(icct_users_revision($id), $input['revision'])
            ) {
                throw new InvalidArgumentException(
                    'This user changed since you opened it. Reload before saving.',
                );
            }
        }
        if ($step === 'list') {
            icct_users_bulk($input);
        } else {
            $id = icct_users_save_step($id, $step, $input);
            reset_user_perms($id);
            if ($id === (int) ($_SESSION['sess_user_id'] ?? 0)) {
                unset($_SESSION['sess_user_config_array']);
            }
        }
        icct_users_execute('COMMIT');
        cacti_log(
            'Users updated by user ' .
                (int) ($_SESSION['sess_user_id'] ?? 0) .
                ': step=' .
                $step .
                ', user=' .
                $id,
            false,
            'ICCT NMS',
        );
        return $id;
    } catch (Throwable $error) {
        db_execute('ROLLBACK');
        throw $error;
    }
}
