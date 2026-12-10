<?php /**
 * Close the Inventory shell and load local progressive UI behavior.
 */ ?>
</section>
</main>
<dialog
    id="message-dialog"
    aria-labelledby="message-title"
    aria-describedby="message-text">
    <div class="message-heading">
        <h2 id="message-title"></h2>
        <button
            type="button"
            id="message-close"
            aria-label="Close message">×</button>
    </div>
    <p id="message-text"></p>
    <div class="message-actions">
        <button
            class="button"
            type="button"
            id="message-cancel">Cancel</button>
        <button
            class="button primary"
            type="button"
            id="message-confirm">OK</button>
    </div>
</dialog>
<dialog
    id="shared-diagnostic-dialog"
    aria-labelledby="shared-diagnostic-title">
    <div class="message-heading">
        <h2 id="shared-diagnostic-title">Device Diagnostics</h2>
        <button
            type="button"
            data-shared-diagnostic-close
            aria-label="Close diagnostics">×</button>
    </div>
    <form id="shared-diagnostic-form">
        <?php icct_nms_token(); ?>
        <input
            type="hidden"
            name="host_id">
        <input
            type="hidden"
            name="action"
            value="queue">
        <div class="field">
            <label
                class="field-label"
                for="shared-diagnostic-tool">Diagnostic method</label>
            <select
                id="shared-diagnostic-tool"
                name="tool"></select>
        </div>
        <div class="protocol-actions">
            <button
                class="button primary"
                type="submit">Run Diagnostic</button>
        </div>
    </form>
    <p
        id="shared-diagnostic-status"
        role="status"
        aria-live="polite"></p>
    <section
        id="shared-diagnostic-reading"
        class="diagnostic-reading"
        aria-label="Diagnostic output"
        hidden>
        <div
            class="device-view-tabs diagnostic-reading-tabs"
            role="tablist"
            aria-label="Diagnostic result">
            <button
                type="button"
                role="tab"
                id="shared-diagnostic-summary-tab"
                aria-selected="true"
                aria-controls="shared-diagnostic-summary">Summary</button>
            <button
                type="button"
                role="tab"
                id="shared-diagnostic-raw-tab"
                aria-selected="false"
                aria-controls="shared-diagnostic-raw"
                tabindex="-1">Raw data</button>
        </div>
        <div
            class="diagnostic-reading-panel"
            id="shared-diagnostic-summary"
            role="tabpanel"
            aria-labelledby="shared-diagnostic-summary-tab"
            tabindex="0"></div>
        <div
            class="diagnostic-reading-panel"
            id="shared-diagnostic-raw"
            role="tabpanel"
            aria-labelledby="shared-diagnostic-raw-tab"
            hidden>
            <pre id="shared-diagnostic-output" tabindex="0" aria-label="Raw diagnostic output"></pre>
        </div>
    </section>
    <div class="message-actions">
        <button
            class="button"
            type="button"
            data-shared-diagnostic-close>Close</button>
    </div>
</dialog>
<script
    src="shared/js/diagnostic-popup.js?v=<?= substr(hash_file('sha256', ICCT_NMS_ROOT . '/shared/js/diagnostic-popup.js'), 0, 12) ?>"
    defer></script>
<script
    src="protocols/syslog/js/syslog-settings.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../protocols/syslog/js/syslog-settings.js'), 0, 12) ?>"
    defer></script>
<script
    src="shared/js/inventory.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/inventory.js'), 0, 12) ?>"
    defer></script>
<?php require_once __DIR__ . '/../services/native_field_help.php'; ?>
<script type="application/json" id="icct-native-field-help"><?= json_encode(icct_nms_native_field_help(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script
    src="shared/js/help-tooltip.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/help-tooltip.js'), 0, 12) ?>"
    defer></script>
<script
    src="protocols/netflow/js/netflow-presets.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../protocols/netflow/js/netflow-presets.js'), 0, 12) ?>"
    defer></script>
<?php if (!empty($deviceViewPage)): ?>
    <script
        src="inventory/js/device-live-readings.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../inventory/js/device-live-readings.js'), 0, 12) ?>"
        defer></script>
    <script
        src="protocols/netflow/js/netflow-view.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../protocols/netflow/js/netflow-view.js'), 0, 12) ?>"
        defer></script>
    <script
        src="ports/js/device-view-ports.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../ports/js/device-view-ports.js'), 0, 12) ?>"
        defer></script>
<?php endif; ?>
<?php if (!empty($wizard)): ?>
    <dialog
        id="unsaved-dialog"
        aria-labelledby="unsaved-title">
        <div class="message-heading">
            <h2 id="unsaved-title">Unsaved changes</h2>
            <button
                type="button"
                data-draft-choice="cancel"
                aria-label="Close unsaved changes">×</button>
        </div>
        <p>Save your changes before leaving this device?</p>
        <div class="message-actions">
            <button
                type="button"
                class="button"
                data-draft-choice="cancel">Keep editing</button>
            <button
                type="button"
                class="button"
                data-draft-choice="discard">Discard</button>
            <button
                type="button"
                class="button primary"
                data-draft-choice="save">Save</button>
        </div>
    </dialog>
    <script
        src="ports/js/ports.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../ports/js/ports.js'), 0, 12) ?>"
        defer></script>
    <script
        src="fcaps/js/fcaps.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../fcaps/js/fcaps.js'), 0, 12) ?>"
        defer></script>
    <script
        src="inventory/js/wizard.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../inventory/js/wizard.js'), 0, 12) ?>"
        defer></script>
<?php endif; ?>
<?php if (!empty($presetsPage)): ?>
    <script src="fcaps/js/fcaps.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../fcaps/js/fcaps.js'), 0, 12) ?>" defer></script>
    <script src="ports/js/ports.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../ports/js/ports.js'), 0, 12) ?>" defer></script>
    <script
        src="protocols/shared/js/protocol-presets.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../protocols/shared/js/protocol-presets.js'), 0, 12) ?>"
        defer></script>
    <script
        src="presets/js/presets.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../presets/js/presets.js'), 0, 12) ?>"
        defer></script>
    <script src="presets/js/type_graph_rule.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../presets/js/type_graph_rule.js'), 0, 12) ?>" defer></script>
    <link rel="stylesheet" href="presets/css/type_protocol_config.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../../presets/css/type_protocol_config.css'), 0, 12) ?>">
    <link rel="stylesheet" href="presets/css/type_multiselect.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../../presets/css/type_multiselect.css'), 0, 12) ?>">
    <script src="presets/js/type_rule_picker.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../presets/js/type_rule_picker.js'), 0, 12) ?>" defer></script>
    <script src="presets/js/type_multiselect.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../presets/js/type_multiselect.js'), 0, 12) ?>" defer></script>
<?php endif; ?>
<?php if (!empty($mapPage)): ?>
    <script
        src="dashboard/widgets/js/dashboard.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../dashboard/widgets/js/dashboard.js'), 0, 12) ?>"
        defer></script>
    <script
        src="shared/assets/vendor/leaflet/leaflet.js"
        defer></script>
    <script
        src="dashboard/rack-view/js/rack-view.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../dashboard/rack-view/js/rack-view.js'), 0, 12) ?>"
        defer></script>
    <script
        src="dashboard/topology/js/topology-view.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../dashboard/topology/js/topology-view.js'), 0, 12) ?>"
        defer></script>
    <script
        src="dashboard/map/js/map.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../dashboard/map/js/map.js'), 0, 12) ?>"
        defer></script>
<?php endif; ?>
<?php if (!empty($topologyConfigurationPage)): ?>
    <script
        src="dashboard/topology/js/topology-configuration.js?v=<?= substr(
            hash_file('sha256', __DIR__ . '/../../dashboard/topology/js/topology-configuration.js'),
            0,
            12,
        ) ?>"
        defer></script>
<?php endif; ?>
<?php if (!empty($mibRepositoryPage)): ?>
    <script
        src="protocols/snmp/mibs/js/mib-upload.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../protocols/snmp/mibs/js/mib-upload.js'), 0, 12) ?>"
        defer></script>
    <?php if (
        ($mode ?? '') ===
        'selection'
    ): ?>
        <script
            src="protocols/snmp/mibs/js/mib-tree.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../protocols/snmp/mibs/js/mib-tree.js'), 0, 12) ?>"
            defer></script>
    <?php endif; ?>
    <?php if (($mode ?? '') === 'list'): ?>
        <script
            src="protocols/snmp/mibs/js/mib-list.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../protocols/snmp/mibs/js/mib-list.js'), 0, 12) ?>"
            defer></script>
    <?php endif; ?>
    <script
        src="protocols/snmp/mibs/js/mib-repository.js?v=<?= substr(
            hash_file('sha256', __DIR__ . '/../../protocols/snmp/mibs/js/mib-repository.js'),
            0,
            12,
        ) ?>"
        defer></script>
    <script
        src="protocols/snmp/mibs/js/mib-wizard.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../../protocols/snmp/mibs/js/mib-wizard.js'), 0, 12) ?>"
        defer></script>
<?php endif; ?>
<?php if (!empty($alarmDetail) || (!empty($alarmsPage) && empty($alarmAckPage) && empty($alarmEscalatePage) && empty($alarmTicketPage))): ?>
    <script src="shared/assets/vendor/pdfmake/pdfmake.min.js" defer></script>
    <script src="shared/assets/vendor/pdfmake/vfs_fonts.js" defer></script>
    <script
        src="alarms/js/alarm-report.js?v=<?= substr(hash_file('sha256', ICCT_NMS_ROOT . '/alarms/js/alarm-report.js'), 0, 12) ?>"
        defer></script>
<?php endif; ?>
<?php if (!empty($alarmDetail)): ?>
    <script
        src="alarms/js/alarm-detail.js?v=<?= substr(hash_file('sha256', ICCT_NMS_ROOT . '/alarms/js/alarm-detail.js'), 0, 12) ?>"
        defer></script>
<?php endif; ?>
<?php if (!empty($alarmAckPage)): ?>
    <script
        src="alarms/js/alarm-ack.js?v=<?= substr(hash_file('sha256', ICCT_NMS_ROOT . '/alarms/js/alarm-ack.js'), 0, 12) ?>"
        defer></script>
<?php endif; ?>
<?php if (!empty($alarmEscalatePage)): ?>
    <script
        src="alarms/js/alarm-escalate.js?v=<?= substr(hash_file('sha256', ICCT_NMS_ROOT . '/alarms/js/alarm-escalate.js'), 0, 12) ?>"
        defer></script>
<?php endif; ?>
<?php if (!empty($alarmTicketPage)): ?>
    <script
        src="alarms/js/ticket-action.js?v=<?= substr(hash_file('sha256', ICCT_NMS_ROOT . '/alarms/js/ticket-action.js'), 0, 12) ?>"
        defer></script>
<?php endif; ?>
<?php if (
    !empty($alarmsPage) &&
    !isset($alarmDetail) &&
    empty($alarmAckPage) &&
    empty($alarmEscalatePage) &&
    empty($alarmTicketPage)
): ?>
    <script
        src="alarms/js/alarms.js?v=<?= substr(hash_file('sha256', ICCT_NMS_ROOT . '/alarms/js/alarms.js'), 0, 12) ?>"
        defer></script>
<?php endif; ?>
<script src="shared/js/permissions.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/permissions.js'), 0, 12) ?>" defer></script>
<script src="shared/js/profile-menu.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/profile-menu.js'), 0, 12) ?>" defer></script>
</body>
</html>
