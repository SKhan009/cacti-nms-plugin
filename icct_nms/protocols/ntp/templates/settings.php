<?php
/** Shared NTP settings for presets and inventory. */
require_once __DIR__ . '/../services/ntp_presets.php';
// Collection values remain saved automatically; alarms are edited through FCAPS graph/data sources.
$ntpAutomaticDevice = empty($presetMode);
$ntpBinding = empty($presetMode) && !empty($id) ? icct_nms_ntp_binding((int) $id) : [];
$ntpOptions = $ntpBinding['settings'] ?? icct_nms_ntp_options($ntp ?? []);
$ntpRetry = ($failedProtocol ?? '') === 'ntp' ? $_POST : [];
if ($ntpRetry && is_scalar($ntpRetry['retention_days'] ?? null)) {
    $ntpOptions['retention_days'] = $ntpRetry['retention_days'];
}
?>
<link rel="stylesheet" href="protocols/ntp/css/settings.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/settings.css'), 0, 12) ?>">
<div data-ntp-settings data-cacti-address="<?= icct_nms_h(icct_nms_ntp_cacti_address()) ?>">
    <div class="protocol-grid cols-4">
        <label class="field">
            <span class="field-label">Collection method
                <?php $ntpHelpText = 'Queries the configured NTP server directly over UDP.'; require __DIR__ . '/help.php'; ?>
            </span>
            <input type="text" value="Direct NTP (UDP 123)" readonly aria-readonly="true">
            <input type="hidden" name="ntp_method" value="udp">
        </label>
        <label class="field" data-ntp-methods="udp">
            <span class="field-label">NTP server IP address (IPv4 or IPv6)
                <?php $ntpHelpText = 'Enter the IP address of the NTP server. To test against this Cacti host, enter its interface IP and make sure Chrony is serving NTP and allows the assigned poller. Queries use the saved port.';
                require __DIR__ . '/help.php'; ?>
            </span>
            <input name="server_address" maxlength="45" autocomplete="off" spellcheck="false" placeholder="192.0.2.10 or 2001:db8::10" value="<?= icct_nms_h(icct_nms_ntp_form_server_address($ntp ?? [])) ?>"
                required>
        </label>

    </div>
    <?php // Keep persisted values in form submissions, including device-type drafts and preset changes.
    $ntpAutomaticValues = [
        'timeout' => $ntp['timeout'] ?? 5,
        'interval_seconds' => max(1, (int) read_config_option('poller_interval')),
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
    <?php if (isset($ntpOptions['graphs'])): ?>
        <input type="hidden" name="graphs" value="<?= icct_nms_h(json_encode($ntpOptions['graphs'], JSON_THROW_ON_ERROR)) ?>">
    <?php endif; ?>
</div>
<script src="protocols/ntp/js/settings.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/settings.js'), 0, 12) ?>" defer></script>
<?php if (!empty($presetMode)) {
    $templateProtocol='ntp'; $templateSettings=$ntp;
    require __DIR__.'/../../shared/templates/template_selection.php';
} ?>
<div class="protocol-actions">

    <button
        class="button primary"
        type="submit">Save</button>
</div>
