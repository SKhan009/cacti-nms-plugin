<?php
/** Section restrictions complement Cacti realms; they never bypass core authorization. */
function icct_nms_permission_sections(): array
{
    return [
        'dashboard' => 'Dashboard',
        'devices' => 'Device Management',
        'chat' => 'Chat',
        'alarms' => 'Alarms',
        'automation' => 'Automation',
        'networks' => 'Automation / Networks',
        'discovered' => 'Automation / Discovered Devices',
        'configuration' => 'Configuration',
        'widgets' => 'Configuration / Widget Configuration',
        'topology' => 'Configuration / Topology Configuration',
        'diagnosis' => 'Configuration / General Diagnosis',
        'presets' => 'Presets',
        'users' => 'Users',
        'user_groups' => 'User Groups',
        'authentication' => 'Authentication',
        'mibs' => 'MIB Repository',
        'mib_files' => 'MIB Repository / MIB Files',
        'settings' => 'Settings',
        'installation' => 'Settings / Installation Checks',
    ];
}
function icct_nms_permission_parent(string $section): ?string
{
    return match ($section) {
        'networks', 'discovered' => 'automation',
        'widgets', 'topology', 'diagnosis' => 'configuration',
        'mib_files' => 'mibs',
        'installation' => 'settings',
        default => null,
    };
}
function icct_nms_permission_ids(): array
{
    $ids = [];
    foreach (
        db_fetch_assoc(
            "SELECT id, file FROM plugin_realms WHERE plugin='icct_nms' AND file LIKE 'icct_permission_%'",
        )
        as $row
    ) {
        if (preg_match('/^icct_permission_(.+)_(view|edit)\.php$/D', $row['file'], $match)) {
            $ids[$match[1]][$match[2]] = (int) $row['id'] + 100;
        }
    }
    return $ids;
}
function icct_nms_can(string $section, string $access = 'view'): bool
{
    $parent = icct_nms_permission_parent($section);
    if ($parent && !icct_nms_can($parent, $access)) {
        return false;
    }
    static $ids;
    $ids ??= icct_nms_permission_ids();
    if (!isset($ids[$section][$access])) {
        return false;
    }
    return is_realm_allowed($ids[$section][$access]) ||
        ($access === 'view' &&
            isset($ids[$section]['edit']) &&
            is_realm_allowed($ids[$section]['edit']));
}
/** Visibility of the plugin's Cacti Backend shortcut; native Cacti realms still apply. */
function icct_nms_can_view_backend(): bool
{
    $realm = (int) db_fetch_cell(
        "SELECT id + 100 FROM plugin_realms WHERE plugin='icct_nms' AND file='icct_backend_view.php'",
    );
    return $realm > 0 && is_realm_allowed($realm) && is_realm_allowed(8);
}

/** Stable virtual realm filenames keep native controller mappings intact. */
function icct_nms_permissions_setup(): void
{
    $backendExists = db_fetch_cell(
        "SELECT id FROM plugin_realms WHERE plugin='icct_nms' AND file='icct_backend_view.php'",
    );
    api_plugin_register_realm('icct_nms', 'icct_backend_view.php', 'View Cacti Backend', false);
    if (!$backendExists) {
        $backendRealm = (int) db_fetch_cell(
            "SELECT id + 100 FROM plugin_realms WHERE plugin='icct_nms' AND file='icct_backend_view.php'",
        );
        foreach (
            ['user_auth_realm' => 'user_id', 'user_auth_group_realm' => 'group_id']
            as $table => $owner
        ) {
            if (
                !db_execute_prepared(
                    "INSERT IGNORE INTO $table ($owner, realm_id) SELECT $owner, ? FROM $table WHERE realm_id=8",
                    [$backendRealm],
                )
            ) {
                throw new RuntimeException('Could not initialize Cacti Backend visibility.');
            }
        }
    }

    $legacy = (int) db_fetch_cell(
        "SELECT id + 100 FROM plugin_realms WHERE plugin='icct_nms' AND FIND_IN_SET('inventory.php', file)",
    );
    $chat = (int) db_fetch_cell(
        "SELECT id + 100 FROM plugin_realms WHERE plugin='icct_nms' AND file='chat.php'",
    );
    foreach (icct_nms_permission_sections() as $section => $label) {
        $source = match ($section) {
            'users', 'user_groups' => 1,
            'authentication' => 15,
            'settings' => 26,
            'chat' => $chat,
            default => $legacy,
        };
        foreach (['view', 'edit'] as $access) {
            $parent = icct_nms_permission_parent($section);
            if ($parent) {
                $source = (int) db_fetch_cell_prepared(
                    'SELECT id + 100 FROM plugin_realms WHERE plugin=? AND file=?',
                    ['icct_nms', 'icct_permission_' . $parent . '_' . $access . '.php'],
                );
            }
            $file = 'icct_permission_' . $section . '_' . $access . '.php';
            $exists = db_fetch_cell_prepared(
                'SELECT id FROM plugin_realms WHERE plugin=? AND file=?',
                ['icct_nms', $file],
            );
            api_plugin_register_realm(
                'icct_nms',
                $file,
                'ICCT NMS: ' . $label . ' — ' . ucfirst($access),
                false,
            );
            if (!$exists && $source) {
                $realm = (int) db_fetch_cell_prepared(
                    'SELECT id + 100 FROM plugin_realms WHERE plugin=? AND file=?',
                    ['icct_nms', $file],
                );
                foreach (['user_auth_realm', 'user_auth_group_realm'] as $table) {
                    $owner = $table === 'user_auth_realm' ? 'user_id' : 'group_id';
                    // Existing core checks still restrict edits. This adds no new effective access.
                    if (
                        !db_execute_prepared(
                            "INSERT IGNORE INTO $table ($owner, realm_id) SELECT $owner, ? FROM $table WHERE realm_id=?",
                            [$realm, $source],
                        )
                    ) {
                        throw new RuntimeException('Could not migrate plugin section permissions.');
                    }
                }
            }
        }
    }
}
function icct_nms_request_section(string $file, array $query = []): ?string
{
    return match ($file) {
        'topology.php' => isset($query['configure']) ? 'widgets' : 'dashboard',
        'topology_configuration.php' => match ($query['tab'] ?? '') {
            'networks' => 'networks',
            'discovered', 'manual-discovery' => 'discovered',
            default => 'topology',
        },
        'inventory.php',
        'device.php',
        'wizard_save.php',
        'wizard_templates.php',
        'export.php',
        'ports.php',
        'protocol.php',
        'netflow.php',
        'syslog.php',
        'ssh_terminal.php',
        'ssh_console.php',
        'diagnostics.php'
            => 'devices',
        'general_diagnosis.php' => 'diagnosis',
        'discovery.php', 'collectors.php' => 'networks',
        'discovery_selection.php' => 'discovered',
        'presets.php', 'rack_placement.php' => 'presets',
        'chat.php' => 'chat',
        'alarms.php' => 'alarms',
        'users.php' => 'users',
        'user_groups.php' => 'user_groups',
        'authentication.php' => 'authentication',
        'mib_repository.php' => 'mib_files',
        'installation.php' => 'installation',
        default => null,
    };
}
function icct_nms_request_access(string $file, string $method, array $query, array $post): string
{
    if ($file === 'topology.php' && isset($query['discover_cacti_peers'])) {
        return 'edit';
    }
    // Interactive SSH can execute commands even when opened using GET.
    if (in_array($file, ['ssh_terminal.php', 'ssh_console.php'], true)) {
        return 'edit';
    }
    if (in_array($method, ['GET', 'HEAD'], true)) {
        return 'view';
    }
    // Explicitly read-only POST endpoints retain their existing CSRF and object checks.
    if ($file === 'device.php' && ($post['action'] ?? '') === 'fault_parameter_read') {
        return 'view';
    }
    if (
        $file === 'chat.php' &&
        in_array($post['action'] ?? '', ['read', 'download_attachment'], true)
    ) {
        return 'view';
    }
    return 'edit';
}
function icct_nms_operation_section(
    string $file,
    string $method,
    array $query,
    array $post,
): ?string {
    $section = icct_nms_request_section($file, $query);
    if ($file === 'topology_configuration.php' && $method === 'POST') {
        $section = match ($post['action'] ?? '') {
            'refresh_neighbours', 'cancel_scan', 'retry_scan', 'manual_scan' => 'discovered',
            'enable_network',
            'disable_network',
            'cancel_network',
            'save_network',
            'run_network'
                => 'networks',
            default => 'topology',
        };
    }
    if ($file === 'topology.php' && $method === 'POST') {
        $section =
            isset($post['dashboard_preferences']) && !isset($post['topology_positions'])
                ? 'widgets'
                : 'topology';
    }

    return $section;
}
function icct_nms_enforce_section(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    $file = basename($_SERVER['SCRIPT_FILENAME'] ?? '');
    $section = icct_nms_operation_section(
        $file,
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        $_GET,
        $_POST,
    );
    if (!$section) {
        return;
    }
    $access = icct_nms_request_access($file, $_SERVER['REQUEST_METHOD'] ?? 'GET', $_GET, $_POST);
    if (!icct_nms_can($section, $access)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        exit(
            'You do not have ' .
                $access .
                ' permission for ' .
                icct_nms_permission_sections()[$section] .
                '.'
        );
    }
}
