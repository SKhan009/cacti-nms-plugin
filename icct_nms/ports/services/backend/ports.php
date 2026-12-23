<?php

require_once __DIR__ . '/../../../shared/services/polling_cadence.php';

/** Read-only IF-MIB/IF-X-MIB observations; preset capacity never creates observed ports. */
require_once __DIR__ . '/../port_evidence.php';
require_once __DIR__ . '/../../../protocols/snmp/services/native_samples.php';
require_once __DIR__ . '/hardware.php';
require_once __DIR__ .
    '/../../../protocols/shared/services/backend/discovery_management_addresses.php';

function icct_backend_ports_signature($host)
{
    return icct_nms_snmp_profile($host);
}
function icct_backend_ports_integer($value)
{
    $value = trim((string) $value);
    if (preg_match('/^\d+$/D', $value)) {
        return (int) $value;
    }
    if (preg_match('/\((\d+)\)$/D', $value, $match)) {
        return (int) $match[1];
    }
    // Cacti strips the numeric suffix from named Net-SNMP enumerations.
    return [
        'up' => 1,
        'down' => 2,
        'testing' => 3,
        'unknown' => 4,
        'dormant' => 5,
        'notpresent' => 6,
        'lowerlayerdown' => 7,
        'true' => 1,
        'false' => 2,
        'other' => 1,
        'ethernetcsmacd' => 6,
        'softwareloopback' => 24,
        'propvirtual' => 53,
        'l2vlan' => 135,
        'l3ipvlan' => 136,
        'tunnel' => 131,
        'ieee80211' => 71,
        'ieee8023adlag' => 161,
        'bridge' => 209,
    ][strtolower($value)] ?? null;
}
/** IF-MIB status is an enumeration, not a counter or a general numeric string. */
function icct_backend_ports_status_integer($value, string $field): ?int
{
    if (!is_int($value) && !is_string($value)) return null;
    $value = trim((string) $value);
    $value = preg_replace('/^INTEGER:\s*/i', '', $value);
    if (!preg_match('/^(?:[1-7]|(?:up|down|testing|unknown|dormant|notpresent|lowerlayerdown)(?:\([1-7]\))?)$/iD', $value)) return null;
    $status = icct_backend_ports_integer($value);
    // Reject contradictory name/number pairs as well as invalid admin enums.
    if (preg_match('/^([a-z]+)\(([1-7])\)$/iD', $value, $parts) &&
        icct_backend_ports_integer($parts[1]) !== (int) $parts[2]) return null;
    return $status >= 1 && $status <= ($field === 'admin' ? 3 : 7) ? $status : null;
}

/** Live status columns must not mix native data-query caches or graph samples.
 * Use the existing configured SNMP transport; bounded column walks and missing configured instances.
 * Failed or missing instances remain unknown, never substituted with old values.
 */
function icct_backend_ports_read_status_columns(callable $read, array $indexes = [], ?callable $get = null, ?float $deadline = null): array
{
    $columns = ['admin' => [], 'oper' => []];
    foreach (['admin' => '1.3.6.1.2.1.2.2.1.7', 'oper' => '1.3.6.1.2.1.2.2.1.8'] as $field => $root) {
        try {
            $rows = $read($root);
        } catch (RuntimeException $error) {
            $rows = [];
        }
        foreach (is_array($rows) ? $rows : [] as $oid => $raw) {
            $oid = ltrim((string) $oid, '.');
            if (!preg_match('/^' . preg_quote($root, '/') . '\.([1-9][0-9]{0,9})$/D', $oid, $match)) continue;
            if ((int) $match[1] > 2147483647 || icct_backend_ports_status_integer($raw, $field) === null) continue;
            $columns[$field][$match[1]] = $raw;
        }
        // A partial walk is common on restricted agents. Retry only saved, enabled
        // alarm interfaces, with the same SNMP transport and a bounded time budget.
        foreach ($indexes as $index) {
            if (!$get || ($deadline !== null && microtime(true) >= $deadline)) break;
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', (string)$index) ||
                (int)$index > 2147483647 || isset($columns[$field][$index])) continue;
            try {
                $raw = $get($root . '.' . $index);
                if (icct_backend_ports_status_integer($raw, $field) !== null) {
                    $columns[$field][$index] = $raw;
                }
            } catch (Throwable $error) {
                // Leave unknown if no actual instance was returned.
            }
        }
    }
    return $columns;
}

function icct_backend_ports_ticks($value)
{
    $value = trim((string) $value);
    if (preg_match('/^\d+$/D', $value)) {
        return (int) $value;
    }
    if (preg_match('/\((\d+)\)/', $value, $match)) {
        return (int) $match[1];
    }
    if (preg_match('/^(\d+):(\d+):(\d+):(\d+)(?:\.(\d+))?$/D', $value, $match)) {
        return ((int) $match[1] * 86400 +
            (int) $match[2] * 3600 +
            (int) $match[3] * 60 +
            (int) $match[4]) *
            100 +
            (int) str_pad(substr($match[5] ?? '', 0, 2), 2, '0');
    }
    if (preg_match('/^(?:(\d+)\s+days?,?\s*)?(\d+):(\d+):(\d+)(?:\.(\d+))?$/i', $value, $match)) {
        return ((int) ($match[1] ?? 0) * 86400 +
            (int) $match[2] * 3600 +
            (int) $match[3] * 60 +
            (int) $match[4]) *
            100 +
            (int) str_pad(substr($match[5] ?? '', 0, 2), 2, '0');
    }
    return null;
}
/** Some agents report a single-letter ifName although ifDescr contains the interface name.
 * Only use a description actually reported for this same ifIndex. Keep the raw name
 * for matching existing alarm settings, not as a replacement for a meaningful ifName.
 */
function icct_backend_ports_normalize_name(array $port): array
{
    $name = trim((string) ($port['name'] ?? ''));
    $description = trim((string) ($port['description'] ?? ''));
    if (preg_match('/^[a-z]$/iD', $name) && strlen($description) > 1 &&
        !preg_match('/^(?:no such |end of mib|endofmibview)/i', $description)) {
        $port['reported_name'] = $name;
        $port['name'] = $description;
    }
    return $port;
}

function icct_backend_ports_parse($columns)
{
    $ports = [];
    $reported = $columns['index'] ?? [];
    // IF-MIB and IF-X-MIB columns use the same ifIndex as their row suffix.
    // Restricted SNMP views can expose these columns while hiding ifIndex itself.
    foreach (['name', 'description', 'admin', 'oper', 'type'] as $field) {
        foreach ($columns[$field] ?? [] as $index => $value) {
            if (isset($reported[$index])) {
                continue;
            }
            $value = trim((string) $value, " \t\r\n\"");
            if (in_array($field, ['name', 'description'], true)
                ? $value !== '' && !preg_match('/^(?:no such |end of mib|endofmibview)/i', $value)
                : icct_backend_ports_integer($value) > 0
            ) {
                $reported[$index] = (string) $index;
            }
        }
    }
    foreach ($reported as $index => $value) {
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', (string) $index) ||
            (int) $index > 2147483647 || (int) $index !== icct_backend_ports_integer($value)) {
            continue;
        }
        $port = ['index' => (int) $index];
        foreach (['name', 'description', 'alias'] as $field) {
            $port[$field] = trim((string) ($columns[$field][$index] ?? ''), " \t\r\n\"");
        }
        foreach (['connector', 'type', 'speed_bps', 'high_speed_mbps'] as $field) {
            $port[$field] = icct_backend_ports_integer($columns[$field][$index] ?? '');
        }
        foreach (['admin', 'oper'] as $field) {
            $port[$field] = icct_backend_ports_status_integer($columns[$field][$index] ?? null, $field);
        }
        $port['last_change_ticks'] = icct_backend_ports_ticks(
            $columns['last_change'][$index] ?? '',
        );
        // Preserve the actual IF-MIB values independently of normalized port state.
        $port['if_mib'] = [];
        foreach (['index','description','type','mtu','speed_bps','phys_address','admin','oper','last_change',
            'in_octets','in_ucast','in_nucast','in_discards','in_errors','in_unknown','out_octets',
            'out_ucast','out_nucast','out_discards','out_errors','out_qlen','specific'] as $field) {
            $raw = $columns[$field][$index] ?? null;
            if ($raw === null || $raw === false || !is_scalar($raw)) continue;
            $raw = trim((string) $raw);
            if ($raw === '' || preg_match('/^(?:no such |end of mib|endofmibview)/i', $raw)) continue;
            $port['if_mib'][$field] = $raw;
        }
        $port['addresses'] = [];
        foreach ($columns['address_index'] ?? [] as $address=>$mapped) {
            if (icct_backend_ports_integer($mapped) === (int) $index && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $port['addresses'][] = ['address'=>$address, 'netmask'=>trim((string) ($columns['address_mask'][$address] ?? ''), " \"" )];
            }
        }
        $port['bridge_port'] = null;
        $port['vlan_id'] = null;
        foreach ($columns['bridge_ifindex'] ?? [] as $bridge => $mapped) {
            if (icct_backend_ports_integer($mapped) === (int) $index) {
                $port['bridge_port'] = (int) $bridge;
                $vlan = icct_backend_ports_integer($columns['pvid'][$bridge] ?? '');
                $port['vlan_id'] = $vlan >= 1 && $vlan <= 4094 ? $vlan : null;
                break;
            }
        }
        if (!$port['name']) {
            $port['name'] = $port['description'] ?: 'ifIndex ' . $index;
        }
        $ports[] = icct_backend_ports_normalize_name($port);
    }
    usort($ports, static fn($a, $b) => $a['index'] <=> $b['index']);
    return $ports;
}
/** Parse Linux iproute2 observations from an authenticated SSH session. */
function icct_backend_ports_linux_parse($json)
{
    $rows = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($rows) || count($rows) > 4096) {
        throw new RuntimeException('Invalid Linux interface response.');
    }
    $ports = [];
    foreach ($rows as $row) {
        if (
            !is_array($row) ||
            !is_int($row['ifindex'] ?? null) ||
            $row['ifindex'] < 1 ||
            !is_string($row['ifname'] ?? null)
        ) {
            continue;
        }
        $flags = $row['flags'] ?? [];
        $state = strtoupper($row['operstate'] ?? 'UNKNOWN');
        $loopback = ($row['link_type'] ?? '') === 'loopback';
        $loopbackActive =
            $loopback &&
            $state === 'UNKNOWN' &&
            in_array('UP', $flags, true) &&
            in_array('LOWER_UP', $flags, true);
        $kind = $row['linkinfo']['info_kind'] ?? '';
        $vlan = $kind === 'vlan' ? ($row['linkinfo']['info_data']['id'] ?? null) : null;
        $label = ['vlan' => 'VLAN', 'bridge' => 'Bridge', 'bond' => 'Bond',
            'veth' => 'Virtual Ethernet pair', 'macvlan' => 'MACVLAN', 'vxlan' => 'VXLAN',
            'tun' => (($row['linkinfo']['info_data']['type'] ?? '') === 'tap' ? 'TAP' : 'TUN')][$kind]
            ?? ($loopback ? 'Loopback' : (($row['link_type'] ?? '') === 'ether' ? 'Ethernet (copper or fiber)' : 'Unclassified'));
        $ports[] = [
            'addresses' => array_map(static fn($a) => ['address'=>$a['local'] ?? '', 'prefix_length'=>$a['prefixlen'] ?? null], $row['addr_info'] ?? []),
            'interface_type' => $label,
            'interface_kind' => $loopback || $kind !== '' ? 'Software' : (($row['link_type'] ?? '') === 'ether' ? 'Physical' : 'Unclassified'),
            'index' => $row['ifindex'],
            'mtu' => $row['mtu'] ?? null,
            'mac' => $row['address'] ?? null,
            'stats' => $row['stats64'] ?? $row['stats'] ?? [],
            'name' => $row['ifname'],
            'description' => $row['ifname'],
            'alias' => $row['ifalias'] ?? '',
            'admin' => in_array('UP', $flags, true) ? 1 : 2,
            'oper' => $loopbackActive
                ? 1
                : [
                        'UP' => 1,
                        'DOWN' => 2,
                        'TESTING' => 3,
                        'NOTPRESENT' => 6,
                        'DORMANT' => 5,
                        'LOWERLAYERDOWN' => 7,
                    ][$state] ?? 4,
            'oper_note' => $loopbackActive ? 'Up (loopback)' : '',
            'reported_operstate' => $state,
            'connector' => ($row['link_type'] ?? '') === 'loopback' ? 2 : null,
            'type' => ($row['link_type'] ?? '') === 'loopback' ? 24 : 6,
            'speed_bps' => null,
            'high_speed_mbps' => null,
            'last_change_ticks' => null,
            'vlan_id' => is_int($vlan) && $vlan >= 1 && $vlan <= 4094 ? $vlan : null,
        ];
    }
    return $ports;
}
function icct_backend_ports_local()
{
    $ports = [];
    $details = [];
    foreach (['/usr/sbin/ip', '/sbin/ip', '/usr/bin/ip'] as $binary) {
        if (is_executable($binary)) {
            $decoded = json_decode((string) shell_exec($binary . ' -j -d address show 2>/dev/null'), true);
            foreach (is_array($decoded) ? $decoded : [] as $row) {
                $details[$row['ifname'] ?? ''] = $row;
            }
            break;
        }
    }
    foreach (glob('/sys/class/net/*') ?: [] as $path) {
        if (!is_readable($path . '/ifindex')) {
            continue;
        }
        $read = static function ($field) use ($path) {
            return is_readable($path . '/' . $field)
                ? trim(file_get_contents($path . '/' . $field))
                : '';
        };
        $index = (int) $read('ifindex');
        if ($index < 1) {
            continue;
        }
        $name = basename($path);
        $flags = hexdec($read('flags'));
        $port = icct_backend_ports_linux_parse(
            json_encode([
                [
                    'linkinfo' => $details[$name]['linkinfo'] ?? [],
                    'addr_info' => $details[$name]['addr_info'] ?? [],
                    'ifindex' => $index,
                    'ifname' => $name,
                    'flags' => array_merge(
                        $flags & 1 ? ['UP'] : [],
                        $flags & 1 && $read('type') === '772' && $read('carrier') === '1'
                            ? ['LOWER_UP']
                            : [],
                    ),
                    'operstate' => $read('operstate'),
                    'link_type' => $read('type') === '772' ? 'loopback' : 'ether',
                    'ifalias' => $read('ifalias'),
                ],
            ]),
        )[0];
        $port['connector'] = is_dir($path . '/device') ? 1 : ($port['type'] === 24 ? 2 : null);
        if (is_dir($path . '/wireless') || file_exists($path . '/phy80211')) {
            $port['interface_type'] = 'Wi-Fi';
        } elseif (strpos((string) realpath($path . '/device'), '/usb') !== false) {
            $port['interface_type'] = 'USB Ethernet adapter';
        } elseif (preg_match('/virtio|vmxnet|hv_netvsc|xen_netfront/i', (string) realpath($path . '/device/driver'))) {
            $port['interface_type'] = 'VM virtual NIC';
            $port['interface_kind'] = 'Software';
        }

        $ports[] = $port;
    }
    usort($ports, static fn($a, $b) => $a['index'] <=> $b['index']);
    return $ports;
}
function icct_backend_ports_store($host, $ports, $source, $key = 'ports_snapshot_', $extra = [])
{
    if ($key === 'hardware_snapshot_') {
        $previous = json_decode((string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
            [$key . $host['id']],
        ), true);
        $sameSource = is_array($previous) &&
            ($previous['signature'] ?? '') === icct_backend_ports_signature($host) &&
            ($previous['source'] ?? '') === $source;
        foreach (['device_revision', 'preset_revision', 'endpoint'] as $field) {
            if (array_key_exists($field, $extra) &&
                ($previous[$field] ?? null) !== $extra[$field]) {
                $sameSource = false;
            }
        }
        if ($sameSource) {
            $current = [];
            foreach ($ports as $port) {
                $current[$port['type'] . ':' . $port['name']] = true;
            }
            foreach ($previous['ports'] ?? [] as $port) {
                if (!in_array($port['type'] ?? '', ['USB', 'Power input'], true) ||
                    !isset($port['name']) ||
                    isset($current[$port['type'] . ':' . $port['name']])) {
                    continue;
                }
                $port['status'] = 'Not present';
                $ports[] = $port;
            }
        }
    }
    $snapshot =
        [
            'signature' => icct_backend_ports_signature($host),
            'time' => time(),
            'source' => $source,
            'ports' => $ports,
            'error' => '',
        ] + $extra;
    icct_backend_category_execute(
        'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
            'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
        [$key . $host['id'], json_encode($snapshot, JSON_THROW_ON_ERROR)],
    );
}
function icct_backend_collect_ports()
{
    global $config;
    $collector = icct_backend_inventory_collector_id();
    $hosts = db_fetch_assoc_prepared(
        "SELECT * FROM host WHERE deleted='' AND disabled='' AND poller_id=?",
        [$collector],
    );
    foreach ($hosts as $host) {
        if (icct_backend_identity_local_endpoint($host['hostname'])) {
            try {
                $hardwareOutput = shell_exec('/usr/bin/timeout 10 /bin/sh -c ' . escapeshellarg(icct_nms_hardware_command()));
                icct_backend_ports_store($host, icct_nms_hardware_parse((string) $hardwareOutput), 'Local Linux hardware', 'hardware_snapshot_');
            } catch (Throwable $e) {
                // Keep the last observation; its timestamp makes collection failures visible as stale.
            }
        }
        if (
            icct_backend_identity_local_endpoint($host['hostname']) &&
            ((int) $host['snmp_version'] < 1 || !icct_backend_protocol_enabled($host['id'], 'snmp'))
        ) {
            icct_backend_ports_store($host, icct_backend_ports_local(), 'Local Linux interfaces');
            continue;
        }
        if (
            (int) $host['snmp_version'] < 1 ||
            !icct_backend_protocol_enabled($host['id'], 'snmp')
        ) {
            continue;
        }
        $observation = icct_nms_snmp_observation_start($host);
        $snapshot = [
            'signature' => icct_backend_ports_signature($host),
            'time' => time(),
            'source' => 'SNMP IF-MIB / IF-X-MIB',
            'ports' => [],
            'error' => '',
        ];
        try {
            icct_nms_snmp_shared($host, static function () use ($host, &$snapshot) {
                $columns = [];
                foreach (
                    [
                        'index' => '1.3.6.1.2.1.2.2.1.1',
                        'description' => '1.3.6.1.2.1.2.2.1.2',
                        'mtu' => '1.3.6.1.2.1.2.2.1.4',
                        'phys_address' => '1.3.6.1.2.1.2.2.1.6',
                        'in_octets' => '1.3.6.1.2.1.2.2.1.10',
                        'in_ucast' => '1.3.6.1.2.1.2.2.1.11',
                        'in_nucast' => '1.3.6.1.2.1.2.2.1.12',
                        'in_discards' => '1.3.6.1.2.1.2.2.1.13',
                        'in_errors' => '1.3.6.1.2.1.2.2.1.14',
                        'in_unknown' => '1.3.6.1.2.1.2.2.1.15',
                        'out_octets' => '1.3.6.1.2.1.2.2.1.16',
                        'out_ucast' => '1.3.6.1.2.1.2.2.1.17',
                        'out_nucast' => '1.3.6.1.2.1.2.2.1.18',
                        'out_discards' => '1.3.6.1.2.1.2.2.1.19',
                        'out_errors' => '1.3.6.1.2.1.2.2.1.20',
                        'out_qlen' => '1.3.6.1.2.1.2.2.1.21',
                        'specific' => '1.3.6.1.2.1.2.2.1.22',
                        'name' => '1.3.6.1.2.1.31.1.1.1.1',
                        'type' => '1.3.6.1.2.1.2.2.1.3',
                        'speed_bps' => '1.3.6.1.2.1.2.2.1.5',
                        'high_speed_mbps' => '1.3.6.1.2.1.31.1.1.1.15',
                        'connector' => '1.3.6.1.2.1.31.1.1.1.17',
                        'alias' => '1.3.6.1.2.1.31.1.1.1.18',
                        'last_change' => '1.3.6.1.2.1.2.2.1.9',
                        'uptime' => '1.3.6.1.2.1.1.3',
                        'bridge_ifindex' => '1.3.6.1.2.1.17.1.4.1.2',
                        'pvid' => '1.3.6.1.2.1.17.7.1.4.5.1.1',
                        'address_index' => '1.3.6.1.2.1.4.20.1.2',
                        'address_mask' => '1.3.6.1.2.1.4.20.1.3',
                    ]
                    as $field => $oid
                ) {
                    try {
                        if ($field === 'uptime') {
                            $value = icct_nms_snmp_typed_get($host, $oid . '.0');
                            if ($value !== false) $columns[$field]['0'] = $value;
                            continue;
                        }
                        $indexes = in_array($field, ['index', 'bridge_ifindex', 'pvid', 'address_index', 'address_mask'], true)
                            ? [] : array_keys($columns['index'] ?? []);
                        $rows = icct_nms_snmp_column(
                            $host, $oid, static fn() => icct_nms_snmp_walk_plain($host, $oid),
                            static fn($missing) => icct_nms_snmp_typed_get($host, $missing), $indexes,
                        );
                    } catch (RuntimeException $error) {
                        // An unreadable MIB column must not discard the other interface fields.
                        continue;
                    }
                    foreach ($rows as $returned => $value) {
                        $prefix = $oid . '.';
                        if (str_starts_with($returned, $prefix)) {
                            $columns[$field][substr($returned, strlen($prefix))] = $value;
                        }
                    }
                }
                // Read volatile status together at the end of inventory collection.
                // Metadata/counter cache timestamps must not age a live status sample.
                $snapshot['status_time'] = time();
                require_once __DIR__ . '/../port_monitoring_service.php';
                $monitoring = icct_nms_saved_port_monitoring((int)$host['id']);
                $alarmIndexes = !empty($monitoring['enabled']) ? array_keys(array_filter(
                    $monitoring['ports'], static fn($rule) => !empty($rule['alarm'])
                )) : [];
                $status = icct_backend_ports_read_status_columns(
                    static fn($root) => icct_nms_snmp_walk_plain($host, $root),
                    $alarmIndexes,
                    static fn($oid) => icct_nms_snmp_typed_get($host, $oid),
                    microtime(true) + min(10, max(1, icct_nms_poller_seconds() / 6)),
                );
                $columns = array_replace($columns, $status);
                if (!$status['admin'] && !$status['oper']) {
                    $snapshot['error'] = 'No current IF-MIB port status was reported. Check the SNMP connection.';
                }
                $snapshot['uptime_ticks'] = icct_backend_ports_ticks($columns['uptime']['0'] ?? '');
                $snapshot['ports'] = icct_backend_ports_parse($columns);
            });
        } catch (Throwable $error) {
            $snapshot['error'] =
                'Interface discovery failed. Check saved SNMP settings and device IF-MIB access.';
        }
        // The collector can observe its own IP addresses directly, independent of its SNMP view.
        if (icct_backend_identity_local_endpoint($host['hostname'])) {
            $localPorts = array_column(icct_backend_ports_local(), null, 'index');
            foreach ($snapshot['ports'] as &$observedPort) {
                $localPort = $localPorts[$observedPort['index']] ?? [];
                if (($localPort['name'] ?? '') === $observedPort['name']) {
                    $observedPort['addresses'] = $localPort['addresses'] ?? [];
                }
            }
            unset($observedPort);
        }
        $snapshot['time'] = icct_nms_snmp_observation_time($host, $observation);
        $previous = json_decode((string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
            ['ports_snapshot_' . $host['id']],
        ), true);
        $snapshot = icct_backend_ports_keep_last_states($snapshot, $previous ?? []);
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['ports_snapshot_' . $host['id'], json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)],
        );
    }
}
/** Keep display state separate from the raw sample used by alarm evaluation. */
function icct_backend_ports_keep_last_states(array $snapshot, array $previous): array
{
    $sameSource = ($previous['signature'] ?? '') === $snapshot['signature'] &&
        ($previous['source'] ?? 'SNMP IF-MIB / IF-X-MIB') === $snapshot['source'];
    if (!$snapshot['ports']) {
        $error = $snapshot['error'] ?:
            'The collector received no readable IF-MIB or IF-X-MIB rows. Check the saved SNMP connection and access to interface tables.';
        return $sameSource && !empty($previous['ports'])
            ? array_replace($previous, ['error' => $error])
            : array_replace($snapshot, ['error' => $error]);
    }
    $previousPorts = $sameSource ? array_column($previous['ports'] ?? [], null, 'index') : [];
    foreach ($snapshot['ports'] as &$port) {
        $old = $previousPorts[$port['index']] ?? [];
        $samePort = ($old['name'] ?? null) === $port['name'] &&
            (empty($old['description']) || empty($port['description']) ||
                $old['description'] === $port['description']) &&
            (empty($old['type']) || empty($port['type']) || $old['type'] === $port['type']);
        foreach (['admin' => 3, 'oper' => 7] as $field => $max) {
            $value = $port[$field] ?? null;
            if (is_int($value) && $value >= 1 && $value <= $max) {
                $port['last_reported'][$field] = $value;
                $port['last_reported_at'][$field] = (int) ($snapshot['status_time'] ?? $snapshot['time'] ?? 0);
            } elseif ($samePort) {
                $last = $old['last_reported'][$field] ?? $old[$field] ?? null;
                if (is_int($last) && $last >= 1 && $last <= $max) {
                    $port['last_reported'][$field] = $last;
                    $port['last_reported_at'][$field] = (int) ($old['last_reported_at'][$field] ??
                        (($old[$field] ?? null) === $last ? ($previous['status_time'] ?? $previous['time'] ?? 0) : 0));
                }
            }
        }
    }
    unset($port);
    return $snapshot;
}

function icct_backend_ports_status($port, $fresh)
{
    if (!$fresh || icct_nms_port_status_conflict($port)) {
        return 'Unknown';
    }
    if (($port['admin'] ?? null) === 2) {
        return 'Disabled';
    }
    if (($port['admin'] ?? null) === 1 && ($port['oper'] ?? null) === 1) {
        return 'In use';
    }
    if (($port['admin'] ?? null) === 1 && ($port['oper'] ?? null) === 2) {
        return 'Available (link down)';
    }
    return [3 => 'Testing', 5 => 'Dormant', 6 => 'Not present', 7 => 'Lower layer down'][
        $port['oper'] ?? 0
    ] ?? 'Unknown';
}
/** Display observed physical connectors; preset capacity is not interface inventory. */
function icct_nms_port_slots($ports, $count)
{
    $physical = array_values(
        array_filter($ports, static fn($p) => icct_nms_port_kind($p) === 'Physical'),
    );
    $candidates = [];
    $mapped = [];
    foreach ($physical as $port) {
        $number = null;
        if (
            preg_match(
                '/^(?:Gi|GigabitEthernet|Te|TenGigabitEthernet|Fa|FastEthernet|Eth|Ethernet|ge-|xe-)[\d\/.-]*[\/](\d+)$/i',
                $port['name'] ?? '',
                $match,
            )
        ) {
            $number = (int) $match[1];
        } elseif (preg_match('/^(?:B|Port|Ethernet)(\d+)$/i', $port['name'] ?? '', $match)) {
            $number = (int) $match[1];
        }
        if ($number > 0) {
            $candidates[$number][] = $port['index'];
        }
    }
    foreach ($candidates as $number => $indices) {
        if (count($indices) === 1) {
            $mapped[$indices[0]] = $number;
        }
    }
    foreach ($ports as &$port) {
        if (isset($mapped[$port['index']])) {
            $port['panel_port'] = $mapped[$port['index']];
        }
    }
    unset($port);
    foreach ($physical as &$port) {
        if (isset($mapped[$port['index']])) {
            $port['panel_port'] = $mapped[$port['index']];
        }
    }
    unset($port);
    // A preset supplies capacity only. Unmapped slots have no measured identity or status.
    $capacity = max(0, (int) $count);
    $chassis = [];
    $assigned = [];
    for ($number = 1; $number <= $capacity; $number++) {
        $match = null;
        foreach ($physical as $port) {
            if (($port['panel_port'] ?? null) === $number) {
                $match = $port;
                break;
            }
        }
        if ($match) {
            $chassis[] = $match;
            $assigned[$match['index']] = true;
        } else {
            $chassis[] = [
                'index' => -$number,
                'name' => 'Port ' . $number,
                'panel_port' => $number,
                'placeholder' => true,
                'status' => 'Not discovered',
            ];
        }
    }
    foreach ($physical as $port) {
        if (!isset($assigned[$port['index']])) {
            $chassis[] = $port;
        }
    }
    return [
        'chassis' => $chassis,
        'ports' => $ports,
        'capacity' => $capacity,
        'physical_count' => count($physical),
    ];
}
function icct_nms_ssh_ports_permitted($host, $snapshot)
{
    try {
        $device = icct_backend_ssh_device((int) $host['id']);
        return !empty($device['monitoring']) &&
            ($snapshot['device_revision'] ?? null) === $device['device_revision'] &&
            ($snapshot['preset_revision'] ?? null) === $device['preset_revision'] &&
            ($snapshot['endpoint'] ?? null) === $device['endpoint'] &&
            icct_backend_protocol_enabled($host['id'], 'ssh');
    } catch (Throwable $error) {
        return false;
    }
}

function icct_backend_ports_view($host)
{
    // Dashboard inventory summaries omit SNMP settings required for permissions
    // and the snapshot signature. Resolve the native record before either check.
    if (!array_key_exists('snmp_version', $host)) {
        $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted=''", [
            (int) ($host['id'] ?? 0),
        ]);
        if (!$host || !array_key_exists('snmp_version', $host)) {
            return [
                'ports' => [],
                'fresh' => false,
                'collected' => 0,
                'uptime_ticks' => null,
                'source' => 'SNMP IF-MIB / IF-X-MIB',
                'message' => 'Device configuration is unavailable.',
            ];
        }
    }
    $snapshot = json_decode(
        (string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
            ['ports_snapshot_' . $host['id']],
        ),
        true,
    );
    if (
        ($snapshot['source'] ?? '') === 'Local Linux interfaces' ||
        empty($snapshot['ports']) ||
        ($snapshot['signature'] ?? '') !== icct_backend_ports_signature($host) ||
        (($snapshot['source'] ?? 'SNMP IF-MIB / IF-X-MIB') === 'SNMP IF-MIB / IF-X-MIB' &&
            ((int) $host['snmp_version'] < 1 ||
                !icct_backend_protocol_enabled($host['id'], 'snmp')))
    ) {
        $ssh = json_decode(
            (string) db_fetch_cell_prepared(
                'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
                ['ports_ssh_snapshot_' . $host['id']],
            ),
            true,
        );
        if (!empty($ssh['ports']) && ($ssh['signature'] ?? '') === icct_backend_ports_signature($host) &&
            icct_nms_ssh_ports_permitted($host, $ssh)
        ) {
            require_once __DIR__ . '/../../../installation/services/ssh_interfaces.php';
            $indexed = icct_nms_ssh_interface_index($ssh['ports']);
            $ssh['ports'] = array_values($indexed);
            $snapshot = $ssh;
        }
    }
    $source = $snapshot['source'] ?? 'SNMP IF-MIB / IF-X-MIB';
    $permitted =
        (int) $host['snmp_version'] > 0 && icct_backend_protocol_enabled($host['id'], 'snmp');
    if ($source === 'Local Linux interfaces') {
        $permitted = icct_backend_identity_local_endpoint($host['hostname']);
    }
    if ($source === 'SSH Linux interfaces') {
        $permitted = icct_nms_ssh_ports_permitted($host, $snapshot);
        try {
            icct_backend_ssh_current_sample((int)$host['id']);
        } catch (Throwable $error) {
            $snapshot['error'] = 'SSH sample unavailable.';
        }
    }
    $statusTime = (int) ($snapshot['status_time'] ?? $snapshot['time'] ?? 0);
    $age = time() - $statusTime;
    $fresh =
        is_array($snapshot) &&
        ($snapshot['signature'] ?? '') === icct_backend_ports_signature($host) &&
        $age >= 0 &&
        $age <= 2 * icct_nms_poller_seconds() &&
        empty($snapshot['error']) &&
        $host['disabled'] === '' &&
        $permitted;
    $same =
        $permitted && is_array($snapshot) &&
        ($snapshot['signature'] ?? '') === icct_backend_ports_signature($host);
    $ports = $same && is_array($snapshot['ports'] ?? null) ? $snapshot['ports'] : [];
    foreach ($ports as &$port) {
        if ($source === 'SNMP IF-MIB / IF-X-MIB') $port = icct_backend_ports_normalize_name($port);
        $port['interface_type'] = icct_nms_port_type_label($port);
        $port['status'] = icct_backend_ports_status($port, $fresh);
        $port['display_state'] = icct_nms_port_display_state($port, $fresh, $statusTime);
        $port['link_tone'] = $port['display_state']['tone'];
    }
    unset($port);
    return [
        'ports' => $ports,
        'fresh' => $fresh,
        'collected' => $same ? $statusTime : 0,
        'profile_changed' => is_array($snapshot) && !$same,
        'uptime_ticks' => $same ? $snapshot['uptime_ticks'] ?? null : null,
        'source' => $source,
        'message' => $fresh
            ? 'Port status from the latest collector observation.'
            : ($same && !empty($snapshot['error'])
                ? $snapshot['error']
                : (!$permitted
                    ? 'Enable SNMP and save valid connection settings to discover interfaces.'
                    : 'Waiting for the assigned Cacti poller to discover interfaces.')),
    ];
}

/** Current neighbour reports and optional learned endpoints from this authorized device. */
function icct_nms_port_connections($id, $ports, $includeEndpoints = false)
{
    require_once __DIR__ .
        '/../../../dashboard/topology/services/topology_configuration_service.php';
    $hosts = array_column(icct_backend_nd_hosts(), null, 'id');
    $host = $hosts[$id] ?? null;
    $connections = [];
    $endpoints = [];
    $protocols = $includeEndpoints ? ['lldp', 'cdp', 'arp', 'fdb'] : ['lldp', 'cdp'];
    $placeholders = implode(',', array_fill(0, count($protocols), '?'));
    foreach (
        db_fetch_assoc_prepared(
            'SELECT protocol,status,succeeded_at,config_hash,data_json FROM ' .
                "plugin_icct_nms_discovery_snapshots WHERE host_id=? AND protocol IN ($placeholders)",
            array_merge([$id], $protocols),
        )
        as $snapshot
    ) {
        if (!icct_nms_discovery_observed($snapshot, $host)) {
            continue;
        }
        $payload = json_decode($snapshot['data_json'], true) ?? [];
        if (in_array($snapshot['protocol'], ['arp', 'fdb'], true)) {
            $endpoints[$snapshot['protocol']] = $payload['endpoints'] ?? [];
            continue;
        }
        foreach ($payload['neighbors'] ?? [] as $peer) {
            if (isset($peer['present']) && !$peer['present']) {
                continue;
            }
            foreach ($ports as $port) {
                if (
                    !empty($peer['local_ifindex'])
                        ? (int) $peer['local_ifindex'] !== (int) $port['index']
                        : strcasecmp(trim($peer['local_port'] ?? ''), $port['name']) !== 0
                ) {
                    continue;
                }
                $connections[$port['index']]['names'][] =
                    trim($peer['remote_name'] ?? '') ?: ($peer['peer_label'] ?? '');
                foreach (
                    icct_nms_management_addresses($peer['management_addresses'] ?? [])
                    as $address
                ) {
                    $connections[$port['index']]['addresses'][] = $address;
                }
            }
        }
    }
    if ($includeEndpoints) {
        $learned = icct_nms_learned_port_endpoints(
            $endpoints['fdb'] ?? [],
            $endpoints['arp'] ?? [],
        );
        foreach ($learned as $index => $rows) {
            $connections[$index]['endpoints'] = $rows;
        }
    }
    return $connections;
}

/** Prefer advertised identity; label forwarding-table evidence as learned. */
function icct_nms_port_connection_cells($port, $connection, $fresh)
{
    $missing = 'Not reported';
    if (!$fresh) {
        return [$missing, $missing, $missing];
    }
    if (!empty($port['hardware'])) {
        $device = ($port['status'] ?? '') === 'Enumerated' &&
            in_array($port['interface_type'] ?? '', ['USB', 'PCI/PCIe'], true)
            ? ($port['description'] ?? '') : '';
        return [$device ?: $missing, '—', '—'];
    }
    $names = array_filter($connection['names'] ?? []);
    $addresses = $connection['addresses'] ?? [];
    $macs = $ips = $vlans = [];
    foreach ($connection['endpoints'] ?? [] as $endpoint) {
        $macs[] = $endpoint['mac'];
        $ips = array_merge($ips, $endpoint['ips']);
        $vlans = array_merge($vlans, $endpoint['vlans']);
    }
    $join = static fn ($values) => implode(', ', array_unique($values));
    $learned = static fn ($values) => $values ? $join($values) . ' (learned)' : $missing;
    $vlan = $port['vlan_id'] ?? null;
    return [
        $names ? $join($names) : $learned($macs),
        $addresses ? $join($addresses) : $learned($ips),
        $vlan ? '[' . $vlan . ']' : $learned($vlans),
    ];
}

/** Group learned MACs by interface. IP evidence comes from the same device and exact ifIndex. */
function icct_nms_learned_port_endpoints($fdb, $arp)
{
    $ips = [];
    foreach ($arp as $row) {
        // Legacy ARP has no reachability field. For IP-MIB require an explicit reachable state.
        if (
            ($row['state'] ?? '') !== 'observed' ||
            (isset($row['neighbor_state']) && $row['neighbor_state'] !== 'Reachable')
        ) {
            continue;
        }
        $ips[(int) $row['ifindex']][$row['mac']][$row['ip']] = $row['ip'];
    }
    $byPort = [];
    foreach ($fdb as $row) {
        $index = (int) $row['ifindex'];
        if ($index <= 0 || (int) $row['status'] !== 3) {
            continue;
        }
        $mac = $row['mac'];
        $endpoint = $byPort[$index][$mac] ?? [
            'mac' => $mac,
            'ips' => array_values($ips[$index][$mac] ?? []),
            'vlans' => [],
        ];
        foreach ($row['vlans'] as $vlan) {
            $endpoint['vlans'][$vlan] = $vlan;
        }
        $byPort[$index][$mac] = $endpoint;
    }
    return $byPort;
}
