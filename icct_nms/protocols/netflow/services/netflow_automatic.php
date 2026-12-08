<?php
require_once __DIR__ . "/../../../ports/services/port_evidence.php";

/** Operational receiver settings are owned by the collector, never the device form. */
function icct_nms_netflow_native_context(int $id, array $saved = []): array
{
    $host = db_fetch_row_prepared("SELECT id,hostname,poller_id FROM host WHERE id=? AND deleted=''", [$id]);
    if (!$host) throw new RuntimeException('The Cacti device is unavailable.');
    $poller = db_fetch_row_prepared('SELECT id,name,hostname FROM poller WHERE id=?', [(int) $host['poller_id']]);
    if (!$poller || trim((string) $poller['hostname']) === '') throw new RuntimeException('Set the assigned collector hostname in Cacti Data Collectors.');
    $source = trim((string) $host['hostname']);
    if (!filter_var($source, FILTER_VALIDATE_IP)) {
        $addresses = array_values(array_unique(gethostbynamel($source) ?: []));
        if (count($addresses) !== 1) throw new RuntimeException('The Cacti device hostname must resolve to one exporter address. Correct the device address in Cacti.');
        $source = $addresses[0];
    }
    // Preserve an installed receiver's port. A new receiver is provisioned on UDP 2055.
    $port = filter_var($saved['port'] ?? 2055, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>65535]]);
    if ($port === false) throw new RuntimeException('The installed NetFlow listener port is invalid.');
    $destination = ($saved['destination_mode'] ?? '') === 'manual'
        ? icct_nms_netflow_destination($saved['collector'] ?? '', $port)
        : ['collector'=>(string) $poller['hostname'], 'port'=>$port];
    return ['collector'=>$destination['collector'], 'collector_name'=>(string) $poller['name'],
        'port'=>$port, 'exporter_address'=>inet_ntop(inet_pton($source)), 'automatic'=>true,
        'sampling_rate'=>1, 'lan_cidrs'=>'', 'wan_interfaces'=>''];
}
function icct_nms_netflow_saved_roles(int $id): array
{
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['netflow_interface_roles_' . $id]);
    if (!$raw) return [];
    $roles = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($roles)) throw new RuntimeException('Saved interface roles are invalid.');
    return $roles;
}
function icct_nms_netflow_role_revision(array $roles): string
{
    return hash('sha256', json_encode($roles, JSON_THROW_ON_ERROR));
}
function icct_nms_netflow_effective_roles(array $roles, array $interfaces): array
{
    $out = [];
    foreach ($roles as $index=>$saved) {
        if (isset($interfaces[$index]) && is_array($saved) && ($saved['name'] ?? '') === $interfaces[$index] &&
            in_array($saved['role'] ?? '', ['LAN','WAN'], true)) $out[(int) $index] = $saved['role'];
    }
    return $out;
}
function icct_nms_netflow_validate_roles(array $input, array $interfaces): array
{
    $roles = $input['netflow_role'] ?? [];
    $names = $input['netflow_role_name'] ?? [];
    if (!is_array($roles) || !is_array($names) || count($roles) > 4096) throw new InvalidArgumentException('Invalid interface roles.');
    $out = [];
    foreach ($roles as $index=>$role) {
        if (!ctype_digit((string) $index) || !isset($interfaces[$index]) || ($names[$index] ?? null) !== $interfaces[$index] ||
            !in_array($role, ['LAN','WAN',''], true)) throw new InvalidArgumentException('An interface changed. Reload the device before saving its roles.');
        if ($role !== '') $out[(int) $index] = ['name'=>$interfaces[$index], 'role'=>$role];
    }
    ksort($out, SORT_NUMERIC);
    return $out;
}
/** Classify the observed link role. A nonzero unknown peer index stays ambiguous. */
function icct_nms_netflow_interface_scope(array $record, array $roles): string
{
    $in = $roles[(int) ($record['input_if'] ?? 0)] ?? '';
    $out = $roles[(int) ($record['output_if'] ?? 0)] ?? '';
    if ($in === 'WAN' || $out === 'WAN') return 'WAN';
    if ($in === 'LAN' && ($out === 'LAN' || (int) ($record['output_if'] ?? 0) === 0)) return 'LAN';
    if ($out === 'LAN' && (int) ($record['input_if'] ?? 0) === 0) return 'LAN';
    return 'Unknown';
}
function icct_nms_netflow_observed_settings(int $id, array $config): array
{
    $observation = json_decode((string) db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['netflow_reception_' . $id]), true);
    if (($observation['transport'] ?? 'udp') !== ($config['transport'] ?? 'udp')) return [];
    if (($observation['source'] ?? '') !== ($config['exporter_address'] ?? '') || (int) ($observation['port'] ?? 0) !== (int) ($config['port'] ?? 0)) return [];
    $versions = $sampling = [];
    foreach ($observation['exporters'] ?? [] as $exporter) {
        $v = (int) ($exporter['version'] ?? 0);
        if (in_array($v, [5,7,9,10], true)) $versions[$v] = $v === 10 ? 'IPFIX' : 'NetFlow v' . $v;
        foreach ($exporter['sampling_rates'] ?? [] as $rate) if (is_numeric($rate) && $rate >= 1) $sampling[(string) $rate] = '1:' . $rate;
    }
    return ['versions'=>array_values($versions), 'sampling'=>array_values($sampling), 'observed_at'=>$observation['checked_at'] ?? null];
}

/** Evidence-based inference; public addressing and default routes alone do not establish WAN. */
function icct_nms_netflow_detect_port(array $port, bool $fresh): array
{
    $result = ['index'=>(int) ($port['index'] ?? 0), 'name'=>(string) ($port['name'] ?? ''),
        'role'=>'Unknown', 'reason'=>'No network role evidence reported'];
    if (!$fresh) return array_replace($result, ['reason'=>'Waiting for current interface discovery']);
    if ((int) ($port['type'] ?? 0) === 24) return array_replace($result, ['role'=>'Loopback','reason'=>'Device reports a software loopback interface']);
    $label = implode(' ', [$port['name'] ?? '', $port['alias'] ?? '', $port['description'] ?? '']);
    $wan = preg_match('/\b(wan|internet)\b/i', $label);
    $lan = preg_match('/\blan\b/i', $label);
    if ($wan && $lan) return array_replace($result, ['reason'=>'Conflicting LAN and WAN interface labels']);
    if ($wan || $lan) return array_replace($result, ['role'=>$wan ? 'WAN':'LAN','reason'=>'Discovered interface name or description identifies '.($wan ? 'WAN':'LAN')]);
    $private = [];
    $other = false;
    foreach ($port['addresses'] ?? [] as $entry) {
        $address = $entry['address'] ?? '';
        $packed = @inet_pton($address);
        if (!$packed) continue;
        if (strlen($packed) === 4) {
            $b = array_values(unpack('C4', $packed));
            $internal = $b[0]===10 || ($b[0]===172 && $b[1]>=16 && $b[1]<=31) || ($b[0]===192 && $b[1]===168);
            if ($b[0]===127 || ($b[0]===169 && $b[1]===254)) continue;
        } else {
            $internal = (ord($packed[0]) & 254) === 252;
            if ($address === '::1' || (ord($packed[0])===254 && (ord($packed[1]) & 192)===128)) continue;
        }
        if ($internal) $private[] = $address; else $other = true;
    }
    if ($private && !$other) return array_replace($result, ['role'=>'LAN','reason'=>'Inferred from discovered private interface address: '.implode(', ', $private)]);
    if ($private && $other) $result['reason'] = 'Mixed private and public addresses; network boundary is ambiguous';
    elseif ($other) $result['reason'] = 'Public address alone does not identify a WAN boundary';
    return $result;
}
function icct_nms_netflow_detected_roles(int $id): array
{
    $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted=''", [$id]);
    $view = $host ? icct_backend_ports_view($host) : [];
    $out = [];
    foreach ($view['ports'] ?? [] as $port) {
        if (!icct_nms_netflow_physical_port($port)) continue;
        $out[(int) $port['index']] = icct_nms_netflow_detect_port($port, !empty($view['fresh']));
    }
    return $out;
}

/** Same physical connector classification as Port Config; no synthetic or software rows. */
function icct_nms_netflow_physical_port(array $port): bool
{
    $index = (int) ($port['index'] ?? 0);
    return $index > 0 && $index <= 2147483647 && empty($port['hardware']) && empty($port['placeholder'])
        && icct_nms_port_kind($port) === 'Physical';
}

/** Display existing Port Config rules and shared alarm observations, without creating parallel rules. */
function icct_nms_netflow_port_monitoring(int $id): array
{
    $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted=''", [$id]);
    if (!$host) return [];
    $view = icct_backend_ports_view($host);
    $settings = icct_nms_port_monitoring($id, $view);
    $faults = array_column(icct_nms_port_faults($host), null, 'rule');
    $utilization = array_column(db_fetch_assoc_prepared("SELECT event_key,severity FROM plugin_icct_nms_netflow_events WHERE host_id=? AND state='Active' AND event_key LIKE 'port_%'", [$id]) ?: [], 'severity', 'event_key');
    $result = [];
    foreach ($view['ports'] as $port) {
        if (!icct_nms_netflow_physical_port($port)) continue;
        $index = (int) $port['index'];
        $rule = $settings['ports'][$index] ?? [];
        $enabled = !empty($settings['enabled']) && !empty($rule['alarm']);
        $same = ($rule['name'] ?? '') === $port['name'];
        $result[$index] = [
            'utilization_alarm' => $enabled && $same ? ($utilization['port_' . $index . '_' . substr(hash('sha256', $port['name']), 0, 16)] ?? null) : null,
            'status' => $port['status'] ?? 'Unknown',
            'monitoring' => !$settings['enabled'] ? 'Disabled in Port Config' : (!$rule ? 'Not configured' : (!$same ? 'Interface identity changed — review Port Config' : ($enabled ? 'Enabled' : 'Disabled in Port Config'))),
            'alarm' => !$enabled ? 'Not enabled' : (!$same ? 'Unknown' : ($faults['port:'.$index]['state'] ?? 'Unknown')),
        ];
    }
    return $result;
}

/** Destination edits do not change exporter identity or its assigned Cacti poller. */
function icct_nms_netflow_destination($address, $port): array
{
    if (!is_string($address) || strlen($address) > 253) throw new InvalidArgumentException('Enter a destination IP address or hostname.');
    $address = trim($address);
    if ($address === '' || (!filter_var($address, FILTER_VALIDATE_IP) && !filter_var($address, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
        throw new InvalidArgumentException('Enter a destination IP address or hostname.');
    }
    $port = filter_var($port, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>65535]]);
    if ($port === false) throw new InvalidArgumentException('Enter a UDP port from 1 to 65535.');
    return ['collector'=>$address, 'port'=>$port, 'destination_mode'=>'manual'];
}

function icct_nms_netflow_transport($transport, $version): array
{
    if (!in_array($transport, ['udp','tcp'], true) || !is_scalar($version) || !in_array((string) $version, ['0','5','7','9','10'], true)) {
        throw new InvalidArgumentException('Choose a valid transport and flow version.');
    }
    if ($transport === 'tcp' && !in_array((int) $version, [0,10], true)) {
        throw new InvalidArgumentException('TCP export requires IPFIX or Auto-detect. NetFlow v5/v7/v9 use UDP.');
    }
    return ['transport'=>$transport, 'expected_version'=>(int) $version];
}
