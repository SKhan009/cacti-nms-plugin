<link rel="stylesheet" href="user_groups/css/groups.css?v=<?= substr(
    hash_file('sha256', __DIR__ . '/../../user_groups/css/groups.css'),
    0,
    12,
) ?>">
<section class="user-groups profile-page" data-unsaved-error="<?= $errorMessage
    ? 'true'
    : 'false' ?>">
<header class="inventory-heading">
    <div><nav class="breadcrumb" aria-label="Breadcrumb"><a href="dashboard/controllers/topology.php">Dashboard</a><span>/</span><span>Profile</span></nav><h1>Profile</h1><p>Manage your account details and personal display settings.</p></div>
    <div class="inventory-tools group-header-actions"><a class="button" href="dashboard/controllers/topology.php">Cancel</a><button class="button primary" type="submit" form="profile-form">Save</button></div>
</header>
<?php if ($errorMessage): ?><p class="group-message error" role="alert"><?= icct_nms_h(
    $errorMessage,
) ?></p><?php endif; ?>
<?php if ($notice): ?><p class="group-message" role="status"><?= icct_nms_h(
    $notice,
) ?></p><?php endif; ?>
<form id="profile-form" method="post" action="<?= icct_nms_h($url) ?>" data-group-editor>
<?php icct_nms_token(); ?>
<input type="hidden" name="revision" value="<?= icct_nms_h($revision) ?>">
<fieldset class="group-section"><legend>User Account Details</legend>
<div class="group-field-grid group-settings-grid">
<label class="field"><span class="field-label">User Name</span><input value="<?= icct_nms_h(
    $account['username'],
) ?>" readonly></label>
<label class="field"><span class="field-label">Full Name</span><input name="full_name" maxlength="120" value="<?= icct_nms_h(
    $account['full_name'],
) ?>"></label>
<label class="field"><span class="field-label">Email Address</span><input type="email" name="email_address" maxlength="60" value="<?= icct_nms_h(
    $account['email_address'],
) ?>"></label>
</div></fieldset>
<?php foreach ($sections as $section => $fields): ?>
<fieldset class="group-section"><legend><?= icct_nms_h($section) ?></legend><?php require __DIR__ .
    '/../../users/templates/settings_fields.php'; ?></fieldset>
<?php endforeach; ?>
</form>
<fieldset class="group-section"><legend>Account Actions</legend>
<div class="group-actions">
<?php if ($sections): ?><form method="post" action="<?= icct_nms_h(
    $url,
) ?>" data-profile-confirm="Reset your personal user settings to their defaults?">
<?php icct_nms_token(); ?><button class="button" name="operation" value="clear_settings">Clear User Settings</button></form><?php endif; ?>
<button type="button" class="button" data-clear-private>Clear Private Data</button>
<?php if (
    read_config_option('auth_cache_enabled') === 'on'
): ?><form method="post" action="<?= icct_nms_h(
    $url,
) ?>" data-profile-confirm="Clear your remembered login tokens on all devices?">
<?php icct_nms_token(); ?><button class="button" name="operation" value="logout_everywhere">Logout Everywhere</button></form><?php endif; ?>
</div><p class="group-message" data-private-notice hidden></p>
</fieldset>
</section>
<script src="profile/js/profile.js?v=<?= substr(
    hash_file('sha256', __DIR__ . '/../js/profile.js'),
    0,
    12,
) ?>" defer></script>
<script src="users/js/users.js?v=<?= substr(
    hash_file('sha256', __DIR__ . '/../../users/js/users.js'),
    0,
    12,
) ?>" defer></script>
