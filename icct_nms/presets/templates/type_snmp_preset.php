<?php if (!is_realm_allowed(23)): ?>
    <p>Cacti Automation permission is required to select an SNMP preset.</p>
<?php else:
    global $fields_snmp_item_with_retry;
    $groups = db_fetch_assoc('SELECT id,name FROM automation_snmp ORDER BY name,id');
    $items = db_fetch_assoc("SELECT id,snmp_id,sequence,snmp_version,snmp_port,snmp_timeout,snmp_retries,
        max_oids,bulk_walk_size,snmp_username,snmp_auth_protocol,snmp_priv_protocol,snmp_context,snmp_engine_id,
        (snmp_community <> '') AS snmp_community, (snmp_password <> '') AS snmp_password,
        (snmp_priv_passphrase <> '') AS snmp_priv_passphrase FROM automation_snmp_items ORDER BY snmp_id,sequence,id");
    $versionsByPreset = array_fill_keys(array_column($groups, 'id'), []);
    $versionsByPreset[0] = [];
    foreach ($items as $option) {
        $versionsByPreset[(int) $option['snmp_id']][(int) $option['snmp_version']] ??= $option;
    }
    $selectedId = (int) ($typeValues['snmp_id'] ?? $editingType['snmp_id'] ?? 0);
    ?>
    <div class="protocol-grid cols-4">
        <label class="field">
            <span class="field-label" data-field-help="Select an SNMP option set from Cacti. Save updates the shared Cacti preset. Each version shows its first polling option in the configured sequence.">Cacti SNMP preset</span>
            <select id="type-core-snmp-preset" name="snmp_id" form="device-type-editor">
                <option value="0">Unassigned</option>
                <?php foreach ($groups as $group): ?>
                    <option value="<?= (int) $group['id'] ?>" <?= (int) $group['id'] === $selectedId ? 'selected' : '' ?>><?= icct_nms_h($group['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </div>
    <?php foreach ($versionsByPreset as $presetId => $versions): ?>
        <fieldset class="radio-group" data-preset-versions="<?= $presetId ?>" <?= $selectedId === $presetId ? '' : 'hidden' ?>>
            <legend data-field-help="<?= icct_nms_h($fields_snmp_item_with_retry['snmp_version']['description']) ?>">Select SNMP Version</legend>
            <?php foreach ([1, 2, 3] as $version): ?>
                <label>
                    <input type="radio" name="preview_version_<?= $presetId ?>" value="<?= $version ?>"
                        <?= isset($versions[$version]) ? '' : 'disabled' ?>
                        <?= $version === array_key_first($versions) ? 'checked' : '' ?>>SNMP V<?= $version ?>
                </label>
            <?php endforeach; ?>
        </fieldset>
    <?php foreach ($versions as $version => $item):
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
            <div class="protocol-grid cols-4">
                <?php foreach ($fields_snmp_item_with_retry as $key => $field):
                    if ($key === 'snmp_version' || !array_key_exists($key, $item)) continue;
                    $raw = $item[$key] ?? '';
                    $value = $field['array'][$raw] ?? $raw;
                    $isSecret = in_array($key, ['snmp_community', 'snmp_password', 'snmp_priv_passphrase'], true);
                    if ($isSecret) {
                        $value = $raw ? 'Configured' : 'Unset';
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
    <?php endforeach; ?>
    <?php endforeach; ?>
<?php endif; ?>
