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
        $page =
            api_user_realm_auth('topology.php') && icct_nms_can('dashboard')
                ? 'plugins/icct_nms/dashboard/controllers/topology.php'
                : 'graph_view.php';
        header('Location: ' . $config['url_path'] . $page);
    }
    return $option;
}

/** Replace presentation only, after core has processed authentication and errors. */
function icct_nms_login_screen($mode)
{
    global $config, $username, $error, $error_msg, $user_enabled, $frv_realm;
    if ($mode !== OPER_MODE_NATIVE) {
        return $mode;
    }
    foreach (['csrf_timeout', 'csrf_ptimeout'] as $messageKey) {
        if (isset($_SESSION['sess_messages'][$messageKey])) {
            $error = true;
            $error_msg = 'Your security token expired or was invalid. Please sign in again.';
            unset($_SESSION['sess_messages'][$messageKey]);
        }
    }
    $assetBase = $config['url_path'] . 'plugins/icct_nms/';
    $realms = [];
    $method = (string) read_config_option('auth_method');
    if ($method === '3') {
        $realms = api_plugin_hook_function('login_realms', [
            1 => ['name' => __('Local'), 'selected' => false],
            2 => ['name' => __('LDAP'), 'selected' => true],
        ]);
    } elseif ($method === '4') {
        $realms = get_auth_realms(true);
    }
    if ($frv_realm && isset($realms[$frv_realm])) {
        foreach ($realms as $key => &$realm) {
            $realm['selected'] = (string) $key === (string) $frv_realm;
        }
        unset($realm);
    }
    require dirname(__DIR__, 2) . '/login/templates/login.php';
    return OPER_MODE_RESKIN;
}

/** Cacti has already destroyed the session before this presentation hook runs. */
function icct_nms_logout_screen($mode)
{
    global $config;
    if ($mode !== OPER_MODE_NATIVE) {
        return $mode;
    }
    // Preserve the native default logout's additional remembered-cookie cleanup.
    clear_auth_cookie();
    header('Cache-Control: no-store');
    $assetBase = $config['url_path'] . 'plugins/icct_nms/';
    $logoutTitle = 'You’re signed out';
    $logoutMessage = match ((string) get_request_var('action')) {
        'timeout' => 'Your session expired. Sign in again to continue.',
        'disabled' => 'Your account has been suspended. Contact your administrator.',
        'remote',
        'remove'
            => 'Your session ended after a data collector change. Sign in again to continue.',
        default => 'You have been signed out of ICCT NMS.',
    };
    require dirname(__DIR__, 2) . '/login/templates/logout.php';
    return OPER_MODE_RESKIN;
}
