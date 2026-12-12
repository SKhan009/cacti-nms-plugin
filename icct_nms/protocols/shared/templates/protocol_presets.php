<?php /** Protocol presets are rendered through shared fields to keep device editors consistent. */
$presetMode = true;
$wizard = true;
$id = 0;
$protocolPresets = icct_nms_protocol_presets();
require_once __DIR__ . '/../../ntp/services/ntp_presets.php';
$protocolPresets['ntp'] = array_replace($protocolPresets['ntp'] ?? [], icct_nms_ntp_new_device_defaults());
if (!empty($typeProtocolEditor)) {
    foreach ($typeProtocolSettings as $section => $sectionSettings) {
        $protocolPresets[$section] = array_replace($protocolPresets[$section] ?? [], $sectionSettings);
    }
}
$failedProtocol = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error) {
    $key = $_POST['preset_protocol'] ?? '';
    if (
        is_string($key) &&
        in_array($key, ['cdp', 'lldp', 'snmp', 'snmp_notifications', 'snmp_discovery', 'ssh', 'serial', 'syslog', 'netflow', 'ntp'], true)
    ) {
        $protocolPresets[$key] = array_intersect_key(
            array_filter($_POST, 'is_scalar'),
            array_flip(icct_nms_protocol_preset_fields($key)),
        );
        $failedProtocol = $key;
    }
}
$protocolDraft = ['cdp', 'lldp', 'snmp', 'snmp_notifications', 'ssh', 'serial', 'syslog', 'netflow', 'ntp', 'tacacs'];
$host = array_replace(icct_nms_defaults(), $protocolPresets['snmp'] ?? []);
$host['snmp_community'] = 'public';
$host['description'] = 'Protocol defaults';
$discovery = [];
$ssh = $protocolPresets['ssh'] ?? [];
$serial = [];
$connections = []; ?>
<section
    id="protocol-defaults"
    class="<?= empty($typeProtocolEditor) ? 'protocol-defaults' : 'type-protocol-defaults' ?>">
    <?php require __DIR__ . '/protocol.php'; ?>
</section>
<script
    type="application/json"
    id="protocol-preset-profiles"><?= json_encode(
        [
            'saved' => icct_nms_protocol_presets(),
            'profiles' => icct_nms_protocol_profiles(),
            'variants' => icct_nms_protocol_variants(),
            'fields' => array_combine(
                ['snmp', 'ssh', 'serial', 'syslog', 'cdp', 'lldp', 'ntp', 'snmp_notifications'],
                array_map('icct_nms_protocol_preset_fields', [
                    'snmp',
                    'ssh',
                    'serial',
                    'syslog',
                    'cdp',
                    'lldp',
                    'ntp',
                    'snmp_notifications',
                ]),
            ),
        ],
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
    ) ?></script>
<?php $wizard = false; ?>
