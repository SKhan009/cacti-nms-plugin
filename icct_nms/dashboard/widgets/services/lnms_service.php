<?php

require_once __DIR__ . '/../../../shared/services/polling_cadence.php';

require_once __DIR__ . '/../../location/services/location_service.php';
require_once __DIR__ . '/../../map/services/map_service.php';
/** LNMS map/radar nodes come only from Cacti's configured pollers. No subnet scans or IP geolocation. */
function icct_nms_lnms_site_assignments()
{
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [
        'lnms_poller_sites',
    ]);
    $value = $raw ? json_decode($raw, true, 32, JSON_THROW_ON_ERROR) : [];
    if (!is_array($value)) {
        return [];
    }
    // Extension references must not outlive their native Cacti records.
    $pollers = array_fill_keys(array_column(db_fetch_assoc('SELECT id FROM poller'), 'id'), true);
    $sites = array_fill_keys(array_column(db_fetch_assoc('SELECT id FROM sites'), 'id'), true);
    $valid = [];
    foreach ($value as $poller => $site) {
        if (
            is_scalar($site) &&
            ctype_digit((string) $site) &&
            isset($pollers[$poller], $sites[(int) $site])
        ) {
            $valid[(int) $poller] = (int) $site;
        }
    }
    return $valid;
}
/** Optional positions distinguish collectors within the same native Cacti site. */
function icct_nms_lnms_location_overrides()
{
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['lnms_poller_coordinates']);
    $saved = $raw ? json_decode($raw, true, 32, JSON_THROW_ON_ERROR) : [];
    $positions = [];
    foreach (is_array($saved) ? $saved : [] as $id => $point) {
        if (!is_array($point) || count($point) !== 2) continue;
        $valid = icct_nms_map_coordinates($point[0] ?? null, $point[1] ?? null);
        if ($valid) $positions[(int)$id] = $valid;
    }
    return $positions;
}
function icct_nms_lnms_save_sites($input)
{
    icct_backend_require_management(3);
    $values = $input['poller_sites'] ?? [];
    if (!is_array($values) || count($values) > 1000) {
        throw new InvalidArgumentException('Select a site for each configured LNMS poller.');
    }
    $pollers = array_column(db_fetch_assoc('SELECT id FROM poller'), 'id');
    $sites = array_column(db_fetch_assoc('SELECT id FROM sites'), 'id');
    $clean = [];
    foreach ($values as $id => $site) {
        if (
            !ctype_digit((string) $id) ||
            !in_array((int) $id, array_map('intval', $pollers), true) ||
            !is_scalar($site) ||
            !ctype_digit((string) $site)
        ) {
            throw new InvalidArgumentException('Select a configured poller and saved site.');
        }
        $site = (int) $site;
        if ($site && !in_array($site, array_map('intval', $sites), true)) {
            throw new InvalidArgumentException('Select an existing Cacti site.');
        }
        if ($site) {
            $clean[(int) $id] = $site;
        }
    }
    $positions = null;
    if (array_key_exists('poller_coordinates', $input)) {
        if (!is_array($input['poller_coordinates']) || count($input['poller_coordinates'])>1000) {
            throw new InvalidArgumentException('Enter valid collector coordinates.');
        }
        $positions = [];
        foreach ($input['poller_coordinates'] as $id => $point) {
            if (!ctype_digit((string)$id) || !in_array((int)$id,array_map('intval',$pollers),true) || !is_array($point)) {
                throw new InvalidArgumentException('Choose a configured collector.');
            }
            $lat=$point['latitude'] ?? ''; $lon=$point['longitude'] ?? '';
            if (!is_scalar($lat) || !is_scalar($lon)) throw new InvalidArgumentException('Enter numeric collector coordinates.');
            if (trim((string)$lat)==='' && trim((string)$lon)==='') continue;
            $valid=icct_nms_map_coordinates($lat,$lon);
            if (!$valid || empty($clean[(int)$id])) throw new InvalidArgumentException('Select a site and enter both valid latitude and longitude for each collector position.');
            $positions[(int)$id]=$valid;
        }
    }
    db_execute('START TRANSACTION');
    try {
    icct_backend_category_execute(
        'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
            'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
        ['lnms_poller_sites', json_encode($clean, JSON_THROW_ON_ERROR)],
    );
    if ($positions !== null) icct_backend_category_execute(
        'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
        ['lnms_poller_coordinates', json_encode($positions, JSON_THROW_ON_ERROR)]
    );
    db_execute('COMMIT');
    } catch (Throwable $e) { db_execute('ROLLBACK'); throw $e; }
    return 'LNMS poller locations saved.';
}
function icct_nms_lnms_poller_status($row, $interval, $now)
{
    if (trim((string) ($row['disabled'] ?? '')) !== '') {
        return 'Disabled';
    }
    $seen = strtotime((string) ($row['last_update'] ?? ''));
    if (!$seen || $seen <= 0 || $seen > $now + 60) {
        return 'Unknown';
    }
    return $now - $seen <= ($interval * 3) ? 'Online' : 'Offline';
}
/** Keep native zoom zero; null or invalid stored values have no override. */
function icct_nms_lnms_site_zoom($value)
{
    return is_scalar($value) && ctype_digit((string) $value) && (int) $value <= 23
        ? (int) $value
        : null;
}
function icct_nms_lnms_data($physicalLinks = [], $siteFilter = 0, $pollerFilter = 0)
{
    global $config;
    $local = (int) ($config['poller_id'] ?? 1);
    $assignments = icct_nms_lnms_site_assignments();
    $positions = icct_nms_lnms_location_overrides();
    $sites = array_column(
        db_fetch_assoc('SELECT id,name,latitude,longitude,zoom FROM sites'),
        null,
        'id',
    );
    $hosts = icct_nms_inventory();
    $gnss = icct_nms_gnss_readings();
    $nodes = [];
    $counts = ['total' => 0, 'online' => 0, 'offline' => 0, 'disabled' => 0, 'other' => 0];
    $interval = icct_nms_poller_seconds();
    $now = time();
    foreach (
        db_fetch_assoc('SELECT id,name,hostname,disabled,last_update FROM poller ORDER BY id')
        as $poller
    ) {
        $id = (int) $poller['id'];
        if ($pollerFilter && $id !== (int) $pollerFilter) {
            continue;
        }
        $isLocal = $id === $local;
        $siteId = (int) ($assignments[$id] ?? 0);
        $locationSource = $siteId ? 'Assigned' : 'Unassigned';
        // A unique literal endpoint match may supply a native site. Shared agent addresses stay ambiguous.
        if (!$siteId) {
            $matches = array_values(
                array_filter(
                    $hosts,
                    static fn($host) => strcasecmp(
                        trim((string) ($host['hostname'] ?? '')),
                        trim((string) $poller['hostname']),
                    ) === 0,
                ),
            );
            if (count($matches) === 1) {
                $siteId = (int) $matches[0]['site_id'];
                $locationSource = 'Device site';
            }
        }
        if ($siteFilter && $siteId !== (int) $siteFilter) {
            continue;
        }
        $site = $sites[$siteId] ?? null;
        $coordinates = $site
            ? icct_nms_map_coordinates($site['latitude'], $site['longitude'])
            : null;
        if ($site && isset($positions[$id])) {
            $coordinates = $positions[$id];
            $locationSource = 'Collector position';
        }
        $fix = $gnss[$id] ?? null;
        if ($fix) {
            $coordinates = $fix['coordinates'];
            $locationSource = 'GNSS · ' . $fix['status'];
        }
        $status = icct_nms_lnms_poller_status($poller, $interval, $now);
        $endpoint = trim((string) $poller['hostname']);
        $resolved = $isLocal && filter_var($_SERVER['SERVER_ADDR'] ?? '', FILTER_VALIDATE_IP)
            ? $_SERVER['SERVER_ADDR']
            : (filter_var($endpoint, FILTER_VALIDATE_IP) ? $endpoint : gethostbyname($endpoint));
        $node = [
            'id' => $id,
            'name' => trim((string) $poller['hostname']) ?: ($poller['name'] ?: 'Poller ' . $id),
            'display_name' => trim((string) $poller['name']) ?: $endpoint,
            'ip_address' => filter_var($resolved, FILTER_VALIDATE_IP) ? $resolved : null,
            'address' => $poller['hostname'],
            'status' => $status,
            'local' => $isLocal,
            'lnms_path' => $isLocal
                ? (string) ($config['url_path'] ?? '/') . 'plugins/icct_nms/'
                : null,
            'site_id' => $site ? (int) $site['id'] : null,
            'site_name' => $site['name'] ?? 'Unassigned',
            'coordinates' => $coordinates,
            'zoom' => icct_nms_lnms_site_zoom($site['zoom'] ?? null),
            'location_source' => $fix ? $locationSource : ($site ? $locationSource : 'Unassigned'),
            'location_status' =>
                $fix['status'] ?? ($coordinates ? 'Site coordinates' : 'Unassigned'),
            'last_fix' => $fix['last_fix'] ?? null,
            'last_seen' => $poller['last_update'],
            'collector_url' => is_realm_allowed(3)
                ? (string) ($config['url_path'] ?? '/') . 'pollers.php?action=edit&id=' . $id
                : null,
        ];
        $deviceCounts = [
            'total' => 0,
            'online' => 0,
            'offline' => 0,
            'disabled' => 0,
            'other' => 0,
        ];
        $alarmCounts = array_fill_keys(['Critical', 'Major', 'Minor', 'Warning', 'Information'], 0);
        foreach ($hosts as $host) {
            if (
                (int) $host['poller_id'] !== $id ||
                ($siteFilter && (int) $host['site_id'] !== (int) $siteFilter)
            ) {
                continue;
            }
            $deviceCounts['total']++;
            $key =
                ['Up' => 'online', 'Down' => 'offline', 'Disabled' => 'disabled'][
                    $host['status_label']
                ] ?? 'other';
            $deviceCounts[$key]++;
            foreach (
                icct_nms_dashboard_alarm_data($host['id'])['fault_counts']
                as $level => $count
            ) {
                $alarmCounts[$level] += $count;
            }
        }
        $node['device_counts'] = $deviceCounts;
        $node['alarm_counts'] = $alarmCounts;
        $node['topology_url'] =
            'dashboard/controllers/topology.php?view=topology&poller_id=' .
            $id .
            ($siteFilter ? '&site_id=' . (int) $siteFilter : '');
        $nodes[] = $node;
        $counts['total']++;
        $counts[
            $status === 'Online'
                ? 'online'
                : ($status === 'Offline'
                    ? 'offline'
                    : ($status === 'Disabled'
                        ? 'disabled'
                        : 'other'))
        ]++;
    }
    $links = icct_nms_lnms_links($nodes, $hosts, $physicalLinks);
    // Report physical link availability separately from collector reachability.
    $states = [];
    foreach ($links as $edge) {
        if ($edge['protocol'] === 'cacti') continue;
        foreach (['source','target'] as $end) $states[$edge[$end]][] = $edge['status'];
    }
    foreach ($nodes as &$node) {
        $node['link_status'] = icct_nms_lnms_availability($states[$node['id']] ?? []);
    }
    unset($node);
    $center = null;
    foreach ($nodes as $node) {
        if ($node['local']) {
            $center = $node;
            break;
        }
    }
    return [
        'site_view' => isset($sites[$siteFilter])
            ? [
                'coordinates' => icct_nms_map_coordinates(
                    $sites[$siteFilter]['latitude'],
                    $sites[$siteFilter]['longitude'],
                ),
                'zoom' => icct_nms_lnms_site_zoom($sites[$siteFilter]['zoom'] ?? null),
            ]
            : null,
        'nodes' => $nodes,
        'center' => $center,
        'counts' => $counts,
        'links' => $links,
        'updated' => date(DATE_ATOM),
    ];
}

/** Native collector communication and independently observed physical device links. */
function icct_nms_lnms_links($nodes, $hosts, $physicalLinks)
{
    $pollers = array_column($nodes, null, 'id');
    $devices = array_column($hosts, null, 'id');
    $out = [];
    // Cacti remote collectors synchronize with poller 1 even with no assigned devices.
    // Label this logical relationship explicitly; it is not a discovered physical cable.
    if (isset($pollers[1])) {
        foreach ($pollers as $id => $poller) {
            if ((int)$id === 1) continue;
            $states = [$pollers[1]['status'], $poller['status']];
            $status = in_array('Disabled', $states, true) ? 'Disabled'
                : (in_array('Offline', $states, true) ? 'Down'
                : ($states === ['Online', 'Online'] ? 'Up' : 'Unknown'));
            $out[] = ['source'=>1, 'target'=>(int)$id, 'label'=>'Cacti collector connection',
                'status'=>$status, 'protocol'=>'cacti'];
        }
    }
    foreach ($physicalLinks as $link) {
        $a = $devices[$link['source']] ?? null;
        $b = $devices[$link['target']] ?? null;
        if (!$a || !$b) {
            continue;
        }
        $source = (int) $a['poller_id'];
        $target = (int) $b['poller_id'];
        if ($source === $target || !isset($pollers[$source], $pollers[$target])) {
            continue;
        }
        $status = $link['status'] ?? 'Unknown';
        $out[] = [
            'source' => $source,
            'target' => $target,
            'source_device' => (int) $a['id'],
            'target_device' => (int) $b['id'],
            'label' => $link['label'] ?? 'Configured connection',
            'status' => $status,
            'protocol' => $link['protocol'] ?? 'manual',
            'color' => $link['color'] ?? null,
            'dash' => $link['dash'] ?? null,
        ];
    }
    return $out;
}

function icct_nms_lnms_availability(array $states): ?string
{
    if (!$states) return null;
    if (count(array_unique($states)) === 1) return reset($states);
    if (in_array('Down', $states, true)) return 'Degraded';
    return 'Unknown';
}
