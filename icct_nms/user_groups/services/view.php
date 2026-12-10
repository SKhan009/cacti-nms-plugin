<?php
/** Build the view model and URLs independently from request handling and markup. */
function icct_groups_url(array $parameters = []): string
{
    return 'user_groups/controllers/user_groups.php' .
        ($parameters ? '?' . http_build_query($parameters) : '');
}

function icct_groups_columns(string $step): array
{
    $columns = ['name' => 'Name', 'id' => 'ID'];
    if ($step === 'list') {
        return $columns + [
            'members' => 'Members',
            'description' => 'Description',
            'policy_graphs' => 'Graph Policy',
            'policy_hosts' => 'Device Policy',
            'policy_graph_templates' => 'Template Policy',
            'policy_trees' => 'Tree Policy',
            'enabled' => 'Enabled',
        ];
    }
    if ($step === 'members') {
        return [
            'name' => 'Login Name',
            'full_name' => 'Full Name',
            'id' => 'ID',
            'associated' => 'Membership',
            'enabled' => 'Enabled',
            'realm' => 'Realm',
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

function icct_groups_cell(array $row, string $key): string
{
    $value = $row[$key] ?? '';
    if (str_starts_with($key, 'policy_')) {
        return (int) $value === 1 ? 'Allow' : 'Deny';
    }
    if ($key === 'enabled') {
        return $value === 'on' ? 'Yes' : 'No';
    }
    if ($key === 'associated') {
        return $value ? 'Yes' : 'No';
    }
    if ($key === 'status') {
        global $host_status;
        return (string) ($host_status[$value] ?? $value);
    }
    return (string) $value;
}

/** Resolve trusted field metadata before rendering; templates perform no SQL. */
function icct_groups_prepare_fields(array $sections, array $values): array
{
    foreach ($sections as &$fields) {
        foreach ($fields as $name => &$field) {
            $field['value'] = $values[$name] ?? ($field['default'] ?? '');
            $field['choices'] = icct_backend_core_field_choices($field);
            $field['description'] = html_entity_decode(
                strip_tags($field['description'] ?? ''),
                ENT_QUOTES,
                'UTF-8',
            );
        }
        unset($field);
    }
    return $sections;
}

function icct_groups_view(int $id, string $step, array $input): array
{
    $group = icct_groups_get($id);
    $view = [
        'group' => $group,
        'steps' => icct_groups_steps(),
        'step' => $step,
        'revision' => icct_groups_revision($id),
        'columns' => icct_groups_columns($step),
        'filter_choices' => [],
        'fields' => [],
        'realms' => [],
        'selected_realms' => [],
    ];
    if ($step === 'general') {
        $view['fields'] = icct_groups_prepare_fields(
            ['Group Details' => icct_groups_general_fields()],
            $group,
        );
    }
    if ($step === 'settings') {
        $view['fields'] = icct_groups_prepare_fields(
            icct_groups_settings_fields(),
            icct_groups_settings($id),
        );
    }
    if ($step === 'realms') {
        $view['realms'] = icct_groups_realms();
        $view['selected_realms'] = icct_groups_ids('user_auth_group_realm', $id, 'realm_id');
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
        $input['_member_search'] = true;
    }
    $view['table'] = icct_groups_table(
        icct_groups_rows($step, $group, $input),
        $input,
        $view['columns'],
    );
    $view['object'] = icct_groups_objects()[$step] ?? null;
    $view['parameters'] = ['id' => $id, 'step' => $step];
    foreach (
        ['search', 'status', 'associated', 'template', 'sort', 'direction', 'rows', 'page']
        as $key
    ) {
        if (isset($input[$key]) && is_scalar($input[$key])) {
            $view['parameters'][$key] = (string) $input[$key];
        }
    }
    return $view;
}
