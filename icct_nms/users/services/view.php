<?php
/** Build the view model and URLs independently from request handling and markup. */
function icct_users_url(array $parameters = []): string
{
    return 'users/controllers/users.php' . ($parameters ? '?' . http_build_query($parameters) : '');
}

function icct_users_columns(string $step): array
{
    $columns = ['name' => 'Name', 'id' => 'ID'];
    if ($step === 'list') {
        return [
            'name' => 'User Name',
            'id' => 'User ID',
            'full_name' => 'Full Name',
            'enabled' => 'Enabled',
            'realm' => 'Realm',
            'policy_graphs' => 'Graph Policy',
            'policy_hosts' => 'Device Policy',
            'policy_graph_templates' => 'Template Policy',
            'last_login' => 'Last Login',
        ];
    }
    if ($step === 'members') {
        return [
            'name' => 'Group Name',
            'id' => 'ID',
            'description' => 'Description',
            'associated' => 'Membership',
            'enabled' => 'Enabled',
        ];
    }
    if ($step === 'graphs') {
        return ['name' => 'Graph Title', 'id' => 'ID', 'permission' => 'Effective Policy'];
    }
    $columns += ['permission' => 'Permission', 'associated' => 'Exception'];
    if ($step === 'devices') {
        $columns += [
            'graphs' => 'Graphs',
            'data_sources' => 'Data Sources',
            'status' => 'Status',
            'hostname' => 'Hostname',
        ];
    }
    if ($step === 'templates') {
        $columns += ['graphs' => 'Graphs'];
    }
    return $columns;
}

/** Resolve trusted field metadata before rendering; templates perform no SQL. */
function icct_users_view(int $id, string $step, array $input): array
{
    $group = icct_users_get($id);
    $view = [
        'group' => $group,
        'steps' => icct_users_steps(),
        'step' => $step,
        'revision' => icct_users_revision($id),
        'columns' => icct_users_columns($step),
        'filter_choices' => [],
        'fields' => [],
        'realms' => [],
        'selected_realms' => [],
        'user_choices' => array_column(
            db_fetch_assoc('SELECT id, username FROM user_auth ORDER BY username'),
            'username',
            'id',
        ),
        'group_choices' => array_column(
            db_fetch_assoc('SELECT id, name FROM user_auth_group ORDER BY name'),
            'name',
            'id',
        ),
    ];
    if ($step === 'general') {
        $view['fields'] = icct_users_prepare_fields(icct_users_general_sections(), $group);
    }
    if ($step === 'settings') {
        $view['fields'] = icct_users_prepare_fields(
            icct_users_settings_fields(),
            icct_users_settings($id),
        );
    }
    if ($step === 'realms') {
        $view['realms'] = icct_users_realms();
        $view['selected_realms'] = icct_users_ids('user_auth_realm', $id, 'realm_id');
        $view['inherited_realms'] = array_map(
            'intval',
            array_column(
                db_fetch_assoc_prepared(
                    "SELECT DISTINCT r.realm_id FROM user_auth_group_realm r INNER JOIN user_auth_group_members m ON m.group_id=r.group_id INNER JOIN user_auth_group g ON g.id=m.group_id WHERE m.user_id=? AND g.enabled='on'",
                    [$id],
                ),
                'realm_id',
            ),
        );
    }
    if ($step === 'graphs' || $step === 'devices') {
        $table = $step === 'graphs' ? 'graph_templates' : 'host_template';
        $view['filter_choices'] =
            [-1 => 'Any Template', 0 => 'No Template'] +
            array_column(
                db_fetch_assoc(
                    $step === 'graphs'
                        ? 'SELECT DISTINCT gt.id, gt.name FROM graph_templates gt INNER JOIN graph_local gl ON gl.graph_template_id = gt.id ORDER BY gt.name'
                        : "SELECT id, name FROM $table ORDER BY name",
                ),
                'name',
                'id',
            );
    }
    if ($step === 'graphs') {
        $input['associated'] = $input['associated'] ?? 'true';
        $input['_graph_search'] = true;
        $notes = [
            1 => 'Permissive: access to the graph, device, or graph template grants graph access.',
            2 => 'Restrictive: access to the graph, or both the device and graph template, grants graph access.',
            3 => 'Device: access to the graph or device grants graph access.',
            4 => 'Graph Template: access to the graph or graph template grants graph access.',
        ];
        $view['policy_note'] = $notes[(int) read_config_option('graph_auth_method')] ?? $notes[4];
    }
    // Match Cacti's Members default; an explicit false value exposes users to add.
    if ($step === 'members') {
        $input['associated'] = $input['associated'] ?? 'true';
        $input['_member_search'] = false;
    }
    $view['table'] = icct_users_table(
        icct_users_rows($step, $group, $input),
        $input,
        $view['columns'],
    );
    $view['object'] = icct_users_objects()[$step] ?? null;
    $view['parameters'] = ['id' => $id, 'step' => $step];
    foreach (
        [
            'search',
            'status',
            'associated',
            'template',
            'sort',
            'direction',
            'rows',
            'page',
            'realm_filter',
            'group_filter',
            'login_filter',
        ]
        as $key
    ) {
        if (isset($input[$key]) && is_scalar($input[$key])) {
            $view['parameters'][$key] = (string) $input[$key];
        }
    }
    return $view;
}
