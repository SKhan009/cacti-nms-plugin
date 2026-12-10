<?php
/** Direct membership actions target one user and reuse core-backed membership writes. */
?>
<div class="group-icon-actions">
    <?php foreach (
        ['add' => 'Add to Group', 'remove' => 'Remove from Group']
        as $icon => $caption
    ): ?>
        <button type="submit" class="group-icon-button" name="member_<?= $icon ?>"
            value="<?= (int) $row['id'] ?>" data-row-action="<?= $icon ?>"
            aria-label="<?= icct_nms_h($caption . ': ' . $row['name']) ?>"
            data-tooltip="<?= $caption ?>"
            <?= ($icon === 'add') === !empty($row['associated']) ? 'disabled' : '' ?>>
            <?php require __DIR__ . '/action_icon.php'; ?>
        </button>
    <?php endforeach; ?>
</div>
