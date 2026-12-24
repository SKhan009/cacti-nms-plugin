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
define('MESSAGE_LEVEL_ERROR', 2);
function cacti_log(...$unused) {}
function raise_message($id, $message, $level) {
    $GLOBALS['notice'] = [$id, $message, $level];
}
if (!icct_nms_activation_deferred('Runner missing <test>')) {
    throw new Exception('Developer application activation was blocked');
}
if ($notice[2] !== MESSAGE_LEVEL_ERROR || !str_contains($notice[1], 'not completed') ||
    !str_contains($notice[1], '&lt;test&gt;')) throw new Exception('Misleading or unsafe warning');
$directory = sys_get_temp_dir() . '/icct-runtime-' . bin2hex(random_bytes(8));
mkdir($directory . '/protocols/snmp/mibs', 0750, true);
mkdir($directory . '/shared/assets/images/device-types', 0750, true);
try {
    $blocker = icct_nms_activation_blocker($ready, $directory);
    if (!str_contains($blocker, 'Privileged installer input is not protected')) {
        throw new Exception('Unsafe privileged source accepted');
    }
    $issues = icct_nms_activation_runtime_directories($directory);
    if ($issues || !is_writable($directory . '/protocols/snmp/mibs/storage') ||
        !is_writable($directory . '/shared/assets/images/device-types/uploads')) {
        throw new Exception('Developer runtime directory creation failed: ' . implode(' ', $issues));
    }
    $upload = $directory . '/shared/assets/images/device-types/uploads';
    rmdir($upload);
    symlink($directory . '/protocols/snmp/mibs/storage', $upload);
    if (!icct_nms_activation_runtime_directories($directory)) throw new Exception('Symlink accepted');
} finally {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        if ($item->isDir() && !$item->isLink()) rmdir($item->getPathname());
        else unlink($item->getPathname());
    }
    rmdir($directory);
}
echo "ICCT Enable warnings, runtime directories and full runner checks passed\n";
