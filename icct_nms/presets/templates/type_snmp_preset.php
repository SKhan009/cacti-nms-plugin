<?php if (!is_realm_allowed(23)): ?>
    <p>Cacti Automation permission is required to select an SNMP preset.</p>
<?php else:
    global $fields_snmp_item_with_retry;
    $groups = db_fetch_assoc('SELECT id,name FROM automation_snmp ORDER BY name,id');
    $items = db_fetch_assoc("SELECT snmp_id,sequence,snmp_version,snmp_port,snmp_timeout,snmp_retries,
        max_oids,bulk_walk_size,snmp_username,snmp_auth_protocol,snmp_priv_protocol,snmp_context,snmp_engine_id,
        (snmp_community <> '') AS snmp_community, (snmp_password <> '') AS snmp_password,
        (snmp_priv_passphrase <> '') AS snmp_priv_passphrase FROM automation_snmp_items ORDER BY snmp_id,sequence,id");
    $selectedId = (int) ($typeValues['snmp_id'] ?? $editingType['snmp_id'] ?? 0);
    ?>
    <div class="protocol-grid cols-4">
        <label class="field">
            <span class="field-label" data-field-help="Select an SNMP option set from Cacti. Its polling options are shown in the order configured in the preset.">Cacti SNMP preset</span>
            <select id="type-core-snmp-preset" name="snmp_id" form="device-type-editor">
                <option value="0">Unassigned</option>
                <?php foreach ($groups as $group): ?>
                    <option value="<?= (int) $group['id'] ?>" <?= (int) $group['id'] === $selectedId ? 'selected' : '' ?>><?= icct_nms_h($group['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </div>
    <?php foreach ($items as $item):
        $version = (int) $item['snmp_version'];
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
        <section data-snmp-preset="<?= (int) $item['snmp_id'] ?>" <?= $selectedId === (int) $item['snmp_id'] ? '' : 'hidden' ?>>
            <h4>SNMP option <?= (int) $item['sequence'] ?></h4>
            <div class="protocol-grid cols-4">
                <?php foreach ($fields_snmp_item_with_retry as $key => $field):
                    if (!array_key_exists($key, $item)) continue;
                    $raw = $item[$key] ?? '';
                    $value = $field['array'][$raw] ?? $raw;
                    if (in_array($key, ['snmp_community', 'snmp_password', 'snmp_priv_passphrase'], true)) {
                        $value = $raw ? 'Configured' : 'Unset';
                    }
                    ?>
                    <label class="field">
                        <span class="field-label" data-field-help="<?= icct_nms_h(strip_tags($field['description'])) ?>"><?= icct_nms_h($field['friendly_name']) ?></span>
                        <input readonly value="<?= icct_nms_h($value ?? '') ?>">
                    </label>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
