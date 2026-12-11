<?php
/** Per-row actions use the same CSRF-protected mutation service as the bulk toolbar. */
$menuId = 'group-menu-' . (int) $row['id']; ?>
<button type="button" class="group-icon-button" popovertarget="<?= $menuId ?>" aria-controls="<?= $menuId ?>" aria-expanded="false"
    aria-label="More actions for <?= icct_nms_h($row['name']) ?>" data-tooltip="More actions">
    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="12" cy="19" r="1"/></svg>
</button>
<div id="<?= $menuId ?>" popover hidden class="group-row-menu" aria-label="Actions for <?= icct_nms_h(
    $row['name'],
) ?>">
    <?php foreach (
        [
            'enable' => 'Enable',
            'disable' => 'Disable',
            'copy' => 'Copy',
        ]
        as $action => $caption
    ): ?>
        <button type="submit" <?= icct_users_protected((int) $row['id'], $action)
            ? 'disabled'
            : '' ?> name="row_<?= $action ?>" value="<?= (int) $row['id'] ?>"
            data-row-action="<?= $action ?>" aria-label="<?= $caption ?> <?= icct_nms_h(
     $row['name'],
 ) ?>"><?= $caption ?></button>
    <?php endforeach; ?>
</div>
