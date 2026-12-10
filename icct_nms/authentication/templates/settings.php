<?php $asset = substr(hash_file('sha256', __DIR__ . '/../../user_groups/css/groups.css'), 0, 12); ?>
<link rel="stylesheet" href="user_groups/css/groups.css?v=<?= $asset ?>">
<section class="user-groups authentication-page" aria-labelledby="auth-heading" data-unsaved-error="<?= $errorMessage
    ? 'true'
    : 'false' ?>">
    <header class="inventory-heading">
        <div>
            <nav class="breadcrumb" aria-label="Breadcrumb"><a href="dashboard/controllers/topology.php">Dashboard</a><span>/</span><span>User Setting</span><span>/</span><span aria-current="page">Authentication</span></nav>
            <div class="group-title-row"><a class="device-back" href="dashboard/controllers/topology.php" aria-label="Back to Dashboard">←</a><h1 id="auth-heading">Authentication</h1></div>
            <p>Manage authentication methods, special users and account security.</p>
        </div>
        <div class="inventory-tools group-header-actions">
            <a class="button" href="dashboard/controllers/topology.php">Cancel</a>
            <button class="button primary" type="submit" form="authentication-form">Save</button>
        </div>
    </header>
    <?php if ($errorMessage): ?><p class="group-message error" role="alert"><?= icct_nms_h(
    $errorMessage,
) ?></p><?php endif; ?>
    <?php if ($notice): ?><p class="group-message" role="status"><?= icct_nms_h(
    $notice,
) ?></p><?php endif; ?>
    <form id="authentication-form" action="<?= icct_nms_h($url) ?>" method="post" data-group-editor>
        <?php icct_nms_token(); ?>
        <input type="hidden" name="revision" value="<?= icct_nms_h($revision) ?>">
        <?php foreach ($sections as $sectionId => $section): ?>
            <fieldset class="group-section" data-auth-section="<?= icct_nms_h($sectionId) ?>">
                <legend><?= icct_nms_h($section['label']) ?></legend>
                <?php foreach ([false, true] as $toggles): ?>
                    <?php if (
                        !array_filter(
                            $section['fields'],
                            static fn($field) => ($field['method'] === 'checkbox') === $toggles,
                        )
                    ) {
                        continue;
                    } ?>
                    <div class="group-field-grid group-settings-grid <?= $toggles
                        ? 'group-settings-toggles has-inputs'
                        : '' ?>">
                    <?php foreach ($section['fields'] as $name => $field): ?>
                        <?php if (($field['method'] === 'checkbox') !== $toggles) {
                            continue;
                        } ?>
                        <?php if ($field['method'] === 'textarea'): ?>
                            <div class="field"><label class="field-label" for="group-field-<?= icct_nms_h(
                                $name,
                            ) ?>" data-field-help="<?= icct_nms_h(
    $field['description'],
) ?>"><?= icct_nms_h($field['friendly_name']) ?></label><textarea id="group-field-<?= icct_nms_h(
    $name,
) ?>" name="<?= icct_nms_h($name) ?>" rows="4" maxlength="<?= (int) $field[
    'max_length'
] ?>"><?= icct_nms_h($field['value']) ?></textarea></div>
                        <?php else: ?>
                            <?php require __DIR__ . '/../../users/templates/field.php'; ?>
                            <?php if ($field['method'] === 'textbox_password'): ?>
                                <?php
                                $name .= '_confirm';
                                $field['friendly_name'] = 'Confirm ' . $field['friendly_name'];
                                require __DIR__ . '/../../users/templates/field.php';
                                ?>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </fieldset>
        <?php endforeach; ?>
    </form>
</section>
<script src="authentication/js/settings.js?v=<?= substr(
    hash_file('sha256', __DIR__ . '/../js/settings.js'),
    0,
    12,
) ?>" defer></script>
<script src="users/js/users.js?v=<?= substr(
    hash_file('sha256', __DIR__ . '/../../users/js/users.js'),
    0,
    12,
) ?>" defer></script>
