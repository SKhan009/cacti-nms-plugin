<?php

/** Cacti input for one saved endpoint-filtered NetFlow measurement. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../../../../include/cli_check.php';
require_once __DIR__ . '/../../shared/services/bootstrap.php';
require_once __DIR__ . '/services/netflow_service.php';

$reading = null;
try {
    $hostId = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $ruleId = $argv[2] ?? '';
    if ($hostId && preg_match('/^[a-f0-9]{24}$/D', $ruleId)) {
        icct_nms_backend();
        $poller = db_fetch_cell_prepared("SELECT poller_id FROM host WHERE id=? AND deleted='' AND disabled=''", [$hostId]);
        $assignment = icct_nms_netflow_assignment($hostId);
        if ($poller !== false && $poller !== null && (int) $poller === (int) $config['poller_id']
            && !empty($assignment['enabled']) && icct_backend_protocol_enabled($hostId, 'netflow')
            && icct_nms_netflow_reception($hostId)['health'] === 'Receiving') {
            foreach (icct_nms_netflow_rules($hostId) as $rule) {
                if ($rule['id'] === $ruleId) {
                    $reading = icct_nms_netflow_scoped_reading($hostId, $rule);
                    break;
                }
            }
        }
    }
} catch (Throwable $error) {
    cacti_log('ICCT NetFlow scoped input: ' . $error->getMessage(), false, 'ICCT NMS');
}
echo $reading !== null && is_finite($reading) ? sprintf('%.10F', $reading) : 'U', PHP_EOL;
