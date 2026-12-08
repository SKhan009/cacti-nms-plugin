<?php if (!is_realm_allowed(23)): ?>
    <p>Cacti Automation access is required to manage graph rules.</p>
<?php else:
    $queries = db_fetch_assoc($GLOBALS['fields_automation_graph_rules_edit1']['snmp_query_id']['sql']);
    $graphRules = [];
    foreach (db_fetch_assoc('SELECT id FROM automation_graph_rules ORDER BY name,id') as $entry) {
        $rule = icct_nms_graph_rule((int) $entry['id']);
        if ($rule) $graphRules[$rule['id']] = $rule;
    }
    $queryFields = [];
    foreach ($queries as $query) $queryFields[$query['id']] = icct_nms_graph_criteria_fields('graphs', (int) $query['id']);
    $meta = $GLOBALS['fields_automation_graph_rules_edit1'] + $GLOBALS['fields_automation_graph_rules_edit2'] + $GLOBALS['fields_automation_graph_rules_edit3'];
?>
<div class="type-create-actions"><button class="button primary" type="button" data-create-rule="type-graph-choice">+ Add Graph Rule</button></div>
<div class="type-rule-grid" id="type-graph-editor">
    <label class="field"><span class="field-label" data-field-help="Select or create a Cacti automation rule for SNMP Data Queries. NTP and NetFlow provision their selected Graph Templates from Protocol Config.">Graph Rule</span>
        <select id="type-graph-choice" data-multi-key="graph_rule_ids" data-multi-label="Graph Rules" data-multi-selected="<?= icct_nms_h(json_encode(isset($typeValues['graph_rule_ids_present']) ? ($typeValues['graph_rule_ids'] ?? []) : icct_nms_type_selected_ids($editingType, 'graph_rule_ids', 'graph_rule_id'))) ?>"><option value="">None</option><option value="new">Create graph rule</option>
            <?php foreach ($graphRules as $rule): ?>
                <option value="<?= (int) $rule['id'] ?>"><?= icct_nms_h($rule['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <div id="graph-preview-options" hidden>
        <?php foreach (['rule'=>__('Rule Details.'), 'hosts'=>__('Matching Devices.'), 'graphs'=>__('Matching Objects.')] as $key=>$caption): ?>
            <label><input type="checkbox" data-graph-toggle="<?= $key ?>" <?= ($_SESSION['automation_graph_rules_show_' . $key] ?? ($key === 'rule')) ? 'checked' : '' ?>>
                <span data-show="<?= icct_nms_h(__('Show') . ' ' . $caption) ?>" data-hide="<?= icct_nms_h(__("Don't Show") . ' ' . $caption) ?>"></span>
            </label>
        <?php endforeach; ?>
    </div>
    <?php foreach ($meta as $key => $field): ?>
        <label class="field" data-graph-detail hidden><span class="field-label" data-field-help="<?= icct_nms_h($field['description']) ?>"><?= icct_nms_h($field['friendly_name']) ?></span>
            <?php if ($key === 'name'): ?>
                <input data-graph-field="name" maxlength="255">
            <?php elseif ($key === 'enabled'): ?>
                <input type="checkbox" data-graph-field="enabled">
            <?php else: ?>
                <select data-graph-field="<?= icct_nms_h($key) ?>">
                    <?php if ($key === 'snmp_query_id') foreach ($queries as $query): ?>
                        <option value="<?= (int) $query['id'] ?>"><?= icct_nms_h($query['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </label>
    <?php endforeach; ?>
</div>
<?php foreach (['devices'=>'Device Selection Criteria','graphs'=>'Graph Creation Criteria'] as $key=>$label): ?>
    <section class="type-graph-criteria" data-graph-group="<?= $key ?>" hidden>
        <div class="graph-criteria-heading">
            <h3><?= $label ?></h3>
            <button type="button" class="button primary" data-add-criterion>Add</button>
        </div>
        <div data-criteria-rows></div>
    </section>
<?php endforeach; ?>
<?php foreach (['hosts'=>__('Matching Devices'), 'graphs'=>__('Matching Objects')] as $key=>$caption): ?>
<section data-match-panel="<?= $key ?>" hidden>
    <h3><?= icct_nms_h($caption) ?></h3>
    <div aria-live="polite" data-match-results></div>
</section>
<?php endforeach; ?>
<div class="type-create-actions" data-new-rule-actions="graph" hidden>
    <button type="button" class="button" data-cancel-rule>Cancel</button>
    <button type="button" class="button primary" data-save-item="graph">Save</button>
</div>
<script type="application/json" id="type-graph-data"><?= json_encode([
    'rules'=>$graphRules, 'selected'=>(string) ($editingType['graph_rule_id'] ?? ''),
    'draft'=>isset($typeValues['graph_rule']) && is_string($typeValues['graph_rule']) ? json_decode($typeValues['graph_rule'], true) : null,
    'types'=>db_fetch_assoc('SELECT id,name,snmp_query_id FROM snmp_query_graph ORDER BY name'),
    'devices'=>icct_nms_graph_criteria_fields('devices', 0), 'graphs'=>$queryFields,
    'operations'=>$GLOBALS['automation_oper'], 'operators'=>$GLOBALS['automation_op_array']['display'],
    'closeBracket'=>AUTOMATION_OPER_RIGHT_BRACKET,
], JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?></script>
<?php endif; ?>
