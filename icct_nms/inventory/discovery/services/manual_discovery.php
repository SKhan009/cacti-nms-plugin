<?php
/** Single-address discovery uses the existing collector queue and Cacti credential sets. */
function icct_nms_manual_input(array $input): array
{
    $ip = $input['address'] ?? null;
    if (!is_string($ip) || !filter_var(trim($ip), FILTER_VALIDATE_IP)) {
        throw new InvalidArgumentException('Enter exactly one IPv4 or IPv6 address (no range or CIDR).');
    }
    $ip = inet_ntop(inet_pton(trim($ip)));
    $snmp = $input['snmp_id'] ?? '0';
    if (!is_scalar($snmp) || !ctype_digit((string) $snmp)) {
        throw new InvalidArgumentException('Choose a Cacti SNMP credential set.');
    }
    $methods = ['icmp', 'ports'];
    if ((int) $snmp > 0) {
        $methods = array_merge($methods, ['snmp', 'cdp', 'lldp', 'arp', 'fdb', 'routes']);
    }
    return [
        'name' => 'Manual discovery: ' . $ip,
        'ranges' => $ip,
        'manual_single' => true,
        'methods' => $methods,
        'ports' => '22,80,443',
        'poller_id' => $input['poller_id'] ?? '',
        'site_id' => 0,
        'snmp_id' => $snmp,
        'timeout_ms' => 1000,
        'run_limit' => 300,
    ];
}

function icct_nms_manual_assert_device_access(string $address, array $evidence = []): array
{
    $ids = icct_nms_scan_existing($address, $evidence);
    foreach ($ids as $id) icct_backend_require_device_access($id);
    return $ids;
}

/** A manual job is a private view of an existing scan, not a new network or host. */
function icct_nms_manual_result(int $id): array
{
    $job = icct_nms_scan_job($id);
    $settings = json_decode($job['config_json'], true, 32, JSON_THROW_ON_ERROR);
    if (empty($settings['manual_single']) || (int) $job['requested_by'] !== icct_backend_current_user_id() ||
        (int) $job['total'] !== 1 || !empty($job['network_id'])) {
        throw new InvalidArgumentException('Manual discovery result is unavailable.');
    }
    $row = db_fetch_row_prepared('SELECT id,address FROM plugin_icct_nms_scan_results WHERE job_id=?', [$id]);
    if (!$row) throw new RuntimeException('Manual discovery result is unavailable.');
    $result = icct_nms_scan_result($row['id']);
    $matches = icct_nms_manual_assert_device_access($row['address'], $result['evidence']);
    if (!empty($result['linked_host'])) {
        icct_backend_require_device_access((int) $result['linked_host']);
        $matches = array_values(array_unique(array_merge($matches, [(int) $result['linked_host']])));
    }
    return [$job, $result, $settings, $matches];
}

function icct_nms_manual_outcome(array $job, array $result): array
{
    if (in_array($job['state'], ['queued','running'], true)) return ['In progress', 'is-info'];
    if ($result['state'] !== 'observed') return ['Incomplete / failed', ''];
    if (!empty($result['evidence']['reachable'])) return ['Discovered', 'is-good'];
    if (!empty($result['evidence']['method_errors'])) return ['No confirmed response / checks incomplete', ''];
    return ['Not discovered (no response)', ''];
}

/** Never equate an open TCP port or an empty SNMP table with protocol support. */
function icct_nms_manual_method_result(string $method, array $settings, array $result): array
{
    if (!in_array($method, $settings['methods'], true)) return ['Not checked', 'Select an SNMP credential set for table discovery.'];
    if ($result['state'] !== 'observed') return ['Not completed', ''];
    $e = $result['evidence'];
    if (isset($e['method_errors'][$method])) return ['Unconfirmed', (string) $e['method_errors'][$method]];
    if ($method === 'icmp') return !empty($e['icmp']) ? ['Responding', 'Cacti ICMP reachability'] : ['No response', ''];
    if ($method === 'snmp') return !empty($e['snmp']) ? ['Responding', 'SNMP identity returned'] : ['Unconfirmed', 'No SNMP identity returned.'];
    if ($method === 'ports') {
        $open = $e['ports']['open'] ?? [];
        return $open ? ['Responding', 'Open TCP: ' . implode(', ', $open)] : ['Unconfirmed', 'No tested TCP port responded.'];
    }
    if (!array_key_exists($method, $e['neighbors'] ?? [])) return ['Not checked', 'No table evidence collected.'];
    $count = (int) ($e['observation_counts'][$method] ?? count($e['neighbors'][$method]));
    return $count ? ['Observed', $count . ' entries reported'] : ['No entries reported', 'This does not prove the protocol is unsupported.'];
}
