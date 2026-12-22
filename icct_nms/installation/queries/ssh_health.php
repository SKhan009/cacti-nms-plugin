<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../../../../include/cli_check.php';
require_once __DIR__ . '/../../shared/services/bootstrap.php';
require_once __DIR__ . '/../services/ssh_catalogue.php';

$host = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$action = $argv[2] ?? '';
$field = $argv[3] ?? '';
if (!$host) exit(1);
// Discovery must also work before the first sample or while enrollment is pending.
if ($action === 'num_indexes') { echo 1, PHP_EOL; exit; }
if ($action === 'index') { echo $host, PHP_EOL; exit; }
if ($action === 'query') {
    $fields = ['index'=>$host,'description'=>'SSH - NMS Device '.$host];
    if (isset($fields[$field])) echo $host, ':', $fields[$field], PHP_EOL;
    exit;
}
if ($action !== 'get' || ($argv[4] ?? '') !== (string)$host || !isset(icct_nms_ssh_health_metrics()[$field])) {
    echo 'U', PHP_EOL;
    exit;
}
try {
    icct_nms_backend();
    if (icct_backend_ssh_enabled() && icct_backend_protocol_enabled($host, 'ssh')) {
        $value = icct_backend_ssh_current_sample($host)[$field] ?? null;
        $unit = icct_nms_ssh_health_metrics()[$field][1];
        if (is_numeric($value) && is_finite((float)$value) && $value >= 0 && ($unit !== '%' || $value <= 100)) {
            echo sprintf('%.3F', $value), PHP_EOL;
            exit;
        }
    }
} catch (Throwable $e) {
    // Never substitute zero for a missing or stale sample.
}
echo 'U', PHP_EOL;
