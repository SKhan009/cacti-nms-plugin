<?php

require_once __DIR__ . '/../../../presets/services/device_type_service.php';
require_once __DIR__ . '/../../../protocols/shared/services/protocol_preset_service.php';
require_once __DIR__ . '/../../../protocols/syslog/services/syslog_service.php';
require_once __DIR__ . '/../../../protocols/ntp/services/ntp_service.php';

/** The native collector owns the host, its verified SNMP settings and its matched template. */
function icct_nms_automation_defaults(int $networkId): array
{
    $network = $networkId ? json_decode((string) db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['discovery_network_' . $networkId]
    ), true) : [];
    $type = !empty($network['onboard_type']) ? (icct_nms_device_types()[$network['onboard_type']] ?? []) : [];
    // Only neighbour discovery is independently configured by the network.
    // Ignore legacy device-protocol extras so they cannot override the preset.
    $extras = array_values(array_intersect($network['onboard_protocols'] ?? [], ['cdp', 'lldp']));
    return [$type, array_values(array_unique(array_merge($type['protocols'] ?? [], $extras)))];
}

function icct_nms_link_automation_network(int $id, int $networkId): void
{
    if ($networkId > 0) {
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())
             ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['automation_network_for_host_' . $id, $networkId]
        );
    }
}

function icct_nms_automation_host_created(array $host, int $networkId): void
{
    $id = (int) $host['id'];
    icct_nms_link_automation_network($id, $networkId);
    if ($networkId > 0) {
        icct_backend_category_execute(
            "UPDATE plugin_icct_nms_scan_results r JOIN plugin_icct_nms_scan_jobs j ON j.id=r.job_id
             SET r.host_id=? WHERE j.network_id=? AND j.poller_id=? AND r.address=? AND r.host_id=0 AND r.state='observed'",
            [$id, $networkId, (int) $host['poller_id'], $host['hostname']]
        );
    }
    [$type, $selected] = icct_nms_automation_defaults($networkId);
    if ($type) {
        icct_backend_category_execute(
            "INSERT INTO plugin_icct_nms_device_classification
             (host_id,category_id,device_type,device_role,assignment_source,updated_by,updated_at)
             VALUES(?,?,?,'','automation',0,NOW()) ON DUPLICATE KEY UPDATE host_id=VALUES(host_id)",
            [$id, $type['category_id'], $type['name']]
        );
    }
    // Apply disabled defaults before configuring any automatic collectors.
    foreach (array_diff($type['configured_protocols'] ?? [], $selected) as $protocol) {
        if (!isset(icct_nms_protocol_choices()[$protocol])) continue;
        if ($protocol === 'snmp' && (int) $host['snmp_version'] > 0) {
            icct_backend_category_execute(
                'REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
                ['protocol_snmp_version_' . $id, (string) $host['snmp_version']]
            );
            icct_backend_category_execute('UPDATE host SET snmp_version=0 WHERE id=?', [$id]);
        }
        icct_backend_protocol_state_write($id, $protocol, false);
    }
    $defaults = icct_nms_protocol_presets();
    foreach ($selected as $protocol) {
        $settings = array_replace($defaults[$protocol] ?? [], $type['protocol_settings'][$protocol] ?? []);
        try {
            if ($protocol === 'syslog') {
                icct_nms_syslog_link_discovered($id, $host['hostname'], $settings);
            } elseif ($protocol === 'netflow' && !icct_nms_netflow_assignment($id)) {
                icct_nms_netflow_store_assignment($id, $host, $settings + icct_nms_netflow_defaults());
            } elseif ($protocol === 'ntp' && !icct_nms_ntp_assignment($id)) {
                icct_nms_ntp_store_assignment($id, $settings + [
                    'method' => 'auto', 'timeout' => 3, 'interval_seconds' => 300, 'stale_seconds' => 900,
                ]);
            }
        } catch (Throwable $error) {
            cacti_log('ICCT Automation host ' . $id . ' could not apply ' . $protocol . ': ' . $error->getMessage(), false, 'ICCT NMS');
        }
    }
    $methods = array_values(array_intersect(['cdp', 'lldp'], $selected));
    if ($methods) {
        require_once __DIR__ . '/../../../protocols/shared/services/protocol_service.php';
        icct_backend_category_execute('START TRANSACTION');
        try {
            db_fetch_cell_prepared('SELECT id FROM host WHERE id=? FOR UPDATE', [$id]);
            if (!icct_nms_discovery_assignment($id)) {
                $interval = max(300, (int) read_config_option('poller_interval'));
                $preset = icct_backend_nd_preset_validate([
                    'name' => 'ICCT device ' . $id . ' neighbours',
                    'methods' => $methods,
                    'enabled' => 1,
                    'interval_seconds' => $interval,
                    'stale_seconds' => max(900, 2 * $interval),
                    'refresh_seconds' => 60,
                ]);
                icct_nms_store_discovery_preset($id, $preset, true);
            }
            icct_backend_category_execute('COMMIT');
        } catch (Throwable $error) {
            icct_backend_category_execute('ROLLBACK');
            cacti_log('ICCT Automation host ' . $id . ' could not apply neighbour discovery: ' . $error->getMessage(), false, 'ICCT NMS');
        }
    }
    $diag = $type['diagnostics'] ?? [];
    if (!empty($diag['tools']) && !db_fetch_cell_prepared(
        'SELECT profile_id FROM plugin_icct_nms_diagnostic_devices WHERE host_id=?', [$id]
    )) {
        require_once __DIR__ . '/../../../protocols/shared/services/protocol_service.php';
        $diag['diagnostic_tools'] = icct_backend_diag_tools($diag['tools']);
        icct_nms_store_diagnostic_profile($id, $diag);
    }
}
