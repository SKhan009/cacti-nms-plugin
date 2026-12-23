<?php

/** Explicit wizard saves only; step navigation never calls this endpoint. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['ok' => false, 'error' => 'POST is required.']);
    exit();
}
$auth_json = true;
require dirname(__DIR__, 2) . '/shared/services/auth.php';
require_once $config['base_path'] . '/include/global_form.php';
require_once dirname(__DIR__, 2) . '/configuration/services/configuration_history.php';
require_once dirname(__DIR__, 2) . '/inventory/discovery/services/discovery_workflow.php';
require_once dirname(__DIR__, 2) . '/shared/services/bootstrap.php';
require_once dirname(__DIR__, 2) . '/inventory/services/inventory.php';
require_once dirname(__DIR__, 2) . '/shared/services/forms.php';
require_once dirname(__DIR__, 2) . '/inventory/services/device_service.php';
require_once dirname(__DIR__, 2) . '/protocols/shared/services/protocol_service.php';
require_once dirname(__DIR__, 2) . '/protocols/shared/services/protocol_preset_service.php';
require_once dirname(__DIR__, 2) . '/protocols/serial/services/serial_service.php';
require_once dirname(__DIR__, 2) . '/graphs/services/graph_service.php';
require_once dirname(__DIR__, 2) . '/graphs/services/data_query_service.php';
require_once dirname(__DIR__, 2) . '/fcaps/services/fcaps_service.php';
try {
    icct_nms_backend();
    icct_nms_post();
    $id = icct_nms_id($_POST['host_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'basic') {
        $old = $id ? icct_nms_device($id) : icct_nms_defaults();
        $id =
            !$id && !empty($_POST['discovery_result'])
                ? icct_nms_scan_wizard_save($_POST)
                : icct_nms_save_device($id, $old, $_POST);
    } else {
        icct_backend_require_management(3);
        $host = icct_nms_device($id);
        // Match the protocol editor: hidden/disabled controls are not a backend permission bypass.
        icct_backend_require_protocol_write($id, $action, $_POST);
        if (!icct_nms_meta('configuration_latest_' . $id)) {
            icct_nms_configuration_record($id, 'Initial baseline');
        }
        switch ($action) {
            case 'configuration_backup':
                icct_nms_configuration_record($id, 'Manual backup', true);
                break;
            case 'ports':
                icct_nms_save_port_monitoring($id, $_POST);
                break;
            case 'faults':
                icct_nms_save_faults($id, $_POST);
                break;
            case 'passive_faults':
                icct_nms_save_passive_faults($id, $_POST);
                break;
            case 'netflow_faults':
                $netflowRevision = icct_nms_netflow_save_rules($id, $_POST);
                break;
            case 'trap_sender':
                icct_nms_save_trap_sender($id, $_POST);
                break;
            case 'snmp':
                icct_backend_category_execute('START TRANSACTION');
                try {
                    icct_nms_save_snmp($id, $host, $_POST);
                    if (($_POST['enable_protocol'] ?? '') === '1') {
                        icct_backend_protocol_state_write($id, 'snmp', true);
                    }
                    icct_backend_category_execute('COMMIT');
                } catch (Throwable $error) {
                    icct_backend_category_execute('ROLLBACK');
                    throw $error;
                }
                // A new manual device can have no SNMP version until this wizard step.
                $progress = json_decode((string)icct_nms_meta('automation_onboarding_'.$id), true);
                if (!empty($progress['pending']['snmp']) && (int)($_POST['snmp_version'] ?? 0) > 0) {
                    $snapshot = icct_nms_onboarding_snapshot((int)$id);
                    if ($snapshot) icct_nms_automation_host_created(icct_nms_device($id),
                        (int)$snapshot['network_id'], $snapshot['type']);
                }
                break;
            case 'ssh':
                $verification = icct_nms_save_ssh($id, $_POST, true);
                if (!$verification) icct_nms_onboarding_stage_saved((int)$id, 'ssh', []);
                break;
            case 'confirm_ssh_host':
                icct_nms_confirm_ssh_host((int)$id, $_POST);
                icct_nms_onboarding_stage_saved((int)$id, 'ssh', []);
                break;
            case 'serial':
                icct_nms_save_serial($id, $_POST);
                break;
            case 'ntp':
                if (!icct_backend_protocol_enabled($id, 'ntp')) {
                    throw new RuntimeException('Enable NTP before editing its settings.');
                }
                icct_nms_ntp_save($id, $_POST);
                break;
            case 'netflow':
                icct_nms_netflow_save($id, $host, $_POST);
                break;
            case 'syslog':
                icct_nms_save_syslog($id, $host, $_POST);
                break;
            case 'discovery':
                icct_nms_save_discovery($id, $_POST);
                break;
            case 'diagnostics':
                icct_nms_save_diagnostics($id, $_POST);
                break;
            case 'toggle_protocol':
                icct_nms_toggle_protocol($id, $host, $_POST);
                break;
            case 'remove_protocol':
                icct_nms_remove_protocol($id, $host, $_POST);
                icct_backend_protocol_state_write($id, $_POST['protocol'], true);
                if ($_POST['protocol'] === 'snmp') {
                    icct_backend_category_execute(
                        'DELETE FROM plugin_icct_nms_meta WHERE meta_key=?',
                        ['protocol_snmp_version_' . $id],
                    );
                }
                break;
            case 'add_graph_template':
            case 'remove_graph_template':
                $message = icct_nms_save_graph_association($id, $_POST);
                break;
            case 'create_query_graphs':
                $message = icct_nms_generate_query_graphs($id, $host, $_POST, $graphSummary);
                if (!empty($graphSummary['graphIds'])) {
                    $visible = array_map('intval', array_column(icct_nms_device_graphs($id), 'local_graph_id'));
                    $hidden = array_values(array_diff($graphSummary['graphIds'], $visible));
                    if ($hidden) {
                        $graphSummary['hiddenGraphIds'] = $hidden;
                        $message .= ' Saved graphs not visible to the current Cacti account: ' .
                            implode(', ', array_slice($hidden, 0, 10)) . '. Check native graph permissions.';
                    }
                }
                break;
            case 'add_data_query':
            case 'change_data_query':
            case 'remove_data_query':
            case 'reload_data_query':
            case 'verbose_data_query':
                $message = icct_nms_save_data_query($id, $host, $_POST);
                if ($action !== 'verbose_data_query') {
                    $queryHtml = icct_nms_saved_query_table($id, $host, $_POST);
                }
                break;
            default:
                throw new InvalidArgumentException('Unknown wizard save action.');
        }
    }
    if (in_array($action, ['syslog', 'trap_sender'], true) ||
        ($action === 'discovery' && isset($_POST['discovery_protocol'])) ||
        (in_array($action, ['toggle_protocol', 'remove_protocol'], true)
            && in_array($_POST['protocol'] ?? '', ['ssh', 'syslog', 'snmp_notifications', 'cdp', 'lldp'], true))) {
        icct_nms_onboarding_stage_saved((int) $id, $action, $_POST);
    }
    icct_nms_protocol_record_overrides($id, $action, $_POST);
    if ($action !== 'basic' && $action !== 'configuration_backup') {
        icct_nms_configuration_record($id, $action);
    }
    echo json_encode(
        [
            'ok' => true,
            'id' => $id,
            'message' => $message ?? 'Changes saved.',
            'ssh_verification' => $verification ?? null,
            'queries' => $queryHtml ?? null,
            'graph_summary' => $graphSummary ?? null,
            'netflow_role_revision' => ($_POST['action'] ?? '') === 'netflow' ? icct_nms_netflow_role_revision(icct_nms_netflow_saved_roles((int) $id)) : null,
            'netflow_revision' => $netflowRevision ?? null,
            'netflow_threat_revision' => isset($netflowRevision) ? hash('sha256', implode("\n", icct_nms_netflow_threat_ips($id))) : null,
            'backups' =>
                $action === 'configuration_backup' ? icct_nms_configuration_history($id) : null,
        ],
        JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
    );
} catch (Throwable $error) {
    http_response_code(400);
    echo json_encode(
        ['ok' => false, 'error' => $error->getMessage()],
        JSON_INVALID_UTF8_SUBSTITUTE,
    );
}
