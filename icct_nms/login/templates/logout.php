<!doctype html>
<html lang="en">
<head>
    <?php html_common_header('Signed out · ICCT NMS'); ?>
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
    <main class="logout-shell">
        <section class="login-card" aria-labelledby="logout-title">
            <span class="logout-icon" aria-hidden="true"><svg viewBox="0 0 32 32" width="32" height="32" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M17 5H6v22h11M13 16h14m-5-5 5 5-5 5"/></svg></span>
            <h1 id="logout-title"><?= html_escape($logoutTitle) ?></h1>
            <p class="login-subtitle" role="status"><?= html_escape($logoutMessage) ?></p>
            <a class="login-submit" href="<?= html_escape(
                $assetBase,
            ) ?>login/controllers/login.php">Back to Login <span aria-hidden="true">→</span></a>
        </section>
    </main>
    <footer class="login-footer">ICCT NMS · Network Management System</footer>
</body>
</html>
