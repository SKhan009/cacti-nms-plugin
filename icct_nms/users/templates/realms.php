<?php
/** All Cacti and extension realms retain their native IDs and save semantics. */
?>
<p>Switches configure direct user permissions. Permissions inherited from enabled groups remain active.</p>
<div class="group-permissions-heading">
    <h2>User Permissions</h2>
    <label class="switch-label group-switch">
        <input type="checkbox" class="switch-input" role="switch" data-select-all="realms[]">
        <span class="switch-track" aria-hidden="true"></span>
        <span>Select all permissions</span>
    </label>
</div>
<?php foreach ($view['realms'] as $section => $realms): ?>
    <?php if (str_starts_with($section, 'ICCT NMS — ')) { continue; } ?>
    <fieldset class="group-section group-permission-section">
        <legend><?= icct_nms_h($section) ?></legend>
        <div class="group-permission-grid">
            <?php foreach ($realms as $realm => $label): ?>
                <label class="switch-label group-switch group-permission" title="<?= icct_nms_h(
                    $label,
                ) ?>">
                    <input type="checkbox" class="switch-input" role="switch" name="realms[]" value="<?= (int) $realm ?>"
                        <?= in_array((int) $realm, $view['selected_realms'], true)
                            ? 'checked'
                            : '' ?>>
                    <span class="switch-track" aria-hidden="true"></span>
                    <span><?=
                    icct_nms_h($label);
                    if (
                        in_array((int) $realm, $view['inherited_realms'], true)
                    ): ?> <small>(Inherited from group)</small><?php endif;
                    ?></span>
                </label>
            <?php endforeach; ?>
        </div>
    </fieldset>
<?php endforeach; ?>

<?php require dirname(__DIR__, 2) . '/shared/templates/section_permissions.php'; ?>
