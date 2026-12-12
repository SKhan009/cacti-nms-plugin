<?php
$trapPreset = ($presetMode ? $protocolPresets : icct_nms_protocol_presets())['snmp_notifications'] ?? [];
$trapEnabled = $trapSender !== '' || (!$trapBinding && (string) ($trapPreset['trap_enabled'] ?? '0') === '1');
?>
<div class="protocol-content trap-receiver-settings" id="trap-receiver-settings">
    <form method="post">
        <?php icct_nms_token(); ?>
        <input type="hidden" name="action" value="<?= $presetMode ? 'save_protocol_defaults' : 'trap_sender' ?>">
        <?php if ($presetMode): ?>
            <input type="hidden" name="preset_protocol" value="snmp_notifications">
        <?php endif; ?>
        <input type="hidden" name="trap_source_mode" value="device">
        <div class="protocol-grid cols-2">
            <label class="field">
                <span class="field-label">Collect traps and informs</span>
                <span class="select-wrap">
                    <select name="trap_enabled">
                        <option value="0" <?= !$trapEnabled ? 'selected' : '' ?>>Off</option>
                        <option value="1" <?= $trapEnabled ? 'selected' : '' ?>>On</option>
                    </select>
                </span>
            </label>
            <label class="field">
                <span class="field-label">Sender IP</span>
                <input readonly value="<?= icct_nms_h(!$presetMode && $id ? $host['hostname'] : 'Device IP address') ?>">
            </label>
        </div>
        <p class="field-help">Send notifications to the assigned collector. The sender IP must be authorized and match the device IP.</p>
        <div class="protocol-actions"><button class="button primary" type="submit">Save</button></div>
    </form>
</div>
