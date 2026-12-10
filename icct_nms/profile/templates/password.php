<link rel="stylesheet" href="user_groups/css/groups.css?v=<?= substr(
    hash_file('sha256', __DIR__ . '/../../user_groups/css/groups.css'),
    0,
    12,
) ?>">
<link rel="stylesheet" href="profile/css/password.css?v=<?= substr(
    hash_file('sha256', __DIR__ . '/../css/password.css'),
    0,
    12,
) ?>">
<section class="user-groups password-page">
    <header class="inventory-heading">
        <div><nav class="breadcrumb" aria-label="Breadcrumb"><a href="dashboard/controllers/topology.php">Dashboard</a><span>/</span><span>Change Password</span></nav><h1>Change Password</h1><p>Update your account password. You will need to sign in again after saving.</p></div>
    </header>
    <?php if (
        $forced
    ): ?><p class="group-message" role="status">You must change your password before continuing.</p><?php endif; ?>
    <?php if ($passwordError): ?><p class="group-message error" role="alert"><?= icct_nms_h(
    $passwordError,
) ?></p><?php endif; ?>
    <div class="password-layout">
    <form id="password-form" method="post" action="<?= icct_nms_h(
        $config['url_path'],
    ) ?>auth_changepassword.php">
        <?php icct_nms_token(); ?>
        <input type="hidden" name="action" value="changepassword">
        <fieldset class="group-section"><legend>Account Security</legend>
            <div class="group-field-grid group-settings-grid">
                <label class="field"><span class="field-label">User Name</span><input name="name" autocomplete="username" value="<?= icct_nms_h(
                    $passwordAccount['username'],
                ) ?>" readonly></label>
                <?php if (!empty($passwordAccount['password'])): ?>
                <label class="field"><span class="field-label">Current Password</span><input type="password" name="current_password" autocomplete="current-password" required></label>
                <?php else: ?><input type="hidden" name="current_password" value=""><?php endif; ?>
                <label class="field"><span class="field-label">New Password</span><input type="password" name="password" autocomplete="new-password" aria-describedby="password-requirements" required></label>
                <label class="field"><span class="field-label">Confirm New Password</span><input type="password" name="password_confirm" autocomplete="new-password" required></label>
            </div>
        </fieldset>
        <div class="inventory-tools group-header-actions">
            <?php if (
                !$forced
            ): ?><a class="button" href="profile/controllers/profile.php">Cancel</a><?php endif; ?>
            <button class="button primary" type="submit" form="password-form">Save</button>
        </div>
    </form>
    <aside class="password-guidance" id="password-requirements" aria-labelledby="password-requirements-title"><h2 id="password-requirements-title">Password Requirements</h2><ul>
        <li>Choose a password different from your current password.</li>
        <?php foreach ($requirements as $requirement): ?><li><?= icct_nms_h(
    $requirement,
) ?></li><?php endforeach; ?>
    </ul><p>Your password is checked against the account security policy when you save.</p></aside>
    </div>
</section>
