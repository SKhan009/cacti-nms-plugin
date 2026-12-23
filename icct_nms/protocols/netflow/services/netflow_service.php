<?php

require_once __DIR__ . '/netflow_rules.php';
require_once __DIR__ . '/netflow_metrics.php';
require_once __DIR__ . '/../../../shared/services/polling_cadence.php';
require_once __DIR__ . '/netflow_automatic.php';
require_once __DIR__ . '/../../../dashboard/topology/services/topology_link_service.php';

function icct_nms_netflow_is_loopback($address)
{
    return $address === '::1' || str_starts_with($address, '127.');
}

/** ICCT-owned NetFlow assignments and authorized read models. nfdump owns wire decoding. */
function icct_nms_netflow_defaults()
{
    return [
        'version' => 9,
        'collector' => '',
        'port' => 2055,
        'no_flow_timeout' => 0,
        'active_timeout' => 60,
        'inactive_timeout' => 15,
        'sampling_rate' => 1,
        'lan_cidrs' => '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16',
        'wan_interfaces' => '',
        'bandwidth_limit_mbps' => 100,
        'port_utilization_percent' => 90,
        'scan_threshold' => 100,
        'syn_pps_threshold' => 1000,
        'udp_pps_threshold' => 10000,
        'icmp_pps_threshold' => 1000,
    ];
}
function icct_nms_netflow_fields()
{
    return array_keys(icct_nms_netflow_defaults());
}
function icct_nms_netflow_alarm_ranges(): array
{
    return [
        'bandwidth_limit_mbps' => [1, 1000000],
        'port_utilization_percent' => [1, 100],
        'scan_threshold' => [2, 1000000],
        'syn_pps_threshold' => [1, 100000000],
        'udp_pps_threshold' => [1, 100000000],
        'icmp_pps_threshold' => [1, 100000000],
    ];
}

/** Resolve flow interface indexes from Cacti’s saved interface names without polling the exporter again. */
function icct_nms_netflow_cached_interfaces(int $id): array
{
    if (!$id) {
        return [];
    }
    $rows = db_fetch_assoc_prepared(
        "SELECT snmp_index,field_name,field_value FROM host_snmp_cache
         WHERE host_id=? AND field_name IN ('ifName','ifDescr','ifIndex')
         ORDER BY FIELD(field_name,'ifIndex','ifDescr','ifName'),snmp_query_id",
        [$id],
    );
    $interfaces = [];
    foreach ($rows as $row) {
        $index = (string) $row['snmp_index'];
        $name = trim((string) $row['field_value']);
        if (ctype_digit($index) && (int) $index > 0 && $name !== '') {
            $interfaces[(int) $index] = $row['field_name'] === 'ifIndex' ? 'Interface' : $name;
        }
    }
    ksort($interfaces, SORT_NUMERIC);
    return $interfaces;
}
function icct_nms_netflow_validate($input)
{
    $out = icct_nms_netflow_defaults();
    foreach ($out as $key => $default) {
        $value = $input[$key] ?? $default;
        if (!is_scalar($value)) {
            throw new InvalidArgumentException('Invalid NetFlow ' . $key);
        }
        $out[$key] = trim((string) $value);
    }
    if (!in_array($out['version'], ['5', '7', '9', '10'], true)) {
        throw new InvalidArgumentException('Choose NetFlow v5, v7, v9 or IPFIX.');
    }
    foreach (
        [
            'port' => [1, 65535],
            'no_flow_timeout' => [0, 86400],
            'active_timeout' => [1, 86400],
            'inactive_timeout' => [1, 86400],
            'sampling_rate' => [1, 1000000],
        ] + icct_nms_netflow_alarm_ranges()
        as $key => $range
    ) {
        $value = filter_var($out[$key], FILTER_VALIDATE_INT);
        if ($value === false || $value < $range[0] || $value > $range[1]) {
            throw new InvalidArgumentException(
                'NetFlow ' . $key . ' must be between ' . $range[0] . ' and ' . $range[1] . '.',
            );
        }
        $out[$key] = $value;
    }
    if ($out['active_timeout'] <= $out['inactive_timeout']) {
        throw new InvalidArgumentException('Active timeout must exceed inactive timeout.');
    }
    if (
        $out['collector'] === '' ||
        strlen($out['collector']) > 253 ||
        (!filter_var($out['collector'], FILTER_VALIDATE_IP) &&
            !filter_var($out['collector'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
    ) {
        throw new InvalidArgumentException(
            'Enter the collector IP address or hostname reachable from the exporter.',
        );
    }
    foreach (array_filter(explode(',', $out['lan_cidrs'])) as $cidr) {
        $parts = explode('/', trim($cidr));
        $ip = $parts[0];
        $bits = $parts[1] ?? '';
        if (
            count($parts) !== 2 ||
            !filter_var($ip, FILTER_VALIDATE_IP) ||
            !ctype_digit($bits) ||
            (int) $bits > (str_contains($ip, ':') ? 128 : 32)
        ) {
            throw new InvalidArgumentException(
                'Use comma-separated IPv4 or IPv6 LAN prefixes in CIDR format.',
            );
        }
    }
    if (
        strlen($out['lan_cidrs']) > 1000 ||
        strlen($out['wan_interfaces']) > 512 ||
        ($out['wan_interfaces'] !== '' &&
            !preg_match('/^\d+(\s*,\s*\d+)*$/D', $out['wan_interfaces']))
    ) {
        throw new InvalidArgumentException(
            'WAN interfaces must be comma-separated numeric ifIndex values.',
        );
    }
    return $out;
}
function icct_nms_netflow_assignment($id)
{
    $row = $id
        ? db_fetch_row_prepared('SELECT * FROM plugin_icct_nms_netflow_devices WHERE host_id=?', [
            (int) $id,
        ])
        : [];
    if (!$row) {
        return [];
    }
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [
        'netflow_config_' . (int) $id,
    ]);
    $configurationError = [];
    try {
        $extra = $raw ? json_decode($raw, true, 32, JSON_THROW_ON_ERROR) : [];
        if (!is_array($extra)) {
            throw new UnexpectedValueException('Expected NetFlow settings.');
        }
    } catch (JsonException | UnexpectedValueException $error) {
        // Keep the editor accessible for repair, but never collect with guessed settings.
        $extra = [];
        $configurationError = ['configuration_error' =>
            'Invalid saved NetFlow configuration. Review the displayed defaults and save this device before collection can resume.'];
    }

    $alarmSettings = json_decode((string) db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
        ['netflow_alarm_thresholds_' . (int) $id],
    ), true);
    $assignment = array_replace(
        icct_nms_netflow_defaults(),
        $row,
        $extra,
        array_intersect_key(is_array($alarmSettings) ? $alarmSettings : [], icct_nms_netflow_alarm_ranges()),
        $configurationError,
    );
    try {
        $assignment = array_replace($assignment, icct_nms_netflow_native_context((int) $id, $assignment));
        $assignment['interface_roles'] = array_column(icct_nms_netflow_detected_roles((int) $id), 'role', 'index');
    } catch (Throwable $error) {
        $assignment['configuration_error'] = $error->getMessage();
    }
    return $assignment;
}
function icct_nms_netflow_save($id, $host, $input)
{
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    icct_nms_netflow_store_assignment($id, $host, $input);
}

function icct_nms_netflow_store_assignment($id, $host, $input, ?array $onboardingSettings = null)
{
    $saved = icct_nms_netflow_assignment($id);
    $newAssignment = !$saved;
    if ($newAssignment) {
        // Discovery supplies the merged preset captured for this device, including on retries.
        require_once __DIR__ . '/../../shared/services/protocol_preset_service.php';
        $saved = $onboardingSettings ?? icct_nms_device_protocol_preset((int) $id, 'netflow');
    }
    $v = array_replace(icct_nms_netflow_defaults(), $saved, icct_nms_netflow_native_context((int) $id, $saved));
    if (array_key_exists('netflow_destination', $input) || array_key_exists('netflow_destination_port', $input)) {
        $address = $input['netflow_destination'] ?? $v['collector'];
        $port = $input['netflow_destination_port'] ?? $v['port'];
        if (is_string($address) && trim($address) === '') {
            $port = icct_backend_topology_integer($port, 1, 65535, 'Destination port');
            $v = array_replace($v, icct_nms_netflow_native_context((int) $id, ['port' => $port]), ['destination_mode' => 'automatic']);
        } else {
            $v = array_replace($v, icct_nms_netflow_destination($address, $port));
        }
    }
    $v = array_replace($v, icct_nms_netflow_transport($input['netflow_transport'] ?? $v['transport'] ?? 'udp', $input['netflow_version'] ?? $v['expected_version'] ?? 0));
    unset($v['configuration_error']);
    $source = $v['exporter_address'];
    $roles = [];
    foreach (icct_nms_netflow_detected_roles((int) $id) as $index=>$detected) {
        if (in_array($detected['role'], ['LAN','WAN'], true)) $roles[$index] = $detected;
    }
    $packed = inet_pton($source);
    if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        $packed = substr($packed, 12);
    }
    $source = inet_ntop($packed);
    if (
        db_fetch_cell_prepared(
            'SELECT host_id FROM plugin_icct_nms_netflow_devices WHERE exporter_address=? AND host_id<>?',
            [$source, (int) $id],
        )
    ) {
        throw new InvalidArgumentException(
            'That exporter IP is already assigned to another device.',
        );
    }
    icct_backend_category_execute('START TRANSACTION', []);
    try {
        icct_backend_category_execute(
            'INSERT INTO ' .
                ('plugin_icct_nms_netflow_devices(host_id,enabled,exporter_address,version,sampling_rate,' .
                    'active_timeout,inactive_timeout,updated_by,updated_at) ') .
                'VALUES(?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE ' .
                ('enabled=VALUES(enabled),exporter_address=VALUES(exporter_address),version=VALUES(version),' .
                    'sampling_rate=VALUES(sampling_rate),active_timeout=VALUES(active_timeout),' .
                    'inactive_timeout=VALUES(inactive_timeout),updated_by=VALUES(updated_by),updated_at=NOW()'),
            [
                (int) $id,
                icct_backend_protocol_enabled($id, 'netflow') ? 1 : 0,
                $source,
                (int) $v['version'],
                $v['sampling_rate'],
                $v['active_timeout'],
                $v['inactive_timeout'],
                icct_backend_current_user_id(),
            ],
        );
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['netflow_config_' . (int) $id, json_encode($v, JSON_THROW_ON_ERROR)],
        );
        if ($roles !== null) {
            icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
                ['netflow_interface_roles_' . (int) $id, json_encode($roles, JSON_THROW_ON_ERROR)]);
            $lan = $wan = [0];
            foreach ($roles as $index=>$role) {
                if ($role['role'] === 'WAN') $wan[] = (int) $index;
                else $lan[] = (int) $index;
            }
            // Zero means the exporter did not report an interface, so never classify it.
            $lan = implode(',', array_filter($lan)) ?: '-1';
            $wan = implode(',', array_filter($wan)) ?: '-1';
            icct_backend_category_execute("UPDATE plugin_icct_nms_netflow_flows SET traffic_scope=CASE WHEN input_if IN($wan) OR output_if IN($wan) THEN 'WAN' WHEN (input_if IN($lan) AND (output_if IN($lan) OR output_if=0)) OR (output_if IN($lan) AND input_if=0) THEN 'LAN' ELSE 'Unknown' END WHERE host_id=?", [(int) $id]);
        }
        require_once __DIR__ . '/netflow_native.php';
        if ($newAssignment) {
            require_once __DIR__ . '/netflow_template_selection.php';
            $selection = icct_nms_netflow_validate_selection(json_encode($saved['template_links'] ?? icct_nms_netflow_default_selection(), JSON_THROW_ON_ERROR));
            icct_nms_apply_protocol_device_template((int) $id, $selection);
            icct_backend_category_execute('INSERT IGNORE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
                ['netflow_template_selection_' . (int) $id, json_encode($selection, JSON_THROW_ON_ERROR)]);
        }
        icct_nms_netflow_native_bind((int) $id);
        icct_backend_category_execute('COMMIT', []);
    } catch (Throwable $e) {
        icct_backend_category_execute('ROLLBACK', []);
        throw $e;
    }
}
function icct_nms_netflow_remove($id)
{
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    icct_backend_category_execute('DELETE FROM plugin_icct_nms_netflow_devices WHERE host_id=?', [
        (int) $id,
    ]);
    icct_backend_category_execute('DELETE FROM plugin_icct_nms_meta WHERE meta_key IN (?,?,?)', [
        'netflow_config_' . (int) $id,
        'netflow_alarm_thresholds_' . (int) $id,
        'netflow_reception_' . (int) $id,
    ]);
}
function icct_nms_netflow_cidr($ip, $cidr)
{
    [$base, $bits] = explode('/', trim($cidr));
    $address = @inet_pton($ip);
    $network = @inet_pton($base);
    if (!$address || !$network || strlen($address) !== strlen($network)) {
        return false;
    }
    $bytes = intdiv((int) $bits, 8);
    $remainder = (int) $bits % 8;
    return substr($address, 0, $bytes) === substr($network, 0, $bytes) &&
        (!$remainder ||
            ((ord($address[$bytes]) ^ ord($network[$bytes])) & (255 << 8 - $remainder)) === 0);
}
function icct_nms_netflow_scope($record, $config)
{
    return icct_nms_netflow_interface_scope($record, $config['interface_roles'] ?? []);
}
function icct_nms_netflow_application($record)
{
    foreach (['application_name', 'nbar_app_name'] as $key) {
        if (!empty($record[$key])) {
            return ['name' => mb_substr((string) $record[$key], 0, 120), 'basis' => 'exporter'];
        }
    }
    foreach (['application_id', 'nbar_app_id'] as $key) {
        if (!empty($record[$key])) {
            return ['name' => 'Application ' . $record[$key], 'basis' => 'exporter'];
        }
    }
    // A transport service is an inference, never an exporter-reported application.
    $protocol = (int) ($record['proto'] ?? $record['protocol'] ?? 0);
    $transport = [6 => 'tcp', 17 => 'udp'][$protocol] ?? null;
    if ($transport !== null) {
        $services = [];
        foreach (['src_port', 'dst_port'] as $key) {
            $port = (int) ($record[$key] ?? 0);
            // Avoid assigning names to ephemeral or private application ports.
            if ($port > 0 && $port < 1024) {
                $service = getservbyport($port, $transport);
                if ($service !== false) $services[$service] = true;
            }
        }
        // DHCP uses a server/client pair of well-known service ports.
        if ($protocol === 17 && isset($services['bootps'], $services['bootpc'])) {
            return ['name' => 'DHCP', 'basis' => 'port-based service'];
        }
        if (count($services) === 1) {
            return ['name' => strtoupper(array_key_first($services)), 'basis' => 'port-based service'];
        }
    }
    return ['name' => 'Not reported', 'basis' => 'unreported'];
}
function icct_nms_netflow_normalize($r, $version, $config)
{
    $source = $r['src4_addr'] ?? ($r['src6_addr'] ?? '');
    $dest = $r['dst4_addr'] ?? ($r['dst6_addr'] ?? '');
    if (!filter_var($source, FILTER_VALIDATE_IP) || !filter_var($dest, FILTER_VALIDATE_IP)) {
        throw new RuntimeException('Decoded flow has invalid addresses.');
    }
    $source = inet_ntop(inet_pton($source));
    $dest = inet_ntop(inet_pton($dest));
    $first = strtotime($r['first'] ?? '');
    $last = strtotime($r['last'] ?? '');
    if (!$first || !$last || $last < $first) {
        throw new RuntimeException('Decoded flow has invalid timestamps.');
    }
    $app = icct_nms_netflow_application($r);
    $out = [
        'version' => (int) $version,
        'src_addr' => $source,
        'dst_addr' => $dest,
        'src_port' => (int) ($r['src_port'] ?? 0),
        'dst_port' => (int) ($r['dst_port'] ?? 0),
        'protocol' => (int) ($r['proto'] ?? 0),
        'tcp_flags' => (string) ($r['tcp_flags'] ?? ''),
        'input_if' => (int) ($r['input_snmp'] ?? 0),
        'output_if' => (int) ($r['output_snmp'] ?? 0),
        'bytes' => (int) ($r['in_bytes'] ?? 0) + (int) ($r['out_bytes'] ?? 0),
        'packets' => (int) ($r['in_packets'] ?? 0) + (int) ($r['out_packets'] ?? 0),
        'first_seen' => date('Y-m-d H:i:s', $first),
        'last_seen' => date('Y-m-d H:i:s', $last),
        'application' => $app['name'],
        'application_basis' => $app['basis'],
        'sampled' => !empty($r['sampled']) ? 1 : 0,
    ];
    if ($out['bytes'] < 0 || $out['packets'] < 0) {
        throw new RuntimeException('Invalid decoded flow counters.');
    }
    // Scale only when no sampling was advertised; nfdump has already scaled advertised samples.
    // Only decoder/exporter sampling evidence is used; no manual multiplier.
    if (!is_int($out['bytes']) || !is_int($out['packets'])) {
        throw new RuntimeException('Sampled flow counters exceed the supported range.');
    }
    $out['traffic_scope'] = icct_nms_netflow_scope($out, $config);
    return $out;
}

/** One parameterized filter is reused for totals, charts, rankings, table pages and CSV. */
/** Reuse the discovered interface inventory; never probe devices in a web request. */
function icct_nms_netflow_interfaces(int $id): array
{
    $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted=''", [$id]);
    $interfaces = [];
    foreach ($host ? icct_backend_ports_view($host)['ports'] : [] as $port) {
        $index = (int) ($port['index'] ?? 0);
        if (icct_nms_netflow_physical_port($port)) {
            $interfaces[$index] = $port['name'] ?: 'Interface ' . $index;
        }
    }
    ksort($interfaces, SORT_NUMERIC);
    return $interfaces;
}

/** In/out are relative to the exporter interface, not the transport service port. */
function icct_nms_netflow_interface_filter(int $id, array $input): array
{
    $value = $input['interface_index'] ?? '';
    $direction = $input['interface_direction'] ?? 'both';
    if (!is_scalar($value) || !in_array($direction, ['both', 'in', 'out'], true)) {
        throw new InvalidArgumentException('Choose a valid interface and direction.');
    }
    if ($value === '') return ['where' => '', 'args' => [], 'index' => 0, 'name' => ''];
    $index = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
    $interfaces = icct_nms_netflow_interfaces($id);
    if ($index === false || !isset($interfaces[$index])) {
        throw new InvalidArgumentException('Interface is no longer in the discovered inventory. Select it again.');
    }
    return [
        'where' => ['in' => 'input_if=?', 'out' => 'output_if=?', 'both' => '(input_if=? OR output_if=?)'][$direction],
        'args' => $direction === 'both' ? [$index, $index] : [$index],
        'index' => $index, 'name' => $interfaces[$index],
    ];
}

/** Match raw exporter indexes to the device's saved interface inventory. */
function icct_nms_netflow_record_interfaces(int $id): array
{
    $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted=''", [$id]);
    $snapshot = $host ? icct_backend_ports_view($host) : [];
    $names = [];
    foreach ($snapshot['ports'] ?? [] as $port) {
        $index = (int) ($port['index'] ?? 0);
        if ($index > 0) {
            $names[$index] = trim((string) ($port['name'] ?? ''));
        }
    }
    return ['names' => $names, 'verified' => !empty($snapshot['fresh']) && $names !== []];
}

/** Keep the list, record count and CSV on the same interface coverage criteria. */
function icct_nms_netflow_interface_coverage(string $coverage, array $inventory): array
{
    if ($coverage === '') return ['', []];
    if ($coverage === 'missing') return ['(input_if=0 OR output_if=0)', []];
    if ($coverage !== 'unmatched') {
        throw new InvalidArgumentException('Choose a valid interface coverage filter.');
    }
    if (!$inventory['verified']) return ['1=0', []];

    $indexes = array_keys($inventory['names']);
    $placeholders = implode(',', array_fill(0, count($indexes), '?'));
    return [
        "((input_if>0 AND input_if NOT IN ($placeholders)) OR (output_if>0 AND output_if NOT IN ($placeholders)))",
        array_merge($indexes, $indexes),
    ];
}

function icct_nms_netflow_filter($id, $input)
{
    icct_backend_require_device_access((int) $id);
    foreach (
        [
            'start',
            'end',
            'hours',
            'src_addr',
            'dst_addr',
            'protocol',
            'version',
            'dst_port',
            'traffic_scope',
            'interface_coverage',
            'application',
            'view',
            'event_severity',
            'archive_severity',
            'event_state',
            'top_n',
            'page',
            'size',
        ]
        as $key
    ) {
        if (isset($input[$key]) && !is_scalar($input[$key])) {
            throw new InvalidArgumentException('Use a single value for each flow filter.');
        }
    }
    $end =
        isset($input['end']) && $input['end'] !== '' ? strtotime((string) $input['end']) : time();
    $hours = (int) ($input['hours'] ?? 24);
    if (!in_array($hours, [1, 24, 168, 720], true)) {
        throw new InvalidArgumentException('Choose a supported flow time range.');
    }
    $start =
        isset($input['start']) && $input['start'] !== ''
            ? strtotime((string) $input['start'])
            : $end - $hours * 3600;
    if (!$end || !$start || $end < $start || $end - $start > 30 * 86400) {
        throw new InvalidArgumentException('Select a valid time range of up to 30 days.');
    }
    $where = ['host_id=?', 'last_seen>=?', 'last_seen<=?'];
    $args = [(int) $id, date('Y-m-d H:i:s', $start), date('Y-m-d H:i:s', $end)];
    foreach (['src_addr', 'dst_addr'] as $key) {
        if (($input[$key] ?? '') !== '') {
            $value = $input[$key];
            if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_IP)) {
                throw new InvalidArgumentException(
                    'Enter an exact source or destination IP address.',
                );
            }
            $where[] = $key . '=?';
            $args[] = inet_ntop(inet_pton($value));
        }
    }
    foreach (['protocol' => 255, 'version' => 10, 'dst_port' => 65535] as $key => $maximum) {
        if (($input[$key] ?? '') !== '') {
            $value = filter_var($input[$key], FILTER_VALIDATE_INT);
            if (
                $value === false ||
                $value < 0 ||
                $value > $maximum ||
                ($key === 'version' && !in_array($value, [5, 7, 9, 10], true))
            ) {
                throw new InvalidArgumentException('Invalid flow ' . $key);
            }
            $where[] = $key . '=?';
            $args[] = $value;
        }
    }
    if (($input['traffic_scope'] ?? '') !== '') {
        if (!in_array($input['traffic_scope'], ['LAN', 'WAN', 'Unknown'], true)) {
            throw new InvalidArgumentException('Choose a valid traffic scope.');
        }
        $where[] = 'traffic_scope=?';
        $args[] = $input['traffic_scope'];
    }
    if (($input['application'] ?? '') !== '') {
        $value = $input['application'];
        if (!is_string($value) || strlen($value) > 120) {
            throw new InvalidArgumentException('Invalid application filter.');
        }
        $where[] = 'application LIKE ?';
        $args[] = '%' . strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $where[count($where) - 1] .= " ESCAPE '!'";
    }
    $top = filter_var($input['top_n'] ?? 10, FILTER_VALIDATE_INT);
    if (!in_array($top, [10, 25, 50, 100], true)) throw new InvalidArgumentException('Choose 10, 25, 50 or 100 top entries.');
    $interface = icct_nms_netflow_interface_filter((int) $id, $input);
    if ($interface['where'] !== '') {
        $where[] = $interface['where'];
        array_push($args, ...$interface['args']);
    }
    $coverage = (string) ($input['interface_coverage'] ?? '');
    $recordInterfaces = ($input['view'] ?? '') === 'records' || $coverage === 'unmatched'
        ? icct_nms_netflow_record_interfaces((int) $id) : [];
    [$coverageWhere, $coverageArgs] = icct_nms_netflow_interface_coverage($coverage, $recordInterfaces);
    if ($coverageWhere !== '') {
        $where[] = $coverageWhere;
        array_push($args, ...$coverageArgs);
    }
    return ['where' => implode(' AND ', $where), 'args' => $args, 'start' => $start, 'end' => $end,
        'interface' => $interface, 'top_n' => $top, 'record_interfaces' => $recordInterfaces];
}
function icct_nms_netflow_rank_expressions(): array
{
    return [
        'hosts' => 'src_addr',
        'destinations' => 'dst_addr',
        'protocols' => 'protocol',
        'applications' => "CONCAT(application,' (',application_basis,')')",
        'conversations' => "CONCAT(src_addr,':',src_port,' → ',dst_addr,':',dst_port,' / ',protocol)",
    ];
}

function icct_nms_netflow_report_expressions(): array
{
    $expressions = icct_nms_netflow_rank_expressions();
    $expressions['hosts'] = 'talkers';
    unset($expressions['destinations']);
    return $expressions;
}

function icct_nms_netflow_rank_rows(
    array $filter, string $expression, int $limit, int $offset = 0, ?array $evidence = null,
): array {
    $columns = '';
    $args = $filter['args'];
    if ($evidence !== null) {
        [$unmatched, $indexes] = icct_nms_netflow_interface_coverage('unmatched', $evidence['interfaces']);
        $columns = ',SUM(input_if=0 OR output_if=0) AS interface_gaps';
        if ($evidence['interfaces']['verified']) {
            $columns .= ',SUM(' . $unmatched . ') AS unmatched_interfaces';
        }
        $indicators = $evidence['indicators'];
        if ($indicators) {
            $marks = implode(',', array_fill(0, count($indicators), '?'));
            $columns .= ",SUM(src_addr IN ($marks) OR dst_addr IN ($marks)) AS indicator_matches";
        }
        $args = array_merge($indexes, $indicators, $indicators, $args);
    }
    $grouped = static fn(string $field, string $role = '') =>
        'SELECT ' . $field . ' AS label' . $role . ',SUM(bytes) AS bytes,SUM(packets) AS packets,COUNT(*) AS flows' .
        ',UNIX_TIMESTAMP(MAX(last_seen)) AS last_epoch' . $columns .
        ' FROM plugin_icct_nms_netflow_flows WHERE ' . $filter['where'] . ' GROUP BY ' . $field;
    $order = ' ORDER BY bytes DESC,label';
    if ($expression === 'talkers') {
        $sql = $grouped('src_addr', ",'Source' AS talker_role") . ' UNION ALL ' .
            $grouped('dst_addr', ",'Destination' AS talker_role");
        $args = array_merge($args, $args);
        $order .= ',talker_role';
    } else {
        $sql = $grouped($expression);
    }
    $rows = db_fetch_assoc_prepared($sql . $order . ' LIMIT ' . $limit . ' OFFSET ' . $offset, $args);
    if ($rows === false) {
        throw new RuntimeException('Unable to read the NetFlow traffic breakdown.');
    }
    return $rows;
}

function icct_nms_netflow_rankings($filter, ?array $groups = null)
{
    $rankings = [];
    foreach (icct_nms_netflow_rank_expressions() as $name => $expression) {
        if ($groups !== null && !in_array($name, $groups, true)) continue;
        $rankings[$name] = icct_nms_netflow_rank_rows($filter, $expression, (int) ($filter['top_n'] ?? 10));
    }
    return $rankings;
}

function icct_nms_netflow_pager(int $total, int $size, $requested): array
{
    $pages = max(1, (int) ceil($total / $size));
    $page = max(1, min($pages, filter_var($requested, FILTER_VALIDATE_INT) ?: 1));
    return ['page' => $page, 'pages' => $pages, 'total' => $total, 'size' => $size];
}

function icct_nms_netflow_chart($where, $args, int $interval)
{
    return db_fetch_assoc_prepared(
        'SELECT FLOOR(UNIX_TIMESTAMP(last_seen)/' . $interval . ')*' . $interval .
            ' AS epoch,traffic_scope,SUM(bytes)*8/' . $interval . ' AS bps ' .
            'FROM plugin_icct_nms_netflow_flows WHERE ' . $where . ' GROUP BY epoch,traffic_scope ORDER BY epoch',
        $args,
    );
}

/** Shared event criteria for the on-screen history and complete CSV report. */
function icct_nms_netflow_event_filter($id, $input, $filter): array
{
    $eventWhere = ['e.host_id=?'];
    $eventArgs = [(int) $id];
    $eventWhere[] = 'e.updated_at BETWEEN ? AND ?';
    $eventArgs[] = date('Y-m-d H:i:s', $filter['start']);
    $eventArgs[] = date('Y-m-d H:i:s', $filter['end']);
    foreach (
        [
            'severity' => ['Critical', 'Major', 'Minor', 'Warning', 'Information'],
            'state' => ['Active', 'Resolved'],
        ]
        as $column => $choices
    ) {
        $value = $input['event_' . $column] ?? '';
        if ($value === '') {
            continue;
        }
        if (!in_array($value, $choices, true)) {
            throw new InvalidArgumentException('Choose a valid anomaly ' . $column . '.');
        }
        $eventWhere[] = 'e.' . $column . '=?';
        $eventArgs[] = $value;
    }
    $type = $input['event_type'] ?? '';
    $types = [
        'dos' => ["%flood%"], 'scan' => ['Possible network scan:%'],
        'malware' => ['Possible worm-like%', 'Suspected malware-associated%'],
        'overuse' => ['Unusually high bandwidth:%', 'High port utilization%'],
        'custom' => [],
    ];
    if ($type !== '') {
        if (!is_string($type) || !array_key_exists($type, $types)) throw new InvalidArgumentException('Choose a valid alert type.');
        if ($type === 'custom') $eventWhere[] = "e.event_key LIKE 'rule\_%'";
        else {
            $eventWhere[] = '(' . implode(' OR ', array_fill(0, count($types[$type]), 'e.message LIKE ?')) . ')';
            array_push($eventArgs, ...$types[$type]);
        }
    }
    return [$eventWhere, $eventArgs];
}

/** Current chart-backed findings, separate from retained flow incident history. */
function icct_nms_netflow_graph_alerts(int $id): ?array
{
    if (db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
        ['netflow_graph_alarm_cutover_' . $id]) !== '1') {
        return null;
    }
    require_once __DIR__ . '/../../../fcaps/services/fcaps_service.php';
    $host = db_fetch_row_prepared('SELECT * FROM host WHERE id=?', [$id]);
    if (!$host) return null;
    $rules = icct_nms_fault_rules($id);
    $sources = [];
    foreach (icct_nms_fault_catalogue() as $item) {
        if ($item['protocol'] === 'netflow') {
            $sources[$item['template_id'] . ':' . $item['metric_id']] = true;
        }
    }
    $alerts = [];
    $evaluated = 0;
    $unknown = 0;
    foreach (icct_nms_fault_observations($host, true) as $observation) {
        $rule = $rules[$observation['rule']] ?? [];
        if (($rule['source'] ?? '') !== 'rrd' || empty($rule['enabled'])
            || !isset($sources[$rule['template_id'] . ':' . $rule['metric_id']])) continue;
        $state = $observation['state'];
        if ($state === 'Unknown' || $state === 'Disabled') {
            $unknown++;
            continue;
        }
        $evaluated++;
        if ($state !== 'Normal') {
            $alerts[] = ['name' => $rule['name'], 'severity' => $state,
                'graph_id' => (int) $observation['graph_id'], 'value' => $observation['value'],
                'units' => $rule['units'] ?? '', 'description' => $rule['description'] ?? '',
                'fix' => $rule['corrective_action'] ?? ''];
        }
    }
    return ['alerts' => $alerts, 'evaluated' => $evaluated, 'unknown' => $unknown];
}

function icct_nms_netflow_read($id, $input)
{
    $filter = icct_nms_netflow_filter($id, $input);
    $view = $input['view'] ?? '';
    if ($view === 'overview' || $view === 'overuse') {
        require_once __DIR__ . '/netflow_rrd.php';
        $page = filter_var($input['archive_page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        return [
            'archive' => icct_nms_netflow_rrd_report((int) $id, $filter['start'], $filter['end'],
                $view === 'overuse' ? 'port_util_peak' : null, $page, (string) ($input['archive_severity'] ?? '')),
            'range' => [$filter['start'], $filter['end']],
        ] + icct_nms_netflow_reception($id);
    }
    $where = $filter['where'];
    $args = $filter['args'];
    $size = (int) ($input['size'] ?? 10);
    if (!in_array($size, [10, 25, 50, 100], true)) {
        $size = 10;
    }
    $totals = db_fetch_row_prepared(
        'SELECT COUNT(*) AS flows,COALESCE(SUM(bytes),0) AS bytes,COALESCE(SUM(packets),0) AS ' .
            'packets,COUNT(DISTINCT src_addr) AS sources,MAX(last_seen) AS latest,' .
            "SUM(input_if=0 AND output_if=0) AS missing_interfaces,SUM(application_basis='exporter') AS identified_applications,SUM(traffic_scope='Unknown') AS unclassified FROM " .
            'plugin_icct_nms_netflow_flows WHERE ' .
            $where,
        $args,
    );
    $pages = max(1, (int) ceil($totals['flows'] / $size));
    $page = max(1, min($pages, (int) ($input['page'] ?? 1)));
    $offset = ($page - 1) * $size;
    $rows = $view === '' || $view === 'records' ? db_fetch_assoc_prepared(
        'SELECT *,UNIX_TIMESTAMP(received_at) AS received_epoch,UNIX_TIMESTAMP(first_seen) AS first_epoch,UNIX_TIMESTAMP(last_seen) AS last_epoch FROM plugin_icct_nms_netflow_flows WHERE ' .
            $where .
            ' ORDER BY last_seen DESC,id DESC LIMIT ' .
            $size .
            ' OFFSET ' .
            $offset,
        $args,
    ) : [];
    $reports = icct_nms_netflow_report_expressions();
    $expression = $reports[$view] ?? null;
    $indicators = $view === 'records' || $expression !== null ? icct_nms_netflow_threat_ips($id) : [];
    $recordIndicators = [];
    if ($view === 'records' && $indicators) {
        $indicatorSet = array_fill_keys($indicators, true);
        foreach ($rows ?: [] as $row) {
            $matched = array_values(array_filter(['src_addr', 'dst_addr'], static fn ($field) => isset($indicatorSet[$row[$field]])));
            if ($matched) $recordIndicators[$row['id']] = $matched;
        }
    }
    $rankEvidence = $expression !== null ? [
        'interfaces' => icct_nms_netflow_record_interfaces((int) $id),
        'indicators' => $indicators,
    ] : null;
    $rankings = $view === '' ? icct_nms_netflow_rankings($filter) : [];
    $rankingPages = [];
    if ($expression !== null) {
        $countExpression = $view === 'hosts'
            ? 'COUNT(DISTINCT src_addr) + COUNT(DISTINCT dst_addr)'
            : 'COUNT(DISTINCT ' . $expression . ')';
        $count = db_fetch_cell_prepared(
            'SELECT ' . $countExpression . ' FROM plugin_icct_nms_netflow_flows WHERE ' . $where,
            $args,
        );
        $pager = icct_nms_netflow_pager((int) $count, $filter['top_n'], $input[$view . '_page'] ?? 1);
        $rankingPages[$view] = $pager;
        $rankings[$view] = icct_nms_netflow_rank_rows(
            $filter, $expression, $pager['size'], ($pager['page'] - 1) * $pager['size'], $rankEvidence,
        );
    }
    $chartInterval = max(300, (int) ceil(($filter['end'] - $filter['start']) / 300 / 300) * 300);
    $chart = isset($input['view']) ? [] : icct_nms_netflow_chart($where, $args, $chartInterval);
    $live = $view === '' && ($input['live'] ?? '') === '1';
    if ($live) require_once __DIR__ . '/../../../shared/services/device_readings.php';
    $events = [];
    $eventPager = null;
    if ($view === '' || $view === 'anomalies') {
        [$eventWhere, $eventArgs] = icct_nms_netflow_event_filter($id, $input, $filter);
        $eventCriteria = implode(' AND ', $eventWhere);
        $eventLimit = 100;
        $eventOffset = 0;
        if ($view === 'anomalies') {
            $count = db_fetch_cell_prepared(
                'SELECT COUNT(*) FROM plugin_icct_nms_netflow_events e WHERE ' . $eventCriteria,
                $eventArgs,
            );
            $eventPager = icct_nms_netflow_pager((int) $count, $size, $input['events_page'] ?? 1);
            $eventLimit = $eventPager['size'];
            $eventOffset = ($eventPager['page'] - 1) * $eventLimit;
        }
        $events = db_fetch_assoc_prepared(
            'SELECT e.*,a.alarm_key,UNIX_TIMESTAMP(e.opened_at) AS opened_epoch,' .
            'UNIX_TIMESTAMP(e.updated_at) AS updated_epoch FROM plugin_icct_nms_netflow_events e ' .
            "LEFT JOIN plugin_icct_nms_alarms a ON a.alarm_key=SHA2(CONCAT('netflow:',e.host_id,':',e.event_key),256) " .
            'AND a.host_id=e.host_id WHERE ' .
            $eventCriteria .
            ' ORDER BY e.updated_at DESC,e.id DESC LIMIT ' . $eventLimit . ' OFFSET ' . $eventOffset,
            $eventArgs,
        );
        if ($events === false) {
            throw new RuntimeException('Unable to read NetFlow findings.');
        }
        foreach ($events as &$event) {
            $event['affected_ips'] = icct_nms_netflow_finding_ips($event['message']);
        }
        unset($event);
    }
    $reception = icct_nms_netflow_reception($id);
    return [
        'bandwidth_limit_mbps' => icct_nms_netflow_assignment($id)['bandwidth_limit_mbps'] ?? null,
        'port_monitoring' => $filter['interface']['index'] ? (icct_nms_netflow_port_monitoring((int) $id)[$filter['interface']['index']] ?? null) : null,
        'interface_reading' => $filter['interface']['index']
            ? icct_nms_link_reading($id, $filter['interface']['name'], $filter['interface']['index']) : null,
        'totals' => $totals,
        'live_readings' => $live ? icct_nms_visible_flow_readings((int) $id) : null,
        'rankings' => $rankings,
        'ranking_pages' => $rankingPages,
        'chart' => $chart,
        'chart_interval' => $chartInterval,
        'rows' => $rows,
        'record_interfaces' => $filter['record_interfaces'],
        'record_indicators' => $recordIndicators,
        'ranking_checks' => $rankEvidence === null ? [] : [
            'unmatched_interfaces' => $rankEvidence['interfaces']['verified'],
            'indicator_matches' => $rankEvidence['indicators'] !== [],
        ],
        'graph_alerts' => $view === 'anomalies' ? icct_nms_netflow_graph_alerts((int) $id) : null,
        'events' => $events,
        'event_pager' => $eventPager,
        'anomaly_check' => json_decode((string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
            ['netflow_anomaly_check_' . (int) $id],
        ), true),
        'page' => $page,
        'pages' => $pages,
        'size' => $size,
        'range' => [$filter['start'], $filter['end']],
        'loopback_exporter' => $reception['assignment'] &&
            icct_nms_netflow_is_loopback($reception['assignment']['exporter_address']),
    ] + $reception;
}

function icct_nms_netflow_reception($id, bool $details = false): array
{
    $worker =
        json_decode(
            (string) db_fetch_cell_prepared(
                'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
                [
                    'netflow_worker_' .
                    (int) db_fetch_cell_prepared('SELECT poller_id FROM host WHERE id=?', [
                        (int) $id,
                    ]),
                ],
            ),
            true,
        ) ?:
        [];
    $assignment = icct_nms_netflow_assignment($id);
    $state = db_fetch_row_prepared(
        'SELECT *,UNIX_TIMESTAMP(last_data_at) AS last_data_epoch FROM plugin_icct_nms_netflow_state WHERE host_id=?',
        [(int) $id],
    );
    $enabled =
        $assignment && $assignment['enabled'] && icct_backend_protocol_enabled($id, 'netflow');
    $fresh = $worker && time() - (int) $worker['heartbeat'] < 90;
    $port = (int) ($assignment['port'] ?? 0);
    $listenerKey = (($assignment['transport'] ?? 'udp') === 'tcp' ? 'tcp-' : '') . $port;
    $bind = $fresh && $enabled ? ($worker['listener_bindings'][$listenerKey] ?? null) : null;
    $listenerFailed =
        $assignment &&
        in_array(
            (string) $listenerKey,
            array_map('strval', $worker['failed_ports'] ?? []),
            true,
        );
    $noFlowTimeout = max(2 * icct_nms_netflow_poll_interval((int) $id) + 30,
        240);
    $lastData = (int) ($state['last_data_epoch'] ?? 0);
    $dataAge = time() - $lastData;
    $health = !$assignment
        ? 'Not configured'
        : (!$enabled
            ? 'Disabled'
            : (!$fresh
                ? 'Collector unavailable'
                : ($listenerFailed
                    ? 'Collector listener error'
                    : (($state['status'] ?? '') === 'error'
                        ? 'Import error'
                        : ($lastData > 0 && $dataAge >= 0 && $dataAge <= $noFlowTimeout
                            ? 'Receiving'
                            : 'Waiting for flows')))));
    $observed = null;
    if ($details && $assignment) {
        $observation = json_decode((string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
            ['netflow_reception_' . (int) $id],
        ), true);
        if (($observation['source'] ?? null) === $assignment['exporter_address'] &&
            ($observation['port'] ?? null) === $port) {
            $observed = $observation;
        }
    }
    return [
        'detected' => $assignment ? icct_nms_netflow_observed_settings((int) $id, $assignment) : [],
        'observation' => $observed,
        'health' => $health,
        'last_data_epoch' => $lastData,
        'error' => $state['last_error'] ?? '',
        'listener' => $bind,
        'listener_status' => !$enabled ? $health : ($bind !== null ? 'Running' : (
            $fresh && !$listenerFailed ? 'Awaiting listener confirmation' : $health
        )),
        'no_flow_timeout' => $noFlowTimeout,
        'assignment' => $assignment ? array_intersect_key($assignment, array_flip([
            'exporter_address', 'version', 'collector', 'port', 'active_timeout',
            'inactive_timeout', 'sampling_rate', 'lan_cidrs', 'wan_interfaces',
        ])) : null,
    ];
}

function icct_nms_netflow_topology($id)
{
    $a = icct_nms_netflow_assignment($id);
    if (!$a) {
        return null;
    }
    $state = db_fetch_row_prepared(
        'SELECT status,last_data_at,total_flows,anomaly_status FROM plugin_icct_nms_netflow_state WHERE host_id=?',
        [(int) $id],
    );
    return [
        'enabled' => !empty($a['enabled']) && icct_backend_protocol_enabled($id, 'netflow'),
        'exporter' => $a['exporter_address'],
        'collector' => $a['collector'] . ':' . $a['port'],
        'last_data' => $state['last_data_at'] ?? 'No flows received',
        'flows' => (int) ($state['total_flows'] ?? 0),
        'anomalies' => (int) db_fetch_cell_prepared(
            "SELECT COUNT(*) FROM plugin_icct_nms_netflow_events WHERE host_id=? AND state='Active'",
            [(int) $id],
        ),
    ];
}

/** Historical fallback is separate from live values and never feeds alarm evaluation. */
function icct_nms_netflow_last_readings($id)
{
    $latest = (int) db_fetch_cell_prepared(
        'SELECT UNIX_TIMESTAMP(MAX(last_seen)) FROM plugin_icct_nms_netflow_flows WHERE host_id=?',
        [(int) $id]
    );
    return $latest > 0 && $latest < time() - 300
        ? icct_nms_netflow_live_readings($id, $latest) : null;
}

/** Current UI values are the same physical sample returned to the native Cacti data source. */
function icct_nms_netflow_sample_hash(array $assignment): string
{
    return hash('sha256', json_encode(array_intersect_key($assignment, array_flip([
        'exporter_address','collector','port','transport','expected_version','interface_roles'
    ])), JSON_THROW_ON_ERROR));
}
function icct_nms_netflow_native_current(int $id, bool $requireFresh = true): array
{
    $empty = ['values'=>[], 'flows'=>0, 'latest_epoch'=>0, 'observed_epoch'=>null, 'health'=>'Not collected'];
    $host = db_fetch_row_prepared("SELECT disabled,deleted FROM host WHERE id=?", [$id]);
    $assignment = icct_nms_netflow_assignment($id);
    if (!$host || $host['disabled'] !== '' || $host['deleted'] !== '' || !$assignment || !$assignment['enabled'] ||
        !icct_backend_protocol_enabled($id, 'netflow')) return array_replace($empty, ['health'=>'Disabled']);
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['netflow_sample_' . $id]);
    if (!$raw) return $empty;
    $sample = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (($sample['configuration'] ?? '') !== icct_nms_netflow_sample_hash($assignment)) return array_replace($empty, ['health'=>'Settings changed']);
    $step = icct_nms_netflow_sample_interval($id);
    $cadence = icct_nms_effective_poll_interval(icct_nms_poller_seconds(), $step);
    $age = time() - (int) ($sample['observed_epoch'] ?? 0);
    if ($requireFresh && ($age < 0 || $age > 2 * $cadence + 30)) return array_replace($empty, ['health'=>'Stale', 'observed_epoch'=>$sample['observed_epoch'] ?? null]);
    require_once __DIR__ . '/netflow_rrd.php';
    $rrd = icct_nms_netflow_rrd_current($id, $step, $requireFresh);
    if (!$rrd['values']) return array_replace($empty, ['health'=>$rrd['observed_epoch'] ? 'Stale' : 'Waiting for RRD', 'observed_epoch'=>$rrd['observed_epoch']]);
    $sample['values'] = $rrd['values'];
    $sample['observed_epoch'] = $rrd['observed_epoch'];
    $sample['values']['distributed_syn_rate'] = $sample['values']['distributed_syn'] ?? null;
    $sample['flows'] = $sample['values']['flows'] ?? 0;
    $sample['latest_epoch'] = isset($sample['values']['flow_age']) ? max(0, $rrd['observed_epoch'] - (int)$sample['values']['flow_age']) : 0;
    $sample['source'] = 'RRD';
    if (time() - $rrd['observed_epoch'] > 2 * $cadence + 30) $sample['health'] = 'Stale';
    if (empty($sample['values']['collector_ok'])) $sample['health'] = 'Collector unavailable';
    unset($sample['configuration']);
    return $sample;
}

function icct_nms_netflow_sample_interval(int $id): int
{
    $binding = json_decode((string) db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['netflow_native_' . $id]), true);
    $step = (int) db_fetch_cell_prepared('SELECT rrd_step FROM data_template_data WHERE local_data_id=?', [(int) ($binding['local_data_id'] ?? 0)]);
    $step = $step > 0 ? $step : icct_nms_poller_seconds();
    return $step;
}

/** Keep RRD resolution separate from the effective collection/freshness cadence. */
function icct_nms_netflow_poll_interval(int $id): int
{
    return icct_nms_effective_poll_interval(icct_nms_poller_seconds(), icct_nms_netflow_sample_interval($id));
}
