<?php
/** Included only by the authenticated topology configuration controller. */
require_once __DIR__ . '/manual_discovery.php';
require_once __DIR__ . '/../../../protocols/shared/services/protocol_choices.php';
icct_backend_require_management(23);
$title = 'Automation / Manual Device Discovery';
$manualPollers = array_column(db_fetch_assoc("SELECT id,name FROM poller WHERE disabled='' ORDER BY name"), 'name', 'id');
$manualCredentials = array_column(db_fetch_assoc('SELECT id,name FROM automation_snmp ORDER BY name'), 'name', 'id');
$canDiscover = is_realm_allowed(3) && icct_nms_can('discovered', 'edit');
$manualUrl = 'dashboard/topology/controllers/topology_configuration.php?tab=manual-discovery';
$manualForm = ['timeout_ms'=>read_config_option('ping_timeout'), 'discovery_mode'=>$manualCredentials ? 'snmp' : 'ssh','ssh_port'=>icct_nms_protocol_presets()['ssh']['port'] ?? '', 'address'=>'', 'poller_id'=>(int) ($config['poller_id'] ?? array_key_first($manualPollers)), 'snmp_id'=>array_key_first($manualCredentials) ?? 0];
$manualJob = $manualResult = $manualSettings = null;
$manualMatches = [];
$manualError = '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$canDiscover || ($_POST['action'] ?? '') !== 'manual_scan') {
            throw new InvalidArgumentException('Manual discovery permission is required.');
        }
        icct_nms_post();
        foreach (array_keys($manualForm) as $field) {
            if (isset($_POST[$field]) && is_scalar($_POST[$field])) $manualForm[$field] = (string) $_POST[$field];
        }
        $request = icct_nms_manual_input($_POST);
        icct_nms_manual_assert_device_access($request['ranges']);
        $id = icct_nms_scan_queue($request);
        icct_nms_redirect($manualUrl . '&job=' . $id);
    }
    if (isset($_GET['job'])) {
        [$manualJob, $manualResult, $manualSettings, $manualMatches] = icct_nms_manual_result(icct_nms_id($_GET['job']));
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $manualForm = ['timeout_ms'=>$manualSettings['timeout_ms'], 'discovery_mode'=>$manualSettings['discovery_mode'] ?? 'snmp', 'ssh_port'=>$manualSettings['ssh_port'] ?? null, 'address'=>$manualResult['address'], 'poller_id'=>$manualJob['poller_id'], 'snmp_id'=>$manualSettings['snmp_id']];
        }
    }
} catch (Throwable $failure) {
    $manualError = $failure->getMessage();
}
$topologyConfigurationPage = true;
require dirname(__DIR__, 3) . '/shared/templates/header.php';
require dirname(__DIR__, 3) . '/inventory/discovery/templates/manual_discovery.php';
require dirname(__DIR__, 3) . '/shared/templates/footer.php';
