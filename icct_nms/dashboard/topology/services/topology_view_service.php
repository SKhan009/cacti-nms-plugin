<?php

require_once __DIR__ . '/topology_configuration_service.php';
require_once __DIR__ . '/../../../presets/services/connection_service.php';
/** Select one central switch deterministically; shape alone does not imply device role. */
function icct_nms_topology_core_id($devices)
{
    foreach ($devices as $device) {
        if (
            preg_match(
                '/core.*(?:switch|sw)|(?:switch|sw).*core/i',
                $device['description'] ?? ($device['name'] ?? ''),
            )
        ) {
            return (int) $device['id'];
        }
    }
    foreach ($devices as $device) {
        if (
            preg_match('/core.*(?:switch|sw)|(?:switch|sw).*core/i', $device['device_type'] ?? '')
        ) {
            return (int) $device['id'];
        }
    }
    foreach ($devices as $device) {
        if (
            preg_match(
                '/switch|\bsw\b/i',
                ($device['device_type'] ?? '') .
                    ' ' .
                    ($device['description'] ?? ($device['name'] ?? '')),
            )
        ) {
            return (int) $device['id'];
        }
    }
    return 0;
}
/** Visual positions are independent of rack units and geographic coordinates. */
function icct_nms_topology_layout()
{
    $raw = (string) db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
        ['topology_layout'],
    );
    return $raw ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : [];
}
/** Canonical endpoint pairs merge reciprocal reports, preserving distinct physical ports. */
function icct_nms_topology_link_key($link)
{
    $endpoints = [
        [(int) $link['source'], trim((string) $link['source_port'])],
        [(int) $link['target'], trim((string) $link['target_port'])],
    ];
    usort($endpoints, static fn($a, $b) => $a[0] <=> $b[0]);
    return json_encode($endpoints, JSON_THROW_ON_ERROR);
}
/** Give each physical port pair a stable ID and direction for refresh/tooltips. */
function icct_nms_topology_store_link(&$links, $link)
{
    if ((int) $link['source'] > (int) $link['target']) {
        [$link['source'], $link['target']] = [$link['target'], $link['source']];
        [$link['source_port'], $link['target_port']] = [$link['target_port'], $link['source_port']];
        [$link['source_ifindex'], $link['target_ifindex']] = [
            $link['target_ifindex'] ?? 0,
            $link['source_ifindex'] ?? 0,
        ];
        [$link['source_identity'], $link['target_identity']] = [
            $link['target_identity'] ?? '', $link['source_identity'] ?? '',
        ];
        [$link['source_manual'], $link['target_manual']] = [
            $link['target_manual'] ?? false, $link['source_manual'] ?? false,
        ];
        $prefix = explode(' · ', $link['label'], 2)[0];
        $link['label'] =
            $prefix . ' · ' . ($link['source_port'] ?: '?') . ' / ' . ($link['target_port'] ?: '?');
    }
    $key = icct_nms_topology_link_key($link);
    $link['id'] = hash('sha256', $key);
    $links[$key] = $link;
}
// Match only unique IPs from the permitted, filtered inventory. Names and learned MACs
// cannot establish routing relationships. Keep direction and interface for each path.
function icct_nms_topology_routes(array $devices, array $reports): array
{
    $addresses = [];
    $names = [];
    foreach ($devices as $device) {
        $names[$device['id']] = $device['name'];
        if (filter_var($device['address'], FILTER_VALIDATE_IP)) {
            $addresses[inet_ntop(inet_pton($device['address']))][] = (int) $device['id'];
        }
    }
    $links = [];
    foreach ($reports as $id=>$report) {
        if (!isset($names[$id])) continue;
        foreach ($report['rows'] as $row) {
            if (empty($row['present'])) continue;
            $targets = $addresses[$row['ip']] ?? [];
            if (count($targets) !== 1 || $targets[0] === (int) $id) continue;
            $target = $targets[0];
            $key = json_encode([$id, $target, $row['ip'], $row['local_port']], JSON_THROW_ON_ERROR);
            $links[$key] = [
                'source'=>(int) $id, 'target'=>$target, 'protocol'=>'routes',
                'label'=>'Layer 3 · ' . $names[$id] . ' → ' . $names[$target],
                'id'=>hash('sha256', json_encode(['routes', $id, $target, $row['ip'], $row['local_port']], JSON_THROW_ON_ERROR)),
                'source_ifindex'=>(int) ($row['local_ifindex'] ?? 0),
                'source_port'=>$row['local_port'], 'gateway'=>$row['ip'],
                'observed'=>icct_nms_display_time($report['observed']),
            ];
        }
    }
    return array_values($links);
}

function icct_nms_topology_data($mapData)
{
    $devices = $mapData['unlocated'];
    foreach ($mapData['sites'] as $site) {
        $devices = array_merge($devices, $site['devices']);
    }
    $inventory = [];
    foreach (icct_nms_inventory() as $host) {
        $inventory[(int) $host['id']] = $host;
    }
    foreach ($devices as &$device) {
        $device = array_replace($device, icct_nms_dashboard_alarm_data($device['id']));
        $device['fault_count'] = array_sum($device['fault_counts']);
    }
    unset($device);
    $types = icct_nms_device_types();
    $index = [];
    $snapshots = [];
    $routeReports = [];
    require_once __DIR__.'/../../../installation/services/ssh_interfaces.php';
    $sshHosts = function_exists('icct_backend_ssh_enabled') && icct_backend_ssh_enabled() &&
        db_fetch_cell("SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key='ssh_schema_version'") === '1' ? array_fill_keys(array_column(db_fetch_assoc(
        'SELECT host_id FROM plugin_icct_nms_ssh_devices WHERE monitoring=1') ?: [], 'host_id'), true) : [];
    $discoveryHosts = array_column(icct_backend_nd_hosts(), null, 'id');
    $addIdentity = static function ($value, $id) use (&$index) {
        if (is_string($value) && trim($value) !== '') {
            $index[strtolower(trim($value))][] = $id;
        }
    };
    foreach ($devices as &$device) {
        $host = $inventory[$device['id']];
        $device['summary'] = [
            'System Uptime (DD:HH:MM:SS)' => icct_nms_uptime($host['snmp_sysUpTimeInstance'] ?? 0),
            'Device Type/Model' => $host['device_type'] ?? '',
            'Polling Interval (Sec)' =>
                $host['polling_interval'] ?? read_config_option('poller_interval'),
            'Serial Number' => $device['serial'] ?? '',
            'Rack Placement' => empty($host['rack_name'])
                ? ''
                : (isset($host['start_unit'])
                    ? 'U' .
                        $host['start_unit'] .
                        '–U' .
                        ((int) $host['start_unit'] + (int) $host['unit_height'] - 1) .
                        ' (' .
                        $host['rack_name'] .
                        ')'
                    : $host['rack_name'] . ' (Peripheral)'),
        ];
        $device['netflow'] = icct_nms_netflow_topology($device['id']);
        $device['diagnostics'] = is_realm_allowed(3)
            ? icct_backend_diag_selected_labels($device['id'])
            : [];
        $device['discovery'] = icct_nms_device_discovery_summary(
            $device['id'],
            $discoveryHosts[$device['id']] ?? null,
        );
        $device['short_name'] =
            trim((string) ($host['short_name'] ?? '')) ?:
            icct_backend_short_name_generate(
                $device['name'],
                $host['device_type'] ?? '',
                (int) $device['id'],
            );
        $device['network_asset'] = icct_nms_type_icon_asset('device');
        $device['image_asset'] = '';
        foreach ($types as $type) {
            if (
                (int) $type['category_id'] === (int) ($host['category_id'] ?? 0) &&
                $type['name'] === ($host['device_type'] ?? '')
            ) {
                $device['network_asset'] = icct_nms_type_asset($type, 'network');
                $device['image_asset'] = icct_nms_type_asset($type, 'image');
                break;
            }
        }
        foreach ([$device['name'], $device['address'], $host['snmp_sysName'] ?? ''] as $value) {
            $addIdentity($value, $device['id']);
        }
        // Use only fresh, permitted observations. Native reports below take precedence per method.
        $id = (int)$device['id'];
        $ssh = [];
        if (isset($sshHosts[$id])) {
            try {
                $ssh = icct_nms_ssh_interface_snapshot($id);
            } catch (Throwable $error) {
                cacti_log('SSH topology snapshot unavailable for host '.$id, false, 'ICCT NMS');
            }
        }
        if (!empty($ssh['topology'])) {
            $observed = date('Y-m-d H:i:s', $ssh['time']);
            if (!empty($ssh['topology']['routes'])) {
                $routeReports[$id] = ['rows'=>$ssh['topology']['routes'], 'observed'=>$observed];
            }
            if (!empty($ssh['topology']['lldp'])) {
                $snapshots[$id]['lldp'] = ['protocol'=>'lldp', 'collected'=>$observed,
                    'data'=>['neighbors'=>$ssh['topology']['lldp']]];
            }
        }
        $rows = db_fetch_assoc_prepared(
            'SELECT data_json,protocol,status,succeeded_at,config_hash FROM ' .
                'plugin_icct_nms_discovery_snapshots WHERE host_id=? AND protocol IN (\'cdp\',\'lldp\',\'routes\')',
            [$device['id']],
        );
        foreach ($rows as $row) {
            if (!icct_nms_discovery_observed($row, $discoveryHosts[$device['id']] ?? null)) {
                continue;
            }
            $payload = json_decode($row['data_json'], true) ?? [];
            if ($row['protocol'] === 'routes') {
                $routeReports[$device['id']] = ['rows'=>$payload['neighbors'] ?? [], 'observed'=>$row['succeeded_at']];
                continue;
            }
            // Index each device's own reported identity before resolving any neighbours.
            foreach ([$payload['name'] ?? '', $payload['identity'] ?? ''] as $value) {
                $addIdentity($value, $device['id']);
            }
            $snapshots[$device['id']][$row['protocol']] = ['protocol' => $row['protocol'], 'data' => $payload, 'collected' => $row['succeeded_at']];
        }
    }
    unset($device);
    $links = [];
    foreach ($snapshots as $id => $rows) {
        foreach ($rows as $row) {
            foreach ($row['data']['neighbors'] ?? [] as $neighbor) {
                if (isset($neighbor['present']) && !$neighbor['present']) {
                    continue;
                }
                // A unique chassis/device identity is stronger evidence than a shared IP address.
                $candidates = array_values(
                    array_unique(
                        array_diff($index[strtolower(trim($neighbor['peer_key'] ?? ''))] ?? [], [
                            $id,
                        ]),
                    ),
                );
                if (count($candidates) > 1) {
                    continue;
                }
                if (!$candidates) {
                    $candidates = [];
                    foreach (
                        array_merge(
                            [$neighbor['peer_label'] ?? '', $neighbor['remote_name'] ?? ''],
                            icct_nms_management_addresses($neighbor['management_addresses'] ?? []),
                        )
                        as $value
                    ) {
                        if (is_string($value)) {
                            $candidates = array_merge(
                                $candidates,
                                $index[strtolower(trim($value))] ?? [],
                            );
                        }
                    }
                    $candidates = array_values(array_unique(array_diff($candidates, [$id])));
                }
                if (count($candidates) !== 1) {
                    continue;
                }
                $link = [
                    'source' => $id,
                    'target' => $candidates[0],
                    'protocol' => $row['protocol'],
                    'source_port' => $neighbor['local_port'] ?? '',
                    'source_ifindex' => $neighbor['local_ifindex'] ?? 0,
                    'target_port' => $neighbor['remote_port'] ?? '',
                    'label' =>
                        strtoupper($row['protocol']) .
                        ' · ' .
                        ($neighbor['local_port'] ?? '?') .
                        ' / ' .
                        ($neighbor['remote_port'] ?? '?') .
                        ' · Last observed ' . icct_nms_display_time($row['collected']),
                ];
                icct_nms_topology_store_link($links, $link);
            }
        }
    }
    $profiles = icct_nms_connections();
    $allowed = array_column($devices, null, 'id');
    foreach (icct_nms_manual_links() as $link) {
        if (!isset($allowed[$link['source']], $allowed[$link['target']])) {
            continue;
        }
        // Keep the rest of the canvas available if a legacy reference is orphaned.
        $profile = $profiles[$link['profile']] ?? [
            'name' => 'Missing preset', 'color' => '#64748b',
        ];
        $link = [
            'source' => $link['source'],
            'target' => $link['target'],
            'protocol' => 'manual',
            'source_port' => $link['source_port'],
            'target_port' => $link['target_port'],
            'source_ifindex' => (int) ($link['source_ifindex'] ?? 0),
            'target_ifindex' => (int) ($link['target_ifindex'] ?? 0),
            'source_identity' => $link['source_identity'] ?? '',
            'target_identity' => $link['target_identity'] ?? '',
            'source_manual' => !empty($link['source_manual']),
            'target_manual' => !empty($link['target_manual']),
            'color' => $profile['color'],
            'dash' => icct_nms_connection_styles()[$profile['line_style'] ?? ''] ?? '',
            'symbol' => $profile['symbol'] ?? 'none',
            'label' =>
                $profile['name'] .
                ' · ' .
                ($link['source_port'] ?: '?') .
                ' / ' .
                ($link['target_port'] ?: '?'),
        ];
        // A manual description replaces only this exact port pair, never another cable.
        icct_nms_topology_store_link($links, $link);
    }
    $cache = [];
    foreach ($links as &$edge) {
        $edge['status'] = icct_nms_link_health(icct_nms_link_endpoints($edge, $cache, $discoveryHosts, $allowed));
    }
    unset($edge);
    $layout = icct_nms_topology_layout();
    return [
        'core_id' => icct_nms_topology_core_id(array_values($inventory)),
        'devices' => $devices,
        'links' => array_values($links),
        'routed_links' => icct_nms_topology_routes($devices, $routeReports),
        'layout' => $layout,
        'revision' => hash('sha256', json_encode($layout)),
        'management' => is_realm_allowed(3),
    ];
}
function icct_nms_topology_save($positions, $revision)
{
    icct_backend_require_management(3);
    if (!is_array($positions) || count($positions) > 5000) {
        throw new InvalidArgumentException('Invalid topology layout.');
    }
    $clean = [];
    foreach ($positions as $id => $point) {
        $id = icct_backend_topology_integer($id, 1, 2147483647, 'Device ID');
        icct_backend_require_device_access($id);
        if (!is_array($point) || count($point) !== 2) {
            throw new InvalidArgumentException('Invalid device position.');
        }
        foreach ($point as $v) {
            if (!is_numeric($v) || !is_finite((float) $v) || $v < 0 || $v > 1) {
                throw new InvalidArgumentException('Position must be inside the topology canvas.');
            }
        }
        $clean[$id] = array_map('floatval', array_values($point));
    }
    $lock = 'icct_topology_layout';
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) {
        throw new RuntimeException('Layout is busy. Retry shortly.');
    }
    try {
        $layout = icct_nms_topology_layout();
        if (!hash_equals(hash('sha256', json_encode($layout)), (string) $revision)) {
            throw new InvalidArgumentException(
                'Layout changed in another page. Reload before saving.',
            );
        }
        foreach ($clean as $id => $point) {
            $layout[$id] = $point;
        }
        $coreId = icct_nms_topology_core_id(icct_nms_inventory());
        if ($coreId) {
            $layout[$coreId] = [0.5, 0.5];
        }
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['topology_layout', json_encode($layout, JSON_THROW_ON_ERROR)],
        );
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
