<?php
/** Review a multi-selection before explicitly adding devices through the existing save service. */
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
require_once dirname(__DIR__, 2) . '/inventory/discovery/services/discovery_selection.php';
$title = 'Add Discovered Devices';
$error = '';
$items = [];
$submitted = $_SERVER['REQUEST_METHOD'] === 'POST';
try {
    icct_nms_backend();
    icct_backend_require_management(3);
    icct_backend_require_management(23);
    if ($submitted) icct_nms_post();
    $selection = $submitted ? $_POST : $_GET;
    $scanInput = $selection['discovery_results'] ?? [];
    $nativeInput = $selection['automation_devices'] ?? [];
    $ids = $scanInput === [] ? [] : icct_nms_discovery_selection_ids($scanInput);
    $nativeIds = $nativeInput === [] ? [] : icct_nms_discovery_selection_ids($nativeInput);
    if (count($ids) + count($nativeIds) < 1 || count($ids) + count($nativeIds) > 100) {
        throw new InvalidArgumentException('Select between 1 and 100 devices.');
    }
    if (count($ids) + count($nativeIds) === 1) $title = 'Add Discovered Device';
    foreach ($ids as $resultId) {
        $item = ['id' => $resultId, 'name' => '-', 'address' => '-', 'type' => '-', 'error' => '', 'saved' => 0, 'details' => []];
        try {
            $values = icct_nms_discovery_selection_values($resultId);
            $item['name'] = $values['description'];
            $item['address'] = $values['hostname'];
            $item['type'] = $values['device_type'] ?: '-';
            $result = icct_nms_scan_result($resultId);
            $job = icct_nms_scan_job($result['job_id']);
            $item['details'] = icct_nms_discovery_selection_details($result, $job, $values);
            if ($submitted) $item['saved'] = icct_nms_scan_wizard_save($values);
        } catch (Throwable $failure) {
            $item['error'] = $failure->getMessage();
        }
        $items[] = $item;
    }
    foreach ($nativeIds as $nativeId) {
        $item = [
            'id' => $nativeId, 'native' => true, 'name' => '-', 'address' => '-',
            'type' => '-', 'error' => '', 'saved' => 0, 'details' => [],
        ];
        try {
            $native = icct_nms_native_discovery_candidate($nativeId);
            $item['address'] = $native['ip'];
            $item['name'] = $native['sysName'] ?: ($native['hostname'] ?: $native['ip']);
            [$type, $protocols] = icct_nms_automation_defaults((int) $native['network_id']);
            $item['type'] = $type['name'] ?? '-';
            $template = icct_nms_native_discovery_template($native, $type);
            $item['details'] = [
                'Device template' => $template['name'] ?? 'No matching template',
                'Configured protocols' => icct_nms_discovery_protocol_labels($protocols),
                'Network' => $native['network_name'],
                'Discovery protocols' => icct_nms_native_discovery_protocols($native),
            ];
            if ($submitted) $item['saved'] = icct_nms_native_discovery_add($nativeId);
        } catch (Throwable $failure) {
            $item['error'] = $failure->getMessage();
        }
        $items[] = $item;
    }
} catch (Throwable $failure) {
    $error = $failure->getMessage();
}
require dirname(__DIR__, 2) . '/shared/templates/header.php';
require dirname(__DIR__) . '/templates/discovery_selection.php';
require dirname(__DIR__, 2) . '/shared/templates/footer.php';
