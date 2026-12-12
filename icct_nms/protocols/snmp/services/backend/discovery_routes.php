<?php

/** Decode the variable-length InetCidrRouteEntry index (RFC 4292, default routing table). */
function icct_nms_route_index_hop(string $index): ?string
{
    if (!preg_match('/^\d+(?:\.\d+)+$/D', $index)) return null;
    $parts = array_map('intval', explode('.', $index));
    $lengths = [1=>4, 2=>16];
    $length = $lengths[$parts[0]] ?? 0;
    if (!$length || $parts[1] !== $length || count($parts) < $length + 6) return null;
    if (max(array_slice($parts, 2, $length)) > 255 || $parts[$length + 2] > 8 * $length) return null;
    $policyLength = $parts[$length + 3];
    $offset = $length + 4 + $policyLength;
    if ($offset + 2 >= count($parts)) return null;
    $size = $lengths[$parts[$offset]] ?? 0;
    $bytes = array_slice($parts, $offset + 2);
    if (!$size || $parts[$offset + 1] !== $size || count($bytes) !== $size || max($bytes) > 255) return null;
    return inet_ntop(pack('C*', ...$bytes));
}

/** A next hop identifies a logical dependency. Many prefixes can share one gateway. */
function icct_nms_route_rows(array $types, array $ports, ?array $gateways, array $interfaces): array
{
    $rows = [];
    foreach ($types as $index => $type) {
        if ((int) $type !== 4) continue; // remote/indirect only
        $port = (int) ($ports[$index] ?? 0);
        $ip = $gateways === null ? icct_nms_route_index_hop($index) : ($gateways[$index] ?? '');
        if ($port < 1 || !filter_var($ip, FILTER_VALIDATE_IP)) continue;
        $bytes = inet_pton($ip);
        $first = ord($bytes[0]);
        if (strlen($bytes) === 4) {
            if (!$first || $first === 127 || $first >= 224 || substr($bytes, 0, 2) === "\xa9\xfe") continue;
        } elseif ($first === 255 || ($first === 254 && (ord($bytes[1]) & 192) === 128) ||
            in_array($ip, ['::', '::1'], true)) continue;
        $ip = inet_ntop($bytes);
        $key = hash('sha256', $port . '|' . $ip);
        $rows[$key] = [
            'key'=>$key, 'ip'=>$ip, 'local_ifindex'=>$port,
            'local_port'=>($interfaces[$port]['name'] ?? '') ?: 'ifIndex ' . $port,
        ];
    }
    return $rows;
}

function icct_nms_collect_routes($session, float $deadline, array $interfaces): array
{
    // Bound optional routing walks on large routers. Never publish a partial table.
    $deadline = min($deadline, microtime(true) + 15);
    $budget = 12000;
    $column = static function ($root, $number, $type) use ($session, $deadline, &$budget) {
        $prefix = $root . '.' . $number;
        $rows = [];
        foreach (icct_backend_nd_snmp_subtree($session, $prefix, $deadline, $budget) as $oid=>$value) {
            if ((int) $value['type'] !== $type) throw new RuntimeException('Unexpected route column type.');
            $rows[substr($oid, strlen($prefix) + 1)] = $value['value'];
        }
        return $rows;
    };
    $root = '1.3.6.1.2.1.4.24.7.1';
    $types = $column($root, 8, 2);
    $gateways = null;
    if ($types) {
        $ports = $column($root, 7, 2);
    } else {
        // MIB-II ipRouteTable for older IPv4 agents.
        $root = '1.3.6.1.2.1.4.21.1';
        $types = $column($root, 8, 2);
        if (!$types) throw new RuntimeException('No readable SNMP routing table.');
        $ports = $column($root, 2, 2);
        $gateways = $column($root, 7, 64);
    }
    return ['neighbors'=>icct_nms_route_rows($types, $ports, $gateways, $interfaces)];
}
