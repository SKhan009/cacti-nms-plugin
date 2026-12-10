<?php

/** Ad hoc diagnostics use the existing authenticated collector queue. */
require dirname(__DIR__, 3) . '/shared/services/auth.php';
require_once dirname(__DIR__, 3) . '/shared/services/bootstrap.php';
require_once dirname(__DIR__, 3) . '/shared/services/forms.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');
$json = $action !== '';
if ($json) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
}
try {
    icct_nms_backend();
    icct_backend_require_management(3);
    $generalDiscoveryLabels = icct_nms_general_discovery_labels();
    $labels = icct_backend_diag_labels() + $generalDiscoveryLabels;
    if ($json) {
        if ($action === 'discovery') {
            icct_nms_post();
            $tool = $_POST['tool'] ?? '';
            if (!is_string($tool)) throw new InvalidArgumentException('Select a discovery protocol.');
            $result = icct_nms_general_discovery_read($_POST['address'] ?? '', $tool);
            $run = ['tool' => $tool, 'status' => 'complete', 'id' => 0, 'started_at' => null, 'finished_at' => null];
            $row = ['hostname' => $result['target']];
        } elseif ($action === 'queue') {
            icct_nms_post();
            if (!is_string($_POST['tool'] ?? null)) {
                throw new InvalidArgumentException('Select a diagnostic method.');
            }
            $jobId = icct_backend_general_diagnosis_run($_POST, $_POST['tool']);
        } elseif ($action === 'status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $jobId = icct_backend_topology_integer($_GET['job_id'] ?? 0, 1, PHP_INT_MAX, 'Diagnostic request');
        } else {
            throw new InvalidArgumentException('Unsupported diagnostic action.');
        }
        if ($action !== 'discovery') {
            $run = icct_backend_diag_job($jobId);
            if ((int) $run['host_id'] !== 0) {
                throw new RuntimeException('This result belongs to a device diagnostic.');
            }
            $row = icct_backend_general_diagnosis_job_context($run);
            $result = json_decode($run['result_json'], true) ?: [];
        }
        $summary = '';
        if (isset($result['output'])) {
            require_once __DIR__ . '/../services/diagnostic_reading.php';
            $display = static fn($value) => icct_nms_h(trim((string) $value) !== '' ? $value : '—');
            ob_start();
            try {
                require __DIR__ . '/../../templates/device_diagnostic_summary.php';
                $summary = ob_get_contents();
            } finally {
                ob_end_clean();
            }
        }
        echo json_encode([
            'ok' => true,
            'job_id' => (int) $run['id'],
            'status' => $run['status'],
            'tool' => $run['tool'],
            'target' => $row['hostname'],
            'output' => $result['output'] ?? '',
            'summary_html' => $summary,
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        exit;
    }
    $title = 'General Diagnosis';
    $diag = ['tools' => []];
    $diagnosisTab = ($_GET['tab'] ?? '') === 'records' ? 'records' : 'diagnosis';
    $collectorName = db_fetch_cell_prepared('SELECT name FROM poller WHERE id=?', [icct_backend_inventory_collector_id()]);
    require dirname(__DIR__, 3) . '/shared/templates/header.php';
    require __DIR__ . '/../templates/general_diagnosis.php';
    require dirname(__DIR__, 3) . '/shared/templates/footer.php';
} catch (Throwable $exception) {
    if ($json) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $exception->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
    } else {
        icct_nms_failure($exception);
    }
}
