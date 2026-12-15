<!-- Alarm sources retain separate settings while sharing the parent form submission. -->
<section
    id="device-fcaps"
    class="device-fcaps"
    data-alarm-editor
    <?= isset($typeAlarms) ? 'data-type-alarms' : 'hidden' ?>>
    <section
        id="fcaps-fault"
        aria-label="Alarms">
        <div class="type-alarm-toolbar">
            <div class="type-alarm-navigation">
                <label class="field"><span class="field-label">Protocol / alarm source</span>
                    <select id="type-alarm-source">
                        <option value="">No selected alarm sources</option>
                    </select>
                </label>
                <input id="type-alarm-search" type="search" aria-label="Search alarm sources" placeholder="Search alarm sources">
            </div>
        <div class="fcaps-form-actions">
            <button
                type="button"
                class="button primary"
                id="add-fault-rule">+ Add Rule</button>
            <?php if (!isset($typeAlarms)): ?><button
                type="submit"
                class="button primary"
                form="fault-form"
                formnovalidate
                id="save-fault-rule">Save</button><?php endif; ?>
        </div>
        </div>
        <?php if (!isset($typeAlarms) && !empty($id)):
            $savedGraphRules = icct_nms_fault_rules($id);
            $savedGraphObservations = icct_nms_fault_observations($old);
            $graphReadiness = icct_nms_fault_graph_readiness((int) $id, $savedGraphRules, $savedGraphObservations);
        ?>
            <div class="inline-feedback" id="fault-graph-readiness" role="status">
                <p>Saved graph alarms:
                    <?= (int) $graphReadiness['active'] ?> monitoring,
                    <?= (int) $graphReadiness['awaiting'] ?> awaiting readings,
                    <?= count($graphReadiness['missing']) ?> graph required.</p>
                <?php if ($graphReadiness['missing']): ?>
                    <p>Graph required: <?= icct_nms_h(implode(', ', $graphReadiness['missing'])) ?>.
                    Create the missing instances in <a href="inventory/controllers/device.php?id=<?= (int) $id ?>#data-query">Step 5 — Data Query</a>
                    (or Step 4 for system graphs).</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <form
            id="fault-form"
            method="post">
            <?php icct_nms_token(); ?>
            <input
                type="hidden"
                name="action"
                value="faults">
            <input
                type="hidden"
                name="fault_rules"
                id="fault-rules-value">
            <div class="fault-workspace">
                <aside
                    class="fault-alarm-sidebar"
                    aria-label="Measurements">
                    <section id="fault-graph-section">
                        <h3>Graph Templates</h3>
                        <div id="fault-alarm-navigation"></div>
                    </section>
                    <section
                        id="fault-oid-section"
                        hidden>
                        <section class="fault-snmp-list">
                            <h3>SNMP OIDs</h3>
                            <div
                                id="fault-oid-navigation"
                                class="fault-snmp-oid-list"></div>
                        </section>
                        <section class="fault-snmp-list">
                            <h3>MIB Repository</h3>
                            <div
                                id="fault-mib-navigation"
                                class="fault-snmp-oid-list"></div>
                        </section>
                    </section>
                    <section
                        id="fault-ntp-section"
                        hidden>
                        <h3>NTP Parameters</h3>
                        <div id="fault-ntp-navigation"></div>
                    </section>
                </aside>
                <div class="fault-alarm-editor">
                    <section
                        class="fault-saved-alarms"
                        aria-label="Alarm rules">
                        <div class="fault-alarm-list-heading">
                            <h3>Alarm rules</h3>
                            <a
                                id="fault-mib-repository-edit"
                                class="button"
                                target="_blank"
                                rel="noopener"
                                hidden>Edit in MIB Repository</a>
                        </div>
                        <ul id="fault-saved-alarm-list"></ul>
                    </section>
                    <section
                        class="fault-saved-alarms"
                        id="fault-mib-preset-section"
                        hidden>
                        <h3><span data-fault-preset-title>MIB Fault Presets</span> <?php $ntpHelpText = 'Select one or multiple alarm presets for the same data source. Each retains its own threshold, severity and enabled state. Use Add Rule for another independent alarm.';
                        require __DIR__ . '/../../protocols/ntp/templates/help.php'; ?></h3>
                        <div
                            id="fault-mib-presets"
                            aria-label="Select MIB fault presets"></div>
                    </section>
                    <?php if (!isset($typeAlarms)): ?>
                        <p id="fault-alarm-empty" hidden>Select a graph data source to configure thresholds. For indexed queries, create graphs for the required ports or sensors to collect readings.</p>
                    <?php endif; ?>
                    <div id="fault-rule-list"></div>
                </div>
            </div>
        </form>
        <?php require __DIR__ . '/passive_faults.php'; ?>
        <?php $faultCatalogue = icct_nms_fault_catalogue();
        $faultRules = $typeAlarms['fault_rules'] ?? $savedGraphRules ?? icct_nms_fault_rules($id);
        $faultObservations = $id ? ($savedGraphObservations ?? icct_nms_fault_observations($old)) : []; ?>
        <script
            type="application/json"
            id="fault-current-readings"><?= json_encode(
                $faultObservations,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE,
            ) ?></script>
    </section>
    <script type="application/json" id="fault-basic-graphs"><?= json_encode(
        $id ? (icct_nms_fault_basic_profile($id)['graph_ids'] ?? null) : null, JSON_THROW_ON_ERROR,
    ) ?></script>
    <script type="application/json" id="fault-query-graphs"><?= json_encode(
        $id ? icct_nms_fault_query_graph_ids($id) : [], JSON_THROW_ON_ERROR,
    ) ?></script>
    <script
        type="application/json"
        id="fault-catalogue"><?= json_encode(
            $faultCatalogue,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE,
        ) ?></script>
    <?php $ntpFaultCurrent = icct_nms_ntp_current($id);
    $ntpFaultAssignment = icct_nms_ntp_assignment($id);
    $ntpEditorParameters = icct_nms_ntp_fault_parameters(
        isset($typeAlarms) ? null : icct_nms_ntp_fault_method($ntpFaultAssignment, $ntpFaultCurrent['sample']),
    );
    foreach (icct_nms_ntp_fault_default_preset() as $parameter => $starter) {
        if (isset($ntpEditorParameters[$parameter])) {
            $ntpEditorParameters[$parameter]['starter'] = $starter;
        }
    } ?>
    <script
        type="application/json"
        id="fault-ntp-parameters"><?= json_encode(
            $ntpEditorParameters,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
        ) ?></script>
    <script
        type="application/json"
        id="fault-ntp-readings"><?= json_encode(
            [
                'values' => icct_nms_ntp_fault_values($ntpFaultCurrent),
                'attempted_epoch' => $ntpFaultCurrent['attempted_epoch'],
                'stale_seconds' => $ntpFaultAssignment['stale_seconds'] ?? null,
                'status' => $ntpFaultCurrent['status'],
            ],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
        ) ?></script>
    <script
        type="application/json"
        id="fault-mib-preset-values"><?= json_encode(
            icct_nms_fault_presets($id, isset($typeAlarms) || !$id, true),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
        ) ?></script>
    <script
        type="application/json"
        id="saved-fault-rules"><?= json_encode($faultRules, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
</section>
<script
    type="application/json"
    id="fault-parameters"><?= json_encode(
        icct_nms_fault_parameters($id),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE,
    ) ?></script>
