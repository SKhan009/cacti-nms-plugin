<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../../../../include/cli_check.php';
require_once __DIR__.'/../../shared/services/bootstrap.php';
require_once __DIR__.'/services/netflow_input.php';
try {
    icct_nms_backend();
    $id = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!$id) throw new InvalidArgumentException('Invalid device ID.');
    // One stable aggregate index per associated device. Discovery can run from
    // Cacti's save transaction before the assignment is visible to this process.
    // Collection still validates the committed assignment and poller ownership.
    $command = $argv[2] ?? '';
    if ($command === 'num_indexes') { echo "1\n"; exit; }
    if ($command === 'index') { echo "$id\n"; exit; }
    $field = $argv[3] ?? '';
    $input = ['index'=>(string)$id, 'description'=>'NetFlow device '.$id];
    if ($command === 'query' && isset($input[$field])) { echo $id.'!'.$input[$field]."\n"; exit; }
    if ($command === 'get' && ($argv[4] ?? '') === (string)$id && isset(icct_nms_netflow_metrics()[$field])) {
        $values = icct_nms_netflow_native_input($id);
        $value = $values[$field] ?? null;
        echo is_numeric($value) && is_finite((float)$value) ? $value : 'U';
        echo "\n";
        exit;
    }
    throw new InvalidArgumentException('Invalid NetFlow query command.');
} catch (Throwable $e) { cacti_log('ICCT NetFlow query: '.$e->getMessage(), false, 'ICCT'); exit(1); }
