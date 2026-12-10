<?php
/** Page composition only. Data and choices have already been resolved by the view service. */
$hasEditorForm = !empty($view['fields']) || $step === 'realms';
$assetVersion = substr(hash_file('sha256', __DIR__ . '/../css/groups.css'), 0, 12);
?>
<link rel="stylesheet" href="user_groups/css/groups.css?v=<?= icct_nms_h($assetVersion) ?>">
<section class="user-groups <?= $step === 'list'
    ? 'user-groups-list'
    : '' ?>" aria-labelledby="groups-heading" data-unsaved-error="<?= $errorMessage
    ? 'true'
    : 'false' ?>">
    <header class="inventory-heading">
        <div>
            <nav class="breadcrumb" aria-label="Breadcrumb">
                <?php if ($step === 'list'): ?>
                    <a href="dashboard/controllers/topology.php">Dashboard</a>
                    <span aria-hidden="true">/</span>
                <?php endif; ?>
                <a href="<?= icct_nms_h(icct_groups_url()) ?>">User Groups</a>
                <?php if ($step === 'list'): ?>
                    <span aria-hidden="true">/</span><span aria-current="page">Table View</span>
                <?php endif; ?>
                <?php if ($step !== 'list'): ?>
                    <span aria-hidden="true">/</span>
                    <span><?= icct_nms_h($view['group']['name'] ?? 'Add Group') ?></span>
                <?php endif; ?>
            </nav>
            <div class="group-title-row">
                <?php if ($step !== 'list'): ?>
                    <a class="device-back" href="<?= icct_nms_h(
                        icct_groups_url(),
                    ) ?>" aria-label="Back to User Groups" title="Back to User Groups">←</a>
                <?php endif; ?>
            <h1 id="groups-heading"><?= $step === 'list'
                ? 'User Groups'
                : ($id
                    ? 'Edit User Group'
                    : 'Add User Group') ?></h1>
            </div>
            <?php if (
                $step !== 'list'
            ): ?><p>Manage group members, permissions and user settings.</p><?php endif; ?>
        </div>
        <?php if ($step === 'list'): ?>
            <div class="inventory-tools"><a class="button primary" href="<?= icct_nms_h(
                icct_groups_url(['step' => 'general']),
            ) ?>">Add User Group</a></div>

        <?php else: ?>
            <div class="inventory-tools group-header-actions">
                <a class="button" href="<?= icct_nms_h(icct_groups_url()) ?>">Cancel</a>
                <?php if ($hasEditorForm): ?>
                    <button class="button primary" type="submit" form="group-editor-form"><?= $id
                        ? 'Save'
                        : 'Create Group' ?></button>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </header>
    <?php if ($errorMessage): ?>
        <p class="group-message error" role="alert"><?= icct_nms_h($errorMessage) ?></p>
    <?php endif; ?>
    <?php if ($notice): ?>
        <p class="group-message" role="status"><?= icct_nms_h($notice) ?></p>
    <?php endif; ?>
    <?php if ($step !== 'list'): ?>
        <?php require __DIR__ . '/stepper.php'; ?>
        <?php if (!$id): ?>
            <p>Create the group to configure members, permissions and user settings.</p>
        <?php elseif (empty($view['group']['enabled'])): ?>
            <p class="group-message">This group is disabled. Its configured permissions do not currently grant access to members.</p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($hasEditorForm): ?>
        <form id="group-editor-form" method="post" action="<?= icct_nms_h(
            icct_groups_url(),
        ) ?>" data-group-editor>
            <?php require __DIR__ . '/form_context.php'; ?>
            <?php if ($step === 'realms'): ?>
                <?php require __DIR__ . '/realms.php'; ?>
            <?php else: ?>
                <?php foreach ($view['fields'] as $section => $fields): ?>
                    <fieldset class="group-section">
                        <legend><?= icct_nms_h($section) ?></legend>
                        <?php if ($step === 'settings'): ?>
                            <?php require __DIR__ . '/settings_fields.php'; ?>
                        <?php else: ?>
                        <div class="group-field-grid <?= $step === 'general'
                            ? 'group-general-grid'
                            : '' ?>">
                            <?php foreach ($fields as $name => $field): ?>
                                <?php require __DIR__ . '/field.php'; ?>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </fieldset>
                <?php endforeach; ?>
            <?php endif; ?>
        </form>
    <?php else: ?>
        <?php require __DIR__ . '/table.php'; ?>
    <?php endif; ?>
<?php if ($step !== 'list'): ?>
    <?php require __DIR__ . '/step_navigation.php'; ?>
<?php endif; ?>
</section>
<script src="user_groups/js/groups.js?v=<?= icct_nms_h(
    substr(hash_file('sha256', __DIR__ . '/../js/groups.js'), 0, 12),
) ?>" defer></script>
