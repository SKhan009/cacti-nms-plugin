<?php

/** Ad hoc diagnostics use the existing authenticated collector queue. */
require dirname(__DIR__, 3) . '/../../include/auth.php';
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
    if ($json) {
        if ($action === 'queue') {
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
        $run = icct_backend_diag_job($jobId);
        if ((int) $run['host_id'] !== 0) {
            throw new RuntimeException('This result belongs to a device diagnostic.');
        }
        $row = icct_backend_general_diagnosis_job_context($run);
        $result = json_decode($run['result_json'], true) ?: [];
        $summary = '';
        if (isset($result['output'])) {
            require_once __DIR__ . '/../services/diagnostic_reading.php';
            $labels = icct_backend_diag_labels();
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
    $labels = icct_backend_diag_labels();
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
