<?php

/**
 * Inventory controller: authenticate, load permitted saved devices and render the list.
 */

require dirname(__DIR__, 2) . '/shared/services/auth.php';
require_once dirname(__DIR__, 2) . '/shared/services/bootstrap.php';
require_once dirname(__DIR__, 2) . '/inventory/services/inventory.php';
try {
    icct_nms_backend();
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        icct_nms_post();
        if (!icct_nms_can('devices', 'edit') || !api_user_realm_auth('host.php')) {
            throw new RuntimeException('Device management permission required.');
        }
        require_once __DIR__ . '/../services/device_actions.php';
        try {
            $_SESSION['icct_nms_notice'] = icct_nms_inventory_action($_POST);
        } catch (Throwable $error) {
            cacti_log('ICCT NMS inventory action: ' . $error->getMessage(), false, 'ICCT NMS');
            $_SESSION['icct_nms_notice'] = 'Could not confirm the device change. Check the current device status and permissions.';
        }
        icct_nms_redirect('inventory/controllers/inventory.php');
        exit;
    }
    $devices = icct_nms_inventory();
    if (($_GET['view'] ?? '') === 'tree' && $devices) {
        icct_nms_redirect(
            'inventory/controllers/device.php?id=' . (int) $devices[0]['id'] . '&view=1&tree=1',
        );
    }
} catch (Throwable $error) {
    icct_nms_failure($error);
}
$title = 'Device Mgmt';
$management = is_realm_allowed(3) && icct_nms_can('devices', 'edit');
$notice = $_SESSION['icct_nms_notice'] ?? '';
unset($_SESSION['icct_nms_notice']);
require dirname(__DIR__, 2) . '/shared/templates/header.php';
if (($_GET['view'] ?? '') === 'tree') {
    $id = 0;
    require dirname(__DIR__, 2) . '/inventory/templates/inventory_tree.php';
    echo '<p class="empty-state">No devices available.</p></div></div>';
} else {
    require dirname(__DIR__, 2) . '/inventory/templates/list.php';
}
require dirname(__DIR__, 2) . '/shared/templates/footer.php';
