<?php
/** Realm names come from Cacti and installed plugins; no hard-coded permission IDs. */
?>
<label class="group-checkbox">
    <input type="checkbox" data-select-all="realms[]"> Select all permissions
</label>
<?php foreach ($view['realms'] as $section => $realms): ?>
    <fieldset class="group-section">
        <legend><?= icct_nms_h($section) ?></legend>
        <div class="group-field-grid">
            <?php foreach ($realms as $realm => $label): ?>
                <label class="group-checkbox">
                    <input type="checkbox" name="realms[]" value="<?= (int) $realm ?>"
                        <?= in_array((int) $realm, $view['selected_realms'], true)
                            ? 'checked'
                            : '' ?>>
                    <span><?= icct_nms_h($label) ?></span>
                </label>
            <?php endforeach; ?>
        </div>
    </fieldset>
<?php endforeach; ?>
