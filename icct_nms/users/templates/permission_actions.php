<?php
/** Row actions change the direct resource rule; effective access still follows core policy. */
?>
<div class="group-icon-actions">
    <?php foreach (
        ['grant' => 'Grant Access', 'revoke' => 'Revoke Access', 'default' => 'Use Default Policy']
        as $icon => $caption
    ): ?>
        <button type="submit" class="group-icon-button" name="permission_<?= $icon ?>"
            value="<?= (int) $row['id'] ?>" data-row-action="<?= $icon ?>"
            aria-label="<?= icct_nms_h($caption . ': ' . $row['name']) ?>"
            data-tooltip="<?= $caption ?>">
            <?php require __DIR__ . '/action_icon.php'; ?>
        </button>
    <?php endforeach; ?>
</div>
