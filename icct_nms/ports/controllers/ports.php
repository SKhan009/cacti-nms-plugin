<?php

require dirname(__DIR__, 2) . '/shared/services/auth.php';
require_once dirname(__DIR__, 2) . '/shared/services/bootstrap.php';
require_once dirname(__DIR__, 2) . '/inventory/services/inventory.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    icct_nms_backend();
    $host = icct_nms_device(icct_nms_id($_GET['id'] ?? 0));
    $view = icct_nms_config_ports_view($host, true);
    echo json_encode(
        ['ok' => true, 'data' => $view, 'settings' => icct_nms_port_monitoring((int) $host['id'], $view)],
        JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
    );
} catch (Throwable $failure) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $failure->getMessage()]);
}
