<?php
require __DIR__ . '/../services/activation.php';
$ready = ['available'=>true, 'target'=>['family'=>'rhel'], 'auto_activation_supported'=>true,
          'https_activation'=>true, 'media_available'=>true];
if (!icct_nms_activation_prepared($ready)) throw new Exception('Prepared runner was rejected');
foreach (['available', 'https_activation', 'media_available', 'auto_activation_supported'] as $key) {
    $limited = $ready;
    unset($limited[$key]);
    if (icct_nms_activation_prepared($limited)) throw new Exception('Missing '.$key);
}
if (icct_nms_activation_prepared($ready + ['media_error'=>'changed'])) throw new Exception('Invalid media');
foreach (['192.0.2.7', '192.0.2.9', '127.0.0.1', '<script>'] as $host) {
    $_SERVER['SERVER_ADDR'] = $host;
    $_SERVER['HTTP_HOST'] = 'untrusted.invalid';
    $message = icct_nms_activation_notice('/usr/share/cacti');
    if (str_contains($message, $host) !== str_starts_with($host, '192.0.2.') ||
        str_contains($message, 'untrusted.invalid') || !str_contains($message, 'Prepare-ICCT-NMS.desktop') ||
        str_contains($message, '<input')) throw new Exception('Incorrect desktop guidance');
}
echo "ICCT Enable authorization notice checks passed\n";
