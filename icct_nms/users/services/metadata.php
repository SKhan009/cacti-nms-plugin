<?php
/** Users use the installed Cacti field metadata and native permission identifiers. */
function icct_users_steps(): array
{
    $steps = [
        'general' => 'General',
        'realms' => 'Permissions',
        'members' => 'Group Membership',
        'graphs' => 'Graph Permissions',
        'devices' => 'Device Permissions',
        'templates' => 'Template Permissions',
        'trees' => 'Tree Permissions',
        'settings' => 'User Settings',
    ];
    if ((int) read_config_option('graph_auth_method') === 3) {
        unset($steps['templates']);
    }
    if ((int) read_config_option('graph_auth_method') === 4) {
        unset($steps['devices']);
    }
    return $steps;
}
function icct_users_general_fields(): array
{
    global $fields_user_user_edit_host;
    $result = [];
    foreach ($fields_user_user_edit_host as $name => $field) {
        $method = $field['method'] ?? '';
        if (str_starts_with($method, 'hidden')) {
            continue;
        }
        if ($method === 'checkbox_group') {
            foreach ($field['items'] as $child => $definition) {
                $result[$child] = $definition + [
                    'method' => 'checkbox',
                    'description' => $field['description'] ?? '',
                ];
            }
        } elseif ($method === 'radio') {
            $field['method'] = 'drop_array';
            $field['array'] = array_column($field['items'], 'radio_caption', 'radio_value');
            $result[$name] = $field;
        } else {
            $result[$name] = $field;
            if ($name === 'password') {
                $result['password_confirm'] = $field;
                $result['password_confirm']['friendly_name'] = 'Confirm Password';
                $result['password']['description'] =
                    'Leave blank to keep the existing password. New local accounts require a password that meets Cacti password rules.';
            }
        }
    }
    $result['login_opts']['description'] =
        'Choose the landing page after login. Group login settings override this choice unless each assigned group uses Defer to the user’s setting. The plugin dashboard also requires Dashboard permission.';
    $result['realm']['array'] = get_auth_realms();
    return $result;
}

function icct_users_general_sections(): array
{
    $fields = icct_users_general_fields();
    $sections = ['User Details' => [], 'Account Options' => [], 'Login Options' => []];
    foreach (
        ['username', 'full_name', 'email_address', 'realm', 'password', 'password_confirm']
        as $key
    ) {
        $sections['User Details'][$key] = $fields[$key];
        unset($fields[$key]);
    }
    foreach ($fields as $key => $field) {
        $sections[$key === 'login_opts' ? 'Login Options' : 'Account Options'][$key] = $field;
    }
    return $sections;
}
