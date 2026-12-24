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
if (isset($notice)) throw new Exception('Pending activation triggered an error popup');
$id = str_repeat('b',32);
$last = icct_nms_activation_version().'/'.$id;
$report = $ready + ['job'=>['action'=>'activate','id'=>$id,'status'=>'complete','verified_setup'=>true]];
foreach ([
    [$report,'',false,$last,'Ready'],
    [$report,'',false,'old/'.$id,'Unconfirmed'],
    [$report,'unprotected',false,$last,'Needs setup'],
    [$report,'legacy runner',true,$last,'Pending'],
] as [$r,$reason,$waiting,$key,$expected]) {
    [$state,$detail] = icct_nms_activation_summary($r,$reason,$waiting,$key);
    if ($state !== $expected || str_contains($detail,'All done') !== ($expected==='Ready')) throw new Exception('Unexpected summary '.$state);
}
unset($report['job']['verified_setup']);
if (icct_nms_activation_summary($report,'',false,$last)[0] !== 'Unconfirmed') throw new Exception('Unverified success');
$report['job']['status']='failed';
if (icct_nms_activation_summary($report,'',false,$last)[0] !== 'Failed') throw new Exception('Lost failure');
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

function db_fetch_cell_prepared($sql,$params,...$rest) {
    return str_contains($sql,'plugin_config') ? $GLOBALS['enabled'] : $GLOBALS['intent'];
}
function db_execute_prepared($sql,$args) {
    global $intent;
    if (str_starts_with($sql,'INSERT') && str_ends_with($args[0],'_last')) {
        $GLOBALS['tracked']=$args[1];
        return true;
    }
    if (str_starts_with($sql,'INSERT')) $intent=$args[1];
    if (str_starts_with($sql,'UPDATE') && $intent===$args[2]) $intent=$args[0];
    if (str_starts_with($sql,'DELETE') && $intent===$args[1]) $intent='';
    return true;
}
$enabled=1;
icct_nms_activation_remember();
$valid=icct_nms_activation_pending();
if (!$valid) throw new Exception('Missing intent');
foreach (['expires'=>time()-1,'version'=>'0','id'=>'../bad'] as $field=>$value) {
    $intent=json_encode([$field=>$value]+json_decode($valid,true));
    if (icct_nms_activation_pending()!=='') throw new Exception('Unsafe intent');
}
$intent=$valid;
try {
    icct_nms_activation_dispatch($directory,$valid);
    throw new Exception('Missing directory accepted');
} catch (RuntimeException $e) {
    if ($intent!==$valid) throw new Exception('Retry was lost');
}
mkdir($directory,0700);
try {
    icct_nms_activation_dispatch($directory,$valid);
    $job=json_decode(file_get_contents($directory.'/activation.json'),true);
    if ($job!==['id'=>json_decode($valid,true)['id'],'action'=>'activate','target'=>'all']) throw new Exception('Incorrect job');
    if ($tracked!==icct_nms_activation_version().'/'.$job['id']) throw new Exception('Job not tracked');
    unlink($directory.'/activation.json');
    icct_nms_activation_dispatch($directory,$valid);
    if ($intent!=='' || file_exists($directory.'/activation.json')) throw new Exception('Duplicate job');
    $enabled=0;
    $intent=$valid;
    icct_nms_activation_dispatch($directory,$valid);
    if (file_exists($directory.'/activation.json')) throw new Exception('Disabled plugin');
} finally {
    rmdir($directory);
}
echo "Enable retry tests passed\n";
