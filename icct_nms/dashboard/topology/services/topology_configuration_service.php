<?php

/** Manual connections are plugin metadata; discovery remains owned by the collectors. */
require_once __DIR__ .
    '/../../../protocols/shared/services/backend/discovery_management_addresses.php';
require_once __DIR__ . '/../../../inventory/services/backend/identity.php';
require_once __DIR__ . '/topology_link_service.php';
require_once __DIR__ . '/../../../protocols/snmp/services/discovery_version.php';

/** Make each visible, configured device due on its assigned Cacti collector. */
function icct_nms_topology_queue_refresh($byId)
{
    icct_backend_require_management();
    $targets = [];
    foreach (icct_backend_nd_hosts() as $host) {
        $id = (int) $host['id'];
        if (!isset($byId[$id]) || !$host['enabled'] || !$host['collection_enabled']) {
            continue;
        }
        $methods = icct_backend_nd_host_methods($host);
        if ($methods) {
            $targets[$id] = $methods;
        }
    }
    if ($targets) {
        $ids = array_keys($targets);
        $slots = implode(',', array_fill(0, count($ids), '?'));
        icct_backend_category_execute(
            "UPDATE plugin_icct_nms_discovery_devices SET last_attempt=NULL WHERE host_id IN ($slots)",
            $ids,
        );
    }
    return ['targets' => $targets, 'started' => time()];
}

function icct_nms_topology_refresh_progress($batch, $byId)
{
    $targets = array_intersect_key($batch['targets'], $byId);
    $total = count($targets);
    $finished = 0;
    $failed = 0;
    if ($targets) {
        $ids = array_keys($targets);
        $slots = implode(',', array_fill(0, count($ids), '?'));
        $rows = db_fetch_assoc_prepared(
            "SELECT s.host_id,s.protocol,s.status FROM plugin_icct_nms_discovery_snapshots s
             JOIN plugin_icct_nms_discovery_devices d ON d.host_id=s.host_id
             WHERE s.host_id IN ($slots) AND s.attempted_at>=d.last_attempt
             AND s.status IN ('success','failed')",
            $ids,
        );
        $results = [];
        foreach ($rows as $row) {
            $results[$row['host_id']][$row['protocol']] = $row['status'];
        }
        foreach ($targets as $id => $methods) {
            $statuses = array_intersect_key($results[$id] ?? [], array_flip($methods));
            if (count($statuses) === count($methods)) {
                $finished++;
                $failed += (int) in_array('failed', $statuses, true);
            }
        }
    }
    return [$total, $finished, $failed];
}

function icct_nms_manual_links()
{
    $json = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [
        'topology_manual_links',
    ]);
    return $json ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : [];
}
function icct_nms_connection_save($input)
{
    icct_backend_require_management(3);
    $source = icct_backend_topology_integer($input['source'] ?? '', 1, 16777215, 'Source device');
    $target = icct_backend_topology_integer($input['target'] ?? '', 1, 16777215, 'Target device');
    if ($source === $target) {
        throw new InvalidArgumentException('Select two different devices.');
    }
    foreach ([$source, $target] as $id) {
        icct_backend_require_device_access($id);
        if (!db_fetch_cell_prepared("SELECT id FROM host WHERE id=? AND deleted=''", [$id])) {
            throw new InvalidArgumentException('Device no longer exists.');
        }
    }
    $profiles = icct_nms_connections();
    $profile = $input['profile'] ?? '';
    if (!isset($profiles[$profile])) {
        throw new InvalidArgumentException('Select a network connection preset.');
    }
    $ports = [];
    foreach (['source' => $source, 'target' => $target] as $end => $id) {
        $choice = $input[$end . '_ifindex'] ?? '0';
        $manual = $choice === 'manual';
        $index = $manual ? 0 : icct_backend_topology_integer($choice, 0, 2147483647, 'Interface index');
        $ports[$end . '_manual'] = $manual;
        $ports[$end . '_inventory'] = false;
        $ports[$end . '_ifindex'] = $index;
        $ports[$end . '_identity'] = '';
        $ports[$end . '_port'] = '';
        if (!$index) {
            if (!empty($input[$end . '_identity'])) {
                throw new InvalidArgumentException('The saved interface is unavailable. Select it again or explicitly leave it unmapped.');
            }
            if ($manual) {
                $name = $input[$end . '_label'] ?? '';
                if (!is_string($name) || trim($name) === '' || !preg_match('/^[^\p{C}]{1,128}$/uD', $name)) {
                    throw new InvalidArgumentException('Enter a port name of 1–128 printable characters.');
                }
                $ports[$end . '_port'] = trim($name);
            }
            continue;
        }
        $identity = $input[$end . '_identity'] ?? '';
        if (!is_string($identity) || !preg_match('/^[a-f0-9]{64}$/D', $identity)) {
            throw new InvalidArgumentException('Select a discovered interface for each mapped endpoint.');
        }
        $choices = icct_nms_link_interface_choices($id);
        $selected = null;
        foreach ($choices['interfaces'] as $port) {
            if ($port['index'] === $index && hash_equals($port['identity'], $identity)) {
                $selected = $port;
                break;
            }
        }
        if (!$selected) {
            throw new InvalidArgumentException(ucfirst($end) . ' interface collection changed or is unavailable. Select the interface again.');
        }
        $ports[$end . '_port'] = $selected['name'];
        $ports[$end . '_identity'] = $identity;
        $ports[$end . '_inventory'] = !empty($selected['inventory']);
    }
    $lock = 'icct_topology_connections';
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) {
        throw new RuntimeException('Connections are busy. Retry shortly.');
    }
    try {
        if (!isset(icct_nms_connections()[$profile])) {
            throw new InvalidArgumentException('Connection preset changed. Select it again.');
        }
        $links = icct_nms_manual_links();
        $key = $input['link_id'] ?? '';
        if ($key !== '' && !isset($links[$key])) {
            throw new InvalidArgumentException('Connection changed. Reload before saving.');
        }
        if ($key !== '') {
            icct_backend_require_device_access($links[$key]['source']);
            icct_backend_require_device_access($links[$key]['target']);
        }
        foreach ($links as $other => $link) {
            if (
                $other !== $key &&
                (($source === $link['source'] &&
                    $target === $link['target'] &&
                    $ports['source_port'] === $link['source_port'] &&
                    $ports['target_port'] === $link['target_port']) ||
                    ($source === $link['target'] &&
                        $target === $link['source'] &&
                        $ports['source_port'] === $link['target_port'] &&
                        $ports['target_port'] === $link['source_port']))
            ) {
                throw new InvalidArgumentException('This connection already exists.');
            }
        }
        if ($key === '') {
            $key = bin2hex(random_bytes(12));
        }
        if (count($links) >= 5000 && !isset($links[$key])) {
            throw new InvalidArgumentException('Connection limit reached.');
        }
        $links[$key] = ['source' => $source, 'target' => $target, 'profile' => $profile] +
            $ports + [
                'updated_by' => icct_backend_current_user_id(),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['topology_manual_links', json_encode($links, JSON_THROW_ON_ERROR)],
        );
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
function icct_nms_connection_delete($key)
{
    icct_backend_require_management(3);
    $lock = 'icct_topology_connections';
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) {
        throw new RuntimeException('Connections are busy.');
    }
    try {
        $links = icct_nms_manual_links();
        if (!is_string($key) || !isset($links[$key])) {
            throw new InvalidArgumentException('Connection no longer exists.');
        }
        foreach (['source', 'target'] as $end) {
            icct_backend_require_device_access($links[$key][$end]);
        }
        unset($links[$key]);
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['topology_manual_links', json_encode($links, JSON_THROW_ON_ERROR)],
        );
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
function icct_nms_discovery_observed($snapshot, $host)
{
    return $host &&
        !empty($host['enabled']) &&
        !empty($host['collection_enabled']) &&
        in_array($snapshot['status'] ?? '', ['success', 'running', 'failed'], true) &&
        ($snapshot['protocol'] !== 'routes' || ($snapshot['status'] !== 'failed' &&
            time() - strtotime($snapshot['succeeded_at'] ?? '') <= 3 * (int) $host['interval_seconds'])) &&
        in_array($snapshot['protocol'], icct_backend_nd_host_methods($host), true) &&
        hash_equals(icct_backend_nd_hash($host), (string) ($snapshot['config_hash'] ?? '')) &&
        strtotime($snapshot['succeeded_at'] ?? '') > 0;
}
function icct_nms_topology_discovery_rows($devices)
{
    $rows = [];
    $hosts = array_column(icct_backend_nd_hosts(), null, 'id');
    foreach ($devices as $device) {
        $host = $hosts[$device['id']] ?? null;
        if (!$host || empty($host['enabled']) || empty($host['collection_enabled'])) {
            continue;
        }
        foreach (
            db_fetch_assoc_prepared(
                'SELECT protocol,status,succeeded_at,attempted_at,config_hash,data_json,error FROM ' .
                    'plugin_icct_nms_discovery_snapshots WHERE host_id=? AND protocol IN (?,?,?,?)',
                [$device['id'], 'lldp', 'cdp', 'arp', 'fdb'],
            )
            as $snapshot
        ) {
            if (!icct_nms_discovery_observed($snapshot, $host)) {
                continue;
            }
            $data = json_decode($snapshot['data_json'], true) ?? [];
            $items = array_merge($data['neighbors'] ?? [], $data['endpoints'] ?? []);
            foreach ($items as $item) {
                if (isset($item['present']) && !$item['present']) {
                    continue;
                }
                $row = [
                    'reporter_id' => (int) $device['id'],
                    'name' =>
                        trim((string) ($item['remote_name'] ?? '')) ?:
                        ($item['peer_label'] ?? ($item['ip'] ?? ($item['mac'] ?? 'Unknown'))),
                    'address' => implode(
                        ', ',
                        icct_nms_management_addresses(
                            $item['management_addresses'] ??
                                (isset($item['ip']) ? [$item['ip']] : []),
                        ),
                    ),
                    'mac' => $item['mac'] ?? '',
                    'reporter' => $device['description'],
                    'protocol' => strtoupper($snapshot['protocol']),
                    'port' => $item['local_port'] ?? ($item['interface'] ?? ''),
                    'remote_port' => $item['remote_port'] ?? '',
                    'status' => 'Observed',
                    'last_check' => $snapshot['succeeded_at'] ?? '',
                    'detail' => in_array($snapshot['protocol'], ['lldp', 'cdp'])
                        ? 'Neighbour adjacency'
                        : ($snapshot['protocol'] === 'arp'
                            ? 'IP neighbour observation'
                            : 'Learned MAC; direct link unconfirmed'),
                ];
                if ($row['protocol'] === 'FDB') {
                    // Only the learned status identifies a forwarding port.
                    $row['learned_port'] = '';
                    if ((int) ($item['status'] ?? 0) === 3) {
                        $row['learned_port'] = $row['port'];
                        if ($row['learned_port'] === '' && (int) ($item['ifindex'] ?? 0) > 0) {
                            $row['learned_port'] = 'ifIndex ' . (int) $item['ifindex'];
                        } elseif (
                            $row['learned_port'] === '' &&
                            (int) ($item['bridge_port'] ?? 0) > 0
                        ) {
                            $row['learned_port'] = 'Bridge port ' . (int) $item['bridge_port'];
                        }
                    }
                }
                $rows[] = $row;
            }
        }
    }
    return $rows;
}

/** Associate IP observations with all learned ports visible to this user. */
function icct_nms_match_discovery_observations($rows)
{
    $macs = [];
    $ports = [];
    $ipMacs = [];
    foreach ($rows as $index => $row) {
        if (!in_array($row['protocol'], ['ARP', 'FDB'], true)) {
            continue;
        }
        $mac = icct_backend_identity_mac($row['mac']);
        if ($mac === '') {
            continue;
        }
        $macs[$index] = $mac;
        if ($row['protocol'] === 'FDB' && $row['learned_port'] !== '') {
            // BRIDGE-MIB and Q-BRIDGE-MIB can report the same port in one snapshot.
            $ports[$mac][$row['reporter_id']][$row['learned_port']] = $row;
        } elseif ($row['protocol'] === 'ARP' && $row['address'] !== '') {
            $ipMacs[$mac] = true;
        }
    }

    $result = [];
    foreach ($rows as $index => $row) {
        $mac = $macs[$index] ?? '';
        if ($row['protocol'] === 'ARP') {
            if ($row['address'] !== '' && isset($ports[$mac])) {
                $row['fdb_matches'] = array_merge(
                    ...array_map('array_values', array_values($ports[$mac])),
                );
                $row['detail'] = 'Matched by MAC; direct link unconfirmed';
            } else {
                $row['detail'] =
                    $mac === '' || $row['address'] === ''
                        ? 'IP neighbour observation; no usable IP-to-MAC mapping'
                        : 'IP neighbour observation; no matching learned port';
            }
        } elseif ($row['protocol'] === 'FDB') {
            if ($row['learned_port'] !== '' && isset($ipMacs[$mac])) {
                continue;
            }
            $row['detail'] =
                $row['learned_port'] === ''
                    ? 'FDB observation; no learned port available'
                    : 'Learned MAC; no matching IP observation';
        }
        $result[] = $row;
    }
    return $result;
}

/** Use the same selected methods, hashes and freshness rules as topology links. */
function icct_nms_device_discovery_summary($id, $host = null)
{
    if ($host === null) {
        $hosts = array_column(icct_backend_nd_hosts(true), null, 'id');
        $host = $hosts[$id] ?? null;
    }
    if (!$host) {
        return [];
    }
    $active =
        ($host['disabled'] ?? '') === '' &&
        !empty($host['enabled']) &&
        !empty($host['collection_enabled']);
    $selected = icct_backend_nd_host_methods($host);
    $configured = icct_backend_nd_host_methods($host, false);
    $snapshots = array_column(
        db_fetch_assoc_prepared(
            'SELECT protocol,status,succeeded_at,config_hash,data_json FROM plugin_icct_nms_discovery_snapshots WHERE host_id=?',
            [$id],
        ),
        null,
        'protocol',
    );
    $rows = [];
    foreach ($configured as $method) {
        $snapshot = $snapshots[$method] ?? null;
        $enabled = $active && in_array($method, $selected, true);
        $observed = $enabled && $snapshot && icct_nms_discovery_observed($snapshot, $host);
        $pending =
            $snapshot &&
            in_array($snapshot['status'], ['queued', 'running'], true) &&
            hash_equals(icct_backend_nd_hash($host), (string) ($snapshot['config_hash'] ?? ''));
        $data = $observed ? json_decode($snapshot['data_json'], true) ?? [] : [];
        $status = match (true) {
            $active && in_array($method, ['cdp', 'lldp', 'routes'], true) &&
                !icct_nms_discovery_version_selected($host['snmp_version'] ?? null) &&
                icct_backend_protocol_enabled($id, $method) => 'Awaiting collection method',
            !$enabled => 'Disabled',
            $pending => ucfirst($snapshot['status']),
            ($snapshot['status'] ?? '') === 'failed' => 'Failed',
            !empty($data['warning']) && in_array($method, ['cdp', 'lldp'], true) => 'Neighbour data unavailable',
            $observed => 'Collected',
            default => 'Not collected',
        };
        $items = array_filter(
            array_merge($data['neighbors'] ?? [], $data['endpoints'] ?? []),
            fn($item) => !isset($item['present']) || $item['present'],
        );
        $rows[] = [
            'method' => $method,
            'label' => icct_backend_nd_method_labels()[$method],
            'status' => $status,
            'count' => $observed ? count($items) : null,
            'last_check' => $snapshot['succeeded_at'] ?? '',
            'evidence' => match ($method) {
                'routes' => 'Layer 3 routed next hop',
                'lldp', 'cdp' => 'Layer 2 neighbour adjacency',
                'arp' => 'IPv4 / IPv6 neighbour observation',
                'fdb' => 'Learned MAC observation',
            },
        ];
    }
    return $rows;
}
