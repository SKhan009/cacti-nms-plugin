<?php if (!is_realm_allowed(23)): ?>
    <p>Cacti Automation permission is required to select an SNMP preset.</p>
<?php else:
    $groups = db_fetch_assoc('SELECT id,name FROM automation_snmp ORDER BY name,id');
    $items = db_fetch_assoc("SELECT snmp_id,sequence,snmp_version,snmp_port,snmp_timeout,snmp_retries,
        max_oids,bulk_walk_size,snmp_username,snmp_auth_protocol,snmp_priv_protocol,snmp_context,snmp_engine_id,
        (snmp_community <> '') AS has_community, (snmp_password <> '') AS has_password,
        (snmp_priv_passphrase <> '') AS has_passphrase FROM automation_snmp_items ORDER BY snmp_id,sequence,id");
    $selectedId = (int) ($typeValues['snmp_id'] ?? $editingType['snmp_id'] ?? 0);
    ?>
    <div class="protocol-grid cols-4">
        <label class="field">
            <span class="field-label">Cacti SNMP preset</span>
            <select id="type-core-snmp-preset" name="snmp_id" form="device-type-editor">
                <option value="0">Unassigned</option>
                <?php foreach ($groups as $group): ?>
                    <option value="<?= (int) $group['id'] ?>" <?= (int) $group['id'] === $selectedId ? 'selected' : '' ?>><?= icct_nms_h($group['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </div>
    <?php foreach ($items as $item):
        $fields = [
            'snmp_version' => 'SNMP Version', 'snmp_port' => 'SNMP Port',
            'snmp_timeout' => 'SNMP Timeout (ms)', 'snmp_retries' => 'SNMP Retries',
            'max_oids' => 'Maximum OIDs Per Get Request',
        ];
        if ((int) $item['snmp_version'] > 1) $fields['bulk_walk_size'] = 'Bulk Walk Size';
        if ((int) $item['snmp_version'] === 3) {
            $fields += [
                'snmp_username' => 'SNMP Username', 'snmp_auth_protocol' => 'Authentication Protocol',
                'has_password' => 'Authentication Password', 'snmp_priv_protocol' => 'Privacy Protocol',
                'has_passphrase' => 'Privacy Passphrase', 'snmp_context' => 'SNMP Context',
                'snmp_engine_id' => 'SNMP Engine ID',
            ];
        } else {
            $fields['has_community'] = 'SNMP Community String';
        }
        ?>
        <section data-snmp-preset="<?= (int) $item['snmp_id'] ?>" <?= $selectedId === (int) $item['snmp_id'] ? '' : 'hidden' ?>>
            <h4>SNMP option <?= (int) $item['sequence'] ?></h4>
            <div class="protocol-grid cols-4">
                <?php foreach ($fields as $key => $label):
                    $value = str_starts_with($key, 'has_') ? ($item[$key] ? 'Configured' : 'Unset') : $item[$key]; ?>
                    <label class="field">
                        <span class="field-label"><?= icct_nms_h($label) ?></span>
                        <input readonly value="<?= icct_nms_h($value ?? '') ?>">
                    </label>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
