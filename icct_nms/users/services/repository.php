<?php
/** Cacti-backed reads. Templates receive prepared view data, never database handles. */
function icct_users_get(int $id): array
{
    if (!$id) {
        return ['id' => 0];
    }
    $group = db_fetch_row_prepared('SELECT *, username AS name FROM user_auth WHERE id = ?', [$id]);
    if (!$group) {
        throw new InvalidArgumentException('This user no longer exists.');
    }
    return $group;
}

function icct_users_ids(string $table, int $id, string $column): array
{
    // Callers supply only fixed identifiers from this module.
    return array_map(
        'intval',
        array_column(
            db_fetch_assoc_prepared("SELECT $column FROM $table WHERE user_id = ?", [$id]),
            $column,
        ),
    );
}

function icct_users_settings(int $id): array
{
    return array_column(
        db_fetch_assoc_prepared('SELECT name, value FROM settings_user WHERE user_id = ?', [$id]),
        'value',
        'name',
    );
}

/** Include every persisted component in the revision to prevent stale form overwrites. */
function icct_users_revision(int $id): string
{
    if (!$id) {
        return 'new';
    }
    $data = [icct_users_get($id)];
    foreach (
        [
            'user_auth_group_members' => 'group_id',
            'user_auth_realm' => 'realm_id',
            'user_auth_perms' => 'type, item_id',
            'settings_user' => 'name',
        ]
        as $table => $order
    ) {
        $data[] = db_fetch_assoc_prepared(
            "SELECT * FROM $table WHERE user_id = ? ORDER BY $order",
            [$id],
        );
    }
    return hash('sha256', json_encode($data));
}

function icct_users_rows(string $step, array $group, array $input = []): array
{
    $id = (int) $group['id'];
    if ($step === 'list') {
        $rows = db_fetch_assoc('SELECT u.id, u.username AS name, u.full_name, u.enabled, u.locked,
            u.realm, u.policy_graphs, u.policy_hosts, u.policy_graph_templates, u.policy_trees,
            (SELECT MAX(time) FROM user_log l WHERE l.user_id = u.id) AS last_login
            FROM user_auth u');
        $realms = get_auth_realms();
        $membership = array_column(
            db_fetch_assoc_prepared(
                'SELECT user_id FROM user_auth_group_members WHERE group_id = ?',
                [(int) ($input['group_filter'] ?? 0)],
            ),
            'user_id',
        );
        return array_values(
            array_filter(
                array_map(static function ($row) use ($realms) {
                    $row['realm_id'] = $row['realm'];
                    $row['realm'] = $realms[$row['realm']] ?? 'Realm ' . $row['realm'];
                    $row['last_login'] = $row['last_login'] ?: 'N/A';
                    return $row;
                }, $rows),
                static function ($row) use ($input, $membership) {
                    $realm = (int) ($input['realm_filter'] ?? -1);
                    $login = (string) ($input['login_filter'] ?? 'all');
                    return ($realm < 0 || $realm === (int) $row['realm_id']) &&
                        (empty($input['group_filter']) || in_array($row['id'], $membership)) &&
                        icct_users_login_matches($row['last_login'], $login);
                },
            ),
        );
    }
    if ($step === 'members') {
        return db_fetch_assoc_prepared(
            'SELECT g.id, g.name, g.description, g.enabled,
            m.group_id AS associated FROM user_auth_group g LEFT JOIN user_auth_group_members m
            ON m.group_id = g.id AND m.user_id = ?',
            [$id],
        );
    }
    $objects = icct_users_objects();
    if (!isset($objects[$step])) {
        return [];
    }
    $definition = $objects[$step];
    $exceptions = array_flip(
        array_map(
            'intval',
            array_column(
                db_fetch_assoc_prepared(
                    'SELECT item_id FROM user_auth_perms WHERE user_id = ? AND type = ?',
                    [$id, $definition['type']],
                ),
                'item_id',
            ),
        ),
    );
    if ($step === 'graphs') {
        // Include enabled group policies when displaying effective graph access.
        $policies = get_policies($id);
        $parts = get_policy_join_select($policies);
        $where = ' WHERE gtg.local_graph_id > 0';
        // Core's unchecked Exceptions filter displays graphs with effective access.
        if (in_array($input['associated'] ?? 'true', [false, 0, '0', 'false'], true)) {
            // Core combines direct permissions with inherited group permissions.
            $where = $policies
                ? get_policy_where(read_config_option('graph_auth_method'), $policies, $where)
                : $where . ' AND 1 = 0';
        }
        $rows = db_fetch_assoc(
            'SELECT gl.id, gtg.title_cache AS name, gl.graph_template_id AS template_id,
            h.disabled' .
                ($parts['sql_select'] !== '' ? ', ' . $parts['sql_select'] : '') .
                ' FROM graph_local gl
            INNER JOIN graph_templates_graph gtg ON gtg.local_graph_id = gl.id
            LEFT JOIN host h ON h.id = gl.host_id ' .
                $parts['sql_join'] .
                $where,
        );
        foreach ($rows as &$row) {
            // Extract only text from core's result; the plugin renders its own safe markup.
            $html = get_permission_string($row, $policies);
            $row['permission'] = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
            preg_match('/data-tooltip=\x27(.*?)\x27/s', $html, $matches);
            $row['reason'] = html_entity_decode(strip_tags($matches[1] ?? ''), ENT_QUOTES, 'UTF-8');
        }
        unset($row);
    } elseif ($step === 'devices') {
        $rows = db_fetch_assoc("SELECT h.id, h.description AS name, h.hostname, h.status,
            h.host_template_id AS template_id,
            (SELECT COUNT(*) FROM graph_local gl WHERE gl.host_id = h.id) AS graphs,
            (SELECT COUNT(*) FROM data_local dl WHERE dl.host_id = h.id) AS data_sources
            FROM host h WHERE h.deleted = ''");
    } elseif ($step === 'templates') {
        $rows = db_fetch_assoc('SELECT gt.id, gt.name,
            (SELECT COUNT(*) FROM graph_local gl WHERE gl.graph_template_id = gt.id) AS graphs
            FROM graph_templates gt');
    } else {
        $rows = db_fetch_assoc('SELECT id, name FROM graph_tree');
    }
    foreach ($rows as &$row) {
        $row['associated'] = isset($exceptions[(int) $row['id']]);
        $allowed = ((int) $group[$definition['policy']] === 1) !== $row['associated'];
        $row['permission'] = $row['permission'] ?? ($allowed ? 'Granted' : 'Restricted');
    }
    return $rows;
}

function icct_users_login_matches(string $last, string $filter): bool
{
    if ($filter === 'all') {
        return true;
    }
    if ($filter === 'never') {
        return $last === 'N/A';
    }
    if ($last === 'N/A') {
        return false;
    }
    $time = strtotime($last);
    return match ($filter) {
        'week' => $time > strtotime('-1 week'),
        'month' => $time > strtotime('-1 month'),
        'older_month' => $time < strtotime('-1 month'),
        'older_two' => $time < strtotime('-2 months'),
        'older_four' => $time < strtotime('-4 months'),
        default => true,
    };
}
