<?php
require_once __DIR__.'/../../installation/services/ssh_interfaces.php';
require_once __DIR__.'/../snmp/services/backend/discovery_routes.php';

/**
 * Convert Linux reports into the same interface and neighbour records as the SNMP collectors.
 * Match network observations to collected interfaces so topology uses the correct ports.
 */
function icct_nms_ssh_topology(array $ports, array $routes, array $lldp): array
{
    $interfaces = icct_nms_ssh_interface_index($ports);
    $indices = array_column($interfaces, 'index', 'name');
    $via = $out = [];
    foreach ($routes as $route) {
        if (!is_array($route) || ($route['type'] ?? 'unicast') !== 'unicast') continue;
        foreach ((array)($route['nexthops'] ?? [$route]) as $hop) {
            if (!is_string($hop['dev'] ?? null) || !isset($indices[$hop['dev']]) ||
                !is_string($hop['gateway'] ?? null) || !is_array($hop['flags'] ?? []) ||
                array_intersect(['dead','linkdown'], $hop['flags'] ?? [])) continue;
            $via[] = $hop['gateway'];
            $out[] = $indices[$hop['dev']];
        }
    }
    $paths = icct_nms_route_rows(array_fill(0, count($via), 4), $out, $via, $interfaces);
    foreach ($paths as &$path) $path['present'] = true;
    unset($path);
    $neighbors = [];
    foreach ((array)($lldp['lldp'][0]['interface'] ?? []) as $entry) {
        $dev = $entry['name'] ?? null;
        if (!is_string($dev) || !isset($indices[$dev]) || ($entry['via'] ?? '') !== 'LLDP') continue;
        $chassis = $entry['chassis'][0] ?? [];
        $name = $chassis['name'][0]['value'] ?? '';
        $port = $entry['port'][0]['id'][0]['value'] ?? '';
        $ips = array_values(array_filter(array_column((array)($chassis['mgmt-ip'] ?? []), 'value'),
            static fn($ip)=>is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)));
        if (!is_string($name) || !is_string($port) || (!$ips && trim($name)==='')) continue;
        if (strlen($name)>255 || strlen($port)>255) continue;
        $neighbors[] = ['local_port'=>$dev, 'local_ifindex'=>$indices[$dev],
            'remote_name'=>$name, 'management_addresses'=>$ips, 'remote_port'=>$port, 'present'=>true];
    }
    return ['routes'=>array_values($paths), 'lldp'=>$neighbors];
}

/**
 * Optional read-only reports on the already authenticated, host-key-checked session.
 * Read optional routing and neighbour information after successful interface collection.
 */
function icct_nms_ssh_collect_topology($ssh, array $ports): array
{
    $read = static function (string $command) use ($ssh): array {
        $raw = '';
        try {
            $ssh->exec($command, static function ($chunk) use (&$raw) {
                $raw .= $chunk;
                if (strlen($raw) > 1048576) throw new RuntimeException('Topology report too large.');
            });
            if (!$ssh->isTimeout() && $ssh->getExitStatus() === 0) {
                $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                if (is_array($data)) return $data;
            }
        } catch (Throwable $error) {
            // Unsupported tools or incomplete reports cannot establish adjacency.
        }
        return [];
    };
    return icct_nms_ssh_topology($ports,
        array_merge($read('LC_ALL=C ip -j -4 route show'), $read('LC_ALL=C ip -j -6 route show')),
        $read('LC_ALL=C lldpcli -f json0 show neighbors details'));
}
