<?php

require_once __DIR__ . '/installation/services/runtime.php';

/** Independent Inventory plugin lifecycle. Device ownership remains with Cacti core. */
function plugin_icct_nms_version()
{
    return [
        'name' => 'icct_nms',
        'version' => '1.4.126',
        'longname' => 'ICCT NMS Device Mgmt',
        'author' => 'NMS Project',
        'homepage' => 'https://www.cacti.net/',
        'email' => 'admin@localhost',
        'compat' => '1.2.0',
    ];
}

function icct_nms_dependency_issues()
{
    $issues = icct_nms_php_requirement_issues();
    return $issues ?: icct_nms_cacti_requirement_issues();
}
function plugin_icct_nms_install()
{
    return plugin_icct_nms_check_config();
}
function plugin_icct_nms_upgrade()
{
    return plugin_icct_nms_check_config();
}
function plugin_icct_nms_check_config()
{
    $issues = icct_nms_dependency_issues();
    if ($issues) {
        $message =
            'ICCT NMS installation stopped. ' .
            implode(' ', $issues) .
            ' See installation/README.md for offline package setup.';
        cacti_log($message, false, 'ICCT NMS');
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, $message . PHP_EOL);
        } elseif (function_exists('raise_message')) {
            if (PHP_OS_FAMILY === 'Linux' && icct_nms_php_requirement_issues()) {
                require_once __DIR__ . '/installation/services/activation.php';
                $message .= '<br>' . icct_nms_activation_notice(dirname(__DIR__, 2));
            }
            raise_message('icct_nms_requirements', $message, MESSAGE_LEVEL_ERROR);
        }
        return false;
    }
    require_once __DIR__ . '/shared/services/schema.php';
    icct_nms_schema_install();
    require_once __DIR__.'/installation/services/ups_core.php';
    icct_install_ups_core();
    require_once __DIR__.'/installation/services/core_limits.php';
    icct_upgrade_core_limits();
    require_once __DIR__ . '/chat/services/database.php';
    require_once __DIR__ . '/chat/services/Store.php';
    $chatStore = new \IcctChat\Store(\IcctChat\localDatabase(dirname(__DIR__, 2)));
    $chatStore->install(gethostname());
    icct_nms_setup_registration();
    if (
        !db_execute_prepared('UPDATE plugin_config SET version=? WHERE directory=?', [
            plugin_icct_nms_version()['version'],
            'icct_nms',
        ])
    ) {
        throw new RuntimeException('ICCT NMS upgrade version could not be saved.');
    }
    require_once __DIR__ . '/installation/services/activation.php';
    icct_nms_schedule_offline_activation();
    return true;
}
/** Registration must run from a Cacti-approved lifecycle setup entry point. */
function icct_nms_setup_registration()
{
    $enabled =
        (int) db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory=?', [
            'icct_nms',
        ]) === 1;
    api_plugin_register_hook(
        'icct_nms',
        'config_arrays',
        'icct_nms_navigation',
        'shared/services/navigation.php',
    );
    api_plugin_register_hook(
        'icct_nms',
        'config_insert',
        'icct_nms_backend_guard',
        'shared/services/backend_access.php',
    );
    api_plugin_register_hook(
        'icct_nms',
        'config_form',
        'icct_nms_login_fields',
        'shared/services/login.php',
    );
    api_plugin_register_hook(
        'icct_nms',
        'custom_password',
        'icct_nms_password_screen',
        'profile/services/password.php',
    );
    api_plugin_register_hook(
        'icct_nms',
        'custom_logout_message',
        'icct_nms_logout_screen',
        'shared/services/login.php',
    );
    api_plugin_register_hook(
        'icct_nms',
        'custom_login',
        'icct_nms_login_screen',
        'shared/services/login.php',
    );
    api_plugin_register_hook(
        'icct_nms',
        'login_options_navigate',
        'icct_nms_login_navigate',
        'shared/services/login.php',
    );
    api_plugin_register_hook(
        'icct_nms',
        'poller_bottom',
        'icct_nms_poller_bottom',
        'shared/services/polling.php',
    );
    // Remove the obsolete embedded-page adapter when upgrading an earlier preview.
    db_execute_prepared('DELETE FROM plugin_hooks WHERE name = ? AND hook = ? AND function = ?', [
        'icct_nms',
        'page_head',
        'icct_nms_user_groups_head',
    ]);
    api_plugin_register_hook(
        'icct_nms',
        'poller_output',
        'icct_nms_poller_output',
        'shared/services/polling.php',
    );
    api_plugin_register_hook(
        'icct_nms',
        'api_device_new',
        'icct_nms_syslog_device_created',
        'protocols/syslog/services/syslog_service.php',
    );
    api_plugin_register_hook(
        'icct_nms',
        'add_graph_template_to_host',
        'icct_nms_protocol_template_associated',
        'protocols/shared/services/template_lifecycle.php',
    );
    api_plugin_register_hook(
        'icct_nms',
        'run_data_query',
        'icct_nms_protocol_query_changed',
        'protocols/shared/services/query_lifecycle.php',
    );
    api_plugin_register_hook(
        'icct_nms',
        'create_complete_graph_from_template',
        'icct_nms_netflow_template_associated',
        'protocols/netflow/services/netflow_template_lifecycle.php',
    );
    foreach (
        [
            'device_remove' => 'icct_nms_snmp_device_removed',
            'api_device_save' => 'icct_nms_snmp_device_saved',
        ]
        as $hook => $callback
    ) {
        api_plugin_register_hook(
            'icct_nms',
            $hook,
            $callback,
            'protocols/snmp/services/sample_lifecycle.php',
        );
    }
    // Retire the login bridge registered in 1.4.23 on existing installations.
    db_execute_prepared('DELETE FROM plugin_hooks WHERE name=? AND hook=? AND `function`=?', [
        'icct_nms',
        'logout_pre_session_destroy',
        'icct_nms_auth_logout',
    ]);
    api_plugin_register_realm(
        'icct_nms',
        'installation.php,collectors.php,discovery.php,netflow.php,alarms.php,mib_repository.php,' .
            'topology_configuration.php,rack_placement.php,topology.php,inventory.php,device.php,' .
            'protocol.php,export.php,diagnostics.php,general_diagnosis.php,wizard_save.php,wizard_templates.php,discovery_selection.php,presets.php,' .
            'ports.php,syslog.php,ssh_terminal.php,ssh_console.php',
        'View ICCT NMS Device Mgmt',
        1,
    );
    api_plugin_register_realm('icct_nms', 'chat.php', 'Use ICCT NMS Chat', 1);
    require_once __DIR__ . '/shared/services/permissions.php';
    icct_nms_permissions_setup();
    $enabled ? api_plugin_enable_hooks('icct_nms') : api_plugin_disable_hooks('icct_nms');
    return true;
}
/** Keep ICCT configuration and core devices for a later reinstall. */
function plugin_icct_nms_uninstall() {}
