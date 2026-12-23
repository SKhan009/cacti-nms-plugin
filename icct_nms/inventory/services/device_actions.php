<?php

/** Called only after the inventory controller checks the session, CSRF and edit realms. */
function icct_nms_inventory_action(array $input): string
{
    global $config;
    $action = $input['device_action'] ?? '';
    $raw = $input['device_id'] ?? '';
    if (!is_string($raw) || !ctype_digit($raw) || (string)(int)$raw !== $raw || (int)$raw < 1 ||
        !in_array($action, ['enable','disable','delete'], true) ||
        ($input['confirmed'] ?? '') !== 'yes') {
        throw new InvalidArgumentException('Invalid device action.');
    }
    $id = (int)$raw;
    // Reload through the inventory ACL, even if this device was visible at page load.
    $host = icct_nms_device($id);
    $identity = hash('sha256', $host['description'] . "\0" . $host['hostname']);
    if (($input['device_identity'] ?? '') !== $identity) {
        throw new RuntimeException('The selected device changed. Reload its details.');
    }
    $choice = $input['delete_type'] ?? '';
    if ($action === 'delete' && !in_array($choice, ['1','2'], true)) {
        throw new InvalidArgumentException('Select how to handle associated data.');
    }
    foreach (['api_automation','api_data_source','api_device','api_graph','api_tree','data_query',
              'html_tree','ping','poller','reports','snmp','template','utility'] as $library) {
        require_once $config['base_path'] . '/lib/' . $library . '.php';
    }
    if ($action === 'delete') {
        // Cacti runs device_remove hooks and handles remote poller propagation.
        api_device_remove_multi([$id], (int)$choice);
    } elseif ($action === 'enable') {
        api_device_enable_devices([$id]);
    } else {
        api_device_disable_devices([$id]);
    }
    $remaining = db_fetch_cell_prepared(
        "SELECT COUNT(*) FROM host WHERE id=? AND deleted=''" .
        ($action === 'delete' ? '' : " AND disabled=?"),
        $action === 'delete' ? [$id] : [$id, $action === 'enable' ? '' : 'on']
    );
    if ((string)$remaining !== ($action === 'delete' ? '0' : '1')) {
        throw new RuntimeException('Cacti did not confirm the requested device state.');
    }
    return $host['description'] . ' ' . ['delete'=>'deleted','enable'=>'enabled','disable'=>'disabled'][$action] . '.';
}
