<?php
/** Cacti-backed reads. Templates receive prepared view data, never database handles. */
function icct_groups_get(int $id): array
{
    if (!$id) {
        return ['id' => 0];
    }
    $group = db_fetch_row_prepared('SELECT * FROM user_auth_group WHERE id = ?', [$id]);
    if (!$group) {
        throw new InvalidArgumentException('This user group no longer exists.');
    }
    return $group;
}

function icct_groups_ids(string $table, int $id, string $column): array
{
    // Callers supply only fixed identifiers from this module.
    return array_map(
        'intval',
        array_column(
            db_fetch_assoc_prepared("SELECT $column FROM $table WHERE group_id = ?", [$id]),
            $column,
        ),
    );
}

function icct_groups_settings(int $id): array
{
    return array_column(
        db_fetch_assoc_prepared('SELECT name, value FROM settings_user_group WHERE group_id = ?', [
            $id,
        ]),
        'value',
        'name',
    );
}

/** Include every persisted component in the revision to prevent stale form overwrites. */
function icct_groups_revision(int $id): string
{
    if (!$id) {
        return 'new';
    }
    $data = [icct_groups_get($id)];
    foreach (
        [
            'user_auth_group_members' => 'user_id',
            'user_auth_group_realm' => 'realm_id',
            'user_auth_group_perms' => 'type, item_id',
            'settings_user_group' => 'name',
        ]
        as $table => $order
    ) {
        $data[] = db_fetch_assoc_prepared(
            "SELECT * FROM $table WHERE group_id = ? ORDER BY $order",
            [$id],
        );
    }
    return hash('sha256', json_encode($data));
}

function icct_groups_rows(string $step, array $group, array $input = []): array
{
    $id = (int) $group['id'];
    if ($step === 'list') {
        return db_fetch_assoc('SELECT g.*, (SELECT COUNT(*) FROM user_auth_group_members m
            WHERE m.group_id = g.id) AS members FROM user_auth_group g');
    }
    if ($step === 'members') {
        $realms = get_auth_realms();
        $rows = db_fetch_assoc_prepared(
            'SELECT u.id, u.username AS name, u.full_name, u.enabled, u.realm,
            m.user_id AS associated FROM user_auth u LEFT JOIN user_auth_group_members m
            ON m.user_id = u.id AND m.group_id = ?',
            [$id],
        );
        foreach ($rows as &$row) {
            $row['realm'] = $realms[$row['realm']] ?? 'Realm ' . $row['realm'];
        }
        return $rows;
    }
    $objects = icct_groups_objects();
    if (!isset($objects[$step])) {
        return [];
    }
    $definition = $objects[$step];
    $exceptions = array_flip(
        array_map(
            'intval',
            array_column(
                db_fetch_assoc_prepared(
                    'SELECT item_id FROM user_auth_group_perms WHERE group_id = ? AND type = ?',
                    [$id, $definition['type']],
                ),
                'item_id',
            ),
        ),
    );
    if ($step === 'graphs') {
        // Match core: disabled groups contribute no effective graph policy.
        $policies = $group['enabled'] === 'on' ? [$group + ['type' => 'group']] : [];
        $parts = get_policy_join_select($policies);
        $where = ' WHERE gtg.local_graph_id > 0';
        // Core's unchecked Exceptions filter displays graphs with effective access.
        if (in_array($input['associated'] ?? 'true', [false, 0, '0', 'false'], true)) {
            // Core's helper requires at least one policy; disabled groups have no access.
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

/** Filter and sort only prepared display fields; no submitted SQL expressions are used. */
function icct_groups_table(array $rows, array $input, array $columns): array
{
    $search = is_scalar($input['search'] ?? '') ? trim((string) ($input['search'] ?? '')) : '';
    $associated = in_array($input['associated'] ?? false, [true, 1, '1', 'true', 'on'], true);
    $memberSearch = !empty($input['_member_search']);
    $graphSearch = !empty($input['_graph_search']);
    $status = in_array($input['status'] ?? '', ['on', 'off'], true) ? $input['status'] : 'all';
    $template = filter_var($input['template'] ?? -1, FILTER_VALIDATE_INT);
    $rows = array_values(
        array_filter($rows, static function ($row) use (
            $search,
            $associated,
            $template,
            $status,
            $memberSearch,
            $graphSearch,
        ) {
            return ($graphSearch || !$associated || !empty($row['associated'])) &&
                ($status === 'all' || (($row['enabled'] ?? '') === 'on') === ($status === 'on')) &&
                ($template === false ||
                    $template < 0 ||
                    !isset($row['template_id']) ||
                    (int) $row['template_id'] === $template) &&
                ($search === '' ||
                    ($memberSearch
                        ? stripos($row['name'], $search) !== false ||
                            stripos($row['full_name'], $search) !== false
                        : ($graphSearch
                            ? stripos($row['name'], $search) !== false
                            : stripos(implode(' ', array_map('strval', $row)), $search) !==
                                false)));
        }),
    );
    $sort =
        is_string($input['sort'] ?? null) && isset($columns[$input['sort']])
            ? $input['sort']
            : 'name';
    $direction = ($input['direction'] ?? '') === 'desc' ? 'desc' : 'asc';
    usort($rows, static function ($a, $b) use ($sort, $direction) {
        $result = strnatcasecmp((string) ($a[$sort] ?? ''), (string) ($b[$sort] ?? ''));
        return ($direction === 'desc' ? -1 : 1) * $result;
    });
    $rowChoice = (int) ($input['rows'] ?? -1);
    if (!array_key_exists($rowChoice, icct_groups_row_choices())) {
        $rowChoice = -1;
    }
    $limit = $rowChoice === -1 ? max(1, (int) read_config_option('num_rows_table')) : $rowChoice;
    $count = count($rows);
    $pages = max(1, (int) ceil($count / $limit));
    $page = max(1, min($pages, (int) ($input['page'] ?? 1)));
    return compact(
        'search',
        'status',
        'associated',
        'template',
        'sort',
        'direction',
        'limit',
        'rowChoice',
        'count',
        'pages',
        'page',
    ) + ['rows' => array_slice($rows, ($page - 1) * $limit, $limit)];
}
