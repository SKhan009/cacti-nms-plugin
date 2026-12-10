<?php
/** Isolated authorization contract tests; no live database or account changes. */
require __DIR__ . '/../services/permissions.php';
$allowed = [];
function db_fetch_assoc($sql)
{
    $rows = [];
    $id = 1000;
    foreach (icct_nms_permission_sections() as $section => $label) {
        foreach (['view', 'edit'] as $access) {
            $rows[] = ['id' => ++$id, 'file' => "icct_permission_{$section}_{$access}.php"];
        }
    }
    return $rows;
}
function is_realm_allowed($id)
{
    return in_array($id, $GLOBALS['allowed'], true);
}
function check_permission($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}
$ids = icct_nms_permission_ids();
foreach (icct_nms_permission_sections() as $section => $label) {
    $allowed = [];
    check_permission(
        !icct_nms_can($section) && !icct_nms_can($section, 'edit'),
        "$label denied without grants",
    );
    $parent = icct_nms_permission_parent($section);
    $allowed = [$ids[$section]['view']];
    if ($parent) {
        $allowed[] = $ids[$parent]['view'];
    }
    check_permission(
        icct_nms_can($section) && !icct_nms_can($section, 'edit'),
        "$label View cannot edit",
    );
    $allowed = [$ids[$section]['edit']];
    if ($parent) {
        $allowed[] = $ids[$parent]['edit'];
    }
    check_permission(
        icct_nms_can($section) && icct_nms_can($section, 'edit'),
        "$label Edit includes View",
    );
}
foreach (
    [
        'users.php',
        'user_groups.php',
        'authentication.php',
        'device.php',
        'topology.php',
        'presets.php',
        'chat.php',
        'alarms.php',
        'mib_repository.php',
        'installation.php',
        'topology_configuration.php',
    ]
    as $file
) {
    check_permission(icct_nms_request_section($file) !== null, "$file mapped to a section");
    check_permission(
        icct_nms_request_access($file, 'POST', [], []) === 'edit',
        "$file writes require Edit",
    );
}
check_permission(
    icct_nms_request_section('topology_configuration.php', ['tab' => 'networks']) === 'networks',
    'Networks use Automation',
);
check_permission(
    icct_nms_request_section('topology.php', ['configure' => '1']) === 'widgets',
    'Widget configuration uses Configuration',
);
check_permission(
    icct_nms_request_access('ssh_console.php', 'GET', [], []) === 'edit',
    'SSH requires Edit even on GET',
);
check_permission(
    icct_nms_request_access('device.php', 'POST', [], ['action' => 'fault_parameter_read']) ===
        'view',
    'Read-only diagnostic request accepts View',
);
check_permission(
    icct_nms_request_access('device.php', 'POST', [], ['action' => 'save']) === 'edit',
    'Device writes reject View',
);

check_permission(
    icct_nms_operation_section(
        'topology_configuration.php',
        'POST',
        ['tab' => 'networks'],
        ['action' => 'save'],
    ) === 'topology',
    'Spoofed Automation tab cannot authorize Configuration writes',
);
check_permission(
    icct_nms_operation_section(
        'topology_configuration.php',
        'POST',
        [],
        ['action' => 'run_network'],
    ) === 'networks',
    'Network operations require Automation regardless of tab',
);
check_permission(
    icct_nms_operation_section(
        'topology.php',
        'POST',
        [],
        ['dashboard_preferences' => '1', 'topology_positions' => '1'],
    ) === 'topology',
    'Dashboard preferences cannot conceal topology writes',
);
check_permission(
    icct_nms_operation_section('topology.php', 'POST', [], ['dashboard_preferences' => '1']) ===
        'widgets',
    'Dashboard preferences require Widget Configuration permissions',
);

$allowed = [$ids['configuration']['edit']];
check_permission(!icct_nms_can('widgets'), 'Parent grant alone cannot bypass submenu restrictions');
$allowed = [$ids['widgets']['edit']];
check_permission(!icct_nms_can('widgets'), 'Submenu requires its parent permission');
check_permission(
    icct_nms_operation_section(
        'topology_configuration.php',
        'POST',
        ['tab' => 'networks'],
        ['action' => 'refresh_neighbours'],
    ) === 'discovered',
    'Discovered actions cannot use Networks permission',
);
