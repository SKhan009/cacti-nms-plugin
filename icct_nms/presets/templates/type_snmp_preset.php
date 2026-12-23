<?php if (!is_realm_allowed(23)): ?>
    <p>Cacti Automation permission is required to select an SNMP preset.</p>
<?php else:
    global $fields_snmp_item_with_retry;
    $groups = db_fetch_assoc("SELECT s.id,s.name FROM automation_snmp s WHERE NOT EXISTS
        (SELECT 1 FROM plugin_icct_nms_meta m WHERE m.meta_key LIKE 'type_snmp_bundle_%'
         AND JSON_VALUE(m.meta_value,'$.id')=s.id) ORDER BY s.name,s.id");
    $items = db_fetch_assoc("SELECT id,snmp_id,sequence,snmp_version,snmp_port,snmp_timeout,snmp_retries,
        max_oids,bulk_walk_size,snmp_username,snmp_auth_protocol,snmp_priv_protocol,snmp_context,snmp_engine_id,
        (snmp_community <> '') AS snmp_community, (snmp_password <> '') AS snmp_password,
        (snmp_priv_passphrase <> '') AS snmp_priv_passphrase FROM automation_snmp_items ORDER BY snmp_id,sequence,id");
    $versionsByPreset = array_fill_keys(array_column($groups, 'id'), []);
    $versionsByPreset[0] = [];
    foreach ($items as $option) {
        $versionsByPreset[(int) $option['snmp_id']][(int) $option['snmp_version']][] = $option;
    }
    $selectedId = (int) ($typeValues['snmp_id'] ?? $editingType['snmp_ids'][0] ?? $editingType['snmp_id'] ?? 0);
    ?>
    <fieldset class="device-discovery-observations">
        <legend>SNMP Network Discovery</legend>
        <input form="device-type-editor" type="hidden" name="type_discovery_present" value="1">
        <?php $checkedMethods = isset($typeValues['type_discovery_present'])
            ? (array)($typeValues['type_discovery_methods'] ?? []) : ($editingType['discovery_methods'] ?? []);
        foreach (['cdp'=>'CDP neighbours', 'lldp'=>'LLDP neighbours', 'routes'=>'Layer 3 next hops', 'arp'=>'IP neighbours', 'fdb'=>'MAC/FDB table'] as $method=>$label): ?>
            <label class="check-row"><input type="checkbox" form="device-type-editor"
                name="type_discovery_methods[]" value="<?= $method ?>"
                <?= in_array($method, $checkedMethods, true) ? 'checked' : '' ?>> <?= $label ?></label>
        <?php endforeach; ?>
    </fieldset>
    <div class="protocol-grid cols-4">
        <label class="field">
            <span class="field-label" data-field-help="Select an SNMP option set from Cacti. Save updates the shared Cacti preset. Options are listed in polling sequence.">Cacti SNMP preset</span>
            <select id="type-core-snmp-preset" name="snmp_id" form="device-type-editor">
                <option value="0">Unassigned</option>
                <?php foreach ($groups as $group): ?>
                    <option value="<?= (int) $group['id'] ?>" <?= (int) $group['id'] === $selectedId ? 'selected' : '' ?>><?= icct_nms_h($group['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </div>
    <?php
    $new = is_array($typeValues['new_snmp'] ?? null) ? $typeValues['new_snmp'] : [];
    $newVersion = (int) ($new['version'] ?? 0);
    ?>
    <div class="type-create-actions"><button type="button" class="button primary" id="type-add-snmp">+ Add SNMP Option</button></div>
    <div id="type-new-snmp" class="protocol-grid cols-4" <?= $newVersion ? '' : 'hidden' ?>>
        <label class="field"><span class="field-label">SNMP Version</span>
            <select id="type-new-snmp-version">
                <?php foreach ([1=>'v1',2=>'v2c',3=>'v3'] as $code=>$label): ?>
                    <option value="<?= $code ?>" <?= $newVersion === $code ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field" id="type-new-snmp-name-field"><span class="field-label">New preset name</span>
            <input id="type-new-snmp-name" maxlength="100" value="<?= icct_nms_h($new['name'] ?? '') ?>">
        </label>
    </div>
    <?php
    $defaults = array_map(static fn($field) => $field['default'] ?? '', $fields_snmp_item_with_retry);
    foreach (['snmp_password','snmp_priv_passphrase','snmp_community'] as $secret) $defaults[$secret] = '';
    foreach ([1,2,3] as $version) {
        $draft = $defaults;
        if ($version === $newVersion && is_array($new['fields'] ?? null)) {
            foreach ($new['fields'] as $key=>$value) {
                if (isset($draft[$key]) && is_string($value) && !in_array($key, ['snmp_password','snmp_priv_passphrase','snmp_community'], true)) $draft[$key] = $value;
            }
        }
        $versionsByPreset[-1][$version][] = $draft + ['id'=>0];
    }
    foreach ($versionsByPreset as $presetId => $versions): ?>
        <?php if ($presetId !== -1): ?><fieldset class="radio-group" data-preset-versions="<?= $presetId ?>" <?= $selectedId === $presetId ? '' : 'hidden' ?>>
            <legend data-field-help="<?= icct_nms_h($fields_snmp_item_with_retry['snmp_version']['description']) ?>">Select SNMP Version</legend>
            <?php foreach ([1, 2, 3] as $version): ?>
                <label>
                    <input type="radio" name="preview_version_<?= $presetId ?>" value="<?= $version ?>"
                        <?= isset($versions[$version]) ? '' : 'disabled' ?>
                        <?= $version === array_key_first($versions) ? 'checked' : '' ?>>SNMP V<?= $version ?>
                </label>
            <?php endforeach; ?>
        </fieldset><?php endif; ?>
    <?php foreach ($versions as $version => $entries): foreach ($entries as $item):
        if ($version === 3) {
            // Cacti derives the displayed security level from the saved protocols.
            $item['snmp_security_level'] = $item['snmp_auth_protocol'] === '[None]'
                ? 'noAuthNoPriv'
                : ($item['snmp_priv_protocol'] === '[None]' ? 'authNoPriv' : 'authPriv');
            unset($item['snmp_community']);
        } else {
            unset($item['snmp_username'], $item['snmp_auth_protocol'], $item['snmp_password'],
                $item['snmp_priv_protocol'], $item['snmp_priv_passphrase'], $item['snmp_context'], $item['snmp_engine_id']);
            if ($version === 1) unset($item['bulk_walk_size']);
        }
        ?>
        <section data-core-item="<?= (int) $item['id'] ?>" data-snmp-version="<?= $version ?>" data-snmp-preset="<?= $presetId ?>" <?= $selectedId === $presetId && $version === array_key_first($versions) ? '' : 'hidden' ?>>
            <?php if (count($entries) > 1): ?><h4>Option <?= (int) $item['sequence'] ?></h4><?php endif; ?>
            <div class="protocol-grid cols-4">
                <?php foreach ($fields_snmp_item_with_retry as $key => $field):
                    if ($key === 'snmp_version' || !array_key_exists($key, $item)) continue;
                    $raw = $item[$key] ?? '';
                    $value = $field['array'][$raw] ?? $raw;
                    $isSecret = in_array($key, ['snmp_community', 'snmp_password', 'snmp_priv_passphrase'], true);
                    if ($isSecret) {
                        $value = $raw ? 'Configured' : 'Unset';
                    }
                    if ($presetId === -1 && $key === 'snmp_community' && (string) $field['default'] !== '') {
                        $value = 'Use Cacti default';
                    }
                    ?>
                    <label class="field">
                        <span class="field-label" data-field-help="<?= icct_nms_h(strip_tags($field['description'])) ?>"><?= icct_nms_h($field['friendly_name']) ?></span>
                        <?php if ($field['method'] === 'drop_array'): ?>
                            <select data-core-field="<?= icct_nms_h($key) ?>">
                                <?php foreach ($field['array'] as $code => $caption): ?>
                                    <option value="<?= icct_nms_h($code) ?>" <?= (string) $code === (string) $raw ? 'selected' : '' ?>><?= icct_nms_h($caption) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($isSecret): ?>
                            <input type="password" data-core-field="<?= icct_nms_h($key) ?>" data-core-secret="<?= icct_nms_h($key) ?>"
                                autocomplete="off" placeholder="<?= icct_nms_h($value) ?>">
                        <?php else: ?>
                            <input data-core-field="<?= icct_nms_h($key) ?>" value="<?= icct_nms_h($raw) ?>" maxlength="<?= (int) ($field['max_length'] ?? 255) ?>">
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; endforeach; ?>
    <?php endforeach; ?>
    <div class="type-create-actions type-snmp-cancel-actions">
        <button type="button" class="button" id="type-cancel-snmp">Cancel</button>
        <button type="button" class="button primary" data-save-item="snmp">Save</button>
    </div>
<?php endif; ?>
