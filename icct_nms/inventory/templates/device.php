<?php /**
 * Basic Information form and saved observations. The controller supplies saved values.
 */ ?>
<form
    method="post"
    class="device-form"
    id="device-form"
    <?= !empty($cloneId) ? 'data-clone="true"' : '' ?>>
    <?php icct_nms_token(); ?>
    <?php if (
        !empty($discoveryResult)
    ): ?>
        <input
            type="hidden"
            name="discovery_result"
            value="<?= (int) $discoveryResult ?>">
    <?php endif; ?>
    <div class="titlebar">
        <div class="device-editor-heading">
            <h1><?= icct_nms_h($title) ?></h1>
            <?php if ($id && !$readonly): ?>
                <p class="device-editor-identity">
                    <span><?= icct_nms_h($old['description'] ?? '') ?></span>
                    <span aria-hidden="true"> · </span>
                    <span><?= icct_nms_h($old['hostname'] ?? '') ?></span>
                </p>
            <?php endif; ?>
        </div>
        <div class="title-actions">
            <a
                class="button"
                href="inventory/controllers/inventory.php">Cancel</a>
            <?php if (!$readonly): ?>
                <button
                    class="button primary"
                    type="button"
                    data-wizard-save><?= !empty($cloneId) ? 'Create Clone' : 'Save' ?></button>
            <?php endif; ?>
        </div>
    </div>
    <?php if (
        !empty($cloneId)
    ): ?>
        <span
            class="field-info section-help clone-instructions"
            tabindex="0"
            role="img"
            aria-label="Enter a new hostname/IP address, then select Create Clone to add the device to Device Mgmt."
            data-tooltip="Enter a new hostname/IP address, then select Create Clone to add the device to Device Mgmt.">ⓘ</span>
    <?php endif; ?>
    <nav
        class="steps"
        aria-label="Device configuration">
        <ol>
            <li class="current">
                <span class="step-marker"></span>
                <span> Basic Information <small>1/7</small>
                </span>
            </li>
            <li>
                <a href="<?= $id ? 'protocols/shared/controllers/protocol.php?id=' . $id : '#protocol' ?>"> Protocol Config <small>2/7</small>
                </a>
            </li>
            <li>
                <a href="<?= $id ? 'protocols/shared/controllers/protocol.php?id=' . $id . '#diagnostics' : '#diagnostics' ?>"> Device Diagnostics <small>3/7</small>
                </a>
            </li>
            <li <?= $id ? '' : 'aria-disabled="true"' ?>>
                <?php if (
                    $id
                ): ?>
                    <a href="protocols/shared/controllers/protocol.php?id=<?= $id ?>#graphs">Graphs
                        <small>4/7</small>
                    </a>
                <?php else: ?>
                    <a href="#graphs">Graphs<small>4/7</small>
                    </a>
                <?php endif; ?>
            </li>
            <li <?= $id ? '' : 'aria-disabled="true"' ?>>
                <?php if (
                    $id
                ): ?>
                    <a href="protocols/shared/controllers/protocol.php?id=<?= $id ?>#data-query">Data
                        Query<small>5/7</small>
                    </a>
                <?php else: ?>
                    <a href="#data-query">Data Query<small>5/7</small>
                    </a>
                <?php endif; ?>
            </li>
            <li>
                <a href="#ports">Port Config<small>6/7</small>
                </a>
            </li>
            <li>
                <a href="#fcaps">Alarms<small>7/7</small>
                </a>
            </li>
        </ol>
    </nav>
    <fieldset
        class="device-fields"
        <?= $readonly ? 'disabled' : '' ?>>
        <?php
        $status = $id ? icct_backend_device_status_name($old) : 'Pending';
        $snmpInformationEnabled = $id && (int) $old['snmp_version'] > 0 &&
            icct_backend_protocol_enabled($id, 'snmp');
        require __DIR__ . '/device_snmp_information.php';
        ?>
        <div class="enable-field">
            <span class="field-label">Enable/Disable Device</span>
            <label class="switch-label">
                <input
                    class="switch-input"
                    type="checkbox"
                    name="enabled"
                    <?= $values['enabled'] ? 'checked' : '' ?> />
                <span class="switch-track"></span>
                <span>Enable</span>
            </label>
        </div>
        <div class="form-grid">
            <?php icct_nms_input('Device Name', 'description', $values['description'], 'text',
                !empty($discoveryResult) ? 'required readonly title="Uses the discovered hostname, or the IP address when no hostname is available."' : 'required');
icct_nms_input(
    'Short Name',
    'short_name',
    $values['short_name'],
    'text',
    'maxlength="8" data-auto-short="' . ($shortNameAuto ? '1' : '0') . '"',
);
icct_nms_input('Hostname/IP Address', 'hostname', $values['hostname'], 'text', 'required');
$categories = [0 => 'Unclassified'];
$segmentTypes = [0 => ''];
foreach (
    db_fetch_assoc('SELECT id,name FROM plugin_icct_nms_categories ORDER BY sort_order,name') as $c
) {
    $categories[$c['id']] = $c['name'];
    $segmentTypes[$c['id']] = icct_backend_category_device_type($c['id'], $id);
}
icct_nms_select('Segment', 'category_id', $categories, $values['category_id']);
$typeProfiles = icct_nms_device_types();
require_once __DIR__ . '/../discovery/services/onboarding_snapshot.php';
$onboardingType = icct_nms_onboarding_type((int) $id, $values);
if ($onboardingType) {
    foreach ($typeProfiles as $key=>$profile) {
        if ($profile['name'] === $onboardingType['name'] && (int) $profile['category_id'] === (int) $onboardingType['category_id']) unset($typeProfiles[$key]);
    }
    $typeProfiles[] = $onboardingType + ['onboarding_snapshot'=>true];
}
$removedProtocols = icct_nms_removed_protocols((int) $id);
foreach ($typeProfiles as &$profile) {
    if (!$id && isset($prefill['onboard_protocols']) && $profile['name'] === $values['device_type']
        && (int) $profile['category_id'] === (int) $values['category_id']) {
        // The network may select a subset of the type's enabled protocols.
        $profile['protocols'] = array_values(array_intersect($profile['protocols'] ?? [], $prefill['onboard_protocols']));
    }
    $profile['protocols'] = array_values(array_diff($profile['protocols'] ?? (!empty($profile['snmp_id']) ? ['snmp'] : []), $removedProtocols));
    if (!$id && !empty($scanResult['evidence']) &&
        icct_nms_type_selected_ids($profile, 'automation_rule_ids', 'automation_rule_id')) {
        $profile['matched_rule'] = icct_nms_selected_device_rule($profile, $scanResult['evidence']);
    }
    if (!$id && in_array('snmp', $profile['protocols'], true)) {
        $neighbours = array_intersect(['cdp','lldp'], $profile['discovery_methods'] ?? []);
        $profile['protocols'] = array_values(array_unique(array_merge($profile['protocols'], $neighbours)));
        $profile['configured_protocols'] = array_values(array_unique(array_merge(
            $profile['configured_protocols'] ?? $profile['protocols'], $neighbours)));
    }
    $profile['configured_protocols'] = array_values(array_diff($profile['configured_protocols'] ?? $profile['protocols'], $removedProtocols));
}
unset($profile);
// Only suggest the existing laptop preset for the seeded type without a user rule.
$laptopPresets = db_fetch_assoc_prepared('SELECT id FROM host_template WHERE hash=? OR name=?',
    [substr(hash('sha256', 'icct_nms:host_template:generic_laptop'), 0, 32), 'Generic Laptop - NMS']);
$laptopPreset = count($laptopPresets) === 1 ? (int) $laptopPresets[0]['id'] : 0;
$deviceRules = array_column(db_fetch_assoc('SELECT id,host_template,availability_method FROM automation_templates'), null, 'id');
$snmpDefaults = [];
if (is_realm_allowed(23)) {
    foreach (db_fetch_assoc('SELECT snmp_id,snmp_version,snmp_port,snmp_timeout,max_oids,snmp_auth_protocol,snmp_priv_protocol
        FROM automation_snmp_items ORDER BY snmp_id,sequence,id') as $item) {
        $group = $item['snmp_id'];
        unset($item['snmp_id']);
        $snmpDefaults[$group] ??= $item;
    }
}
$typeChoices = ['' => 'None'];
foreach ($typeProfiles as $profile) {
    if ((int) $profile['category_id'] === (int) $values['category_id']) {
        $typeChoices[$profile['name']] = $profile['name'];
    }
}
icct_nms_select('Device Type', 'device_type', $typeChoices, $values['device_type']); ?>
            <script
                type="application/json"
                id="device-type-profiles"><?= json_encode(
                    array_map(static function ($p) use ($deviceRules, $snmpDefaults, $laptopPreset) {
                        $settings = [];
                        foreach ($p['protocol_settings'] ?? [] as $section => $fields) {
                            $allowed = icct_nms_protocol_preset_fields($section);
                            if ($section === 'ntp') $allowed = icct_nms_ntp_setting_fields();
                            $settings[$section] = array_intersect_key($fields, array_flip($allowed));
                        }
                        $snmpSource = ($p['snmp_id'] ?? 0) ?: ($p['snmp_ids'][0] ?? 0);
                        if (empty($p['onboarding_snapshot']) && isset($snmpDefaults[$snmpSource])) {
                            $settings['snmp'] = $snmpDefaults[$snmpSource];
                        }
                        $ruleIds = icct_nms_type_selected_ids($p, 'automation_rule_ids', 'automation_rule_id');
                        $rule = $p['matched_rule'] ?? (count($ruleIds) === 1 ? ($deviceRules[$ruleIds[0]] ?? []) : []);
                        if (!$ruleIds && !$rule && ($p['seed_key'] ?? '') === 'inventory:laptop' && $laptopPreset) {
                            $rule = ['host_template'=>$laptopPreset];
                        }
                        if (isset($p['discovery_methods'])) {
                            $settings['snmp_discovery']['methods[]'] = array_values(array_intersect(['arp','fdb','routes'], $p['discovery_methods']));
                        }
                        if (empty($p['onboarding_snapshot']) && isset($rule['availability_method']) && in_array('snmp', $p['protocols'] ?? [], true)) {
                            $settings['snmp']['availability_method'] = $rule['availability_method'];
                        }
                        return [
                            'host_template_id' => $rule['host_template'] ?? 0,
                            'name' => $p['name'],
                            'category_id' => $p['category_id'],
                            'notes' => $p['notes'] ?? '',
                            'cross_launch_url' => $p['cross_launch_url'] ?? '',
                            'rack_id' => $p['rack_id'] ?? 0,
                            'physical_ports' => $p['physical_ports'],
                            'protocols' => $p['protocols'] ?? (!empty($p['snmp_id']) ? ['snmp'] : []),
                            'configured_protocols' => $p['configured_protocols'] ?? $p['protocols'] ?? (!empty($p['snmp_id']) ? ['snmp'] : []),
                            'protocol_settings' => $settings,
                            'diagnostics' => $p['diagnostics'] ?? [],
                            'shape' => icct_nms_type_shape($p),
                        ];
                    }, array_values($typeProfiles)),
                    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
                ) ?></script>
            <?php icct_nms_core_select('Device Site Location', 'site_id', $values['site_id']);
$racks = [0 => 'Unassigned'];
$rackData = icct_nms_device_rack_choices($id);
foreach ($rackData as $r) {
    $racks[$r['id']] = $r['name'];
}
icct_nms_select('Rack Name', 'rack_id', $racks, $values['rack_id']); ?>
            <label class="field rack-unit-field">
                <span class="field-label">Placement in the Rack</span>
                <details id="rack-unit-picker">
                    <summary>Select units</summary>
                    <div class="rack-unit-options"></div>
                </details>
                <input
                    type="hidden"
                    name="rack_position"
                    value="<?= icct_nms_h($values['rack_position']) ?>">
                <input
                    type="hidden"
                    name="rack_units[]"
                    value=""
                    disabled
                    id="rack-empty-units">
            </label>
            <?php icct_nms_input(
                'MAC Address',
                'mac_address',
                $values['mac_address'],
                'text',
                'data-identity-auto="' .
                    (empty($meta['mac_address']) && !empty($observedIdentity['mac_address']) ? '1' : '0') .
                    '"',
            );
icct_nms_core_select('Device Template', 'host_template_id', $values['host_template_id']);
icct_nms_core_select('Poller Association', 'poller_id', $values['poller_id']);
icct_nms_core_select('No. of Collection Threads', 'device_threads', $values['device_threads']);
icct_nms_input(
    'Cross Launch URL',
    'cross_launch_url',
    $values['cross_launch_url'],
    'url',
    'placeholder="https://device-hostname" maxlength="2048"' .
        (($_GET['focus'] ?? '') === 'cross_launch_url' ? ' autofocus' : ''),
); ?>
        </div>
        <label class="field notes">
            <span class="notes-heading">
                <span class="field-label">Notes/Description</span>
                <span id="notes-count"></span>
            </span>
            <textarea
                name="notes"
                maxlength="<?= max(148, mb_strlen((string) $values['notes'])) ?>"><?= icct_nms_h($values['notes']) ?></textarea>
        </label>
    </fieldset>
    <?php if (!$readonly && empty($wizard)): ?>
        <footer class="form-footer">
            <!-- Basic Information is the first step; Next validates and saves before advancing. -->
            <button
                class="button previous"
                type="button"
                disabled
                aria-label="Previous step">Previous ←</button>
            <button
                class="button next"
                type="submit"
                aria-label="<?= !empty($cloneId) ? 'Create Clone' : 'Next step' ?>"><?= !empty($cloneId) ? 'Create Clone' : 'Next →' ?></button>
        </footer>
    <?php endif; ?>
</form>
<script
    type="application/json"
    id="rack-data">
    <?= json_encode(
        $rackData,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
    ) ?>
</script>
<script
    type="application/json"
    id="segment-data">
    <?= json_encode(
        $segmentTypes,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
    ) ?>
</script>
<script
    type="application/json"
    id="identity-endpoint">
    <?= json_encode(
        $old['hostname'] ?? '',
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
    ) ?>
</script>
