<!doctype html>
<html lang="<?= html_escape(str_replace('_', '-', read_config_option('user_language') ?: 'en')) ?>">
<head>
<?php html_common_header('Sign in · ICCT NMS'); ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="<?= html_escape($assetBase) ?>login/css/login.css?v=<?= substr(
    hash_file('sha256', __DIR__ . '/../css/login.css'),
    0,
    12,
) ?>">
</head>
<body class="icct-login">
<header class="login-brand">
    <img src="<?= html_escape(
        $assetBase,
    ) ?>shared/assets/images/drdo-logo.svg" alt="DRDO" width="52" height="52">
    <img src="<?= html_escape(
        $assetBase,
    ) ?>shared/assets/images/bharat-electronics-logo.svg" alt="Bharat Electronics" width="190" height="52">
    <span>ICCT NMS</span>
</header>
<main class="login-shell">
    <section class="login-intro" aria-labelledby="product-title">
        <p class="login-eyebrow">NETWORK MANAGEMENT SYSTEM</p>
        <h1 id="product-title">Your network.<br>One connected view.</h1>
        <p class="login-description">Monitor devices, explore your network topology, and stay on top of alarms from a single workspace.</p>
        <div class="login-network" aria-hidden="true"><svg viewBox="0 0 480 190" fill="none"><path d="M60 95H180M240 95H420M240 95V35H350M240 95V155H350" stroke="currentColor" stroke-width="2"/><rect x="180" y="65" width="60" height="60" rx="4" fill="currentColor"/><circle cx="60" cy="95" r="17"/><circle cx="350" cy="35" r="17"/><circle cx="350" cy="155" r="17"/><circle cx="420" cy="95" r="17"/><path d="M197 85H223M197 95H223M197 105H215" stroke="white" stroke-width="3"/></svg></div>
        <p class="login-intro-caption">Visibility. Control. Connection.</p>
    </section>
    <section class="login-card" aria-labelledby="signin-title">
        <h2 id="signin-title">Sign in</h2>
        <p class="login-subtitle">Enter your account details to continue.</p>
        <?php if ($error): ?><div class="login-error" role="alert"><?= html_escape(
    $error_msg,
) ?></div><?php endif; ?>
        <form id="login" name="login" method="post" action="<?= html_escape(
            $config['url_path'],
        ) ?>plugins/icct_nms/login/controllers/login.php">
            <input type="hidden" name="action" value="login">
            <input type="hidden" name="__csrf_magic" value="<?= html_escape(csrf_get_tokens()) ?>">
            <?php api_plugin_hook_function('login_before', [
                'error' => $error,
                'error_msg' => $error_msg,
                'username' => $username,
                'user_enabled' => $user_enabled,
                'action' => get_nfilter_request_var('action'),
            ]); ?>
            <label for="login_username">Username</label>
            <input id="login_username" name="login_username" type="text" autocomplete="username" value="<?= html_escape(
                $username,
            ) ?>" required autocapitalize="none" spellcheck="false">
            <label for="login_password">Password</label>
            <div class="login-password"><input id="login_password" name="login_password" type="password" autocomplete="current-password" required><button type="button" class="login-reveal" aria-label="Show password" aria-pressed="false" aria-controls="login_password"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button></div>
            <?php if (
                $realms
            ): ?><label for="realm">Authentication Realm</label><select id="realm" name="realm"><?php foreach (
    $realms
    as $key => $realm
): ?><option value="<?= html_escape((string) $key) ?>" <?= !empty($realm['selected'])
    ? 'selected'
    : '' ?>><?= html_escape($realm['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
            <?php if (
                read_config_option('auth_cache_enabled') === 'on'
            ): ?><label class="login-remember"><input type="checkbox" name="remember_me" id="remember_me" <?= isset(
    $_COOKIE['cacti_remembers'],
) || !isempty_request_var('remember_me')
    ? 'checked'
    : '' ?>><span>Keep me signed in</span></label><?php endif; ?>
            <button type="submit" class="login-submit">Sign in <span aria-hidden="true">→</span></button>
            <?php api_plugin_hook('login_after'); ?>
        </form>
        <p class="login-help">Need access? Contact your administrator.</p>
    </section>
</main>
<footer class="login-footer">ICCT NMS · Network Management System</footer>
<script src="<?= html_escape($assetBase) ?>login/js/login.js?v=<?= substr(
    hash_file('sha256', __DIR__ . '/../js/login.js'),
    0,
    12,
) ?>" defer></script>
<?php include $config['include_path'] . '/global_session.php'; ?>
</body>
</html>
