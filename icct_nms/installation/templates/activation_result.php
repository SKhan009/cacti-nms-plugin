<?php
$base = $config['url_path'];
$controller = $base . 'plugins/icct_nms/installation/controllers/installation.php';
$failed = $activationId === 'submission-failed';
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<title>ICCT NMS offline installation</title>
</head><body>
<main id="main">
    <section data-icct-activation="<?= icct_nms_h($activationId) ?>"
             data-endpoint="<?= icct_nms_h($controller . '?view=package-job') ?>"
             aria-live="polite">
        <h2>ICCT NMS offline installation</h2>
        <p>Cacti application enabled. System installation status is shown separately below.</p>
        <p data-activation-result role="status"><?= $failed ? 'Installation failed. The offline package request could not be submitted.' : 'Installing and verifying offline dependencies…' ?></p>
        <p><a href="<?= icct_nms_h($base . 'plugins.php') ?>">Plugin Management</a>
            · <a href="<?= icct_nms_h($controller . '?tab=packages') ?>">Offline Packages</a></p>
    </section>
    <?php if (!$failed): ?>
    <script src="<?= icct_nms_h($base . 'plugins/icct_nms/installation/js/activation_result.js') ?>?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/activation_result.js'), 0, 12) ?>"></script>
    <?php endif; ?>
</main></body></html>
