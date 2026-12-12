<?php

require_once __DIR__ . '/../../../shared/services/polling_cadence.php';

require_once __DIR__ . '/../../../shared/services/native_rrd.php';

/** Geographic topology uses native Cacti sites and this plugin's permitted inventory. */
function icct_nms_map_coordinates($latitude, $longitude)
{
    if (!is_numeric($latitude) || !is_numeric($longitude)) {
        return null;
    }
    $lat = (float) $latitude;
    $lon = (float) $longitude;
    if (
        !is_finite($lat) ||
        !is_finite($lon) ||
        abs($lat) > 90 ||
        abs($lon) > 180 ||
        ($lat == 0 && $lon == 0)
    ) {
        return null;
    }
    return [$lat, $lon];
}
function icct_nms_map_metrics($readings)
{
    $cpu = $readings['cpu_percent'] ?? ($readings['5min_cpu'] ?? null);
    if ($cpu === null && isset($readings['ssCpuIdle'])) {
        $cpu = 100 - (float) $readings['ssCpuIdle'];
    }
    $memory = $readings['memory_percent'] ?? null;
    if (
        $memory === null &&
        isset($readings['mem_total'], $readings['mem_free']) &&
        $readings['mem_total'] > 0
    ) {
        $memory = 100 * (1 - $readings['mem_free'] / $readings['mem_total']);
    }
    $out = ['cpu' => $cpu, 'memory' => $memory, 'packet_loss' => null];
    foreach ($out as $key => $value) {
        $out[$key] =
            is_numeric($value) && $value >= 0 && $value <= 100 ? round((float) $value, 2) : null;
    }
    return $out;
}
/** Read only fresh AVERAGE values from graph data sources accessible to this account. */
function icct_nms_map_readings($id)
{
    global $config;
    $graphs = icct_nms_device_graphs($id);
    if (!$graphs) {
        return [];
    }
    $ids = implode(',', array_map('intval', array_column($graphs, 'local_graph_id')));
    $sources = db_fetch_assoc_prepared(
        "SELECT DISTINCT dtr.local_data_id,dtr.data_source_name,gtg.title_cache,gtg.vertical_label FROM graph_local gl JOIN graph_templates_graph gtg ON gtg.local_graph_id=gl.id JOIN graph_templates_item gti ON gti.local_graph_id=gl.id JOIN data_template_rrd dtr ON dtr.id=gti.task_item_id WHERE gl.host_id=? AND gl.id IN ($ids)",
        [$id],
    );
    if (!$sources) {
        return [];
    }
    require_once $config['base_path'] . '/lib/rrd.php';
    $now = time();
    $baseInterval = icct_nms_poller_seconds();
    $cache = [];
    $values = [];
    foreach ($sources as $source) {
        $metric = $source['data_source_name'];
        $known = [
            'cpu_percent',
            '5min_cpu',
            'ssCpuIdle',
            'memory_percent',
            'mem_total',
            'mem_free',
        ];
        if (!in_array($metric, $known, true)) {
            $units = strtolower(trim($source['vertical_label'] ?? ''));
            $title = strtolower($source['title_cache'] ?? '');
            if (!in_array($units, ['%', 'percent', 'percentage'], true)) {
                continue;
            }
            if (
                preg_match('/cpu|processor/', $title) &&
                preg_match('/usage|utilization|used/', $metric)
            ) {
                $metric = 'cpu_percent';
            } elseif (
                preg_match('/memory|ram/', $title) &&
                preg_match('/usage|utilization|used/', $metric)
            ) {
                $metric = 'memory_percent';
            } else {
                continue;
            }
        }
        try {
            $key = (int) $source['local_data_id'];
                $interval = icct_nms_rrd_cadence($key, $baseInterval);
            if (!isset($cache[$key])) {
                $cache[$key] = icct_nms_rrd_fetch(
                    $key,
                    $now - 3 * $interval,
                    $now,
                    $interval,
                    true,
                    null,
                    'AVERAGE',
                );
            }
            $fetch = $cache[$key];
            $column = array_search(
                $source['data_source_name'],
                $fetch['data_source_names'] ?? [],
                true,
            );
            $points = $column === false ? [] : $fetch['values'][$column] ?? [];
            krsort($points, SORT_NUMERIC);
            foreach ($points as $stamp => $point) {
                if ((int) $stamp > $now) {
                    continue;
                }
                if (
                    $now - (int) $stamp <= 2 * $interval &&
                    is_numeric($point) &&
                    is_finite((float) $point)
                ) {
                    $values[$metric] = (float) $point;
                }
                break; // Never replace a missing latest reading with an older good sample.
            }
        } catch (Throwable $failure) {
            /* Missing RRDs remain unknown. */
        }
    }
    return $values;
}
/** Diagnostic results stay private to their requesting account; expose measured fields only. */
function icct_nms_map_measurement($host)
{
    $empty = [
        'state' => 'Not measured',
        'packet_loss' => null,
        'latency_ms' => null,
        'method' => null,
        'target' => null,
        'collector_id' => null,
        'collected_at' => null,
    ];
    if (($host['disabled'] ?? '') !== '') {
        return $empty;
    }
    $job = db_fetch_row_prepared(
        'SELECT * FROM plugin_icct_nms_diagnostic_jobs WHERE host_id=? AND user_id=? AND ' .
            'tool=\'ping\' AND status IN (\'complete\',\'failed\') ORDER BY id DESC LIMIT 1',
        [(int) $host['id'], icct_backend_current_user_id()],
    );
    if (!$job) {
        return $empty;
    }
    try {
        $row = icct_backend_diag_assignment((int) $host['id'], 'ping');
    } catch (Throwable $error) {
        return $empty;
    }
    if (
        !hash_equals($job['config_hash'], icct_backend_diag_signature($row)) ||
        (int) $job['poller_id'] !== (int) $host['poller_id']
    ) {
        return $empty;
    }
    $result = json_decode($job['result_json'], true);
    if (
        !is_array($result) ||
        !empty($result['truncated']) ||
        !empty($result['timed_out']) ||
        ($result['target'] ?? '') !== $host['hostname']
    ) {
        return $empty;
    }
    $age = time() - strtotime($job['finished_at'] ?? '');
    if ($age < 0 || $age > 900) {
        return $empty;
    }
    $output = $result['output'] ?? '';
    if (
        !preg_match(
            '/(\d+) packets transmitted,\s*(\d+) (?:packets )?received.*?([0-9.]+)% packet loss/s',
            $output,
            $loss,
        ) ||
        (int) $loss[1] < 1 ||
        (int) $loss[2] > (int) $loss[1] ||
        (float) $loss[3] > 100
    ) {
        return $empty;
    }
    $latency = null;
    if (preg_match('/(?:rtt|round-trip)[^=]*=\s*[0-9.]+\/([0-9.]+)\/[0-9.]+/', $output, $rtt)) {
        $latency = (float) $rtt[1];
    }
    return [
        'state' => 'Current',
        'packet_loss' => round(100 * (1 - (int) $loss[2] / (int) $loss[1]), 2),
        'latency_ms' => $latency,
        'method' => 'ping',
        'target' => $host['hostname'],
        'collector_id' => (int) $job['poller_id'],
        'collected_at' => $job['finished_at'],
    ];
}
/** Shared active journal projection for every dashboard view. */
function icct_nms_dashboard_alarm_data($id)
{
    static $byHost = null;
    if ($byHost === null) {
        $byHost = [];
        foreach (icct_nms_alarm_rows() as $alarm) {
            if ($alarm['state'] === 'Active') {
                $byHost[(int) $alarm['host_id']][] = $alarm;
            }
        }
    }
    $counts = array_fill_keys(['Critical', 'Major', 'Minor', 'Warning', 'Information'], 0);
    $alarms = [];
    $highest = null;
    $latestTrap = null;
    foreach ($byHost[(int) $id] ?? [] as $row) {
        if (!isset($counts[$row['severity']])) {
            continue;
        }
        $counts[$row['severity']]++;
        // Alarm rows are ordered by most recent first occurrence.
        if ($latestTrap === null && $row['source'] === 'SNMP Traps') {
            $latestTrap = ['name'=>$row['name'], 'severity'=>$row['severity']];
        }
        $alarms[] = [
            'name' => $row['name'],
            'severity' => $row['severity'],
            'source' => $row['source'],
            'time' => (int) $row['occurred_epoch'],
            'event_description' => $row['description'],
            'alarm_key' => $row['alarm_key'],
            'corrective_action' => $row['fix'],
        ];
        if (
            $highest === null ||
            array_search($row['severity'], array_keys($counts), true) <
                array_search($highest['severity'], array_keys($counts), true)
        ) {
            $highest = ['severity' => $row['severity'], 'message' => $row['name']];
        }
    }
    return ['fault_counts' => $counts, 'fault_alarms' => $alarms, 'alarm' => $highest, 'latest_trap' => $latestTrap];
}
function icct_nms_map_data()
{
    $sites = [];
    $unlocated = [];
    $counts = ['total' => 0, 'online' => 0, 'offline' => 0, 'disabled' => 0, 'other' => 0];
    $types = icct_nms_device_types();
    foreach (icct_nms_inventory() as $row) {
        $id = (int) $row['id'];
        $location = db_fetch_row_prepared(
            'SELECT name,address1,city,state,country,latitude,longitude FROM sites WHERE id=?',
            [(int) $row['site_id']],
        );
        $native = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted=''", [$id]);
        $device = [
            'id' => $id,
            'site_id' => (int) $row['site_id'],
            'poller_id' => (int) $row['poller_id'],
            'name' => $row['description'],
            'status' => $row['status_label'],
            'address' => $row['hostname'],
            'system' => $native['snmp_sysDescr'] ?? '',
            'category' => $row['segment'] ?? '',
            'serial' => $row['serial_number'] ?? ($row['manual_serial_number'] ?? ''),
            'shape' => icct_nms_device_shape($row['category_id'], $row['device_type'], $types),
            'image' => '',
            'alarm' => null,
            'response_ms' => null,
        ];
        $portView = icct_backend_ports_view($native ?: $row);
        $device['ports'] = [
            'fresh' => $portView['fresh'],
            'collected' => $portView['collected'],
            'items' => array_map(
                static fn($port) => array_intersect_key(
                    $port,
                    array_flip([
                        'index',
                        'name',
                        'admin',
                        'oper',
                        'status',
                        'speed_bps',
                        'high_speed_mbps',
                        'oper_note',
                        'reported_operstate',
                        'type',
                    ]),
                ),
                $portView['ports'],
            ),
        ];
        $counts['total']++;
        $counts[
            $device['status'] === 'Up'
                ? 'online'
                : ($device['status'] === 'Down'
                    ? 'offline'
                    : ($device['status'] === 'Disabled'
                        ? 'disabled'
                        : 'other'))
        ]++;
        if (
            icct_backend_config_connection_status($id) === null &&
            $device['status'] === 'Up' &&
            icct_backend_parameter_is_fresh($row['last_updated']) &&
            ($native['total_polls'] ?? 0) > 0
        ) {
            $device['response_ms'] = (float) $native['cur_time'];
        }
        if ($device['serial'] === '') {
            $device['serial'] = (string) db_fetch_cell_prepared(
                'SELECT observed_value FROM plugin_icct_nms_device_inventory WHERE host_id=? AND ' .
                    'inventory_key=\'serial_number\' AND status IN (\'ok\',\'changed\') AND ' .
                    'last_success>=DATE_SUB(NOW(),INTERVAL 10 MINUTE)',
                [$id],
            );
        }
        foreach ($types as $type) {
            if (
                (int) $type['category_id'] === (int) $row['category_id'] &&
                $type['name'] === $row['device_type']
            ) {
                $device['image'] = icct_nms_type_asset($type, 'map');
                break;
            }
        }
        $device += icct_nms_map_metrics(icct_nms_map_readings($id));
        $device['diagnostics'] = is_realm_allowed(3) ? icct_backend_diag_selected_labels($id) : [];
        $device['diagnostic_measurement'] = icct_nms_map_measurement($row);
        $device['packet_loss'] = $device['diagnostic_measurement']['packet_loss'];
        $device = array_replace($device, icct_nms_dashboard_alarm_data($id));
        $portStates = [];
        foreach (icct_nms_fault_observations($row) as $fault) {
            if (strpos((string) $fault['rule'], 'port:') === 0) {
                $portStates[substr($fault['rule'], 5)] = $fault['state'];
            }
        }
        foreach ($device['ports']['items'] as &$port) {
            $port['alarm_state'] = $portStates[$port['index']] ?? 'Unmonitored';
        }
        unset($port);
        $point = icct_nms_map_coordinates(
            $location['latitude'] ?? null,
            $location['longitude'] ?? null,
        );
        if (!$point || empty($location['name'])) {
            $device['site'] = $location['name'] ?? 'No site';
            $unlocated[] = $device;
            continue;
        }
        $siteId = (int) $row['site_id'];
        if (!isset($sites[$siteId])) {
            $sites[$siteId] = [
                'id' => $siteId,
                'name' => $location['name'],
                'coordinates' => $point,
                'location' => implode(
                    ', ',
                    array_filter([
                        $location['address1'],
                        $location['city'],
                        $location['state'],
                        $location['country'],
                    ]),
                ),
                'devices' => [],
            ];
        }
        $sites[$siteId]['devices'][] = $device;
    }
    return ['sites' => array_values($sites), 'unlocated' => $unlocated, 'counts' => $counts];
}

/** Build a bounded WMS request; destination and layer come only from administrator configuration. */
function icct_nms_map_wms_parameters($input, $layer)
{
    if (!isset($input['bbox']) || !is_string($input['bbox'])) {
        throw new InvalidArgumentException('Invalid map bounds.');
    }
    $bbox = explode(',', $input['bbox']);
    if (count($bbox) !== 4) {
        throw new InvalidArgumentException('Invalid map bounds.');
    }
    foreach ($bbox as $v) {
        if (!is_numeric($v) || !is_finite((float) $v) || abs((float) $v) > 20037509) {
            throw new InvalidArgumentException('Invalid map bounds.');
        }
    }
    if ((float) $bbox[0] >= (float) $bbox[2] || (float) $bbox[1] >= (float) $bbox[3]) {
        throw new InvalidArgumentException('Invalid map bounds.');
    }
    $size = [];
    foreach (['width', 'height'] as $key) {
        $value = filter_var($input[$key] ?? 256, FILTER_VALIDATE_INT);
        if ($value === false || $value < 1 || $value > 2048) {
            throw new InvalidArgumentException('Invalid map size.');
        }
        $size[$key] = $value;
    }
    return [
        'service' => 'WMS',
        'version' => '1.1.1',
        'request' => 'GetMap',
        'layers' => $layer,
        'styles' => '',
        'srs' => 'EPSG:3857',
        'bbox' => implode(',', $bbox),
        'width' => $size['width'],
        'height' => $size['height'],
        'format' => 'image/png',
        'transparent' => 'false',
        'bgcolor' => '0xe8eef1',
    ];
}

/** Relay raster tiles after Cacti authentication without exposing the GeoServer endpoint. */
function icct_nms_map_tile()
{
    global $config;
    $url = $config['nms_geoserver_wms_url'] ?? '';
    $layer = $config['nms_geoserver_layer'] ?? '';
    try {
        if (
            !$url ||
            !$layer ||
            !preg_match('~^https?://~i', $url) ||
            !function_exists('curl_init')
        ) {
            throw new RuntimeException('GeoServer is not configured.');
        }
        $params = icct_nms_map_wms_parameters($_GET, $layer);
        session_write_close();
        $handle = curl_init(
            $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($params),
        );
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($handle);
        $code = curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($code !== 200 || !is_string($body) || substr($body, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            throw new RuntimeException('GeoServer tile unavailable.');
        }
        header('Content-Type: image/png');
        header('Cache-Control: private, max-age=300');
        print $body;
    } catch (Throwable $error) {
        http_response_code($error instanceof InvalidArgumentException ? 400 : 503);
        header('Content-Type: text/plain');
        print $error instanceof InvalidArgumentException
            ? $error->getMessage()
            : 'GeoServer map unavailable.';
    }
}

/** Aggregate only the devices already permitted by the inventory access checks. */
function icct_nms_map_site_summary($site)
{
    $counts = ['total' => 0, 'online' => 0, 'offline' => 0, 'disabled' => 0, 'other' => 0];
    $alarms = array_fill_keys(['Critical', 'Major', 'Minor', 'Warning', 'Information'], 0);
    foreach ($site['devices'] as $device) {
        $counts['total']++;
        $counts[
            match ($device['status']) {
                'Up' => 'online',
                'Down' => 'offline',
                'Disabled' => 'disabled',
                default => 'other',
            }
        ]++;
        foreach ($alarms as $severity => $count) {
            $alarms[$severity] += (int) ($device['fault_counts'][$severity] ?? 0);
        }
    }
    $state = $counts['offline']
        ? 'Offline'
        : ($counts['online'] === $counts['total'] && $counts['total']
            ? 'Online'
            : ($counts['disabled'] === $counts['total'] && $counts['total']
                ? 'Disabled'
                : 'Other'));
    return [
        'id' => (int) $site['id'],
        'name' => $site['name'],
        'coordinates' => $site['coordinates'],
        'counts' => $counts,
        'fault_counts' => $alarms,
        'status' => $state,
    ];
}
