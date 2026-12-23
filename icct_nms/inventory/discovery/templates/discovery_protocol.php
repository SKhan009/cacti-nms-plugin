<?php
$mode = $discoveryForm['discovery_mode'] ?? 'snmp';
$port = $discoveryForm['ssh_port'] ?? icct_nms_protocol_presets()['ssh']['port'] ?? '';
?>
<div class="form-grid" data-discovery-protocol>
    <div class="field">
        <label for="discovery-mode">Discovery protocol</label>
        <select id="discovery-mode" name="discovery_mode" required>
            <?php foreach (icct_nms_discovery_modes() as $key=>$label): ?>
                <option value="<?= $key ?>" <?= $mode === $key ? 'selected' : '' ?>><?= icct_nms_h($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="discovery-ssh-port">SSH port</label>
        <input id="discovery-ssh-port" name="ssh_port" type="number" min="1" max="65535" value="<?= icct_nms_h(is_scalar($port) ? (string)$port : '') ?>">
        <small>An SSH handshake identifies the service. Monitoring verifies authentication after host key approval.</small>
    </div>
</div>
<script src="inventory/discovery/js/discovery-protocol.js" defer></script>
