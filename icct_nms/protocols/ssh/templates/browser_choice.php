<?php
// Keep navigation outside credential forms. Only the administrator can enable HTTP.
try {
    $secureOrigin = icct_backend_ssh_config()['origin'];
    $browserPolicy = icct_nms_ssh_http_test();
    $plainOrigin = icct_nms_ssh_http_origin($secureOrigin, $browserPolicy, time());
} catch (Throwable $error) {
    return;
}
?>
<div role="radiogroup" aria-label="Browser connection" class="check-row" data-ssh-browser>
    <span>Browser connection</span>
    <?php foreach (['HTTPS' => $secureOrigin, 'HTTP' => $plainOrigin] as $label => $address): ?>
        <label><input type="radio" name="ssh_browser_scheme"
            value="<?= icct_nms_h($address) ?>"> <?= $label ?></label>
    <?php endforeach; ?>
    <small>HTTP exposes passwords and terminal traffic.</small>
</div>
<script src="protocols/ssh/js/browser-choice.js" defer></script>
