<?php

require_once __DIR__ . '/../../../../ports/services/port_evidence.php';
require_once __DIR__ . '/../../../../protocols/shared/services/backend/discovery_management_addresses.php';

/** Validate an ad hoc target without creating or changing a managed device. */
function icct_backend_general_diagnosis_context(array $input, int $collector): array
{
    $target = $input['address'] ?? '';
    if (!is_string($target) || !filter_var(trim($target), FILTER_VALIDATE_IP)) {
        throw new InvalidArgumentException('Enter a valid IPv4 or IPv6 address.');
    }
    $target = inet_ntop(inet_pton(trim($target)));
    $tools = $input['diagnostic_tools'] ?? [];
    if (!is_array($tools) || !$tools) {
        throw new InvalidArgumentException('Select at least one diagnostic method.');
    }
    foreach ($tools as $tool) {
        if (!is_string($tool) || !isset(icct_backend_diag_labels()[$tool])) {
            throw new InvalidArgumentException('Unsupported diagnostic method.');
        }
    }
    if (in_array('arp', $tools, true) && filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        throw new InvalidArgumentException('ARP supports IPv4 only. For IPv6, select another diagnostic method.');
    }
    foreach (['ping_count', 'trace_hops', 'bandwidth_seconds', 'pathchar_hops', 'pathchar_timeout'] as $field) {
        if (isset($input[$field]) && filter_var($input[$field], FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException('Diagnostic limits must be whole numbers.');
        }
    }
    // Only shared numeric parameters are accepted; target, collector and scope are server-owned.
    $profile = icct_backend_diag_profile_validate([
        'diagnostic_profile_name' => 'General Diagnosis',
        'diagnostic_tools' => $tools,
    ] + array_intersect_key($input, array_flip([
        'ping_count', 'trace_hops', 'bandwidth_seconds', 'pathchar_hops', 'pathchar_timeout',
    ])));
    return [
        'host_id' => 0,
        'hostname' => $target,
        'poller_id' => $collector,
        'scope' => 'general',
    ] + $profile;
}

function icct_backend_general_diagnosis_run(array $input, string $tool): int
{
    icct_backend_require_management(3);
    $row = icct_backend_general_diagnosis_context($input, icct_backend_inventory_collector_id());
    if (!in_array($tool, icct_backend_diag_tools($row['tools']), true)) {
        throw new InvalidArgumentException('Select the diagnostic method before running it.');
    }
    return icct_backend_diag_submit($row, $tool, json_encode($row, JSON_THROW_ON_ERROR));
}

/** Revalidate the stored request at execution time; browser input never becomes command arguments. */
function icct_backend_general_diagnosis_job_context(array $job): array
{
    $saved = json_decode((string) ($job['request_json'] ?? ''), true);
    if ((int) $job['host_id'] !== 0 || !is_array($saved) || ($saved['scope'] ?? '') !== 'general') {
        throw new RuntimeException('Invalid general diagnostic request.');
    }
    $row = icct_backend_general_diagnosis_context([
        'address' => $saved['hostname'] ?? '',
        'diagnostic_tools' => icct_backend_diag_tools($saved['tools'] ?? ''),
    ] + $saved, (int) $job['poller_id']);
    if (!in_array($job['tool'], icct_backend_diag_tools($row['tools']), true)) {
        throw new RuntimeException('Diagnostic method is not part of this request.');
    }
    return $row;
}

/** Discovery readings use existing poller observations and the current account's device access. */
function icct_nms_general_discovery_labels(): array
{
    return [
        'discovery_snmp' => 'SNMP interfaces',
        'discovery_lldp' => 'LLDP neighbours',
        'discovery_cdp' => 'CDP neighbours',
        'discovery_arp' => 'Device ARP / IP neighbours',
        'discovery_fdb' => 'MAC forwarding table (FDB)',
    ];
}

function icct_nms_general_discovery_read($address, string $tool): array
{
    if (!isset(icct_nms_general_discovery_labels()[$tool]) ||
        !is_string($address) || !filter_var(trim($address), FILTER_VALIDATE_IP)) {
        throw new InvalidArgumentException('Select a discovery protocol and enter a valid device IP address.');
    }
    $target = inet_ntop(inet_pton(trim($address)));
    $packed = inet_pton($target);
    $user = icct_backend_current_user_id();
    $matches = array_values(array_filter(icct_backend_nd_hosts(), static fn($host) =>
        filter_var($host['hostname'], FILTER_VALIDATE_IP) &&
        inet_pton($host['hostname']) === $packed &&
        is_device_allowed((int) $host['id'], $user)
    ));
    if (count($matches) !== 1) {
        throw new InvalidArgumentException('Enter the IP of one accessible device with a saved discovery assignment.');
    }
    $host = $matches[0];
    icct_backend_require_device_access((int) $host['id']);
    $protocol = $tool === 'discovery_snmp' ? 'identity' : substr($tool, strlen('discovery_'));
    if (empty($host['enabled']) || empty($host['collection_enabled']) ||
        !icct_backend_protocol_enabled($host['id'], 'snmp') ||
        ($protocol !== 'identity' && !in_array($protocol, icct_backend_nd_host_methods($host), true))
    ) {
        throw new InvalidArgumentException('Enable this discovery collection for the device before viewing readings.');
    }
    $snapshot = db_fetch_row_prepared(
        'SELECT status,succeeded_at,config_hash,data_json,error FROM plugin_icct_nms_discovery_snapshots WHERE host_id=? AND protocol=?',
        [(int) $host['id'], $protocol],
    );
    $sameSettings = $snapshot && hash_equals(icct_backend_nd_hash($host), (string) $snapshot['config_hash']);
    $data = $sameSettings && !empty($snapshot['succeeded_at']) ? json_decode($snapshot['data_json'], true) : [];
    [$headers, $rows] = icct_nms_general_discovery_table($protocol, is_array($data) ? $data : []);
    $message = !$sameSettings || empty($snapshot['succeeded_at'])
        ? 'The poller has no successful observation for the current settings.'
        : ($rows ? 'Last successful observation from the assigned poller.' : 'The last successful observation contained no entries.');
    $error = $sameSettings && $snapshot['status'] === 'failed'
        ? (string) $snapshot['error']
        : ($protocol === 'identity' ? ($data['interface_error'] ?? '') : '');
    $collector = db_fetch_cell_prepared('SELECT name FROM poller WHERE id=?', [(int) $host['poller_id']]);
    $result = [
        'target' => $target,
        'execution_host' => $collector,
        'discovery_message' => $message,
        'discovery_error' => $error,
        'discovery_collected' => $sameSettings ? $snapshot['succeeded_at'] : null,
        'discovery_table' => [icct_nms_general_discovery_labels()[$tool], $headers, $rows],
    ];
    $result['output'] = json_encode([
        'target' => $target, 'collector' => $collector, 'message' => $message,
        'error' => $error, 'last_success' => $result['discovery_collected'],
        'columns' => $headers, 'rows' => $rows,
    ], JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    return $result;
}

function icct_nms_general_discovery_table(string $protocol, array $data): array
{
    if ($protocol === 'identity') {
        $rows = array_map(static fn($port) => [
            $port['index'] ?? '', $port['name'] ?? '', $port['description'] ?? '',
            icct_nms_port_state_label($port['admin'] ?? null), icct_nms_port_state_label($port['oper'] ?? null),
            !empty($port['high_speed_mbps']) ? $port['high_speed_mbps']
                : (!empty($port['speed_bps']) ? $port['speed_bps'] / 1000000 : ''),
        ], array_values($data['interfaces'] ?? []));
        return [['ifIndex', 'Interface', 'Description', 'Admin status', 'Link status', 'Speed (Mb/s)'], $rows];
    }
    if (in_array($protocol, ['lldp', 'cdp'], true)) {
        $neighbors = array_filter($data['neighbors'] ?? [], static fn($peer) => $peer['present'] ?? true);
        $rows = array_map(static fn($peer) => [
            $peer['local_port'] ?? '', $peer['remote_name'] ?? $peer['peer_label'] ?? '',
            $peer['remote_port'] ?? '',
            implode(', ', icct_nms_management_addresses($peer['management_addresses'] ?? [])),
        ], array_values($neighbors));
        return [['Local port', 'Neighbour', 'Remote port', 'Management IP'], $rows];
    }
    if ($protocol === 'arp') {
        $rows = array_map(static fn($entry) => [
            $entry['interface'] ?? '', $entry['ifindex'] ?? '', $entry['ip'] ?? '',
            $entry['mac'] ?? '', $entry['neighbor_state'] ?? $entry['state'] ?? '',
        ], $data['endpoints'] ?? []);
        return [['Interface', 'ifIndex', 'IP address', 'MAC address', 'State'], $rows];
    }
    $rows = array_map(static fn($entry) => [
        $entry['interface'] ?? '', $entry['ifindex'] ?? '', $entry['bridge_port'] ?? '',
        $entry['mac'] ?? '', implode(', ', $entry['vlans'] ?? []), $entry['state'] ?? '',
    ], $data['endpoints'] ?? []);
    return [['Interface', 'ifIndex', 'Bridge port', 'Learned MAC', 'VLANs', 'State'], $rows];
}
