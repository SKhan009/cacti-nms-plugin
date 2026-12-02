<?php

/** Native multi-output data input. Diagnostic text must never enter Cacti's numeric output. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../../../include/cli_check.php';
require_once __DIR__ . '/../../shared/services/bootstrap.php';
require_once __DIR__ . '/services/netflow_input.php';
$values = [];
try {
    icct_nms_backend();
    $id = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 16777215]]);
    if (!$id) throw new InvalidArgumentException('Invalid NetFlow device ID.');
    $values = icct_nms_netflow_native_input($id);
} catch (Throwable $error) {
    cacti_log('ICCT NetFlow input: ' . $error->getMessage(), false, 'ICCT NMS');
}
echo icct_nms_netflow_output($values), PHP_EOL;
