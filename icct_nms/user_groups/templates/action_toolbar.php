<?php
/** Bulk actions are available directly, with copy naming deferred to its dialog. */
?>
<?php if (!in_array($step, ['list', 'members', 'graphs'], true)): ?>
<div class="group-action-toolbar" role="toolbar" aria-label="Selected record actions">
    <span data-selection-count aria-live="polite">0 selected</span>
    <div class="group-icon-actions">
        <?php foreach ($actions as $icon => $caption): ?>
            <button class="group-icon-button" type="submit" name="operation" value="<?= icct_nms_h(
                $icon,
            ) ?>"
                aria-label="<?= icct_nms_h($caption) ?> selected" data-tooltip="<?= icct_nms_h(
     $caption,
 ) ?> selected"
                data-bulk-action>
                <?php require __DIR__ . '/action_icon.php'; ?>
            </button>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
<?php if ($step === 'list'): ?>
    <dialog class="group-copy-dialog" aria-labelledby="group-copy-title">
        <h2 id="group-copy-title">Copy User Groups</h2>
        <p>Copies include permissions and settings. Members are not copied.</p>
        <?php icct_nms_input(
            'Copy Name Prefix',
            'prefix',
            'New Group',
            'text',
            'maxlength="' . (icct_groups_name_limit() - 2) . '"',
        ); ?>
        <div class="group-actions">
            <button class="button" type="button" data-copy-cancel>Cancel</button>
            <button class="button primary" type="button" data-copy-confirm>Copy Groups</button>
        </div>
    </dialog>
<?php endif; ?>
