<?php

require dirname(__DIR__, 3) . '/shared/services/auth.php';
require_once dirname(__DIR__, 3) . '/shared/services/bootstrap.php';
require_once dirname(__DIR__, 3) . '/inventory/services/inventory.php';
require_once dirname(__DIR__, 3) . '/presets/services/connection_service.php';
require_once dirname(__DIR__, 3) . '/protocols/shared/services/protocol_service.php';
require_once dirname(__DIR__, 3) .
    '/dashboard/topology/services/topology_configuration_service.php';
require_once dirname(__DIR__, 3) . '/configuration/services/network_configuration_service.php';
require_once dirname(__DIR__, 3) . '/inventory/discovery/services/discovery_workflow.php';
$error = '';
$tab = $_GET['tab'] ?? 'connections';
if (!in_array($tab, ['connections', 'map', 'networks', 'discovered', 'manual-discovery'], true)) {
    $tab = 'connections';
}
try {
    icct_nms_backend();
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['tab'] ?? '') === 'diagnostics') {
        icct_nms_redirect('topology_configuration.php?tab=connections');
    }
    $management = is_realm_allowed(3);
    $automation = is_realm_allowed(23);
    if ($tab === 'manual-discovery') {
        require dirname(__DIR__, 3) . '/inventory/discovery/services/manual_discovery_page.php';
        exit();
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['type_protocol_states'])) {
        icct_backend_require_management(23);
        $states = [];
        foreach (icct_nms_device_types() as $key => $type) {
            $states[$key] = [
                'protocols' => array_values($type['protocols'] ?? []),
                'configured' => array_values($type['configured_protocols'] ?? $type['protocols'] ?? []),
            ];
        }
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode(['types' => $states], JSON_THROW_ON_ERROR);
        exit();
    }

    if ($tab === 'map') {
        if (!is_realm_allowed(3)) {
            http_response_code(403);
            exit('Collector administration access is required.');
        }
        require_once dirname(__DIR__, 3) . '/shared/services/forms.php';
        require_once dirname(__DIR__, 3) . '/dashboard/location/services/location_service.php';
        $title = 'Topology Configuration';
        $peerCollectors = db_fetch_assoc('SELECT id,name,hostname FROM poller ORDER BY id');
        $peerCollectorAddresses = array_column($peerCollectors, 'hostname');
        $gnssPoller = (int) ($_GET['gnss'] ?? $config['poller_id'] ?? 1);
        if (!in_array($gnssPoller, array_map('intval', array_column($peerCollectors, 'id')), true)) {
            $gnssPoller = 0;
        }
        $gnssError = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            icct_nms_post();
            if (($_POST['action'] ?? '') !== 'save_gnss' || !$gnssPoller || (int) ($_POST['poller_id'] ?? 0) !== $gnssPoller) {
                throw new InvalidArgumentException('Select a configured collector.');
            }
            try {
                icct_nms_gnss_save($_POST);
                header('Location: topology_configuration.php?tab=map&gnss=' . $gnssPoller . '&saved=1', true, 303);
                exit();
            } catch (InvalidArgumentException $e) {
                $gnssError = $e->getMessage();
            }
        }
        $gnssSource = db_fetch_row_prepared('SELECT enabled,config_json FROM plugin_icct_nms_gnss_sources WHERE poller_id=?', [$gnssPoller]);
        $gnssReading = icct_nms_gnss_readings()[$gnssPoller] ?? null;
        $topologyConfigurationPage = true;
        require dirname(__DIR__, 3) . '/shared/templates/header.php';
        require dirname(__DIR__, 3) . '/dashboard/topology/templates/topology_configuration.php';
        require dirname(__DIR__, 3) . '/shared/templates/footer.php';
        exit();
    }
    $devices = icct_nms_inventory();
    $byId = array_column($devices, null, 'id');
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['interface_device'])) {
        $id = icct_nms_id($_GET['interface_device']);
        icct_backend_require_device_access($id);
        if (!isset($byId[$id])) {
            throw new InvalidArgumentException('Device is unavailable.');
        }
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode(icct_nms_link_interface_choices($id), JSON_THROW_ON_ERROR);
        exit();
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            icct_nms_post();
            $action = $_POST['action'] ?? '';
            if ($action === 'refresh_neighbours') {
                $_SESSION['icct_topology_refresh'] = icct_nms_topology_queue_refresh($byId);
                icct_nms_redirect('dashboard/topology/controllers/topology_configuration.php?tab=discovered');
            }
            if (in_array($action, ['cancel_scan', 'retry_scan'], true)) {
                if ($action === 'cancel_scan') {
                    icct_nms_scan_cancel($_POST['job_id'] ?? 0);
                } else {
                    icct_nms_scan_retry($_POST['job_id'] ?? 0);
                }
            } elseif (in_array($action, ['enable_network', 'disable_network', 'cancel_network'], true)) {
                icct_nms_network_action($_POST['network_id'] ?? '', $action);
            } elseif (in_array($action, ['save_network', 'run_network'], true)) {
                if ($action === 'save_network') {
                    icct_nms_network_save($_POST);
                } else {
                    $runNotice = icct_nms_network_run($_POST['network_id'] ?? '');
                }
            } elseif ($action === 'save_link') {
                icct_nms_connection_save($_POST);
            } elseif ($action === 'delete_link') {
                icct_nms_connection_delete($_POST['link_id'] ?? '');
            } else {
                throw new InvalidArgumentException('Unknown action.');
            }
            $_SESSION['icct_nms_notice'] =
                $action === 'run_network'
                    ? $runNotice
                    : ($action === 'save_link' ? 'Connection saved successfully.' : 'Topology configuration saved.');
            icct_nms_redirect(
                'dashboard/topology/controllers/topology_configuration.php?tab=' . $tab,
            );
        } catch (Throwable $failure) {
            $error = $failure->getMessage();
        }
    }
    $refreshPending = false;
    $refreshMessage = '';
    if ($management && $tab === 'discovered' && isset($_SESSION['icct_topology_refresh'])) {
        $batch = $_SESSION['icct_topology_refresh'];
        [$total, $finished, $failed] = icct_nms_topology_refresh_progress($batch, $byId);
        $refreshPending = $finished < $total && time() - $batch['started'] < 1800;
        if (!$total) {
            $refreshMessage = 'No devices have active neighbour collection.';
        } elseif ($refreshPending) {
            $refreshMessage = "Waiting for assigned collectors. $finished of $total devices finished.";
        } else {
            $refreshMessage = "$finished of $total devices finished. Devices with collection errors: $failed.";
            if ($finished < $total) {
                $refreshMessage .= ' Timed out waiting for the remaining results.';
            }
        }
        if (!$refreshPending) {
            unset($_SESSION['icct_topology_refresh']);
        }
    }
    $profiles = icct_nms_connections();
    $links = array_filter(
        icct_nms_manual_links(),
        fn($link) => isset($byId[$link['source']], $byId[$link['target']]),
    );
    $scanResults = $automation ? icct_nms_scan_rows($byId) : [];
    $connectionScanResults = [];
    foreach ($scanResults as $row) {
        $key = $row['poller_id'] . '|' . $row['address'];
        if (!isset($connectionScanResults[$key])) {
            $connectionScanResults[$key] = $row;
        }
    }
    $observations = array_merge(
        icct_nms_topology_discovery_rows($devices),
        icct_nms_scan_neighbour_rows($scanResults),
    );
    if ($tab === 'discovered') {
        $observations = icct_nms_match_discovery_observations($observations);
    }
    $networks = [];
    $coreDevices = [];
    if ($automation) {
        $networks = db_fetch_assoc(
            'SELECT id,name,subnet_range,enabled,total_ips,up_hosts,snmp_hosts,last_started,last_status FROM automation_networks ORDER BY name',
        );
        $nativeRunning = array_column(
            db_fetch_assoc('SELECT DISTINCT network_id FROM automation_processes'),
            'network_id',
        );
        $scanJobs = [];
        foreach (
            db_fetch_assoc(
                'SELECT * FROM plugin_icct_nms_scan_jobs WHERE network_id>0 ORDER BY id DESC',
            )
            as $job
        ) {
            if (!isset($scanJobs[$job['network_id']])) {
                $scanJobs[$job['network_id']] = $job;
            }
        }
        $coreDevices = db_fetch_assoc(
            'SELECT ' .
                'd.id,d.network_id,d.hostname,d.ip,d.sysName,d.sysLocation,d.sysDescr,d.os,d.snmp,d.known,d.up,FROM_UNIXTIME(d.time) ' .
                'AS last_check,n.name AS network,n.poller_id,n.ping_method,h.host_id FROM automation_devices d LEFT JOIN automation_networks ' .
                "n ON n.id=d.network_id LEFT JOIN (SELECT poller_id,hostname,MIN(id) AS host_id FROM host
                 WHERE deleted='' GROUP BY poller_id,hostname HAVING COUNT(*)=1) h
                 ON h.poller_id=n.poller_id AND h.hostname=d.ip ORDER BY d.time DESC,d.id DESC",
        );
    }
    // One canonical address per collector across manual, overlapping and native results.
    $shown = [];
    foreach ($scanResults as $row) {
        $shown[$row['poller_id'].'|'.icct_nms_discovery_address_key($row['address'])] = true;
    }
    $coreDevices = array_filter($coreDevices ?? [], static function ($row) use (&$shown) {
        $key = $row['poller_id'].'|'.icct_nms_discovery_address_key($row['ip']);
        if (isset($shown[$key])) return false;
        $shown[$key] = true;
        return true;
    });
    $networkOptions = [];
    $networkEdit = null;
    if (
        $automation &&
        $tab === 'networks' &&
        (isset($_GET['network_edit']) || ($error && ($_POST['action'] ?? '') === 'save_network'))
    ) {
        $networkOptions = icct_nms_network_options();
        $networkEdit = empty($_GET['network_edit'])
            ? icct_nms_network_defaults($networkOptions)
            : icct_nms_network_get($_GET['network_edit']);
        if ($error && ($_POST['action'] ?? '') === 'save_network') {
            $networkEdit = array_replace($networkEdit, $_POST, [
                'id' => $_POST['network_id'] ?? 0,
                'scan_methods' => $_POST['scan_methods'] ?? [],
                'onboard_protocols' => $_POST['onboard_protocols'] ?? [],
                'onboard_selection' => $_POST['onboard_selection'] ?? [],
            ]);
            foreach (
                [
                    'enabled',
                    'enable_netbios',
                    'add_to_cacti',
                    'same_sysname',
                    'rerun_data_queries',
                    'notification_enabled',
                ]
                as $key
            ) {
                $networkEdit[$key] = empty($_POST[$key]) ? '' : 'on';
            }
            foreach (
                ['day_of_week', 'month', 'day_of_month', 'monthly_week', 'monthly_day']
                as $key
            ) {
                $networkEdit[$key] = $_POST[$key] ?? [];
            }
        }
    }
    $edit = $links[$_GET['edit'] ?? ''] ?? [];
    if ($error && ($_POST['action'] ?? '') === 'save_link') {
        $edit = $_POST;
    }
} catch (Throwable $failure) {
    icct_nms_failure($failure);
}
$title = ['connections' => 'Topology Configuration', 'networks' => 'Automation / Networks',
    'discovered' => 'Automation / Discovered Devices'][$tab];
$notice = $_SESSION['icct_nms_notice'] ?? '';
unset($_SESSION['icct_nms_notice']);
$topologyConfigurationPage = true;
require dirname(__DIR__, 3) . '/shared/templates/header.php';
require dirname(__DIR__, 3) . '/dashboard/topology/templates/topology_configuration.php';
require dirname(__DIR__, 3) . '/shared/templates/footer.php';
