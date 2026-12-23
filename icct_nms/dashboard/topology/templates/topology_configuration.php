<?php

/** Topology settings and validation feedback are rendered from the controller view model. */
require_once dirname(__DIR__, 3) . '/shared/services/discovery_presentation.php';
$discoveryValue = static function ($value) {
    $value = trim((string) $value);
    return in_array(strtolower($value), ['', '—', 'unknown', 'unknown hostname', 'unnamed neighbour', 'not detected', 'not reported'], true)
        ? '-' : $value;
};
$discoveredIdentity = static function ($name, $address) use ($discoveryValue) {
    $name = $discoveryValue($name);
    $address = $discoveryValue($address);
    $hostname = $name !== $address ? $name : '-';
    echo '<span class="discovered-hostname">' . icct_nms_h($hostname) . '</span>';
    echo '<span class="discovered-address">' . icct_nms_h($address) . '</span>';
};
$connectionEndpoint = static function ($name, $port, $address = '') {
    $name = trim((string) $name);
    $address = trim((string) $address);
    if ($name === '' || $name === 'Unknown') {
        $name = $address !== '' ? $address : 'Not identified';
    }
    if ($address !== '' && strcasecmp($name, $address) !== 0) {
        $name .= ' (' . $address . ')';
    }
    $port = trim((string) $port);
    echo '<span>' . icct_nms_h($name) . '</span><br>' . icct_nms_h($port === '' ? 'Not specified' : $port);
};
$connectionFieldHelp = static function ($label, $text) { ?>
    <span
        class="field-info"
        tabindex="0"
        role="img"
        aria-label="Information about <?= icct_nms_h($label) ?>"
        data-tooltip="<?= icct_nms_h($text) ?>">
        <svg
            viewBox="0 0 20 20"
            aria-hidden="true">
            <circle
                cx="10"
                cy="10"
                r="8" />
            <path d="M10 9v5M10 6v.5" />
        </svg>
    </span>
<?php };
$rowIcon = static function ($name) {
    $paths = [
        'edit' => '<path d="m16 3 5 5L8 21l-5 1 1-5ZM14 5l5 5"/>',
        'remove' => '<path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/>',
        'configure' => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M7 8h10M7 16h10M10 5v6M14 13v6"/>',
        'view' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
        'add' => '<path d="M12 5v14M5 12h14"/>',
        'run' => '<path d="m8 4 12 8-12 8Z"/>',
        'pause' => '<path d="M7 4h3v16H7ZM14 4h3v16h-3Z"/>',
        'cancel' => '<path d="m6 6 12 12M18 6 6 18"/>',
        'retry' => '<path d="M3 10a9 9 0 1 1 1 7M3 4v6h6"/>',
    ];
    echo '<svg viewBox="0 0 24 24" aria-hidden="true">' . $paths[$name] . '</svg>';
};
$connectionDeviceActions = static function ($id) use ($management, $rowIcon) {
    if (!$management || $id < 1) {
        return;
    }
    ?>
    <a
        class="icon-button"
        href="inventory/controllers/device.php?id=<?= (int) $id ?>#protocol"
        aria-label="Device Configuration"
        title="Device Configuration">
        <?php $rowIcon('configure'); ?>
    </a>
<?php
};
$scanResultAction = static function ($d) use ($management, $rowIcon) {
    if (!$management) {
        return;
    }
    if (!empty($d['ambiguous'])) { ?>
        <a
            class="icon-button"
            href="inventory/controllers/inventory.php"
            aria-label="Review matches"
            title="Review matches">
            <?php $rowIcon('view'); ?>
        </a>
    <?php } elseif ($d['host_id']) { ?>
        <a
            class="icon-button"
            href="inventory/controllers/device.php?id=<?= (int) $d['host_id'] ?>"
            aria-label="Configure"
            title="Configure">
            <?php $rowIcon('edit'); ?>
        </a>
    <?php } elseif ($d['reachable']) { ?>
        <a
            class="icon-button"
            href="inventory/controllers/discovery_selection.php?discovery_results%5B%5D=<?= (int) $d['id'] ?>"
            aria-label="Review / Add"
            title="Review / Add">
            <?php $rowIcon('add'); ?>
        </a>
<?php }
    };
?>
<section class="topology-configuration">
    <?php if ($tab !== 'discovered'): ?>
    <div class="titlebar">
        <h1><?= icct_nms_h($title) ?></h1>
        <?php if ($tab === 'connections'): ?>
            <a class="button" href="dashboard/controllers/topology.php">View Topology</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($tab === 'connections' || $tab === 'map'): ?>
        <nav class="presets-tabs" aria-label="Topology configuration">
            <a href="dashboard/topology/controllers/topology_configuration.php?tab=connections" <?= $tab === 'connections' ? 'aria-current="page"' : '' ?>>Network Topology</a>
            <?php if ($management): ?>
                <a href="dashboard/topology/controllers/topology_configuration.php?tab=map" <?= $tab === 'map' ? 'aria-current="page"' : '' ?>>Map Topology</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
    <?php if ($tab === 'connections'): ?>
        <h2>Manual device connections</h2>
        <?php if ($management): ?>
            <form
                method="post"
                class="topology-config-form"
                action="dashboard/topology/controllers/topology_configuration.php?tab=connections">
                <?php icct_nms_token(); ?>
                <input
                    type="hidden"
                    name="action"
                    value="save_link">
                <input
                    type="hidden"
                    name="link_id"
                    value="<?= icct_nms_h($edit['link_id'] ?? ($_GET['edit'] ?? '')) ?>">
                <div class="form-grid">
                    <?php foreach (['source' => 'Source Device', 'target' => 'Target Device'] as $key => $label): ?>
                        <div class="field">
                            <label for="<?= $key ?>"><?= $label ?> * <span
                                    class="field-info"
                                    tabindex="0"
                                    role="img"
                                    aria-label="<?= $key === 'source'
                                        ? 'Choose the device where the connection starts. Search by device name or address.'
                                        : 'Choose the connected device. It must be different from the source device. Search by name or address.' ?>"
                                    data-tooltip="<?= $key === 'source'
                                        ? 'Choose the device where the connection starts. Search by device name or address.'
                                        : 'Choose the connected device. It must be different from the source device. Search by name or address.' ?>">
                                    <svg
                                        viewBox="0 0 20 20"
                                        aria-hidden="true">
                                        <circle
                                            cx="10"
                                            cy="10"
                                            r="8" />
                                        <path d="M10 9v5M10 6v.5" />
                                    </svg>
                                </span>
                            </label>
                            <select
                                class="connection-device-select"
                                id="<?= $key ?>"
                                name="<?= $key ?>"
                                required>
                                <option value="">Select device</option>
                                <?php foreach ($devices as $d): ?>
                                    <option
                                        value="<?= (int) $d['id'] ?>"
                                        data-address="<?= icct_nms_h($d['hostname'] ?? '') ?>"
                                        <?= (int) ($edit[$key] ?? 0) === (int) $d['id'] ? 'selected' : '' ?>><?= icct_nms_h($d['description']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endforeach; ?>
                    <div class="field">
                        <label for="profile">Network Connection * <?php $connectionFieldHelp(
                            'Network Connection',
                            'Choose a preset from Presets → Network Connections, such as Ethernet or Fiber. The ' .
                                'preset controls how this connection is drawn in topology.',
                        ); ?></label>
                        <select
                            id="profile"
                            name="profile"
                            required>
                            <option value="">Select connection type</option>
                            <?php foreach ($profiles as $key => $p): ?>
                                <option
                                    value="<?= icct_nms_h($key) ?>"
                                    <?= ($edit['profile'] ?? '') === $key ? 'selected' : '' ?>><?= icct_nms_h($p['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php foreach (['source' => 'Source Port', 'target' => 'Target Port'] as $end => $label): ?>
                        <?php
                        $deviceId = (int) ($edit[$end] ?? 0);
                        $choices = $deviceId && isset($byId[$deviceId])
                            ? icct_nms_link_interface_choices($deviceId) : ['interfaces' => [], 'message' => 'Select a device first.'];
                        $manual = !empty($edit[$end . '_manual']) || ($edit[$end . '_ifindex'] ?? '') === 'manual';
                        $index = (int) ($edit[$end . '_ifindex'] ?? 0);
                        $identity = $edit[$end . '_identity'] ?? '';
                        // Upgrade legacy labels only when the current snapshot contains one exact match.
                        if (!$manual && !$index && !empty($edit[$end . '_port'])) {
                            $matches = array_values(array_filter($choices['interfaces'],
                                fn($port) => in_array($edit[$end . '_port'], [$port['name'], $port['description']], true)));
                            if (count($matches) === 1) {
                                $index = $matches[0]['index'];
                                $identity = $matches[0]['identity'];
                            }
                        }
                        $mapped = false;
                        ?>
                        <div class="field">
                            <label for="<?= $end ?>_port"><?= $label ?> <?php $connectionFieldHelp(
                                $label, 'Choose a collected interface for monitoring or enter a port name for documentation only.',
                            ); ?></label>
                            <select id="<?= $end ?>_port" name="<?= $end ?>_ifindex"
                                title="<?= icct_nms_h($choices['message']) ?>"
                                aria-description="<?= icct_nms_h($choices['message']) ?>"
                                data-interface-picker="<?= $end ?>"
                                data-interface-device="<?= $deviceId ?: '' ?>"
                                data-selected-index="<?= $index ?>"
                                data-selected-identity="<?= icct_nms_h($identity) ?>">
                                <option value="0">Interface not mapped</option>
                                <option value="manual" <?= $manual ? 'selected' : '' ?>>Enter port name</option>
                                <?php if ($deviceId && !$choices['interfaces']): ?>
                                    <option disabled><?= icct_nms_h($choices['message'] ?: 'No collected interfaces available') ?></option>
                                <?php endif; ?>
                                <?php foreach ($choices['interfaces'] as $port): ?>
                                    <?php $selected = $index === $port['index'] && $identity === $port['identity']; $mapped = $mapped || $selected; ?>
                                    <option value="<?= $port['index'] ?>" data-identity="<?= icct_nms_h($port['identity']) ?>"
                                        <?= $selected ? 'selected' : '' ?>><?= icct_nms_h($port['name'] . ' · ifIndex ' . $port['index'] . ($port['alias'] !== '' ? ' · ' . $port['alias'] : '') . (!empty($port['inventory']) ? ' · Inventory' : '')) ?></option>
                                <?php endforeach; ?>
                                <?php if ($index && !$mapped): ?>
                                    <option value="<?= $index ?>" selected disabled>Saved interface changed or unavailable — select again</option>
                                <?php endif; ?>
                            </select>
                            <input name="<?= $end ?>_label" maxlength="128" aria-label="<?= $label ?> name"
                                placeholder="Port name (unmonitored)" <?= $manual ? 'required' : 'hidden disabled' ?>
                                value="<?= icct_nms_h($edit[$end . '_label'] ?? ($manual ? ($edit[$end . '_port'] ?? '') : '')) ?>">
                            <small data-interface-message="<?= $end ?>" role="status" aria-live="polite"><?= icct_nms_h($choices['message']) ?></small>
                            <input type="hidden" name="<?= $end ?>_identity" value="<?= icct_nms_h($identity) ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="type-editor-actions">
                    <a
                        class="button"
                        href="<?= icct_nms_h(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) ?>?tab=connections">Cancel</a>
                    <button type="submit" class="button primary">Save Connection</button>
                </div>
            </form>
        <?php endif; ?>
        <h2>Manual connections and automatically detected devices</h2>
        <div class="topology-discovery-filters connection-filters">
            <div class="field">
                <label for="connectionSearch">Search connections</label>
                <input
                    type="search"
                    id="connectionSearch"
                    placeholder="Device, address, port or method">
            </div>
            <div class="field">
                <label for="connectionOrigin">Connection source</label>
                <select id="connectionOrigin">
                    <option value="">All connections</option>
                    <option>Manual</option>
                    <option>Automatic</option>
                </select>
            </div>
        </div>
        <div class="topology-table-scroll">
            <table
                class="action-table site-table"
                id="connectionResults">
                <thead>
                    <tr>
                        <th>Source / Port</th>
                        <th>Target / Port</th>
                        <th>Connection / Method</th>
                        <th>Source</th>
                        <th>Status</th>
                        <th>Last Detected</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($links as $key => $link): ?>
                        <tr data-origin="Manual">
                            <td><?php $connectionEndpoint($byId[$link['source']]['description'], $link['source_port']); ?></td>
                            <td><?php $connectionEndpoint($byId[$link['target']]['description'], $link['target_port']); ?></td>
                            <td><?= icct_nms_h($profiles[$link['profile']]['name'] ?? 'Custom') ?></td>
                            <td>Manual</td>
                            <td>
                                <span class="device-status other">Configured</span>
                            </td>
                            <td>—</td>
                            <td>
                                <div class="topology-row-actions">
                                    <?php if ($management): ?>
                                        <a
                                            class="icon-button"
                                            href="<?= icct_nms_h(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) ?>?tab=connections&amp;edit=<?= icct_nms_h($key) ?>"
                                            aria-label="Edit"
                                            title="Edit">
                                            <?php $rowIcon('edit'); ?>
                                        </a>
                                        <form
                                            method="post"
                                            class="topology-inline-form"
                                            data-confirm-action="Remove connection"
                                            data-confirm-text="<?= icct_nms_h('Remove the manual connection between ' . $byId[$link['source']]['description'] . ' (' . $link['source_port'] . ') and ' . $byId[$link['target']]['description'] . ' (' . $link['target_port'] . ')? Both devices will stay in inventory.') ?>">
                                            <?php icct_nms_token(); ?>
                                            <input
                                                type="hidden"
                                                name="action"
                                                value="delete_link">
                                            <input
                                                type="hidden"
                                                name="link_id"
                                                value="<?= icct_nms_h($key) ?>">
                                            <button
                                                class="icon-button"
                                                aria-label="Remove connection"
                                                title="Remove connection">
                                                <?php $rowIcon('remove'); ?>
                                            </button>
                                        </form>
                                    <?php $connectionDeviceActions((int)$link['source']); endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($observations as $d): ?>
                        <tr
                            data-origin="Automatic"
                            data-reporter-id="<?= (int) $d['reporter_id'] ?>">
                            <td><?php $connectionEndpoint($d['reporter'], $d['port']); ?></td>
                            <td><?php $connectionEndpoint($d['name'], $d['remote_port'], $d['address']); ?></td>
                            <td><?= icct_nms_h($d['protocol']) ?><div><?= icct_nms_h($d['detail']) ?></div>
                            </td>
                            <td>Automatic</td>
                            <td>
                                <span class="device-status <?= $d['status'] === 'Collected' ? 'online' : 'other' ?>"><?= icct_nms_h($d['status']) ?></span>
                            </td>
                            <td><?= icct_nms_h($d['last_check']) ?></td>
                            <td>
                                <div class="topology-row-actions">
                                    <?php $connectionDeviceActions((int) $d['reporter_id']); ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($connectionScanResults as $d): ?>
                        <tr data-origin="Automatic">
                            <td><?php $connectionEndpoint($d['name'], 'Not reported', $d['address']); ?></td>
                            <td><?php $connectionEndpoint('', 'Not reported'); ?></td>
                            <td><?= icct_nms_h($d['method']) ?><div><?= icct_nms_h($d['detail']) ?></div>
                            </td>
                            <td>Automatic</td>
                            <td>
                                <span class="device-status <?= $tone ?>" title="Status at last discovery check"><?= icct_nms_h($status) ?></span>
                            </td>
                            <td><?= icct_nms_time_cell($d['observed_at']) ?></td>
                            <td>
                                <div class="topology-row-actions">
                                    <?php $scanResultAction($d); ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr
                        id="connectionEmpty"
                        <?= $links || $observations || $connectionScanResults ? 'hidden' : '' ?>>
                        <td colspan="7">No matching manual connections or detected devices.</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <nav
            class="inventory-pagination"
            aria-label="Connection results pages">
            <label>Items per page: <select id="connectionSize">
                    <option selected>10</option>
                    <option>25</option>
                    <option>50</option>
                    <option>100</option>
                </select>
            </label>
            <span
                id="connectionRange"
                aria-live="polite"></span>
            <div class="page-controls">
                <label>
                    <span class="sr-only">Page</span>
                    <select id="connectionPageNumber"></select>
                </label>
                <span id="connectionPageCount"></span>
                <button
                    type="button"
                    id="connectionPrevious"
                    aria-label="Previous page"
                    class="pagination-control">
                    <svg
                        class="pagination-arrow"
                        viewBox="0 0 24 24"
                        aria-hidden="true"
                        focusable="false">
                        <path d="M15 5 7 12 15 19Z" />
                    </svg>
                </button>
                <button
                    type="button"
                    id="connectionNext"
                    aria-label="Next page"
                    class="pagination-control">
                    <svg
                        class="pagination-arrow"
                        viewBox="0 0 24 24"
                        aria-hidden="true"
                        focusable="false">
                        <path d="M9 5 17 12 9 19Z" />
                    </svg>
                </button>
            </div>
        </nav>
    <?php elseif ($tab === 'map'): ?>
        <?php require dirname(__DIR__, 3) . '/configuration/templates/lnms_peers.php'; ?>
    <?php elseif ($tab === 'networks'): ?>
        <?php if (!$automation): ?>
            <p>Your account does not have Cacti Automation permission.</p>
        <?php else: ?>
            <?php if ($networkEdit !== null):
                require __DIR__ . '/../../../configuration/templates/network_configuration.php';
            else: ?>
                <div class="titlebar">
                    <h2>Discovery networks</h2>
                    <a
                        class="button primary"
                        href="<?= icct_nms_h(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) ?>?tab=networks&amp;network_edit=0">Add Network</a>
                </div>
                <table
                    class="action-table site-table"
                    <?= $nativeRunning ||
            array_filter($scanJobs, fn ($job) => in_array($job['state'], ['queued', 'running'], true))
            ? 'data-live-discovery'
            : '' ?>>
                    <thead>
                        <tr>
                            <th>Network</th>
                            <th>Subnet Range</th>
                            <th>Enabled</th>
                            <th>Addresses / Up / SNMP</th>
                            <th>Last Started</th>
                            <th>Result</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($networks as $network): ?>
                            <tr>
                                <td><?= icct_nms_h($network['name']) ?></td>
                                <td><?= icct_nms_h($network['subnet_range']) ?></td>
                                <td><span class="discovery-tag <?= $network['enabled'] === 'on' ? 'is-good' : '' ?>"><?= $network['enabled'] === 'on' ? 'Enabled' : 'Disabled' ?></span></td>
                                <td>
                                    <div class="discovery-tags">
                                        <?php foreach (['total_ips' => ['Addresses', 'is-info'], 'up_hosts' => ['Up', 'is-good'], 'snmp_hosts' => ['SNMP', 'is-snmp']] as $key => [$label, $tone]): ?>
                                            <span class="discovery-tag <?= (int) $network[$key] > 0 ? $tone : '' ?>"><?= $label ?> <?= (int) $network[$key] ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                                <td><?= icct_nms_time_cell($network['last_started']) ?></td>
                                <td>
                                    <?php $job = $scanJobs[$network['id']] ?? null;
                                    $nativeBusy = in_array($network['id'], $nativeRunning);
                                    $result = $job ? ucfirst($job['state']) : trim((string) $network['last_status']);
                                    $tone = [
                                        'completed' => 'is-good', 'running' => 'is-info', 'queued' => 'is-info',
                                        'partial' => 'is-warning', 'cancelled' => 'is-warning', 'failed' => 'is-error',
                                    ][strtolower($result)] ?? ''; ?>
                                    <div class="discovery-tags">
                                        <?php if ($nativeBusy): ?><span class="discovery-tag is-info">Native discovery running</span><?php endif; ?>
                                        <?php if ($result !== ''): ?>
                                            <span class="discovery-tag <?= $tone ?>"><?= icct_nms_h($result) ?><?= $job ? ' · ' . (int) $job['completed'] . ' / ' . (int) $job['total'] : '' ?></span>
                                        <?php elseif (!$nativeBusy): ?>—<?php endif; ?>
                                    </div>
                                    <?php if ($job && !empty($job['last_error'])): ?><div><?= icct_nms_h($job['last_error']) ?></div><?php endif; ?>
                                </td>
                                <td>
                                    <div class="topology-row-actions network-row-actions">
                                        <a class="icon-button"
                                            href="<?= icct_nms_h(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) ?>?tab=networks&amp;network_edit=<?= (int) $network['id'] ?>"
                                            aria-label="Configure" title="Configure"><?php $rowIcon('edit'); ?></a>
                                        <?php $discoveryBusy = $nativeBusy || ($job && in_array($job['state'], ['queued', 'running'], true)); ?>
                                        <form method="post" class="topology-inline-form"
                                            data-confirm-action="<?= $discoveryBusy ? 'Cancel discovery' : 'Run discovery' ?>"
                                            data-confirm-danger="<?= $discoveryBusy ? 'true' : 'false' ?>"
                                            data-confirm-text="<?= icct_nms_h(($discoveryBusy ? 'Cancel discovery on ' : 'Run discovery on ') . $network['name'] . ' (' . $network['subnet_range'] . ')?') ?>">
                                            <?php icct_nms_token(); ?>
                                            <input type="hidden" name="action" value="<?= $discoveryBusy ? 'cancel_network' : 'run_network' ?>">
                                            <input type="hidden" name="network_id" value="<?= (int) $network['id'] ?>">
                                            <button type="submit" class="icon-button"
                                                aria-label="<?= $discoveryBusy ? 'Cancel Discovery' : 'Discover Now' ?>"
                                                title="<?= $discoveryBusy ? 'Cancel Discovery' : 'Discover Now' ?>"
                                                <?= !$discoveryBusy && $network['enabled'] !== 'on' ? 'disabled' : '' ?>><?php $rowIcon($discoveryBusy ? 'pause' : 'run'); ?></button>
                                        </form>
                                        <details class="row-menu">
                                            <summary aria-label="Network actions" title="Network actions" aria-expanded="false">&#8942;</summary>
                                            <div class="row-menu-panel">
                                                <?php foreach (['enable_network' => 'Enable', 'disable_network' => 'Disable'] as $networkAction => $networkLabel): ?>
                                                    <form method="post" data-confirm-action="<?= $networkLabel ?> network"
                                                        data-confirm-danger="<?= $networkAction === 'disable_network' ? 'true' : 'false' ?>"
                                                        data-confirm-text="<?= icct_nms_h($networkLabel . ' discovery on ' . $network['name'] . ' (' . $network['subnet_range'] . ')?') ?>">
                                                        <?php icct_nms_token(); ?>
                                                        <input type="hidden" name="action" value="<?= $networkAction ?>">
                                                        <input type="hidden" name="network_id" value="<?= (int) $network['id'] ?>">
                                                        <button type="submit" <?=
                                                            ($networkAction === 'enable_network' && $network['enabled'] === 'on') ||
                                                            ($networkAction === 'disable_network' && $network['enabled'] !== 'on')
                                                            ? 'disabled' : '' ?>><?= $networkLabel ?></button>
                                                    </form>
                                                <?php endforeach; ?>
                                            </div>
                                        </details>
                                        <form method="post" action="<?= icct_nms_h($config['url_path']) ?>automation_networks.php" class="topology-inline-form">
                                            <?php icct_nms_token(); ?>
                                            <input type="hidden" name="action" value="actions">
                                            <input type="hidden" name="drp_action" value="1">
                                            <input type="hidden" name="chk_<?= (int) $network['id'] ?>" value="on">
                                            <button type="submit" class="icon-button" aria-label="Delete network" title="Delete network" <?= $nativeBusy || ($job && in_array($job['state'], ['queued', 'running'], true)) ? 'disabled' : '' ?>><?php $rowIcon('remove'); ?></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$networks): ?>
                            <tr>
                                <td colspan="7">No discovery networks configured.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
        <?php endif; endif; ?>
    <?php else: ?>
        <div class="titlebar">
            <h2 class="discovery-heading">
                <?php if ($automation): ?>
                    <a class="device-back" href="dashboard/topology/controllers/topology_configuration.php?tab=networks" aria-label="Back to Networks">←</a>
                <?php endif; ?>
                Discovered devices and neighbours <span
            class="field-info section-help"
            tabindex="0"
            role="img"
            aria-label="Last reported LLDP/CDP neighbours that uniquely match an accessible Cacti device appear as dashboard connections. ARP/FDB entries remain observations. Add unknown devices to Cacti before including them in the device topology."
            data-tooltip="Last reported LLDP/CDP neighbours that uniquely match an accessible Cacti device appear as dashboard connections. ARP/FDB entries remain observations. Add unknown devices to Cacti before including them in the device topology.">ⓘ</span></h2>
            <div class="topology-heading-actions">
                <?php if ($automation): ?>
                    <a
                        class="button"
                        href="<?= icct_nms_h($config['url_path']) ?>automation_devices.php">Manage / Add to Cacti</a>
                <?php endif; ?>
                <?php if ($management): ?>
                    <form method="post">
                        <?php icct_nms_token(); ?>
                        <input type="hidden" name="action" value="refresh_neighbours">
                        <button class="button" type="submit" <?= $refreshPending ? 'disabled' : '' ?>>Refresh</button>
                    </form>
                <?php else: ?>
                <a
                    class="button"
                    href="<?= icct_nms_h(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) ?>?tab=discovered">Refresh</a>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($refreshMessage !== ''): ?>
            <p role="status" <?= $refreshPending ? 'data-live-discovery' : '' ?>><?= icct_nms_h($refreshMessage) ?></p>
        <?php endif; ?>
        <div class="topology-discovery-filters">
            <div class="field">
                <label for="discoveredSearch">Search</label>
                <input
                    type="search"
                    id="discoveredSearch"
                    placeholder="Device, IP, MAC, reporter or port"
                    value="<?= icct_nms_h(is_string($_GET['mac'] ?? null) ? $_GET['mac'] : '') ?>">
            </div>
            <div class="field">
                <label for="discoveredProtocol">Protocol</label>
                <select id="discoveredProtocol">
                    <option value="">All protocols</option>
                    <option value="SNMP">SNMP</option>
                    <option value="SSH">SSH</option>
                    <option value="ICMP">ICMP</option>
                    <option value="TCP">TCP</option>
                    <option value="LLDP|CDP">LLDP / CDP</option>
                    <option value="ARP|FDB">ARP / FDB</option>
                </select>
            </div>
            <div class="field">
                <label for="discoveredStatus">Status</label>
                <select id="discoveredStatus">
                    <option value="">All statuses</option>
                    <?php foreach (['Detected', 'No response', 'Scan failed', 'Up', 'Down', 'Observed'] as $statusLabel): ?>
                        <option><?= $statusLabel ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="discoveredNetwork">Network</label>
                <select id="discoveredNetwork">
                    <option value="">All networks</option>
                    <?php foreach ($networks as $network): ?>
                        <option
                            value="<?= (int) $network['id'] ?>"
                            <?= (string) ($_GET['network'] ?? '') === (string) $network['id'] ? 'selected' : '' ?>><?= icct_nms_h($network['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="discovered-selection-bar">
            <p id="discoveredCount" aria-live="polite"></p>
            <?php if ($management): ?><p id="discoveredSelected" role="status">0 selected</p><?php endif; ?>
            <?php if ($management): ?>
                <form id="manual-device-form" action="inventory/controllers/discovery_selection.php" method="get">
                    <button class="button primary" id="manual-device-add" disabled>Add Device</button>
                </form>
            <?php endif; ?>
        </div>
        <div class="topology-table-scroll discovered-list" tabindex="0" role="region" aria-label="Discovered devices and neighbours">
            <table
                class="site-table"
                id="discoveredTable">
                <thead>
                    <tr>
                        <?php if ($management): ?><th class="manual-device-choice" scope="col"><input type="checkbox" id="discoveredSelectAll" aria-label="Select all eligible devices on this page" title="Select all eligible devices on this page" disabled></th><?php endif; ?>
                        <th>Hostname / IP Address</th>
                        <th>Operating System</th>
                        <th>MAC Address</th>
                        <th>Network / Reporting Device</th>
                        <th>Discovery protocol / method</th>
                        <th>Local / Remote Port</th>
                        <th>Status</th>
                        <th>Last Check</th>
                        <th>Evidence</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($scanResults as $d):
                        $status = ($d['state'] ?? '') === 'failed' ? 'Scan failed' : ($d['reachable'] ? 'Detected' : 'No response');
                        $tone = $status === 'Scan failed' ? 'offline' : ($status === 'Detected' ? 'online' : 'other');
                        $protocols = $d['confirmed_protocols'] ?: $d['configured_protocols'];
                        $label = $d['confirmed_protocols'] ? implode(' / ', $protocols)
                            : ($protocols ? 'Configured: ' . implode(' / ', $protocols) : 'Unknown');
                        ?>
                        <tr
                            data-protocols="<?= icct_nms_h(implode('|', array_unique(array_merge($d['confirmed_protocols'], array_intersect($d['configured_protocols'], ['SSH']))))) ?>"
                            data-networks="<?= icct_nms_h(implode('|', $d['networks'])) ?>"
                            data-network="<?= (int) $d['network_id'] ?>">
                            <?php if ($management): ?>
                                <td class="manual-device-choice">
                                    <?php if (($d['state'] ?? '') === 'observed' && $d['reachable'] && !$d['host_id'] && empty($d['ambiguous'])): ?>
                                        <input type="checkbox" form="manual-device-form" name="discovery_results[]"
                                            value="<?= (int) $d['id'] ?>" aria-label="Select <?= icct_nms_h($d['address']) ?> for manual addition">
                                    <?php else: ?>
                                        <input type="checkbox" disabled aria-label="Not eligible for addition" title="Only completed, reachable, unregistered and unambiguous devices can be added.">
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <td><?php $discoveredIdentity($d['name'], $d['address']); ?></td>
                            <td><?= icct_nms_h($discoveryValue(icct_nms_discovery_operating_system($d))) ?></td>
                            <td>-</td>
                            <td><?= icct_nms_h($d['scan_name'] . ' / ' . $d['collector']) ?></td>
                            <td><?= icct_nms_h($label) ?></td>
                            <td>-</td>
                            <td>
                                <span class="device-status <?= $d['reachable'] ? 'online' : 'other' ?>"><?= $d['reachable'] ? 'Detected' : (!empty($d['ssh_unconfirmed']) ? 'SSH unconfirmed' : 'No response') ?></span>
                            </td>
                            <td><?= icct_nms_h($discoveryValue(icct_nms_display_time($d['observed_at']))) ?></td>
                            <td><?= icct_nms_h($discoveryValue($d['detail'])) ?><div class="topology-row-actions">
                                    <?php if ($d['host_id'] || !empty($d['ambiguous'])) $scanResultAction($d); ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($coreDevices as $d):
                        $status = $d['up'] ? 'Up' : 'Down';
                        $ping = [PING_ICMP=>'ICMP', PING_TCP=>'TCP', PING_TCP_CLOSED=>'TCP', PING_UDP=>'UDP', PING_SNMP=>'SNMP'][(int) $d['ping_method']] ?? null;
                        $protocols = $d['snmp'] ? ['SNMP'] : [];
                        $labels = $protocols;
                        if ($ping && !in_array($ping, $protocols, true)) {
                            $labels[] = 'Configured: ' . $ping;
                        }
                        ?>
                        <tr
                            data-protocols="<?= icct_nms_h(implode('|', $protocols)) ?>"
                            data-network="<?= (int) $d['network_id'] ?>">
                            <?php if ($management): ?>
                                <td class="manual-device-choice">
                                    <?php if (!$d['known'] && !$d['host_id'] && filter_var($d['ip'], FILTER_VALIDATE_IP)): ?>
                                        <input type="checkbox" form="manual-device-form" name="automation_devices[]"
                                            value="<?= (int) $d['id'] ?>" aria-label="Select <?= icct_nms_h($d['ip']) ?> for manual addition">
                                    <?php else: ?>
                                        <input type="checkbox" disabled aria-label="Already registered or unavailable" title="Already registered or unavailable for addition.">
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <td><?php $discoveredIdentity($d['sysName'] ?: $d['hostname'], $d['ip']); ?></td>
                            <td><?= icct_nms_h($discoveryValue(icct_nms_discovery_operating_system($d))) ?></td>
                            <td>-</td>
                            <td><?= icct_nms_h($discoveryValue($d['network'])) ?></td>
                            <td><?= icct_nms_h(implode(' / ', $labels) ?: '-') ?></td>
                            <td>-</td>
                            <td>
                                <span class="device-status <?= icct_nms_status_class($status) ?>"><?= $status ?></span>
                            </td>
                            <td><?= icct_nms_h($discoveryValue($d['last_check'])) ?></td>
                            <td>
                                <?php if (isset($byId[$d['host_id']])): ?>
                                    <a href="inventory/controllers/device.php?id=<?= (int) $d['host_id'] ?>">Open in Device Mgmt</a>
                                <?php else: ?>
                                    <?= $d['known'] || $d['host_id'] ? 'Known to Cacti' : 'Not added' ?>
                                <?php endif; ?>
                                · SNMP <?= $d['snmp'] ? 'Up' : 'Down' ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($observations as $d):
                        $fdbMatches = $d['fdb_matches'] ?? [];
                        $sources = array_merge([$d], $fdbMatches);
                        $sourceLabels = [];
                        if ($fdbMatches) {
                            $sourceLabels[] = 'ARP: ';
                            foreach ($fdbMatches as $i => $match) {
                                $sourceLabels[] = count($fdbMatches) > 1 ? 'FDB ' . ($i + 1) . ': ' : 'FDB: ';
                            }
                        } ?>
                        <tr
                            data-protocols="<?= icct_nms_h($fdbMatches ? 'ARP|FDB' : $d['protocol']) ?>"
                            data-network="">
                            <?php if ($management): ?><td class="manual-device-choice"><input type="checkbox" disabled aria-label="Neighbour observation only" title="Neighbour observations cannot be added directly."></td><?php endif; ?>
                            <td><?php $discoveredIdentity($d['name'], $d['address']); ?></td>
                            <td><?= icct_nms_h($discoveryValue(icct_nms_discovery_operating_system($d))) ?></td>
                            <td><?= icct_nms_h($discoveryValue($d['mac'] ?? '')) ?></td>
                            <td>
                                <?php foreach ($sources as $i => $source): ?>
                                    <span class="observation-value"><?= icct_nms_h(($sourceLabels[$i] ?? '') . $discoveryValue($source['reporter'])) ?></span>
                                <?php endforeach; ?>
                            </td>
                            <td><?= icct_nms_h($fdbMatches ? 'ARP + FDB' : $d['protocol']) ?></td>
                            <td>
                                <?php foreach ($sources as $i => $source):
                                    $port = ($source['learned_port'] ?? '') ?: $source['port'];
                                    if ($source['remote_port'] !== '') {
                                        $port = ($port ?: '-') . ' / ' . $source['remote_port'];
                                    } ?>
                                    <span class="observation-value"><?= icct_nms_h(($sourceLabels[$i] ?? '') . $discoveryValue($port)) ?></span>
                                <?php endforeach; ?>
                            </td>
                            <td>
                                <?php foreach ($sources as $i => $source): ?>
                                    <span class="observation-value"><?= icct_nms_h($sourceLabels[$i] ?? '') ?><span class="device-status in-use" title="Neighbour observation; reachability not verified">Observed</span></span>
                                <?php endforeach; ?>
                            </td>
                            <td>
                                <?php foreach ($sources as $i => $source): ?>
                                    <span class="observation-value"><?= icct_nms_h(($sourceLabels[$i] ?? '') . $discoveryValue($source['last_check'])) ?></span>
                                <?php endforeach; ?>
                            </td>
                            <td><?= icct_nms_h($discoveryValue($d['detail'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr
                        id="discoveredEmpty"
                        hidden>
                        <td colspan="<?= $management ? 10 : 9 ?>">No matching discovery results.</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <nav
            class="inventory-pagination discovery-pagination"
            aria-label="Discovery results pages">
            <label>Items per page: <select id="discoveredSize">
                    <option selected>10</option>
                    <option>25</option>
                    <option>50</option>
                    <option>100</option>
                </select>
            </label>
            <span
                id="discoveredRange"
                aria-live="polite"></span>
            <div class="page-controls">
                <label>
                    <span class="sr-only">Page</span>
                    <select id="discoveredPageNumber"></select>
                </label>
                <span id="discoveredPage"></span>
                <button
                    type="button"
                    id="discoveredPrevious"
                    aria-label="Previous page"
                    class="pagination-control">
                    <svg
                        class="pagination-arrow"
                        viewBox="0 0 24 24"
                        aria-hidden="true"
                        focusable="false">
                        <path d="M15 5 7 12 15 19Z" />
                    </svg>
                </button>
                <button
                    type="button"
                    id="discoveredNext"
                    aria-label="Next page"
                    class="pagination-control">
                    <svg
                        class="pagination-arrow"
                        viewBox="0 0 24 24"
                        aria-hidden="true"
                        focusable="false">
                        <path d="M9 5 17 12 9 19Z" />
                    </svg>
                </button>
            </div>
        </nav>

    <?php endif; ?>
</section>
