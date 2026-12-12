<!-- Discovery observations show collector evidence before it is applied to inventory. -->
<input
    type="hidden"
    name="discovery_methods_present"
    value="1">
<fieldset class="device-discovery-observations">
    <legend>SNMP Network Discovery</legend>
    <label class="check-row" title="Show logical links to unique inventory IPs reported as remote route next hops.">
        <input type="checkbox" name="methods[]" value="routes"
            <?= in_array('routes', $savedMethods, true) ? 'checked' : '' ?>> Layer 3 next hops (routing table)
    </label>
    <?php foreach (
        ['arp' => 'IP neighbours (IPv4 / IPv6)', 'fdb' => 'MAC/FDB table'] as $method => $label
    ): ?>
        <label class="check-row">
            <input
                type="checkbox"
                name="methods[]"
                value="<?= $method ?>"
                <?= in_array($method, $savedMethods, true) ? 'checked' : '' ?>> <?= $label ?> <span
                class="field-info"
                tabindex="0"
                role="img"
                aria-label="Information about <?= icct_nms_h($label) ?>"
                data-tooltip="<?= $method === 'arp'
                    ? 'Collect IPv4 ARP (ipNetToMediaTable) and IPv4/IPv6 neighbours (ipNetToPhysicalTable) ' .
                        'through IP-MIB, using this device’s saved SNMP credentials. SNMP and collection must ' .
                        'be enabled. These are observations, not confirmed direct connections.'
                    : 'Collect learned MAC addresses through BRIDGE-MIB (dot1dTpFdbTable) and Q-BRIDGE-MIB ' .
                        '(dot1qTpFdbTable), using this device’s saved SNMP credentials. SNMP and collection ' .
                        'must be enabled. A learned MAC is not a confirmed direct connection.' ?>">
                <svg
                    viewBox="0 0 20 20"
                    aria-hidden="true">
                    <circle
                        cx="10"
                        cy="10"
                        r="8" />
                    <path d="M10 9v5M10 6v.5" />
                </svg>
            </span>
        </label>
    <?php endforeach; ?>
    <label class="check-row">
        <input
            type="checkbox"
            name="collection_enabled"
            value="1"
            <?= !$discovery || !empty($discovery['collection_enabled']) ? 'checked' : '' ?>> Enable collection
    </label>
</fieldset>
