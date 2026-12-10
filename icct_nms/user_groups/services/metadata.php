<?php
/**
 * Translate installed Cacti metadata into plugin-owned form definitions.
 * No Cacti controller or presentation code is included by this module.
 */
function icct_groups_steps(): array
{
    $steps = [
        'general' => 'General',
        'members' => 'Members',
        'realms' => 'Permissions',
        'graphs' => 'Graph Permissions',
        'devices' => 'Device Permissions',
        'templates' => 'Template Permissions',
        'trees' => 'Tree Permissions',
        'settings' => 'User Settings',
    ];
    $method = (int) read_config_option('graph_auth_method');
    if ($method === 3) {
        unset($steps['templates']);
    }
    if ($method === 4) {
        unset($steps['devices']);
    }
    return $steps;
}

/** Respect the installed schema, which may be narrower than the core form metadata. */
function icct_groups_name_limit(): int
{
    static $limit;
    if ($limit === null) {
        $type = db_fetch_cell("SHOW COLUMNS FROM user_auth_group LIKE 'name'", 'Type');
        $limit = preg_match('/varchar\((\d+)\)/i', (string) $type, $match) ? (int) $match[1] : 20;
    }
    return $limit;
}

function icct_groups_general_fields(): array
{
    $rights = [1 => 'Defer to the user’s setting', 2 => 'Grant access', 3 => 'Restrict access'];
    return [
        'name' => [
            'friendly_name' => 'Group Name',
            'method' => 'textbox',
            'max_length' => icct_groups_name_limit(),
            'description' => 'The name of this Cacti user group.',
        ],
        'description' => [
            'friendly_name' => 'Group Description',
            'method' => 'textbox',
            'max_length' => 255,
            'description' => 'A descriptive name that may include spaces and special characters.',
        ],
        'enabled' => [
            'friendly_name' => 'Enabled',
            'method' => 'checkbox',
            'default' => '',
            'description' =>
                'Enable this group’s permissions. Disabling a group does not disable its individual user accounts.',
        ],
        'graph_settings' => [
            'friendly_name' => 'Allow custom user settings',
            'method' => 'checkbox',
            'default' => 'on',
            'description' => 'Allow members to keep their own graph and user preferences.',
        ],
        'show_tree' => [
            'friendly_name' => 'Tree Rights',
            'method' => 'drop_array',
            'array' => $rights,
            'default' => 1,
            'description' => 'Control access to the graph tree view.',
        ],
        'show_list' => [
            'friendly_name' => 'Graph List Rights',
            'method' => 'drop_array',
            'array' => $rights,
            'default' => 1,
            'description' => 'Control access to the graph list view.',
        ],
        'show_preview' => [
            'friendly_name' => 'Graph Preview Rights',
            'method' => 'drop_array',
            'array' => $rights,
            'default' => 1,
            'description' => 'Control access to the graph preview view.',
        ],
        'login_opts' => [
            'friendly_name' => 'Login Options',
            'method' => 'drop_array',
            'default' => 5,
            'array' => [
                4 => 'Defer to the user’s setting',
                1 => 'Open the requested page',
                2 => 'Open Console',
                3 => 'Open Graphs',
                5 => 'Open plugin dashboard after login',
            ],
            'description' =>
                'This group’s login choice overrides individual user choices. Select Defer to the user’s setting to let each user choose. The destination also requires its permission.',
        ],
    ];
}

/** Flatten checkbox groups while retaining every installed setting and its help text. */
function icct_groups_settings_fields(): array
{
    global $settings_user, $tabs_graphs;
    $sections = [];
    foreach ($settings_user as $section => $fields) {
        if ($section === 'fonts' && (int) read_config_option('font_method') === 1) {
            continue;
        }
        $name = $tabs_graphs[$section] ?? ucfirst($section);
        foreach ($fields as $key => $field) {
            if (($field['method'] ?? '') === 'checkbox_group') {
                foreach ($field['items'] as $child => $definition) {
                    $sections[$name][$child] = $definition + [
                        'method' => 'checkbox',
                        'description' => $field['description'] ?? '',
                    ];
                }
            } else {
                // Core uses zero to mean no explicitly selected default tree.
                if ($key === 'default_tree_id') {
                    $field['none_value'] = 'No default tree';
                }
                // Some core defaults fall outside choices after system limits are applied.
                if (
                    isset($field['array']) &&
                    $field['array'] &&
                    !array_key_exists((string) ($field['default'] ?? ''), $field['array'])
                ) {
                    $field['default'] = array_key_first($field['array']);
                }
                $sections[$name][$key] = $field;
            }
        }
    }
    return $sections;
}

/** Core, external-link, plugin and legacy realms share Cacti's numeric identifiers. */
function icct_groups_realms(): array
{
    global $user_auth_realms, $user_auth_roles;
    $remaining = $user_auth_realms;
    $sections = [];
    foreach ($user_auth_roles as $role => $ids) {
        foreach ($ids as $id) {
            if (isset($remaining[$id])) {
                $label = $remaining[$id];
                if ((int) $id !== 101) {
                    $label = str_replace(['Plugin ->', 'Plugin ', 'Configure '], '', $label);
                }
                $sections[$role][$id] = trim(
                    str_replace(['View ', 'Management'], ['', 'Administration'], $label),
                );
                unset($remaining[$id]);
            }
        }
    }
    foreach (
        db_fetch_assoc(
            'SELECT id, title, style, extendedstyle FROM external_links ORDER BY sortorder',
        )
        as $link
    ) {
        $id = (int) $link['id'] + 10000;
        $styles = [
            'CONSOLE' => 'Console',
            'TAB' => 'Top Tab',
            'FRONT' => 'Bottom Console',
            'FRONTTOP' => 'Top Console',
        ];
        $prefix = $styles[$link['style']] ?? $link['style'];
        $sections['External Link Permissions'][$id] =
            $prefix .
            ': ' .
            ($link['style'] === 'CONSOLE'
                ? ($link['extendedstyle'] ?: 'External Links') . '/' . $link['title']
                : ucfirst($link['title']));
        unset($remaining[$id]);
    }
    foreach (
        db_fetch_assoc('SELECT pc.name, pr.id, pr.display, pr.file FROM plugin_realms pr
        INNER JOIN plugin_config pc ON pc.directory = pr.plugin ORDER BY pc.name, pr.display')
        as $realm
    ) {
        $id = (int) $realm['id'] + 100;
        if (str_starts_with($realm['file'], 'icct_permission_')) {
            unset($remaining[$id]);
            continue;
        }
        // Cacti lists registered plugin realms even when absent from the global catalog.
        $inRole = false;
        foreach ($user_auth_roles as $roleIds) {
            if (in_array($id, $roleIds)) {
                $inRole = true;
            }
        }
        if (!$inRole) {
            $label = $user_auth_realms[$id] ?? $realm['display'];
            $sections['Plugin Permissions'][$id] = trim(
                str_contains($label, '->') ? substr($label, strpos($label, '->') + 2) : $label,
            );
            unset($remaining[$id]);
        }
    }
    require_once dirname(__DIR__, 2) . '/shared/services/permissions.php';
    $pluginIds = icct_nms_permission_ids();
    foreach (icct_nms_permission_sections() as $key => $label) {
        foreach ($pluginIds[$key] ?? [] as $access => $id) {
            $sections['ICCT NMS — ' . $label][$id] = ucfirst($access);
        }
    }
    if ($remaining) {
        $sections['Legacy Permissions'] = $remaining;
    }
    return $sections;
}

/** SQL identifiers below are code-owned; request data never selects a table or column. */
function icct_groups_objects(): array
{
    return [
        'graphs' => ['type' => 1, 'table' => 'graph_local', 'policy' => 'policy_graphs'],
        'trees' => ['type' => 2, 'table' => 'graph_tree', 'policy' => 'policy_trees'],
        'devices' => ['type' => 3, 'table' => 'host', 'policy' => 'policy_hosts'],
        'templates' => [
            'type' => 4,
            'table' => 'graph_templates',
            'policy' => 'policy_graph_templates',
        ],
    ];
}

/** Core already limits these choices to PHP's max_input_vars budget. */
function icct_groups_row_choices(): array
{
    // Match Device Mgmt pagination across every User Groups step.
    return [10 => '10', 25 => '25', 50 => '50', 100 => '100'];
}
