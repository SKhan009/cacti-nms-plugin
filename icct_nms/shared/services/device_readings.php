<?php
require_once __DIR__ . '/native_rrd.php';
require_once __DIR__ . '/../../graphs/services/graph_service.php';
require_once __DIR__ . '/../../protocols/shared/services/protocol_service.php';
require_once __DIR__ . '/../../protocols/netflow/services/netflow_templates.php';

/** Match only authorized graph items on this endpoint. The two standard Cacti
 * ping templates report milliseconds, and Advanced Ping also reports percent loss. */
function icct_nms_link_sources(int $id): array
{
    $ids = array_filter(array_map('intval', array_column(icct_nms_device_graphs($id), 'local_graph_id')));
    if (!$ids) return [];
    $flow = icct_nms_netflow_template_hash('data');
    $rows = db_fetch_assoc_prepared(
        'SELECT DISTINCT d.id,dt.hash,r.data_source_name AS field
         FROM graph_local gl JOIN graph_templates_item i ON i.local_graph_id=gl.id
         JOIN data_template_rrd r ON r.id=i.task_item_id
         JOIN data_local d ON d.id=r.local_data_id AND d.host_id=gl.host_id
         JOIN data_template dt ON dt.id=d.data_template_id
         WHERE gl.host_id=? AND gl.id IN (' . implode(',', $ids) . ')
         AND dt.hash IN (?,?,?) ORDER BY d.id',
        [$id, $flow, '04ef4da0d125620474bcbb3a72c7356c', 'a30a81cb1de65b52b7da542c8df3f188']);
    $sources = [];
    foreach ($rows as $row) {
        $kind = $row['hash'] === $flow ? 'flow' : 'ping';
        $sources[$kind][(int) $row['id']][] = $row['field'];
    }
    return $sources;
}

function icct_nms_link_ping_sample(array $fetch, array $fields, int $now, int $step): ?array
{
    $samples = [];
    foreach ($fetch['data_source_names'] ?? [] as $column => $name) {
        if (!in_array($name, $fields, true) || !in_array($name, ['avg','ping','loss'], true)) continue;
        foreach ($fetch['values'][$column] ?? [] as $at => $value) {
            if ($at > $now || $now - $at >= 2 * $step || !is_numeric($value) ||
                !is_finite((float) $value) || $value < 0 || ($name === 'loss' && $value > 100)) continue;
            $samples[$at][$name] = (float) $value;
        }
    }
    if (!$samples) return null;
    $at = max(array_keys($samples));
    $sample = $samples[$at];
    $loss = $sample['loss'] ?? null;
    return ['source' => 'Cacti ping RRD', 'at' => (int) $at, 'previous' => $now - $at >= $step,
        'latency_ms' => $loss === 100.0 ? null : ($sample['avg'] ?? $sample['ping'] ?? null),
        'packet_loss' => $loss, 'reachability' => $loss === 100.0 ? 'Unreachable' : 'Reachable'];
}

function icct_nms_link_diagnostics(array $device, array $sources): array
{
    global $config;
    $job = $device['diagnostic_measurement'] ?? [];
    $best = null;
    if (($device['status'] ?? '') === 'Disabled') return ['source' => 'Disabled'];
    foreach ($sources as $id => $fields) {
        try {
            require_once $config['base_path'] . '/lib/rrd.php';
            $step = icct_nms_rrd_cadence($id, icct_nms_poller_seconds());
            $now = time();
            $data = icct_nms_rrd_fetch($id, $now - 3 * $step, $now, $step);
            $sample = icct_nms_link_ping_sample($data ?: [], $fields, $now, $step);
            if ($sample && (!$best || $sample['at'] > $best['at'] ||
                ($sample['at'] === $best['at'] && isset($sample['packet_loss'])))) $best = $sample;
        } catch (Throwable $error) {
            continue;
        }
    }
    $last = (int) ($job['last_at'] ?? strtotime($job['collected_at'] ?? ''));
    // Immediate pings bypass the job queue. Revalidate the requesting user's assignment.
    if (isset($device['diagnostics']['ping']) && is_realm_allowed(3)) {
        $id = (int) $device['id'];
        $instant = json_decode((string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
            ['instant_ping_' . icct_backend_current_user_id() . '_' . $id]), true);
        if (isset($instant['at'], $instant['signature'], $instant['packet_loss']) &&
            $instant['at'] > $last && $instant['at'] <= time()) {
            try {
                $signature = icct_backend_diag_signature(icct_backend_diag_assignment($id, 'ping'));
                if (hash_equals($signature, $instant['signature'])) {
                    $last = $instant['at'];
                    if (time() - $last <= 3 * icct_nms_poller_seconds()) {
                        $job = $instant + ['state'=>'Current', 'collected_at'=>date('Y-m-d H:i:s', $last)];
                    }
                }
            } catch (Throwable $error) {
                // A changed or removed profile invalidates the saved result.
            }
        }
    }
    if ($best) return $best + ['last_ping' => $last ?: null];
    // Already checked by map_measurement for user, assignment, target, poller and freshness.
    if (($job['state'] ?? '') === 'Current') {
        return ['source' => 'Diagnostics ping', 'at' => strtotime($job['collected_at']),
            'packet_loss' => $job['packet_loss'], 'latency_ms' => $job['latency_ms'],
            'reachability' => $job['packet_loss'] >= 100 ? 'Unreachable' : 'Reachable'];
    }
    return ['source' => 'No current ping sample', 'last_at' => $last ?: null];
}

/** Read only fields that can be displayed. Never pass a host or credential row to the browser. */
function icct_nms_saved_device_settings(int $id): array
{
    global $availability_options, $ping_methods;
    icct_backend_require_device_access($id);
    $host = db_fetch_row_prepared("SELECT h.snmp_version,h.snmp_port,h.availability_method,
        h.ping_method,p.name AS collector,t.name AS template FROM host h
        LEFT JOIN poller p ON p.id=h.poller_id LEFT JOIN host_template t ON t.id=h.host_template_id
        WHERE h.id=? AND h.deleted=''", [$id]);
    if (!$host) throw new RuntimeException('Device unavailable.');
    $discovery = icct_nms_discovery_assignment($id);
    $methods = !empty($discovery['protocol']) ? icct_backend_nd_host_methods($discovery, false) : [];
    $version = (int) $host['snmp_version'];
    $bindings = [
        'snmp' => $version > 0,
        'snmp_notifications' => icct_nms_trap_sender($id) !== '',
        'lldp' => in_array('lldp', $methods, true),
        'cdp' => in_array('cdp', $methods, true),
        'ssh' => db_fetch_cell_prepared('SELECT d.host_id FROM plugin_icct_nms_ssh_devices d
            JOIN plugin_icct_nms_ssh_presets p ON p.id=d.preset_id WHERE d.host_id=?', [$id]),
        'serial' => icct_backend_serial_assignment($id),
        'netflow' => !empty(icct_nms_netflow_assignment($id)['enabled']),
        'ntp' => icct_nms_ntp_assignment($id),
        'syslog' => icct_backend_syslog_assignment($id),
    ];
    $labels = ['snmp'=>'SNMP','snmp_notifications'=>'SNMP Traps','lldp'=>'LLDP','cdp'=>'CDP',
        'ssh'=>'SSH','serial'=>'Serial','netflow'=>'NetFlow / IPFIX','ntp'=>'NTP','syslog'=>'Syslog'];
    $protocols = [];
    foreach ($bindings as $key => $assigned) {
        if ($assigned && icct_backend_protocol_enabled($id, $key)) $protocols[] = $labels[$key];
    }
    $availability = (int) $host['availability_method'];
    return [
        'Device Template' => $host['template'] ?: 'None',
        'Data Collector' => $host['collector'] ?: '—',
        'Configured Protocols' => implode(', ', $protocols) ?: 'None',
        'Discovery Protocol' => implode(', ', array_map(
            static fn($key) => icct_backend_nd_method_labels()[$key] ?? strtoupper($key), $methods
        )) ?: 'None',
        'Default SNMP Version' => [0=>'None',1=>'SNMP v1',2=>'SNMP v2c',3=>'SNMP v3'][$version] ?? '—',
        'SNMP Port' => $version ? (int) $host['snmp_port'] : '—',
        'Availability Method' => $availability_options[$availability] ?? '—',
        'Ping Method' => in_array($availability, [1,3,4], true) ? ($ping_methods[$host['ping_method']] ?? '—') : '—',
        'Polling Interval (Sec)' => icct_nms_poller_seconds(),
    ];
}

/** Apply the same Cacti graph visibility and freshness checks to every live presentation. */
function icct_nms_visible_flow_readings(int $id, ?array $sources = null): array
{
    $sources ??= icct_nms_link_sources($id)['flow'] ?? [];
    $source = (int) db_fetch_cell_prepared('SELECT MIN(d.id) FROM data_local d JOIN data_template t
        ON t.id=d.data_template_id WHERE d.host_id=? AND t.hash=?', [$id, icct_nms_netflow_template_hash('data')]);
    $fields = $sources[$source] ?? [];
    if (!$fields) return ['health'=>'No accessible flow graph','values'=>[], 'flows'=>null, 'latest_epoch'=>null,'observed_epoch'=>null];
    $sample = icct_nms_netflow_native_current($id);
    $sample['values'] = array_intersect_key($sample['values'], array_flip($fields));
    $sample['flows'] = $sample['values']['flows'] ?? null;
    if (!isset($sample['values']['flow_age'])) $sample['latest_epoch'] = null;
    return $sample;
}

function icct_nms_device_ping_fields(array $ping): array
{
    $at = $ping['at'] ?? $ping['last_at'] ?? null;
    return [
        'Diagnostic Source' => $ping['source'],
        'Reachability' => $ping['reachability'] ?? 'Unknown',
        'Latency (ms)' => isset($ping['latency_ms']) ? round($ping['latency_ms'], 3) : '—',
        'Packet Loss (%)' => isset($ping['packet_loss']) ? round($ping['packet_loss'], 2) : '—',
        'Last Diagnostic' => icct_nms_display_time($ping['last_ping'] ?? $at),
    ];
}

/** One display snapshot for the initial device page and subsequent refreshes. */
function icct_nms_device_overview(array $host): array
{
    require_once __DIR__ . '/../../dashboard/map/services/map_service.php';
    $id = (int) $host['id'];
    $status = icct_backend_device_status_name($host);
    $sources = icct_nms_link_sources($id);
    $ping = icct_nms_link_diagnostics([
        'id'=>$id, 'status'=>$status,
        'diagnostics'=>is_realm_allowed(3) ? icct_backend_diag_selected_labels($id) : [],
        'diagnostic_measurement'=>icct_nms_map_measurement($host),
    ], $sources['ping'] ?? []);
    $settings = icct_nms_saved_device_settings($id) + icct_nms_device_ping_fields($ping);
    $current = $status === 'Up' && !empty($host['total_polls']) &&
        icct_backend_parameter_is_fresh($host['last_updated'] ?? '');
    $response = $current && is_numeric($host['cur_time'] ?? null) ? (float) $host['cur_time'] : null;
    $loss = $ping['packet_loss'] ?? ($current && is_numeric($host['cur_loss'] ?? null) ? (float) $host['cur_loss'] : null);
    return ['settings'=>$settings, 'status'=>$status,
        'loss'=>isset($loss) ? round($loss, 2) . '%' : '—',
        'response'=>isset($response) ? number_format($response, 2) . ' ms' : '—',
        'uptime'=>icct_nms_uptime($host['snmp_sysUpTimeInstance'] ?? 0)];
}
