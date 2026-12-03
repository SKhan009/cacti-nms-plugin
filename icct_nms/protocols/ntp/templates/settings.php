<?php
/** Shared NTP settings for presets and inventory. */
require_once __DIR__ . '/../services/ntp_presets.php';
// Collection values remain saved automatically; alarms are edited through FCAPS graph/data sources.
$ntpAutomaticDevice = empty($presetMode);
// Legacy Automatic assignments display their effective method without changing saved data.
if (($ntp['method'] ?? '') === 'auto') {
    $ntpContext = $ntpAssignment ?? $old ?? [];
    $ntp['method'] = !empty($ntpContext['hostname'])
        ? icct_nms_ntp_effective_method($ntp + $ntpContext) : 'udp';
}
$ntpBinding = !empty($id) ? icct_nms_ntp_binding((int) $id) : [];
$ntpOptions = $ntpBinding['settings'] ?? icct_nms_ntp_options($ntp ?? []);
$ntpRetry = ($failedProtocol ?? '') === 'ntp' ? $_POST : [];
if ($ntpRetry && is_scalar($ntpRetry['retention_days'] ?? null)) {
    $ntpOptions['retention_days'] = $ntpRetry['retention_days'];
}
$ntpHelp = [
    'method' => 'Direct NTP queries the server address you enter. Local collector chrony reads the assigned collector’s clock and requires its address in Basic Information.',
];
$ntpSsh = [];
$ntpChoices = array_diff_key(icct_nms_ntp_methods(), ['auto' => true]);
if (empty($presetMode) && !empty($id)) {
    try {
        $ntpSsh = icct_backend_ssh_device($id, false);
    } catch (Throwable $error) {
    }
}
if (empty($presetMode)) {
    $ntpHelp['method'] .= ' Use verified SSH to read a remote Linux device’s chrony status. SSH profile: ' .
        ($ntpSsh['preset_name'] ?? 'Assign and verify a profile in SSH settings') . '.';
} else {
    $ntpHelp['method'] .= ' Device chrony over verified SSH uses each device’s assigned SSH profile and verified host key.';
}
$ntpSshVerified = !empty($ntpSsh['enabled']) && !empty($ntpSsh['host_key']) &&
    ($ntpSsh['verified_endpoint'] ?? null) === ($ntpSsh['endpoint'] ?? null);
$ntpSshEnabled = empty($presetMode) && !empty($id) && $ntpSsh &&
    icct_backend_protocol_enabled($id, 'ssh');
?>
<link rel="stylesheet" href="protocols/ntp/css/settings.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/settings.css'), 0, 12) ?>">
<div data-ntp-settings data-cacti-address="<?= icct_nms_h(icct_nms_ntp_cacti_address()) ?>">
    <div class="protocol-grid cols-4">
        <label class="field">
            <span class="field-label">Collection method
                <?php $ntpHelpText = $ntpHelp['method']; require __DIR__ . '/help.php'; ?>
            </span>
            <select name="ntp_method" required>
                <option value="">Choose collection method</option>
                <?php foreach ($ntpChoices as $method => $label): ?>
                    <option value="<?= $method ?>" <?= ($ntp['method'] ?? '') === $method ? 'selected' : '' ?>><?= icct_nms_h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field" data-ntp-methods="udp">
            <span class="field-label">NTP server IP or hostname
                <?php $ntpHelpText = 'Enter a fixed NTP server IP or hostname, including a Cacti server running an NTP service. Queries use the saved port automatically.';
                require __DIR__ . '/help.php'; ?>
            </span>
            <input name="server_address" maxlength="253" value="<?= icct_nms_h(icct_nms_ntp_form_server_address($ntp ?? [])) ?>"
                required>
        </label>

        <label class="field" data-ntp-methods="local ssh">
            <span class="field-label">Expected chrony source IP (optional)
                <?php $ntpHelpText = 'Leave blank to use the source selected by chrony. This optional expected source is for alarm matching; it does not configure chrony or select its time server.';
                require __DIR__ . '/help.php'; ?>
            </span>
            <input <?= empty($ntpLimitMultiple['expected_source']) ? 'name="expected_source"' : '' ?> maxlength="45" <?= !empty($ntpLimitMultiple['expected_source']) ? 'readonly' : '' ?> value="<?= icct_nms_h($ntp['expected_source'] ?? '') ?>">
        </label>
    </div>
    <?php // Keep persisted values in form submissions, including device-type drafts and preset changes.
    $ntpAutomaticValues = [
        'timeout' => $ntp['timeout'] ?? 5,
        'interval_seconds' => $ntp['interval_seconds'] ?? max(60, (int) read_config_option('poller_interval')),
        'server_port' => $ntp['server_port'] ?? 123,
        'retention_days' => $ntpOptions['retention_days'] ?? 30,
    ];
    if (!$ntpAutomaticDevice) {
        foreach (['maximum_offset_ms', 'maximum_delay_ms', 'alarm_unsynchronized'] as $field) {
            if (empty($ntpLimitMultiple[$field])) $ntpAutomaticValues[$field] = $ntp[$field] ?? '';
        }
    }
    foreach ($ntpAutomaticValues as $field => $value): ?>
        <input type="hidden" name="<?= $field ?>" value="<?= icct_nms_h($value) ?>">
    <?php endforeach; ?>
    <input type="hidden" name="ntp_graph_selection" value="all">
</div>
<?php if (empty($presetMode)): ?>
<div
    class="inline-feedback error"
    data-ntp-ssh-error
    data-ssh-enabled="<?= $ntpSshEnabled ? '1' : '0' ?>"
    data-ssh-verified="<?= $ntpSshVerified ? '1' : '0' ?>"
    role="alert"
    hidden></div>
<?php endif; ?>
<script src="protocols/ntp/js/settings.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/settings.js'), 0, 12) ?>" defer></script>
<div class="protocol-actions">

    <button
        class="button primary"
        type="submit">Save</button>
</div>
