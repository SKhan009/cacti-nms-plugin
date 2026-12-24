<?php

/**
 * Register plugin navigation using the existing Cacti authorization realms.
 */

/**
 * Add the presentation entry point to the existing Cacti console navigation.
 */
function icct_nms_navigation()
{
    global $config, $menu, $menu_glyphs, $user_auth_realm_filenames;
    if (!api_plugin_is_enabled('icct_nms')) {
        return;
    }
    if (PHP_SAPI !== 'cli' && !empty($_SESSION['sess_user_id']) && is_realm_allowed(26)) {
        require_once __DIR__ . '/../../installation/services/activation.php';
        icct_nms_activation_resume();
    }
    // Reuse Cacti's User Administration permission, including group grants.
    $user_auth_realm_filenames['user_groups.php'] = 1;
    $user_auth_realm_filenames['users.php'] = 1;
    $user_auth_realm_filenames['authentication.php'] = 15;
    $user_auth_realm_filenames['profile.php'] = 20;
    $user_auth_realm_filenames['login.php'] = -1;
    if (is_realm_allowed(1)) {
        $menu['ICCT NMS'][
            'EXTERNAL::' .
                $config['url_path'] .
                'plugins/icct_nms/user_groups/controllers/user_groups.php'
        ] = 'User Groups';
    }
    // Cacti's native external-link flag bypasses its AJAX #main fragment loader.
    // The responsive Inventory is a complete document and opens in its own tab.
    $menu['ICCT NMS'][
        'EXTERNAL::' . $config['url_path'] . 'plugins/icct_nms/dashboard/controllers/topology.php'
    ] = 'Dashboard';
    $url = $config['url_path'] . 'plugins/icct_nms/inventory/controllers/inventory.php';
    $menu['ICCT NMS']['EXTERNAL::' . $url] = 'Device Mgmt';
    $menu['ICCT NMS'][
        'EXTERNAL::' . $config['url_path'] . 'plugins/icct_nms/chat/controllers/chat.php'
    ] = 'Chat';
    if (is_realm_allowed(3)) {
        $menu['ICCT NMS'][
            'EXTERNAL::' .
                $config['url_path'] .
                'plugins/icct_nms/inventory/diagnostics/controllers/general_diagnosis.php'
        ] = 'General Diagnosis';
    }
    $menu['ICCT NMS'][
        'EXTERNAL::' . $config['url_path'] . 'plugins/icct_nms/presets/controllers/presets.php'
    ] = 'Presets';
    $menu['ICCT NMS'][
        'EXTERNAL::' .
            $config['url_path'] .
            'plugins/icct_nms/dashboard/controllers/topology.php?configure=1'
    ] = 'Widget Configuration';
    $menu['ICCT NMS'][
        'EXTERNAL::' .
            $config['url_path'] .
            'plugins/icct_nms/dashboard/topology/controllers/topology_configuration.php'
    ] = 'Topology Configuration';
    $menu['ICCT NMS'][
        'EXTERNAL::' .
            $config['url_path'] .
            'plugins/icct_nms/protocols/snmp/mibs/controllers/mib_repository.php'
    ] = 'MIB Repository';
    $menu['ICCT NMS'][
        'EXTERNAL::' . $config['url_path'] . 'plugins/icct_nms/alarms/controllers/alarms.php'
    ] = 'Alarms';
    if (is_realm_allowed(26)) {
        $menu['Settings'][
            'EXTERNAL::' .
                $config['url_path'] .
                'plugins/icct_nms/installation/controllers/installation.php'
        ] = 'Installation Checks';
    }
    $menu_glyphs['Settings'] = 'fas fa-cog';
    $menu_glyphs['ICCT NMS'] = 'fas fa-network-wired';
}
