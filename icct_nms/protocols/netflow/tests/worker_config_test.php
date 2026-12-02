<?php
// Isolated configurations: no sockets, persistent database or device changes.
require __DIR__ . '/../services/netflow_collector.php';
require __DIR__ . '/../services/netflow_service.php';
function icct_backend_protocol_enabled($id, $protocol) { return $id !== 6; }
function db_fetch_row_prepared($sql, $parameters) {
    $id = $parameters[0];
    if ($id === 3) return [];
    return ['host_id' => $id, 'port' => $id === 4 ? 0 : 2055,
        'collector' => '127.0.0.1', 'exporter_address' => $id === 5 ? 'invalid' : '127.0.0.1'];
}
function db_fetch_cell_prepared($sql, $parameters) {
    if ($parameters[0] === 'netflow_config_1') return 'null';
    if ($parameters[0] === 'netflow_config_2') return '{broken';
    return '{}';
}
set_error_handler(static function ($severity, $message) { throw new ErrorException($message, 0, $severity); });
$errors = [];
$ready = icct_nms_netflow_worker_assignments(array_map(static fn($id) => ['host_id' => $id], range(1, 7)), $errors);
if (array_column($ready, 'host_id') !== [7] || array_keys($errors) !== [1, 2, 3, 4, 5]
    || $ready[0]['port'] !== 2055) {
    throw new RuntimeException('Invalid assignments must be isolated and valid exporters preserved.');
}
echo "NetFlow invalid configuration isolation passed.\n";
