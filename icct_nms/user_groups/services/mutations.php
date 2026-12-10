<?php
/**
 * Validated writes to Cacti's existing group tables.
 * The controller checks User Administration and CSRF before entering this service.
 */
function icct_groups_execute(string $sql, array $parameters = []): void
{
    if (!db_execute_prepared($sql, $parameters)) {
        throw new RuntimeException('Cacti could not save the user group.');
    }
}

function icct_groups_selection($value): array
{
    if (!is_array($value)) {
        throw new InvalidArgumentException('Invalid selection.');
    }
    $ids = [];
    foreach ($value as $id) {
        if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1) {
            throw new InvalidArgumentException('Invalid selected identifier.');
        }
        $ids[] = (int) $id;
    }
    return array_values(array_unique($ids));
}

/** Preserve fields that are hidden by core configuration or supplied by another plugin. */
function icct_groups_validate_fields(array $fields, array $input): array
{
    $values = [];
    foreach ($fields as $name => $field) {
        $method = $field['method'] ?? '';
        if (array_key_exists($name, $input) && !is_scalar($input[$name])) {
            throw new InvalidArgumentException('Invalid value for ' . $name . '.');
        }
        if ($method === 'checkbox') {
            $values[$name] = !empty($input[$name]) ? 'on' : '';
        } elseif (array_key_exists($name, $input)) {
            $definition = $field;
            if ($method === 'drop_language') {
                $definition['method'] = 'drop_array';
            }
            $values[$name] = icct_backend_core_field_value($name, $definition, $input[$name]);
        }
    }
    return $values;
}

/** Reset removed members before deleting membership, otherwise core cannot find them. */
function icct_groups_reset_members(int $id): void
{
    foreach (icct_groups_ids('user_auth_group_members', $id, 'user_id') as $user) {
        reset_user_perms($user);
    }
}

function icct_groups_save_general(int $id, array $input): int
{
    $values = icct_groups_validate_fields(icct_groups_general_fields(), $input);
    $name = trim($values['name'] ?? '');
    if ($name === '' || !preg_match('/^[A-Za-z0-9._\\\\@ -]+$/D', $name)) {
        throw new InvalidArgumentException(
            'Enter a group name using letters, numbers, spaces, . _ @ - or backslash.',
        );
    }
    if (
        db_fetch_cell_prepared('SELECT id FROM user_auth_group WHERE name = ? AND id <> ?', [
            $name,
            $id,
        ])
    ) {
        throw new InvalidArgumentException('A user group with this name already exists.');
    }
    $values['name'] = $name;
    $values['id'] = $id;
    if (!$id) {
        // Native Cacti starts new groups with default allow policies and no members.
        $values += [
            'policy_graphs' => 1,
            'policy_hosts' => 1,
            'policy_graph_templates' => 1,
            'policy_trees' => 1,
        ];
    }
    $values = api_plugin_hook_function('user_group_admin_setup_sql_save', $values);
    $saved = (int) sql_save($values, 'user_auth_group');
    if (!$saved) {
        throw new RuntimeException('Cacti could not save this group.');
    }
    return $saved;
}

function icct_groups_save_step(int $id, string $step, array $input): int
{
    if ($step === 'general') {
        return icct_groups_save_general($id, $input);
    }
    $group = icct_groups_get($id);
    if (!$id) {
        throw new InvalidArgumentException('Create the group before configuring other steps.');
    }
    $action = $input['operation'] ?? '';
    if ($step === 'members') {
        if (!in_array($action, ['add', 'remove'], true)) {
            throw new InvalidArgumentException('Choose a membership action.');
        }
        foreach (icct_groups_selection($input['selected'] ?? []) as $user) {
            if (!db_fetch_cell_prepared('SELECT id FROM user_auth WHERE id = ?', [$user])) {
                throw new InvalidArgumentException('A selected user no longer exists.');
            }
            reset_user_perms($user);
            if ($action === 'add') {
                icct_groups_execute(
                    'REPLACE INTO user_auth_group_members (group_id, user_id) VALUES (?, ?)',
                    [$id, $user],
                );
            } else {
                icct_groups_execute(
                    'DELETE FROM user_auth_group_members WHERE group_id = ? AND user_id = ?',
                    [$id, $user],
                );
            }
        }
    } elseif ($step === 'realms') {
        $catalog = [];
        foreach (icct_groups_realms() as $realms) {
            $catalog += $realms;
        }
        $selected = icct_groups_selection($input['realms'] ?? []);
        if (array_diff($selected, array_keys($catalog))) {
            throw new InvalidArgumentException('Unknown permission selected.');
        }
        // Only replace known realms. Disabled/uninstalled extension data is retained.
        foreach ($catalog as $realm => $label) {
            icct_groups_execute(
                'DELETE FROM user_auth_group_realm WHERE group_id = ? AND realm_id = ?',
                [$id, $realm],
            );
            if (in_array((int) $realm, $selected, true)) {
                icct_groups_execute(
                    'INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (?, ?)',
                    [$id, $realm],
                );
            }
        }
    } elseif ($step === 'settings') {
        foreach (icct_groups_settings_fields() as $fields) {
            foreach (icct_groups_validate_fields($fields, $input) as $name => $value) {
                icct_groups_execute(
                    'REPLACE INTO settings_user_group (group_id, name, value) VALUES (?, ?, ?)',
                    [$id, $name, $value],
                );
            }
        }
    } else {
        $definition = icct_groups_objects()[$step] ?? null;
        if (!$definition) {
            throw new InvalidArgumentException('Unknown permission step.');
        }
        if ($action === 'policy') {
            $policy = $input['policy'] ?? '';
            if (!in_array((string) $policy, ['1', '2'], true)) {
                throw new InvalidArgumentException('Choose Allow or Deny.');
            }
            icct_groups_execute(
                'UPDATE user_auth_group SET ' . $definition['policy'] . ' = ? WHERE id = ?',
                [$policy, $id],
            );
        } else {
            if (!in_array($action, ['grant', 'revoke', 'default'], true)) {
                throw new InvalidArgumentException('Choose a permission action.');
            }
            foreach (icct_groups_selection($input['selected'] ?? []) as $item) {
                if (
                    !db_fetch_cell_prepared(
                        'SELECT id FROM ' . $definition['table'] . ' WHERE id = ?',
                        [$item],
                    )
                ) {
                    throw new InvalidArgumentException('A selected item no longer exists.');
                }
                icct_groups_execute(
                    'DELETE FROM user_auth_group_perms WHERE group_id = ? AND type = ? AND item_id = ?',
                    [$id, $definition['type'], $item],
                );
                $exception =
                    ($action === 'grant' && (int) $group[$definition['policy']] === 2) ||
                    ($action === 'revoke' && (int) $group[$definition['policy']] === 1);
                if ($exception) {
                    icct_groups_execute(
                        'INSERT INTO user_auth_group_perms (group_id, type, item_id) VALUES (?, ?, ?)',
                        [$id, $definition['type'], $item],
                    );
                }
            }
        }
    }
    return $id;
}

/** Copy permissions/settings, but never silently add users to a copied group. */
function icct_groups_copy(int $id, string $prefix): int
{
    $group = icct_groups_get($id);
    $prefix = trim($prefix) ?: 'New Group';
    if (
        mb_strlen($prefix) > icct_groups_name_limit() - 2 ||
        !preg_match('/^[A-Za-z0-9._\\\\@ -]+$/D', $prefix)
    ) {
        throw new InvalidArgumentException(
            'The copy name prefix must fit the installed group name limit.',
        );
    }
    $number = 1;
    do {
        $suffix = ' ' . $number++;
        $name = mb_substr($prefix, 0, icct_groups_name_limit() - strlen($suffix)) . $suffix;
    } while (db_fetch_cell_prepared('SELECT id FROM user_auth_group WHERE name = ?', [$name]));
    $group['id'] = 0;
    $group['name'] = $name;
    $copy = (int) sql_save($group, 'user_auth_group');
    if (!$copy) {
        throw new RuntimeException('Could not copy the group.');
    }
    foreach (
        [
            'user_auth_group_realm' => 'realm_id',
            'user_auth_group_perms' => 'item_id, type',
            'settings_user_group' => 'name, value',
        ]
        as $table => $columns
    ) {
        icct_groups_execute(
            "INSERT INTO $table (group_id, $columns) SELECT ?, $columns FROM $table WHERE group_id = ?",
            [$copy, $id],
        );
    }
    return $copy;
}

function icct_groups_bulk(array $input): void
{
    $ids = icct_groups_selection($input['selected'] ?? []);
    if (!$ids) {
        throw new InvalidArgumentException('Select at least one group.');
    }
    $operation = $input['operation'] ?? '';
    if (!in_array($operation, ['enable', 'disable', 'delete', 'copy'], true)) {
        throw new InvalidArgumentException('Choose a group action.');
    }
    foreach ($ids as $id) {
        icct_groups_get($id);
        if ($operation === 'copy') {
            icct_groups_copy($id, (string) ($input['prefix'] ?? 'New Group'));
        } elseif ($operation === 'delete') {
            icct_groups_reset_members($id);
            foreach (
                [
                    'user_auth_group_members',
                    'user_auth_group_realm',
                    'user_auth_group_perms',
                    'settings_user_group',
                ]
                as $table
            ) {
                icct_groups_execute("DELETE FROM $table WHERE group_id = ?", [$id]);
            }
            icct_groups_execute('DELETE FROM user_auth_group WHERE id = ?', [$id]);
        } else {
            icct_groups_execute('UPDATE user_auth_group SET enabled = ? WHERE id = ?', [
                $operation === 'enable' ? 'on' : '',
                $id,
            ]);
            reset_group_perms($id);
        }
    }
}

/** Transaction and optimistic revision checks protect all multi-table operations. */
function icct_groups_mutate(int $id, string $step, array $input): int
{
    icct_groups_execute('START TRANSACTION');
    try {
        if ($id) {
            db_fetch_row_prepared('SELECT id FROM user_auth_group WHERE id = ? FOR UPDATE', [$id]);
            if (
                !is_string($input['revision'] ?? null) ||
                !hash_equals(icct_groups_revision($id), $input['revision'])
            ) {
                throw new InvalidArgumentException(
                    'This group changed since you opened it. Reload before saving.',
                );
            }
        }
        if ($step === 'list') {
            icct_groups_bulk($input);
        } else {
            $id = icct_groups_save_step($id, $step, $input);
            reset_group_perms($id);
        }
        icct_groups_execute('COMMIT');
        cacti_log(
            'User Groups updated by user ' .
                (int) ($_SESSION['sess_user_id'] ?? 0) .
                ': step=' .
                $step .
                ', group=' .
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
