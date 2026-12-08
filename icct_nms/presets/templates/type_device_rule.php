<?php if (!is_realm_allowed(23)): ?>
    <p>Cacti Automation access is required to manage device rules.</p>
<?php else:
    $rules = db_fetch_assoc('SELECT r.id,r.host_template,r.availability_method,r.sysDescr,r.sysName,r.sysOid,t.name
        FROM automation_templates r LEFT JOIN host_template t ON t.id=r.host_template ORDER BY r.sequence,r.id');
    $selectedRule = (string) ($typeValues['rule_choice'] ?? $editingType['automation_rule_id'] ?? '');
    $draft = is_array($typeValues['device_rule'] ?? null) ? $typeValues['device_rule'] : [];
    $defaultAvailability = read_config_option('availability_method');
?>
<div class="type-create-actions"><button class="button primary" type="button" data-create-rule="type-rule-choice">+ Add Device Rule</button></div>
<div class="type-rule-grid">
    <label class="field">
        <span class="field-label" data-field-help="Use a Cacti Device Rule when discovery must match device identity to a base template. NTP and NetFlow add the graph templates selected in Protocol Config.">Device Rule</span>
        <select name="rule_choice" id="type-rule-choice" data-multi-key="automation_rule_ids" data-multi-label="Device Rules" data-multi-selected="<?= icct_nms_h(json_encode(isset($typeValues['automation_rule_ids_present']) ? ($typeValues['automation_rule_ids'] ?? []) : icct_nms_type_selected_ids($editingType, 'automation_rule_ids', 'automation_rule_id'))) ?>" form="device-type-editor">
            <option value="">None</option>
            <option value="new" <?= $selectedRule === 'new' ? 'selected' : '' ?>>Create device rule</option>
            <?php foreach ($rules as $rule): ?>
                <option value="<?= (int) $rule['id'] ?>" <?= $selectedRule === (string) $rule['id'] ? 'selected' : '' ?>>
                    <?= icct_nms_h(($rule['name'] ?? 'Deleted template')) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>
    <div id="type-rule-fields" hidden>
        <?php foreach ([
            'host_template' => ['Device Template', 'Template assigned to matching discovered devices.', array_column(db_fetch_assoc('SELECT id,name FROM host_template ORDER BY name'), 'name', 'id')],
            'availability_method' => ['Availability Method', 'Availability check for discovered devices.', $GLOBALS['availability_options']],
            'sysDescr' => ['System Description Match', 'Expression to match against the SNMP system description.', 255],
            'sysName' => ['System Name Match', 'Expression to match against the SNMP system name.', 128],
            'sysOid' => ['System OID Match', 'Expression to match against the SNMP system object identifier.', 60],
        ] as $field => [$label, $help, $choices]): ?>
            <label class="field">
                <span class="field-label" data-field-help="<?= icct_nms_h($help) ?>"><?= icct_nms_h($label) ?></span>
                <?php if (is_array($choices)): ?>
                    <span class="select-wrap">
                    <select name="device_rule[<?= $field ?>]" form="device-type-editor" data-rule-field="<?= $field ?>" <?= $field === 'host_template' ? 'data-searchable-template="Device Template"' : '' ?> disabled>
                        <?php foreach ($choices as $key => $name): ?>
                            <option value="<?= (int) $key ?>"><?= icct_nms_h($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                    </span>
                <?php else: ?>
                    <input name="device_rule[<?= $field ?>]" form="device-type-editor" data-rule-field="<?= $field ?>" maxlength="<?= $choices ?>" disabled>
                <?php endif; ?>
            </label>
        <?php endforeach; ?>
        <input type="hidden" form="device-type-editor" name="rule_revision" id="type-rule-revision">
    </div>
</div>
<div class="type-create-actions" data-new-rule-actions="device" hidden>
    <button type="button" class="button" data-cancel-rule>Cancel</button>
    <button type="button" class="button primary" data-save-item="device">Save</button>
</div>
    <?php foreach ($rules as &$rule) {
        $rule['revision'] = icct_nms_rule_revision($rule);
        $rule['sysDescr'] = htmlspecialchars_decode($rule['sysDescr'] ?? '', ENT_QUOTES);
    }
    unset($rule); ?>
    <script type="application/json" id="type-rule-data"><?= json_encode([
        'rules' => array_column($rules, null, 'id'), 'availability' => $defaultAvailability,
        'draft' => $draft, 'revision' => $typeValues['rule_revision'] ?? null,
    ], JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?></script>
<?php endif; ?>
