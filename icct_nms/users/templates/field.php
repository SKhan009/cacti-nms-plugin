<?php
/** Render one metadata-defined field using plugin controls and shared accessible tooltips. */
$controlId = 'group-field-' . $name;
$method = $field['method'] ?? 'textbox';
$value = $field['value'];
// General rights and login choices remain mutually exclusive, as in Cacti.
$showOptions = in_array($name, ['show_tree', 'show_list', 'show_preview', 'login_opts'], true);
?>
<div class="field">
    <label id="<?= icct_nms_h($controlId) ?>-label" class="field-label" for="<?= icct_nms_h(
    $controlId,
) ?>"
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
    <?php elseif ($showOptions): ?>
        <div class="group-choice-options" role="radiogroup" aria-labelledby="<?= icct_nms_h(
            $controlId,
        ) ?>-label">
            <?php foreach ($field['choices'] as $option => $caption): ?>
                <label class="switch-label group-switch group-choice">
                    <input type="radio" class="switch-input" name="<?= icct_nms_h($name) ?>"
                        value="<?= icct_nms_h($option) ?>" <?= (string) $value === (string) $option
    ? 'checked'
    : '' ?>>
                    <span class="switch-track" aria-hidden="true"></span>
                    <span><?= icct_nms_h($caption) ?></span>
                </label>
            <?php endforeach; ?>
        </div>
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
            type="<?= $method === 'textbox_password'
                ? 'password'
                : 'text' ?>" autocomplete="<?= $method === 'textbox_password'
    ? 'new-password'
    : 'off' ?>" value="<?= $method === 'textbox_password' ? '' : icct_nms_h($value) ?>"
            maxlength="<?= (int) ($field['max_length'] ?? 255) ?>" <?= $name === 'username'
    ? 'required'
    : '' ?>>
    <?php endif; ?>
</div>
