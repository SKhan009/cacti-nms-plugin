<?php /**
 * Shared Inventory shell with the actual authenticated account and assigned collector.
 */

require_once __DIR__ . '/../services/presentation.php';
require_once __DIR__ . '/../services/permissions.php';
$permissionSection = icct_nms_request_section(basename($_SERVER['SCRIPT_FILENAME'] ?? ''), $_GET);
$permissionReadOnly = $permissionSection && (!icct_nms_can($permissionSection, 'edit') || ($permissionSection === 'dashboard' && !icct_nms_can('widgets', 'edit')));
require_once __DIR__ . '/../services/shell_context.php';
$headerContext = icct_nms_shell_context(!empty($chatPage), $node ?? []);
$serverStatus = $headerContext['server_status'];
$collector = $headerContext['collector'];
if (isset($headerContext['user'])) {
    $user = $headerContext['user'];
} ?>
<!doctype html>
<html lang="en" data-refresh-seconds="<?= (int) $headerContext['refresh_seconds'] ?>">
    <head>
        <meta charset="utf-8" />
        <meta
            name="viewport"
            content="width=device-width,initial-scale=1" />
        <base href="<?= icct_nms_h($config['url_path'] . 'plugins/icct_nms/') ?>">
        <style>:root {<?php foreach (icct_nms_severity_colors() as $severity => $color): ?>
            --icct-severity-<?= strtolower($severity) ?>: <?= $color ?>;
        <?php endforeach; ?>}</style>
        <script>const icctSeverityColors = Object.freeze(<?= json_encode(icct_nms_severity_colors(), JSON_THROW_ON_ERROR) ?>);</script>
        <script src="shared/js/navigation.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/navigation.js'), 0, 12) ?>"></script>
        <script src="shared/js/browser-utils.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/browser-utils.js'), 0, 12) ?>"></script>
        <script src="shared/js/severity.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/severity.js'), 0, 12) ?>"></script>
        <title><?= icct_nms_h($title) ?> · ICCT NMS</title>
        <!-- Content version keeps deployed spacing changes fresh in cached browsers. -->
        <link
            rel="stylesheet"
            href="shared/css/inventory.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/inventory.css'), 0, 12) ?>" />
        <?php if (($activePreset ?? '') === 'site'): ?>
            <link
                rel="stylesheet"
                href="presets/css/sites.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../../presets/css/sites.css'), 0, 12) ?>" />
        <?php endif; ?>
        <?php if (!empty($installationPage)): ?>
            <link rel="stylesheet"
                href="installation/css/installation.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../../installation/css/installation.css'), 0, 12) ?>">
        <?php endif; ?>
        <?php if (
            !empty($mibRepositoryPage) &&
            ($mode ?? '') === 'list'
        ): ?>
            <link
                rel="stylesheet"
                href="protocols/snmp/mibs/css/mib-list.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../../protocols/snmp/mibs/css/mib-list.css'), 0, 12) ?>">
        <?php endif; ?>
        <?php if (
            !empty($mibRepositoryPage)
        ): ?>
            <link
                rel="stylesheet"
                href="protocols/snmp/mibs/css/mib-wizard.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../../protocols/snmp/mibs/css/mib-wizard.css'), 0, 12) ?>">
        <?php endif; ?>
        <?php if (!empty($mapPage)): ?>
            <link
                rel="stylesheet"
                href="shared/assets/vendor/leaflet/leaflet.css">
            <link
                rel="stylesheet"
                href="dashboard/map/css/map.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../../dashboard/map/css/map.css'), 0, 12) ?>">
            <link
                rel="stylesheet"
                href="dashboard/widgets/css/cards.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../../dashboard/widgets/css/cards.css'), 0, 12) ?>">
        <?php endif; ?>
        <link
            rel="stylesheet"
            href="shared/css/tables.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/tables.css'), 0, 12) ?>">
        <?php if (!empty($chatPage)): ?>
            <meta name="chat-token" content="<?= icct_nms_h($token) ?>">
            <link rel="stylesheet" href="chat/assets/chat.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../../chat/assets/chat.css'), 0, 12) ?>">
            <script src="chat/assets/chat.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../chat/assets/chat.js'), 0, 12) ?>" defer></script>
        <?php endif; ?>
    </head>
    <body data-plugin-readonly="<?= $permissionReadOnly ? 'true' : 'false' ?>" class="icct-inventory<?= !empty($chatPage) ? ' icct-chat' : '' ?>">
        <header class="topbar">
            <div class="header-menu">
                <button
                    class="icon-button"
                    type="button"
                    aria-label="Navigation menu"
                    aria-expanded="false">☰</button>
                <nav
                    class="header-menu-panel"
                    aria-label="Main navigation">
                    <a <?php if (!icct_nms_can('dashboard')): ?>hidden<?php endif; ?> href="dashboard/controllers/topology.php">Dashboard</a>
                    <a <?php if (!icct_nms_can('devices')): ?>hidden<?php endif; ?> href="inventory/controllers/inventory.php">Device Mgmt</a>
                    <?php if (api_user_realm_auth('chat.php')): ?>
                        <a <?php if (!icct_nms_can('chat')): ?>hidden<?php endif; ?> href="chat/controllers/chat.php">Chat</a>
                    <?php endif; ?>
                    <a <?php if (!icct_nms_can('alarms')): ?>hidden<?php endif; ?> href="alarms/controllers/alarms.php">Alarms</a>
                    <div class="installation-settings-menu" <?php if (!(icct_nms_can('networks') || icct_nms_can('discovered'))): ?>hidden<?php endif; ?>>
                        <button type="button" class="settings-menu-trigger" aria-expanded="false" aria-controls="automation-submenu">Automation</button>
                        <div class="settings-submenu" id="automation-submenu" hidden>
                            <?php if (is_realm_allowed(23)): ?>
                                <a <?php if (!icct_nms_can('networks')): ?>hidden<?php endif; ?> href="dashboard/topology/controllers/topology_configuration.php?tab=networks">Networks</a>
                                <a <?php if (!icct_nms_can('discovered')): ?>hidden<?php endif; ?> href="dashboard/topology/controllers/topology_configuration.php?tab=manual-discovery">Manual Device Discovery</a>
                            <?php endif; ?>
                            <a <?php if (!icct_nms_can('discovered')): ?>hidden<?php endif; ?> href="dashboard/topology/controllers/topology_configuration.php?tab=discovered">Discovered Devices</a>
                        </div>
                    </div>
                    <div class="installation-settings-menu" <?php if (!(icct_nms_can('widgets') || icct_nms_can('topology') || icct_nms_can('diagnosis'))): ?>hidden<?php endif; ?>>
                        <button type="button" class="settings-menu-trigger" aria-expanded="false" aria-controls="configuration-submenu">Configuration</button>
                        <div class="settings-submenu" id="configuration-submenu" hidden>
                            <a <?php if (!icct_nms_can('widgets')): ?>hidden<?php endif; ?> href="dashboard/controllers/topology.php?configure=1">Widget Configuration</a>
                            <a <?php if (!icct_nms_can('topology')): ?>hidden<?php endif; ?> href="dashboard/topology/controllers/topology_configuration.php">Topology Configuration</a>
                            <?php if (is_realm_allowed(3)): ?>
                                <a <?php if (!icct_nms_can('diagnosis')): ?>hidden<?php endif; ?> href="inventory/diagnostics/controllers/general_diagnosis.php">General Diagnosis</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <a <?php if (!icct_nms_can('presets')): ?>hidden<?php endif; ?> href="presets/controllers/presets.php#segment">Presets</a>
                    <?php if ((is_realm_allowed(1) && (icct_nms_can('users') || icct_nms_can('user_groups'))) || (is_realm_allowed(15) && icct_nms_can('authentication'))): ?>
                        <div class="installation-settings-menu">
                            <button type="button" class="settings-menu-trigger" aria-expanded="false" aria-controls="user-setting-submenu">User Setting</button>
                            <div class="settings-submenu" id="user-setting-submenu" hidden>
                                <?php if (is_realm_allowed(1)): ?>
                                    <a <?php if (!icct_nms_can('user_groups')): ?>hidden<?php endif; ?> href="user_groups/controllers/user_groups.php">User Groups</a>
                                    <a <?php if (!icct_nms_can('users')): ?>hidden<?php endif; ?> href="users/controllers/users.php">Users</a>
                                <?php endif; ?>
                                <?php if (is_realm_allowed(15)): ?>
                                    <a <?php if (!icct_nms_can('authentication')): ?>hidden<?php endif; ?> href="authentication/controllers/authentication.php">Authentication</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <div class="installation-settings-menu" <?php if (!(icct_nms_can('mib_files'))): ?>hidden<?php endif; ?>>
                        <button type="button" class="settings-menu-trigger" aria-expanded="false" aria-controls="mib-repo-submenu">MIB Repository</button>
                        <div class="settings-submenu" id="mib-repo-submenu" hidden>
                            <a <?php if (!icct_nms_can('mib_files')): ?>hidden<?php endif; ?> href="protocols/snmp/mibs/controllers/mib_repository.php">MIB Files</a>
                        </div>
                    </div>
                    <?php if (is_realm_allowed(26) && icct_nms_can('installation')): ?>
                        <div class="installation-settings-menu">
                            <button
                                type="button"
                                class="settings-menu-trigger"
                                aria-expanded="false"
                                aria-controls="settings-submenu">Settings</button>
                            <div
                                class="settings-submenu"
                                id="settings-submenu"
                                hidden>
                                <a <?php if (!icct_nms_can('installation')): ?>hidden<?php endif; ?> href="installation/controllers/installation.php">Installation Checks
                                </a>
                            </div>
                        </div>
                    <?php endif; ?>
                </nav>
            </div>
            <div class="brand">
                <a
                    class="brand-home"
                    href="dashboard/controllers/topology.php"
                    aria-label="DRDO — Dashboard">
                    <img
                        class="brand-logo brand-logo-drdo"
                        src="shared/assets/images/drdo-logo.svg"
                        alt="DRDO"
                        width="34"
                        height="34">
                </a>
                <a
                    class="brand-home"
                    href="dashboard/controllers/topology.php"
                    aria-label="Bharat Electronics — Dashboard">
                    <img
                        class="brand-logo brand-logo-bel"
                        src="shared/assets/images/bharat-electronics-logo.svg"
                        alt="Bharat Electronics"
                        width="128"
                        height="34">
                </a>
            </div>
            <div class="station">
                <strong title="Cacti server">
                    <span
                        class="status-dot"
                        aria-hidden="true"></span><?= icct_nms_h($serverStatus['hostname']) ?>

                </strong>
                <span><?= icct_nms_h($collector) ?> · Poller <?= icct_nms_h(read_config_option('poller_interval')) ?> sec</span>
            </div>
            <div
                class="system-metrics"
                aria-label="Cacti server resource usage">
                <?php foreach (
                    ['cpu' => 'CPU', 'ram' => 'RAM', 'disk' => 'DISK'] as $metric => $label
                ): ?>
                    <span title="<?= $label === 'DISK' ? 'Cacti filesystem usage' : 'Cacti server ' . $label . ' usage' ?>"><?= $label ?>: <?= $serverStatus[$metric] === null ? '—' : icct_nms_h($serverStatus[$metric]) . '%' ?></span>
                <?php endforeach; ?>
            </div>
            <?php if (icct_nms_can_view_backend()): ?>
            <a
                class="cacti-backend-button"
                href="<?= icct_nms_h($config['url_path']) ?>index.php">Cacti Backend</a>
            <?php endif; ?>
            <details class="profile-menu">
            <summary class="profile" aria-label="Account menu">
                <svg
                    class="user-avatar"
                    viewBox="0 0 32 32"
                    aria-hidden="true">
                    <circle
                        cx="16"
                        cy="16"
                        r="14" />
                    <circle
                        cx="16"
                        cy="12"
                        r="5"
                        fill="currentColor"
                        stroke="none" />
                    <path
                        d="M7 26v-3a9 9 0 0 1 18 0v3"
                        fill="currentColor"
                        stroke="none" />
                </svg>
                <span>
                    <strong><?= icct_nms_h($user['username']) ?></strong>
                    <small><?= icct_nms_h($user['full_name']) ?></small>
                </span>
                <span class="profile-menu-caret" aria-hidden="true">⌄</span>
            </summary>
            <nav class="profile-dropdown" aria-label="Account actions">
                <?php if (is_realm_allowed(20)): ?>
                    <a href="profile/controllers/profile.php">Profile</a>
                <?php endif; ?>
                <?php if ($headerContext['can_change_password']): ?>
                    <a href="<?= icct_nms_h($config['url_path']) ?>auth_changepassword.php">Change Password</a>
                <?php endif; ?>
                <a class="profile-logout" href="<?= icct_nms_h($config['url_path']) ?>logout.php">Logout</a>
            </nav>
            </details>
        </header>
        <main class="workspace">
            <section class="device-panel">
                <?php if (!empty($error)): ?>
                    <p
                        class="feedback error"
                        role="alert"><?= icct_nms_h($error) ?></p>
                <?php endif; ?>
                <?php if (!empty($notice)): ?>
                    <p
                        class="feedback"
                        role="status"><?= icct_nms_h($notice) ?></p>
                <?php endif; ?>
