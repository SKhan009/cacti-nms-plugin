<?php

/** Administrator-supplied indicators only; never infer infection from a service port. */
function icct_nms_netflow_validate_threat_ips($text): array
{
    if (!is_string($text) || strlen($text) > 25000) throw new InvalidArgumentException('Enter up to 500 malicious IP addresses.');
    $ips = [];
    foreach (preg_split('/[\s,]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) throw new InvalidArgumentException('Each malicious-IP indicator must be an IPv4 or IPv6 address.');
        $ips[] = inet_ntop(inet_pton($ip));
    }
    $ips = array_values(array_unique($ips));
    if (count($ips) > 500) throw new InvalidArgumentException('Use no more than 500 malicious IP addresses.');
    return $ips;
}
function icct_nms_netflow_threat_ips($id): array
{
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['netflow_threat_ips_' . (int) $id]);
    return icct_nms_netflow_validate_threat_ips((string) $raw);
}

/** Extract the endpoints recorded with an event, including events from older collectors. */
function icct_nms_netflow_finding_ips(string $message): array
{
    preg_match_all('/(?<![0-9A-Za-z])[0-9A-Fa-f:.]+(?![0-9A-Za-z])/', $message, $matches);
    $ips = [];
    foreach ($matches[0] as $candidate) {
        $candidate = rtrim($candidate, '.');
        if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ips[] = $candidate;
            continue;
        }
        if (!filter_var($candidate, FILTER_VALIDATE_IP) && str_ends_with($candidate, ':') &&
            !str_ends_with($candidate, '::')) {
            $candidate = substr($candidate, 0, -1);
        }
        if ($candidate !== '::' && filter_var($candidate, FILTER_VALIDATE_IP)) {
            $ips[] = inet_ntop(inet_pton($candidate));
        }
    }
    return array_values(array_unique($ips));
}

/** Findings are suspected patterns with explicit measured evidence and target IPs. */
function icct_nms_netflow_flood_findings(array $rows, array $config): array
{
    $findings = [];
    foreach ($rows as $row) {
        $udp = (int) $row['protocol'] === 17;
        $threshold = $config[$udp ? 'udp_pps_threshold' : 'icmp_pps_threshold'];
        $rate = (float) $row['packets'] / 300;
        if ($rate < $threshold) continue;
        $label = $udp ? 'UDP' : ((int) $row['protocol'] === 58 ? 'ICMPv6' : 'ICMP');
        $findings['flood_' . $row['protocol'] . '_' . $row['dst_addr']] = ['Critical', sprintf(
            'Possible %s%s flood / DoS targeting %s: %.2f packets/s over 5 minutes (threshold %s), %d source IPs; example source %s. Investigate legitimate bursts before confirming an attack.',
            (int) $row['sources'] > 1 ? 'distributed ' : '', $label, $row['dst_addr'], $rate,
            $threshold, $row['sources'], $row['example_source'],
        )];
    }
    return $findings;
}
function icct_nms_netflow_indicator_findings(array $rows, array $indicators): array
{
    $findings = [];
    foreach ($rows as $row) {
        $matched = array_values(array_intersect([$row['src_addr'], $row['dst_addr']], $indicators));
        if (!$matched) continue;
        $key = 'malware_' . hash('sha256', $row['src_addr'] . '|' . $row['dst_addr']);
        $findings[$key] = ['Major', sprintf(
            'Suspected malware-associated communication: %s → %s matches configured malicious IP %s; %d flow records, %d packets, %d bytes over 5 minutes. Verify the indicator and investigate the endpoint; this does not confirm virus infection.',
            $row['src_addr'], $row['dst_addr'], implode(', ', $matched), $row['flows'], $row['packets'], $row['bytes'],
        )];
    }
    return $findings;
}
function icct_nms_netflow_extended_findings($id, $window, $config): array
{
    $rows = db_fetch_assoc_prepared(
        'SELECT dst_addr,protocol,COUNT(DISTINCT src_addr) AS sources,MIN(src_addr) AS example_source,SUM(packets) AS packets FROM plugin_icct_nms_netflow_flows WHERE ' . $window .
        ' AND protocol IN(17,1,58) GROUP BY dst_addr,protocol HAVING SUM(packets)>=?',
        [(int) $id, min($config['udp_pps_threshold'], $config['icmp_pps_threshold']) * 300],
    );
    if ($rows === false) throw new RuntimeException('Unable to evaluate UDP/ICMP flood traffic.');
    $findings = icct_nms_netflow_flood_findings($rows, $config);
    $indicators = icct_nms_netflow_threat_ips($id);
    if ($indicators) {
        $marks = implode(',', array_fill(0, count($indicators), '?'));
        $rows = db_fetch_assoc_prepared(
            'SELECT src_addr,dst_addr,COUNT(*) AS flows,SUM(packets) AS packets,SUM(bytes) AS bytes FROM plugin_icct_nms_netflow_flows WHERE ' . $window .
            " AND (src_addr IN($marks) OR dst_addr IN($marks)) GROUP BY src_addr,dst_addr",
            array_merge([(int) $id], $indicators, $indicators),
        );
        if ($rows === false) throw new RuntimeException('Unable to evaluate malicious-IP indicators.');
        $findings += icct_nms_netflow_indicator_findings($rows, $indicators);
    }
    return $findings;
}

/** Fresh SNMP capacity decides saturation; flows only attribute contributors. */
function icct_nms_netflow_port_utilization(array $port): ?float
{
    $capacity = (float) ($port['high_speed_mbps'] ?? 0) * 1000000;
    if ($capacity <= 0) $capacity = (float) ($port['speed_bps'] ?? 0);
    if (($port['measurement_state'] ?? '') !== 'valid' || $capacity <= 0 ||
        (int) ($port['sample_started'] ?? 0) <= 0 || (int) ($port['sample_ended'] ?? 0) <= (int) $port['sample_started']) return null;
    foreach (['in_bps','out_bps'] as $key) {
        if (!isset($port[$key]) || !is_numeric($port[$key]) || !is_finite((float) $port[$key]) || $port[$key] < 0) return null;
    }
    return max($port['in_bps'], $port['out_bps']) * 100 / $capacity;
}

function icct_nms_netflow_port_findings(int $id, array $config, array &$evaluated): array
{
    $evaluated = [];
    $snapshot = icct_nms_link_snapshot($id);
    if (empty($snapshot['available'])) return [];
    $settings = icct_nms_port_monitoring($id);
    if (empty($settings['enabled'])) return [];
    $findings = [];
    foreach ($snapshot['interfaces'] as $port) {
        if (!icct_nms_netflow_physical_port($port)) continue;
        $index = (int) $port['index'];
        $name = (string) ($port['name'] ?? '');
        $rule = $settings['ports'][$index] ?? [];
        if (empty($rule['alarm']) || ($rule['name'] ?? '') !== $name) continue;
        $utilization = icct_nms_netflow_port_utilization($port);
        if ($utilization === null) continue;
        $key = 'port_' . $index . '_' . substr(hash('sha256', $name), 0, 16);
        $evaluated[] = $key;
        if ($utilization < ($config['port_utilization_percent'] ?? 90)) continue;
        $rows = db_fetch_assoc_prepared(
            'SELECT src_addr,SUM(bytes) AS bytes FROM plugin_icct_nms_netflow_flows WHERE host_id=? AND (input_if=? OR output_if=?) AND last_seen BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?) GROUP BY src_addr ORDER BY bytes DESC LIMIT 3',
            [$id, $index, $index, (int) ($port['sample_started'] ?? 0), (int) ($port['sample_ended'] ?? 0)],
        );
        if ($rows === false) throw new RuntimeException('Unable to correlate port utilization and flow contributors.');
        $contributors = array_map(static fn($r) => $r['src_addr'] . ' (' . $r['bytes'] . ' exported bytes)', $rows);
        $findings[$key] = ['Major', sprintf(
            'High port utilization on %s (ifIndex %d): %.1f%% of capacity; threshold %d%%. SNMP sample %s to %s. %s Exported flows may be sampled or incomplete; contributors are not proof of the root cause.',
            $name, $index, $utilization, $config['port_utilization_percent'] ?? 90,
            date('c', (int) ($port['sample_started'] ?? 0)), date('c', (int) ($port['sample_ended'] ?? 0)),
            $contributors ? 'Top source IPs in the same sample window: ' . implode(', ', $contributors) . '.' : 'No matching exported flows in the sample window.',
        )];
    }
    return $findings;
}
