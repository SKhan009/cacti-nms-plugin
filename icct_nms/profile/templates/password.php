<link rel="stylesheet" href="user_groups/css/groups.css?v=<?= substr(
    hash_file('sha256', __DIR__ . '/../../user_groups/css/groups.css'),
    0,
    12,
) ?>">
<section class="user-groups password-page">
    <header class="inventory-heading">
        <div><nav class="breadcrumb" aria-label="Breadcrumb"><a href="dashboard/controllers/topology.php">Dashboard</a><span>/</span><span>Change Password</span></nav><h1>Change Password</h1><p>Update your account password. You will need to sign in again after saving.</p></div>
        <div class="inventory-tools group-header-actions">
            <?php if (
                !$forced
            ): ?><a class="button" href="profile/controllers/profile.php">Cancel</a><?php endif; ?>
            <button class="button primary" type="submit" form="password-form">Save</button>
        </div>
    </header>
    <?php if (
        $forced
    ): ?><p class="group-message" role="status">You must change your password before continuing.</p><?php endif; ?>
    <?php if ($passwordError): ?><p class="group-message error" role="alert"><?= icct_nms_h(
    $passwordError,
) ?></p><?php endif; ?>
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
    </form>
    <fieldset class="group-section" id="password-requirements"><legend>Password Requirements</legend><ul>
        <li>Choose a password different from your current password.</li>
        <?php foreach ($requirements as $requirement): ?><li><?= icct_nms_h(
    $requirement,
) ?></li><?php endforeach; ?>
    </ul></fieldset>
</section>
