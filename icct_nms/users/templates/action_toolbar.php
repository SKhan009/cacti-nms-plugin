<?php
/** Bulk actions are available directly, with copy naming deferred to its dialog. */
?>
<?php if (!in_array($step, ['list', 'members'], true)): ?>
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
        <h2 id="group-copy-title">Copy Users</h2>
        <div data-new-user-copy>
            <p>Copies include permissions, settings and group memberships. Set a new password before using a copied local account.</p>
            <?php icct_nms_input(
                'New User Name',
                'prefix',
                'NewUser',
                'text',
                'maxlength="255"',
            ); ?>
            <?php icct_nms_input('Full Name', 'new_fullname', '', 'text', 'maxlength="128"'); ?>
            <?php icct_nms_select('Authentication Realm', 'new_realm', get_auth_realms(), 0); ?>
        </div>
        <div data-existing-user-copy hidden>
            <p>This replaces this user’s direct permissions and settings with those of the selected user, and adds their group memberships. The login name and password are preserved.</p>
            <?php icct_nms_select(
                'Copy from User',
                'template_user',
                [0 => 'Select a user'] + $view['user_choices'],
                0,
            ); ?>
        </div>
        <div class="group-actions">
            <button class="button" type="button" data-copy-cancel>Cancel</button>
            <button class="button primary" type="button" data-copy-confirm>Copy User</button>
        </div>
    </dialog>
<?php endif; ?>
