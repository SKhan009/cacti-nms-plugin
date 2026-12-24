<?php
require __DIR__ . '/../services/activation.php';
$ready = ['available'=>true, 'target'=>['family'=>'rhel'], 'auto_activation_supported'=>true,
          'https_activation'=>true, 'media_available'=>true];
if (!icct_nms_activation_prepared($ready) || icct_nms_activation_failure($ready) !== '') {
    throw new Exception('Prepared runner was rejected');
}
foreach (['available', 'https_activation', 'media_available', 'auto_activation_supported'] as $key) {
    $limited = $ready;
    unset($limited[$key]);
    $error = icct_nms_activation_failure($limited);
    if (icct_nms_activation_prepared($limited) || $error === '' ||
        stripos($error, 'approval') !== false) throw new Exception('Missing '.$key);
}
if (icct_nms_activation_failure($ready + ['media_error'=>'changed']) !== 'changed') {
    throw new Exception('Invalid media');
}
if (icct_nms_activation_failure(['available'=>false, 'message'=>'']) === '') throw new Exception('Empty failure');
if (icct_nms_activation_failure(['available'=>false, 'message'=>'Runner missing']) !== 'Runner missing') {
    throw new Exception('Lost runner error');
}
echo "ICCT Enable error and full runner checks passed\n";
