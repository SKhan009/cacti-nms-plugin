<?php
/** Render one metadata-defined field using plugin controls and shared accessible tooltips. */
$controlId = 'group-field-' . $name;
$method = $field['method'] ?? 'textbox';
$value = $field['value'];
?>
<div class="field">
    <label class="field-label" for="<?= icct_nms_h($controlId) ?>"
        data-field-help="<?= icct_nms_h($field['description']) ?>"
        title="<?= icct_nms_h($field['description']) ?>">
        <?= icct_nms_h($field['friendly_name'] ?? $name) ?>
    </label>
    <?php if ($method === 'checkbox'): ?>
        <label class="switch-label group-switch">
            <input id="<?= icct_nms_h(
                $controlId,
            ) ?>" type="checkbox" class="switch-input" role="switch" name="<?= icct_nms_h($name) ?>"
                value="on" <?= $value === 'on' ? 'checked' : '' ?>>
            <span class="switch-track" aria-hidden="true"></span>
            <span class="group-switch-state" aria-hidden="true"></span>
        </label>
    <?php elseif ($field['choices']): ?>
        <span class="select-wrap">
            <select id="<?= icct_nms_h($controlId) ?>" name="<?= icct_nms_h($name) ?>">
                <?php if (!array_key_exists((string) $value, $field['choices'])): ?>
                    <option value="<?= icct_nms_h(
                        $value,
                    ) ?>" selected>Saved value unavailable: <?= icct_nms_h($value) ?></option>
                <?php endif; ?>
                <?php foreach ($field['choices'] as $option => $caption): ?>
                    <option value="<?= icct_nms_h($option) ?>" <?= (string) $value ===
(string) $option
    ? 'selected'
    : '' ?>><?= icct_nms_h($caption) ?></option>
                <?php endforeach; ?>
            </select>
        </span>
    <?php else: ?>
        <input id="<?= icct_nms_h($controlId) ?>" name="<?= icct_nms_h($name) ?>"
            type="text" value="<?= icct_nms_h($value) ?>"
            maxlength="<?= (int) ($field['max_length'] ?? 255) ?>" <?= $name === 'name'
    ? 'required'
    : '' ?>>
    <?php endif; ?>
</div>
