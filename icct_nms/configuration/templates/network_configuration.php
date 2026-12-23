<?php

/** Network configuration forms display persisted collector settings and validation feedback. */
$networkField = function ($key, $label, $kind = 'text', $tip = '', $extra = '') use ($networkEdit, $networkOptions) {
    $value = $networkEdit[$key] ?? (['scan_timeout' => 500][$key] ?? ''); ?>
    <div
        class="field"
        <?= $extra ?>>
        <label for="network_<?= $key ?>" data-field-help="<?= icct_nms_h($tip) ?>"><?= icct_nms_h($label) ?></label>
        <?php if (isset($networkOptions[$key])):
            $selected = is_array($value) ? $value : explode(',', (string)$value); ?>
            <select
                id="network_<?= $key ?>"
                name="<?= $key ?><?= $kind === 'multi' ? '[]' : '' ?>"
                <?= $kind === 'multi' ? 'multiple size="5"' : '' ?>>
                <?php foreach ($networkOptions[$key] as $n => $text): ?>
                    <option
                        value="<?= icct_nms_h($n) ?>"
                        <?= in_array((string) $n, array_map('strval', $selected), true) ? 'selected' : '' ?>><?= icct_nms_h($text) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($kind === 'checkbox'): ?>
            <label class="network-check">
                <input
                    id="network_<?= $key ?>"
                    type="checkbox"
                    name="<?= $key ?>"
                    value="1"
                    <?= !empty($value) ? 'checked' : '' ?>> Enable
            </label>
        <?php elseif ($kind === 'textarea'): ?>
            <textarea
                id="network_<?= $key ?>"
                name="<?= $key ?>"
                rows="2"
                maxlength="1024"
                required><?= icct_nms_h($value) ?></textarea>
        <?php elseif ($kind === 'read'): ?>
            <span
                id="network_<?= $key ?>"
                class="network-readonly"><?= icct_nms_h($value !== '' ? $value : '—') ?></span>
        <?php else: ?>
            <input
                id="network_<?= $key ?>"
                name="<?= $key ?>"
                type="<?= $kind === 'number' ? 'number' : 'text' ?>"
                value="<?= icct_nms_h($value) ?>"
                <?= in_array($key, ['name', 'start_at', 'ping_timeout', 'ping_retries', 'ping_port'], true)
                    ? 'required'
                    : '' ?>
                <?= $kind === 'number'
                    ? 'min="0" max="' . ($key === 'ping_port' ? '65535' : '99999') . '"'
                    : 'maxlength="' .
                        (['notification_fromname' => 32, 'notification_fromemail' => 128, 'start_at' => 30][$key] ??
                            250) .
                        '"' ?>
                <?= $key === 'start_at' ? 'placeholder="YYYY-MM-DD HH:MM:SS"' : '' ?>>
        <?php endif; ?>
    </div>
<?php };
?>
<form
    method="post"
    class="topology-config-form network-editor"
    id="networkEditor">
    <?php icct_nms_token(); ?>
    <input
        type="hidden"
        name="action"
        value="save_network">
    <input
        type="hidden"
        name="network_id"
        value="<?= (int) $networkEdit['id'] ?>">
    <div class="titlebar">
        <h2><?= $networkEdit['id'] ? 'Edit' : 'Add' ?> Network</h2>
        <div class="type-editor-actions">
            <a
                class="button"
                href="<?= icct_nms_h(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) ?>?tab=networks">Cancel</a>
            <button class="button primary">Save</button>
        </div>
    </div>
    <h3>General Settings</h3>
    <div class="form-grid">
        <?php $networkField('name', 'Network Name *', 'text', 'Enter a name you will recognize in the Networks list and discovery results.');
$networkField('poller_id', 'Data Collector', 'text', 'Choose the collector that can reach the addresses in this network.');
$networkField('site_id', 'Associated Site', 'text', 'Choose the site associated with devices discovered on this network.');
$networkField('sched_type', 'Schedule Type', 'text', 'Choose Manual to start discovery yourself, or select how often Cacti should run it.');
$networkField(
    'dns_servers',
    'Alternate DNS Servers',
    'text',
    'Space-separated DNS IP addresses or names. Blank uses the collector’s DNS.',
);
$networkField('threads', 'Discovery Threads', 'text', 'Set how many discovery workers can check addresses at the same time.');
$networkField('run_limit', 'Run Limit', 'text', 'Set the maximum duration of one discovery run.');
$networkField('total_ips', 'Total IP Addresses', 'read', 'Calculated when the network is saved.'); ?>
    </div>
    <div class="network-subnets">
        <?php $networkField(
            'subnet_range',
            'Subnet Range *',
            'textarea',
            'Enter addresses or ranges separated by commas or new lines. Use 10.0.2.15/32 for one host or 10.0.2.0/24 for a subnet.',
        ); ?>
    </div>
    <div class="network-toggle-grid">
        <?php foreach (
            [
                'enabled' => ['Network Enabled', 'Allow the scheduler to run discovery for this network.'],
                'enable_netbios' => ['Enable NetBIOS', 'Look up NetBIOS names during discovery.'],
                'add_to_cacti' => ['Automatically Add to Cacti', 'Create Cacti devices automatically when discovered hosts match an automation rule.'],
                'same_sysname' => ['Allow Same sysName on Different Hosts', 'Allow different hosts to be discovered with the same SNMP system name.'],
                'rerun_data_queries' => ['Rerun Data Queries', 'Run data queries again for known devices during discovery.'],
            ] as $key => [$label, $tip]
        ) {
            $networkField($key, $label, 'checkbox', $tip);
        } ?>
    </div>
    <h3>Notification Settings</h3>
    <div class="form-grid">
        <?php $networkField('notification_enabled', 'Notifications', 'checkbox', 'Send discovery reports to the recipients configured below.');
$networkField(
    'notification_email',
    'Notification Email',
    'text',
    'Separate recipients with commas or semicolons.',
    'data-network-notification',
);
$networkField(
    'notification_fromname',
    'Sender Name',
    'text',
    'Blank uses Cacti defaults.',
    'data-network-notification',
);
$networkField(
    'notification_fromemail',
    'Sender Email',
    'text',
    'Blank uses Cacti defaults.',
    'data-network-notification',
); ?>
    </div>
    <h3 data-network-schedules="2,3,4,5">Discovery Timing</h3>
    <div class="form-grid">
        <?php $networkField(
            'start_at',
            'Starting Date/Time *',
            'text',
            'Uses the Cacti server timezone.',
            'data-network-schedules="2,3,4,5"',
        );
$networkField('recur_every', 'Rerun Every', 'text', 'Choose the number of days or weeks between runs, according to the schedule type.', 'data-network-schedules="2,3"');
$networkField('day_of_week', 'Days of Week', 'multi', 'Select the weekdays on which discovery should run.', 'data-network-schedules="3"');
$networkField('month', 'Months of Year', 'multi', 'Select the months in which discovery should run.', 'data-network-schedules="4,5"');
$networkField('day_of_month', 'Days of Month', 'multi', 'Select the calendar dates on which discovery should run.', 'data-network-schedules="4"');
$networkField('monthly_week', 'Weeks of Month', 'multi', 'Choose which occurrence of the selected weekday to use each month.', 'data-network-schedules="5"');
$networkField('monthly_day', 'Days of Week', 'multi', 'Choose the weekdays to use with the selected weeks of the month.', 'data-network-schedules="5"'); ?>
    </div>
    <?php $discoveryForm = $networkEdit; require __DIR__.'/../../inventory/discovery/templates/discovery_protocol.php'; ?>
    <p data-ssh-review hidden>SSH-only results go to Discovered Devices for review. Verify the device host key before enabling monitoring.</p>
    <div data-snmp-discovery>
    <h3 data-field-help="Select the checks the collector should run for addresses in this network. You can combine methods.">Additional checks</h3>
    <input
        type="hidden"
        name="scan_methods_present"
        value="1">
    <input type="hidden" name="neighbor_protocols_shared" value="1">
    <?php $networkDiscoveryMethods = array_values(array_unique(array_merge(
        $networkEdit['scan_methods'] ?? ['icmp', 'snmp'],
        array_intersect($networkEdit['onboard_protocols'] ?? [], ['cdp', 'lldp'])
    ))); ?>
    <div class="network-toggle-grid">
        <?php foreach (icct_nms_scan_methods() as $key => $label): if (in_array($key, ['snmp','ssh'],true)) continue; ?>
            <label class="network-check">
                <input
                    type="checkbox"
                    name="scan_methods[]"
                    value="<?= $key ?>"
                    <?= in_array($key, $networkDiscoveryMethods, true) ? 'checked' : '' ?>> <?= icct_nms_h($label) ?>
            </label>
        <?php endforeach; ?>
    </div>
    <div class="form-grid">
        <?php $networkField(
            'scan_ports',
            'TCP Ports',
            'text',
            'Comma-separated ports or ranges, 1–65535.',
        );
?>
    </div>
    </div>
    <div class="form-grid">
    <?php $networkField('scan_timeout', 'Probe Timeout (ms)', 'number', '100–10000 ms per probe.'); ?>
    </div>
    <h3 data-snmp-discovery>SNMP Discovery Credentials</h3>
    <div class="form-grid">
        <div class="field">
            <label for="network_snmp_id" data-field-help="Required for SNMP, CDP and LLDP discovery. Select a native Cacti SNMP option set independently of the device type preset.">SNMP Credential Set</label>
            <select id="network_snmp_id" name="snmp_id" aria-describedby="network-snmp-help">
                <option value="0">Select credential set</option>
                <?php foreach ($networkOptions['snmp_id'] as $credentialId => $credentialName): ?>
                    <option value="<?= (int) $credentialId ?>" <?= (int) ($networkEdit['snmp_id'] ?? 0) === (int) $credentialId ? 'selected' : '' ?>><?= icct_nms_h($credentialName) ?></option>
                <?php endforeach; ?>
            </select>
            <p id="network-snmp-help">Required when SNMP, CDP or LLDP discovery is selected. Manage sets in Cacti Backend / Automation / SNMP Options.</p>
            <?php if (!$networkOptions['snmp_id']): ?>
                <p role="alert">No SNMP credential sets are available. Create one in Cacti before enabling SNMP discovery.</p>
            <?php endif; ?>
        </div>
    </div>
    <h3>Add Device Defaults</h3>
    <input type="hidden" name="onboard_present" value="1">
    <input type="hidden" name="onboard_selection_present" value="1">
    <div class="form-grid">
        <div class="field">
            <label for="network-onboard-type" data-field-help="Devices added from this network inherit the selected device type’s protocol settings. Select one or more enabled protocols for new devices. Select all to follow the preset.">Device type preset</label>
            <span class="select-wrap">
            <select id="network-onboard-type" name="onboard_type" data-searchable-template="Device type preset">
                <option value="">Unassigned</option>
                <?php $segments = array_column(db_fetch_assoc('SELECT id,name FROM plugin_icct_nms_categories'), 'name', 'id');
                $types = icct_nms_device_types();
                $selectedType = $networkEdit['onboard_type'] ?? '';
                $inherited = is_string($selectedType) ? ($types[$selectedType]['protocols'] ?? []) : [];
                $configured = $types[$selectedType]['configured_protocols'] ?? $inherited;
                foreach ($types as $key => $type): ?>
                    <option value="<?= icct_nms_h($key) ?>" data-protocols="<?= icct_nms_h(json_encode(array_values($type['protocols'] ?? []))) ?>" data-configured-protocols="<?= icct_nms_h(json_encode(array_values($type['configured_protocols'] ?? $type['protocols'] ?? []))) ?>" <?= ($networkEdit['onboard_type'] ?? '') === $key ? 'selected' : '' ?>>
                        <?= icct_nms_h(($segments[$type['category_id']] ?? 'Unclassified') . ' / ' . $type['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            </span>
        </div>
    </div>
    <p id="network-type-state-status" role="status" hidden></p>
    <div class="network-toggle-grid">
        <?php foreach (array_diff_key(icct_nms_network_device_protocols(), ['cdp'=>true, 'lldp'=>true]) as $key => $label):
            $fromType = in_array($key, $inherited, true);
            $isConfigured = in_array($key, $configured, true) || $fromType; ?>
            <label class="network-check" <?= $isConfigured ? '' : 'hidden' ?>>
                <input type="checkbox" name="onboard_selection[]" data-type-protocol value="<?= icct_nms_h($key) ?>"
                    <?= $fromType && in_array($key, (array) ($networkEdit['onboard_selection'] ?? $inherited), true) ? 'checked' : '' ?>
                    <?= $fromType ? '' : 'disabled' ?>>
                <?= icct_nms_h($label) ?>
                <span class="protocol-origin from-type"><?= $fromType ? 'Device type' : 'Disabled in device type' ?></span>
            </label>
        <?php endforeach; ?>
    </div>
    <h3>Reachability Settings</h3>
    <div class="form-grid">
        <?php $networkField('ping_method', 'Ping Method', 'text', 'Choose how Cacti checks whether an address is reachable.');
$networkField('ping_port', 'Ping Port', 'number', 'Enter the destination port used by the selected reachability method.', 'data-network-ping="2,3,5"');
$networkField('ping_timeout', 'Ping Timeout (ms)', 'number', 'Set how many milliseconds to wait for a reply to each reachability check.', 'data-network-ping="1,2,3,5"');
$networkField('ping_retries', 'Ping Retry Count', 'number', 'Set how many times to retry a reachability check after a timeout.', 'data-network-ping="1,2,3,5"'); ?>
    </div>
    <div class="type-editor-actions">
        <a
            class="button"
            href="<?= icct_nms_h(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) ?>?tab=networks">Cancel</a>
        <button class="button primary">Save</button>
    </div>
</form>
