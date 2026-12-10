<?php

/** Native Cacti login option 4 is reserved for group inheritance. */
function icct_nms_login_fields()
{
    global $fields_user_user_edit_host;
    $fields_user_user_edit_host['login_opts']['default'] = '5';
    $fields_user_user_edit_host['login_opts']['items']['icct_nms'] = [
        'radio_value' => '5',
        'radio_caption' => 'Open plugin dashboard after login',
    ];
}

/** Called by Cacti only after authentication and group login policy resolution. */
function icct_nms_login_navigate($option)
{
    global $config;
    if ((string) $option === '5') {
        require_once __DIR__ . '/permissions.php';
        $page = api_user_realm_auth('topology.php') && icct_nms_can('dashboard')
            ? 'plugins/icct_nms/dashboard/controllers/topology.php'
            : 'graph_view.php';
        header('Location: ' . $config['url_path'] . $page);
    }
    return $option;
}
