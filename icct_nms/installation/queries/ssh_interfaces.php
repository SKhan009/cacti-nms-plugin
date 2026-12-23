<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../../../../include/cli_check.php';
require_once __DIR__ . '/../../shared/services/bootstrap.php';
require_once __DIR__ . '/../services/ssh_interfaces.php';
$id = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$action = $argv[2] ?? '';
$field = $argv[3] ?? '';
if (!$id || !in_array($action, ['index','num_indexes','query','get'], true)) exit(1);
try {
    icct_nms_backend();
    $rows = icct_nms_ssh_interface_rows($id);
} catch (Throwable $error) {
    $rows = [];
}
if ($action === 'get') {
    echo $rows[$argv[4] ?? ''][$field] ?? 'U', PHP_EOL;
} elseif ($action === 'num_indexes') {
    echo count($rows), PHP_EOL;
} else {
    foreach ($rows as $index=>$values) {
        if ($action === 'index') echo $index, PHP_EOL;
        elseif (isset($values[$field])) echo $index, ':', $values[$field], PHP_EOL;
    }
}
