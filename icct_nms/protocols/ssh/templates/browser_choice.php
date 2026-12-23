<?php
// Navigation only. Never submit the browser origin as a device setting.
try {
    $secureOrigin = icct_backend_ssh_config()['origin'];
} catch (Throwable $error) {
    return;
}
try {
    $plainOrigin = icct_nms_ssh_http_origin($secureOrigin, icct_nms_ssh_http_test(), time());
} catch (RuntimeException $error) {
    $plainOrigin = null;
}
?>
<div role="radiogroup" aria-label="Browser protocol" data-ssh-browser>
    <?php foreach (['HTTP'=>$plainOrigin, 'HTTPS'=>$secureOrigin] as $scheme=>$origin): ?>
        <label><input type="radio" form="ssh-origin-navigation" name="ssh_browser_scheme"
            value="<?= icct_nms_h($origin ?? '') ?>" <?= $origin === null ? 'disabled' : '' ?>><?= $scheme ?></label>
    <?php endforeach; ?>
</div>
<script src="protocols/ssh/js/browser-choice.js?v=<?= substr(hash_file('sha256', __DIR__.'/../js/browser-choice.js'), 0, 12) ?>" defer></script>
