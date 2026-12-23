<?php
$disabled = ($actionDevice['disabled'] ?? '') === 'on';
$identity = hash('sha256', $actionDevice['description'] . "\0" . $actionDevice['hostname']);
?>
<div data-device-actions="<?= (int)$id ?>"
    data-identity="<?= $identity ?>"
    data-caption="<?= icct_nms_h($actionDevice['description'] . ' · ' . $actionDevice['hostname']) ?>">
    <button type="button" data-device-action="<?= $disabled ? 'enable' : 'disable' ?>"><?= $disabled ? 'Enable' : 'Disable' ?> Device</button>
    <div class="danger-action"><button type="button" data-device-action="delete">Delete Device</button></div>
</div>
