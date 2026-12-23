<?php

/**
 * Basic Information controller: load saved values and handle native device creation or editing.
 */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['fault_parameter_read', 'direct_device_readings'], true)) {
    $auth_json = true;
}
require dirname(__DIR__, 2) . '/shared/services/auth.php';
require_once $config['base_path'] . '/include/global_form.php';
require_once dirname(__DIR__, 2) . '/configuration/services/configuration_history.php';
require_once dirname(__DIR__, 2) . '/inventory/discovery/services/discovery_workflow.php';
require_once dirname(__DIR__, 2) . '/shared/services/bootstrap.php';
require_once dirname(__DIR__, 2) . '/inventory/services/inventory.php';
require_once dirname(__DIR__, 2) . '/shared/services/forms.php';
require_once dirname(__DIR__, 2) . '/inventory/services/device_service.php';
require_once dirname(__DIR__, 2) . '/graphs/services/graph_service.php';
require_once dirname(__DIR__, 2) . '/graphs/services/data_query_service.php';
require_once dirname(__DIR__, 2) . '/fcaps/services/fcaps_service.php';
require_once dirname(__DIR__, 2) . '/protocols/shared/services/protocol_service.php';
require_once dirname(__DIR__, 2) . '/protocols/serial/services/serial_service.php';
require_once dirname(__DIR__, 2) . '/protocols/shared/services/protocol_preset_service.php';
if (($_GET['fragment'] ?? '') === 'triggered_alarms' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    ob_start();
    try {
        icct_nms_backend();
        $id = icct_nms_id($_GET['id'] ?? 0);
        icct_nms_device($id);
        require_once dirname(__DIR__, 2) . '/alarms/services/alarm_service.php';
        $deviceAlarms = icct_nms_device_alarm_rows($id);
        echo '<table data-alarm-refresh-result><tbody>';
        require dirname(__DIR__, 2) . '/inventory/templates/device_triggered_alarm_rows.php';
        echo '</tbody></table>';
        echo ob_get_clean();
    } catch (Throwable $error) {
        ob_end_clean();
        http_response_code(400);
        echo 'Unable to refresh triggered alarms.';
    }
    exit();
}
if (($_GET['fragment'] ?? '') === 'live_readings' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        icct_nms_backend();
        $id = icct_nms_id($_GET['id'] ?? 0);
        $host = icct_nms_device($id);
        $scope = $_GET['scope'] ?? '';
        if ($scope === 'details') {
            require_once dirname(__DIR__, 2) . '/shared/services/device_readings.php';
            $result = ['overview' => icct_nms_device_overview($host)];
        } elseif (in_array($scope, ['ntp', 'ntp_overview'], true)) {
            $assignment = icct_nms_ntp_assignment($id);
            $ntp = $assignment ? icct_nms_ntp_latest($id) : null;
            if ($ntp !== null) {
                $ntp['readings'] = icct_nms_ntp_reading_values($ntp);
                $ntp['last_success_display'] = icct_nms_ntp_clock_time($ntp['last_success'], '—');
                $ntp['last_attempt_display'] = icct_nms_protocol_time($ntp['last_attempt']);
            }
            $result = ['ntp' => $ntp];
            if ($ntp !== null && $scope === 'ntp_overview') {
                require_once dirname(__DIR__, 2) . '/protocols/ntp/services/ntp_overview.php';
                require_once dirname(__DIR__, 2) . '/protocols/ntp/services/ntp_graph_view.php';
                $range = $_GET['ntp_range'] ?? '';
                $result['overview'] = icct_nms_ntp_overview($id, $ntp, $assignment);
                $result['performance'] = icct_nms_ntp_graph_readings($id, is_string($range) ? $range : '');
            }
        } else {
            require_once dirname(__DIR__, 2) . '/inventory/services/live_readings.php';
            $result = icct_nms_device_live_readings($host);
        }
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        http_response_code(400);
        echo json_encode(['error' => $error->getMessage()]);
    }
    exit();
}
// Interactive, read-only access with the saved Cacti SNMP profile.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'direct_device_readings') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        icct_nms_backend();
        if (!csrf_check_tokens($_POST['__csrf_magic'] ?? '')) throw new RuntimeException('Invalid request token. Reload the page.');
        $host = icct_nms_device(icct_nms_id($_GET['id'] ?? 0));
        require_once dirname(__DIR__, 2) . '/inventory/services/direct_device_readings.php';
        $scope = $_POST['scope'] ?? 'all';
        $cursor = $_POST['cursor'] ?? '';
        if (!is_string($scope) || !is_string($cursor)) throw new InvalidArgumentException('Invalid read request.');
        echo json_encode(icct_nms_direct_read_device($host, $scope, $cursor) + ['poller_seconds' => icct_nms_poller_seconds()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $error) {
        http_response_code(400);
        echo json_encode(['error' => $error->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit();
}
// Read-only preview uses the saved device protocol credentials; never exposes them to JS.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'fault_parameter_read') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        icct_nms_backend();
        icct_nms_post();
        $host = icct_nms_device(icct_nms_id($_GET['id'] ?? 0));
        if (($_POST['source'] ?? 'snmp') === 'rrd') {
            echo json_encode(['readings' => icct_nms_fault_rrd_read(
                $host,
                icct_nms_id($_POST['template_id'] ?? 0),
                icct_nms_id($_POST['metric_id'] ?? 0),
                (int) ($_POST['limit_graph_id'] ?? 0),
            )]);
            exit();
        }
        if (
            $host['disabled'] !== '' ||
            (int) $host['snmp_version'] < 1 ||
            !icct_backend_protocol_enabled((int) $host['id'], 'snmp')
        ) {
            throw new InvalidArgumentException(
                'Enable SNMP in Protocol Config and save the device first.',
            );
        }
        $oid = icct_nms_fault_oid($_POST['oid'] ?? '');
        require_once $config['base_path'] . '/lib/snmp.php';
        $value = icct_nms_fault_snmp_read($host, $oid);
        echo json_encode(['value' => $value]);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit();
}
if (($_GET['fragment'] ?? '') === 'syslog_history' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    ob_start();
    try {
        icct_nms_backend();
        $id = icct_nms_id($_GET['id'] ?? 0);
        $old = icct_nms_device($id);
        require dirname(__DIR__, 2) . '/protocols/syslog/templates/device_view_syslog.php';
        echo ob_get_clean();
    } catch (Throwable $failure) {
        ob_end_clean();
        http_response_code(400);
    }
    return;
}
if (($_GET['fragment'] ?? '') === 'ports' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        icct_nms_backend();
        $id = icct_nms_id($_GET['id'] ?? 0);
        $old = icct_nms_device($id);
        require dirname(__DIR__, 2) . '/ports/templates/device_view_ports.php';
    } catch (Throwable $failure) {
        http_response_code(400);
    }
    return;
}
$error = '';
$notice = '';
try {
    icct_nms_backend();
    $id = icct_nms_id($_GET['id'] ?? 0);
    $readonly = isset($_GET['view']) || !is_realm_allowed(3) || !icct_nms_can('devices', 'edit');
    if (!$id) {
        icct_backend_require_management(3);
    }
    $old = $id ? icct_nms_device($id) : icct_nms_defaults();
    // Keep bookmarks to the former NTP graph subtab working after consolidation.
    if ($id && $readonly && $_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['ntp_tab'] ?? '') === 'graphs') {
        header('Location: ' . $config['url_path'] . 'plugins/icct_nms/inventory/controllers/device.php?' .
            http_build_query(['id' => $id, 'view' => 1]) . '#view-graphs');
        exit();
    }
    $values = $old;
    $meta = $id ? icct_nms_metadata($id) : [];
    $classification = $id
        ? db_fetch_row_prepared(
            'SELECT * FROM plugin_icct_nms_device_classification WHERE host_id=?',
            [$id],
        )
        : [];
    $rack = $id
        ? db_fetch_row_prepared('SELECT * FROM plugin_icct_nms_rack_devices WHERE host_id=?', [$id])
        : [];
    $values += ['description' => '', 'hostname' => '', 'notes' => ''];
    $values['enabled'] = ($old['disabled'] ?? '') !== 'on';
    $values['short_name'] = $id ? icct_backend_short_name_get($id) : '';
    $shortNameAuto = $values['short_name'] === '';
    $values['serial_number'] = $meta['serial_number'] ?? '';
    $values['mac_address'] = $meta['mac_address'] ?? '';
    $values['chassis_id'] = $meta['chassis_id'] ?? '';
    $observedIdentity = $id ? icct_backend_identity_observed($old) : [];
    foreach (['mac_address', 'serial_number', 'chassis_id'] as $field) {
        if (trim((string) $values[$field]) === '' && !empty($observedIdentity[$field])) {
            $values[$field] = $observedIdentity[$field];
        }
    }
    $values['category_id'] = $classification['category_id'] ?? 0;
    $values['device_type'] = $classification['device_type'] ?? '';
    $peripheralRack = $id ? (int) icct_nms_meta('rack_peripheral_' . $id) : 0;
    $values['rack_id'] = $rack['rack_id'] ?? $peripheralRack;
    $values['rack_position'] = $rack
        ? $rack['start_unit'] . ':' . $rack['unit_height']
        : ($peripheralRack
            ? 'peripheral'
            : '');
    $values['cross_launch_url'] = $id ? icct_nms_meta('icct_cross_launch_' . $id) : '';
    // Clone only visible, non-secret settings into an unsaved Add Device form.
    // Require a new endpoint and identity; never copy credentials, rack placement or observations.
    $cloneId = icct_nms_id($_GET['clone_id'] ?? 0);
    if ($cloneId && !$id) {
        $source = icct_nms_device($cloneId);
        foreach (
            ['description', 'host_template_id', 'site_id', 'poller_id', 'device_threads', 'notes']
            as $field
        ) {
            $values[$field] = $source[$field];
        }
        $values['description'] .= ' (Copy)';
        $values['hostname'] = '';
        $sourceClass = db_fetch_row_prepared(
            'SELECT category_id FROM plugin_icct_nms_device_classification WHERE host_id=?',
            [$cloneId],
        );
        $values['category_id'] = $sourceClass['category_id'] ?? 0;
        $values['device_type'] = icct_backend_category_device_type(
            $values['category_id'],
            $cloneId,
        );
    }
    $discoveryResult =
        !$id && !$cloneId
            ? (int) ($_GET['discovery_result'] ?? ($_POST['discovery_result'] ?? 0))
            : 0;
    if ($discoveryResult) {
        $prefill = icct_nms_scan_wizard_values($discoveryResult);
        $matches = $prefill['linked_host'] ? [$prefill['linked_host']] : icct_nms_scan_existing($prefill['hostname']);
        if (count($matches) > 1) {
            throw new InvalidArgumentException(
                'Multiple saved devices match this address. Review them in Device Mgmt before adding another device.',
            );
        }
        if (count($matches) === 1) {
            icct_backend_require_device_access($matches[0]);
            icct_nms_redirect('inventory/controllers/device.php?id=' . $matches[0]);
        }
        $scanResult = icct_nms_scan_result($discoveryResult);
        $old = icct_nms_scan_wizard_host($discoveryResult);
        $values = array_replace($values, $old, $prefill);
        $shortNameAuto = true;
    }
    if (!$id && !$cloneId && !$discoveryResult && isset($_GET['automation_device'])) {
        icct_backend_require_management(23);
        require_once __DIR__ . '/../discovery/services/discovery_selection.php';
        $native = icct_nms_native_discovery_candidate(icct_nms_id($_GET['automation_device']));
        $values['hostname'] = $native['ip'];
        $values['description'] = $native['sysName'] ?: ($native['hostname'] ?: $native['ip']);
        $values['poller_id'] = $native['poller_id'];
        $values['site_id'] = $native['site_id'];
        [$type, $prefill['onboard_protocols'], $prefill['discovery_methods']] = icct_nms_automation_defaults((int) $native['network_id']);
        $match = icct_nms_native_discovery_template($native, $type);
        if (!empty($match['host_template'])) $values['host_template_id'] = (int)$match['host_template'];
        if ($type) {
            $values['category_id'] = $type['category_id'];
            $values['device_type'] = $type['name'];
        }
    }
    if ($shortNameAuto && $values['description'] !== '') {
        $values['short_name'] = icct_backend_short_name_generate(
            $values['description'],
            $values['device_type'],
            $id,
        );
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        icct_nms_post();
        if ($readonly) {
            throw new RuntimeException('This device is read only.');
        }
        try {
            $saved = $discoveryResult
                ? icct_nms_scan_wizard_save($_POST)
                : icct_nms_save_device($id, $old, $_POST);
            $_SESSION['icct_nms_notice'] = $cloneId
                ? 'Device “' .
                    trim($_POST['description']) .
                    '” cloned successfully and added to Device Mgmt.'
                : 'Device “' . trim($_POST['description']) . '” saved successfully.';
            icct_nms_redirect('inventory/controllers/inventory.php');
        } catch (Throwable $e) {
            $error = $e->getMessage();
            $values = array_replace($values, array_filter($_POST, 'is_scalar'));
            $values['enabled'] = isset($_POST['enabled']);
            $shortNameAuto = trim((string) ($values['short_name'] ?? '')) === '';
            if ($shortNameAuto) {
                $values['short_name'] = icct_backend_short_name_generate(
                    $values['description'],
                    $values['device_type'],
                    $id,
                );
            }
        }
    }
    $notice = $_SESSION['icct_nms_notice'] ?? '';
    unset($_SESSION['icct_nms_notice']);
    $title = $readonly
        ? 'Device Details'
        : ($id
            ? 'Edit Device'
            : ($cloneId
                ? 'Clone Device'
                : 'Add Device'));
    require dirname(__DIR__, 2) . '/shared/templates/header.php';
    $treeView = $readonly && $id && isset($_GET['tree']);
    if ($treeView) {
        $devices = icct_nms_inventory();
        $management = is_realm_allowed(3);
        require dirname(__DIR__, 2) . '/inventory/templates/inventory_tree.php';
    }
    $wizard = !$readonly;
    if ($wizard) {
        $host = $old;
        echo '<div id="device-wizard" data-device-id="' .
            (int) $id .
            '" data-initial-step="' .
            icct_nms_h($_GET['step'] ?? 'basic') .
            '">';
    }
    require dirname(__DIR__, 2) .
        ($readonly ? '/inventory/templates/device_view.php' : '/inventory/templates/device.php');
    if ($treeView) {
        echo '</div></div>';
    }
    if ($wizard) {
        require dirname(__DIR__, 2) . '/inventory/services/wizard_view.php';
        $automationNetworkId = $id ? (int) icct_nms_meta('automation_network_for_host_' . $id) : 0;
        $onboardingSnapshot = icct_nms_onboarding_snapshot((int) $id);
        if ($onboardingType) {
            $networkDeviceType = $onboardingType;
            $networkProtocolChoices = $onboardingSnapshot['protocols'];
            $protocolDraft = array_values(array_unique(array_merge($protocolDraft ?? [],
                $onboardingType['configured_protocols'] ?? [], $networkProtocolChoices)));
        } elseif ($automationNetworkId && !$onboardingSnapshot) {
            [$networkDeviceType, $networkProtocolChoices] = icct_nms_automation_defaults($automationNetworkId);
            $protocolDraft = array_values(array_unique(array_merge($protocolDraft ?? [], $networkProtocolChoices)));
        }
        if (!empty($discoveryResult) && (int) $old['snmp_version'] > 0) {
            $scanJob = icct_nms_scan_job($scanResult['job_id']);
            $protocolDraft = array_values(
                array_intersect(json_decode($scanJob['config_json'], true)['methods'] ?? [], [
                    'cdp',
                    'lldp',
                ]),
            );
        }
        if (!empty($prefill['onboard_protocols'])) {
            $protocolDraft = array_unique(array_merge($protocolDraft ?? [], $prefill['onboard_protocols']));
        }
        $networkProtocolChoices = array_values(array_diff($networkProtocolChoices ?? ($prefill['onboard_protocols'] ?? []), $removedProtocols ?? []));
        $protocolDraft = array_values(array_diff($protocolDraft ?? [], $removedProtocols ?? []));
        $discoveryDefaults = icct_nms_protocol_presets();
        if (!empty($prefill['discovery_ssh_port']) && !empty($discoveryResult)) {
            $discoveryDefaults['ssh']['port'] = (int)$prefill['discovery_ssh_port'];
        }
        if ($id && empty($ssh)) {
            $observedPort = (int)icct_nms_meta('discovery_ssh_port_'.$id);
            if ($observedPort > 0 && $observedPort <= 65535) $discoveryDefaults['ssh']['port'] = $observedPort;
        }
        echo '<script type="application/json" id="protocol-default-values">' .
            json_encode(
                $discoveryDefaults,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
            ) .
            '</script>';
        echo '<script type="application/json" id="protocol-device-overrides">' .
            json_encode(
                !empty($discoveryResult)
                    ? ['snmp' => array_keys(icct_nms_protocol_presets()['snmp'] ?? [])]
                    : icct_nms_protocol_device_overrides($id),
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
            ) .
            '</script>';
        $discoveryMethods = $discovery ? icct_backend_nd_host_methods($discovery, false) : [];
        $discoveryPreset =
            $id && $discoveryMethods ? icct_nms_meta('device_discovery_preset_' . $id) : '';
        if (!$discoveryMethods) {
            $discoveryPreset = '';
        } elseif (
            $discoveryPreset !== 'snmp_discovery' &&
            !in_array($discoveryPreset, $discoveryMethods, true)
        ) {
            $discoveryPreset = array_intersect(['arp', 'fdb', 'routes'], $discoveryMethods)
                ? 'snmp_discovery'
                : (in_array('lldp', $discoveryMethods, true)
                    ? 'lldp'
                    : 'cdp');
        }
        echo '<script type="application/json" id="protocol-inheritance">' .
            json_encode(
                [
                    'baseline' => icct_nms_protocol_inheritance_baseline(),
                    'variants' => icct_nms_protocol_variants(),
                    'profiles' => icct_nms_protocol_profiles(),
                    'discoveryPreset' => $discoveryPreset,
                ],
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
            ) .
            '</script>';
        echo '<div id="wizard-panels" hidden>';
        require dirname(__DIR__, 2) . '/protocols/shared/templates/protocol.php';
        require dirname(__DIR__, 2) . '/ports/templates/ports.php';
        require dirname(__DIR__, 2) . '/fcaps/templates/fcaps.php';
        echo '</div><footer class="form-footer wizard-footer"><button type="button" class="button" ' .
            'id="wizard-previous">Previous ←</button><button type="button" class="button" ' .
            'id="wizard-next">Next →</button></footer></div>';
    }
    require dirname(__DIR__, 2) . '/shared/templates/footer.php';
} catch (Throwable $e) {
    icct_nms_failure($e);
}
