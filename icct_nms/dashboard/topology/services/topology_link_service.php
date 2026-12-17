<?php

/** Match only an explicit index with its saved identity, or a unique exact legacy label. */
function icct_nms_link_port($ports, $label, $index = 0, $identity = '')
{
    if ($index > 0) {
        $port = $ports[$index] ?? null;
        if (!$port || ($identity !== '' && !hash_equals(icct_backend_interface_identity($port), $identity))) {
            return null;
        }
        // Fresh LLDP/CDP observations may carry an authoritative index without an IF-MIB label.
        // New manual mappings always carry the fingerprint checked above.
        return $port;
    }
    $matches = [];
    foreach ($ports as $key => $port) {
        if ($label !== '' &&
            in_array($label, [$port['name'] ?? '', $port['description'] ?? '', 'ifIndex ' . $key], true)) {
            $matches[] = $port;
        }
    }
    return count($matches) === 1 ? $matches[0] : null;
}

/** Reuse the assigned collector's typed interface snapshot; page requests never probe devices. */
function icct_nms_link_snapshot($id, $hosts = null)
{
    $empty = ['available' => false, 'interfaces' => [],
        'measurement_state' => 'collection_disabled',
        'measurement_message' => ''];
    $hosts ??= array_column(icct_backend_nd_hosts(), null, 'id');
    $host = $hosts[$id] ?? null;
    $empty['measurement_message'] = 'Enable SNMP and network discovery collection for interface readings.';
    if (!$host || empty($host['enabled']) || empty($host['collection_enabled']) ||
        !icct_backend_protocol_enabled($id, 'snmp')) {
        return $empty;
    }
    $snapshot = db_fetch_row_prepared(
        "SELECT status,succeeded_at,config_hash,data_json FROM plugin_icct_nms_discovery_snapshots WHERE host_id=? AND protocol='identity'",
        [$id],
    );
    if (!$snapshot || !hash_equals(icct_backend_nd_hash($host), (string) ($snapshot['config_hash'] ?? ''))) {
        return array_replace($empty, ['measurement_state' => 'waiting_for_second_sample',
            'measurement_message' => 'Waiting for collection with the current device settings.']);
    }
    $age = time() - strtotime($snapshot['succeeded_at'] ?? '');
    if ($age < 0 || $age > 3 * (int) $host['interval_seconds']) {
        return array_replace($empty, ['measurement_state' => 'collection_stale',
            'measurement_message' => 'Waiting for new interface measurements.',
            'collected' => $snapshot['succeeded_at'] ?? null]);
    }
    if ($snapshot['status'] !== 'success') {
        return array_replace($empty, ['measurement_state' => 'collection_failed',
            'measurement_message' => 'Interface collection has not completed successfully.']);
    }
    $payload = json_decode($snapshot['data_json'], true) ?? [];
    return ['available' => true, 'interfaces' => $payload['interfaces'] ?? [],
        'collected' => $snapshot['succeeded_at'], 'collected_epoch' => $payload['collected'] ?? null,
        'interval_seconds' => (int) $host['interval_seconds']];
}

/**
 * A configured endpoint can use Cacti's actual interface inventory even if
 * neighbour/identity collection is disabled. Inventory mappings are not
 * measurement identities: never treat them as proof of a live cable or rate.
 */
function icct_nms_link_inventory_choices($id)
{
    $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted=''", [$id]);
    if (!$host || !empty($host['disabled']) || empty($host['snmp_version'])) {
        return [];
    }
    // Native cached inventory can document a manual link independently of
    // whether plugin SNMP collection is selected. Do not start any polling.
    $view = icct_backend_protocol_enabled($id, 'snmp') ? icct_backend_ports_view($host) : [];
    if (!empty($view['profile_changed'])) {
        return [];
    }
    $ports = [];
    foreach (($view['source'] ?? 'SNMP IF-MIB / IF-X-MIB') === 'SNMP IF-MIB / IF-X-MIB'
        ? ($view['ports'] ?? []) : [] as $port) {
        $index = (int) ($port['index'] ?? 0);
        if ($index > 0) $ports[$index] = $port;
    }
    // Reuse the native IF-MIB query cache used by the Port Configuration view.
    // Require a real ifIndex association and reject ambiguous cross-query names.
    $rows = db_fetch_assoc_prepared(
        "SELECT c.snmp_index,c.snmp_query_id,
                MAX(CASE WHEN c.field_name='ifName' THEN c.field_value END) AS if_name,
                MAX(CASE WHEN c.field_name='ifDescr' THEN c.field_value END) AS if_descr
         FROM host_snmp_cache c
         JOIN host_snmp_query h ON h.host_id=c.host_id AND h.snmp_query_id=c.snmp_query_id
         WHERE c.host_id=? AND c.present=1 AND c.field_name IN ('ifName','ifDescr','ifIndex')
         GROUP BY c.snmp_query_id,c.snmp_index
         HAVING MAX(CASE WHEN c.field_name='ifIndex' THEN c.field_value END)=c.snmp_index",
        [(int) $id]
    ) ?: [];
    $cached = [];
    $ambiguous = [];
    foreach ($rows as $row) {
        $index = (int) $row['snmp_index'];
        $name = trim((string) ($row['if_name'] ?: $row['if_descr']));
        if ($index < 1 || $index > 2147483647 || (string) $index !== (string) $row['snmp_index'] ||
            $name === '' || isset($ports[$index])) continue;
        if (isset($cached[$index]) && $cached[$index]['name'] !== $name) {
            $ambiguous[$index] = true;
        }
        $cached[$index] = ['index' => $index, 'name' => $name, 'description' => $row['if_descr'] ?? ''];
    }
    $ports += array_diff_key($cached, $ambiguous);
    ksort($ports, SORT_NUMERIC);
    $choices = [];
    foreach ($ports as $index => $port) {
        $name = trim((string) (($port['name'] ?? '') ?: ($port['description'] ?? '')));
        if ($name === '' || $index > 2147483647) continue;
        // Separate namespace from live identity fingerprints; includes the device.
        $identity = hash('sha256', json_encode(['cacti-interface-inventory', (int) $id,
            $index, $name], JSON_THROW_ON_ERROR));
        $choices[] = ['index' => $index, 'name' => $name, 'identity' => $identity,
            'description' => $port['description'] ?? '', 'alias' => $port['alias'] ?? '',
            'inventory' => true];
    }
    return $choices;
}

function icct_nms_link_interface_choices($id)
{
    $snapshot = icct_nms_link_snapshot($id);
    $choices = [];
    foreach ($snapshot['interfaces'] as $index => $port) {
        $name = ($port['name'] ?? '') ?: ($port['description'] ?? '');
        if ($name === '') {
            continue;
        }
        $choices[] = ['index' => (int) $index, 'name' => $name,
            'identity' => icct_backend_interface_identity($port),
            'description' => $port['description'] ?? '', 'alias' => $port['alias'] ?? '',
            'inventory' => false];
    }
    if (!$choices) {
        $choices = icct_nms_link_inventory_choices($id);
        if ($choices) {
            return ['interfaces' => $choices,
                'message' => 'Ports from Cacti interface inventory. Live link readings require current identity collection.',
                'collected' => null];
        }
    }
    return ['interfaces' => $choices, 'message' => $snapshot['measurement_message'] ??
        ($choices ? '' : 'No named interfaces in the latest collection.'),
        'collected' => $snapshot['collected'] ?? null];
}

function icct_nms_link_reading($id, $label, $index = 0, $identity = '', $manual = false, $snapshot = null)
{
    $empty = ['port' => $label ?: 'Not specified', 'available' => false,
        'in_bps' => null, 'out_bps' => null, 'capacity_bps' => null,
        'measurement_state' => 'interface_not_mapped', 'measurement_message' => 'Interface not mapped.'];
    if ($manual) {
        return array_replace($empty, ['measurement_message' => 'Manually named port. Map a collected interface to monitor it.']);
    }
    if ($label === '' && $index <= 0) {
        return $empty;
    }
    $snapshot ??= icct_nms_link_snapshot($id);
    if (!$snapshot['available']) {
        unset($snapshot['interfaces']);
        return array_replace($empty, $snapshot);
    }
    $port = icct_nms_link_port($snapshot['interfaces'], $label, $index, $identity);
    if (!$port) {
        return array_replace($empty, ['measurement_message' =>
            'Interface not mapped. The saved interface is missing or its identity changed. Select it again.']);
    }
    $speed = (float) ($port['high_speed_mbps'] ?? 0) * 1000000;
    if ($speed <= 0) {
        $speed = (float) ($port['speed_bps'] ?? 0);
    }
    $state = $port['measurement_state'] ??
        (isset($port['in_octets'], $port['out_octets'], $port['discontinuity'])
            ? 'waiting_for_second_sample' : 'counters_inaccessible');
    $result = array_replace($empty, [
        'port' => ($port['name'] ?? '') ?: ($port['description'] ?? $label),
        'ifindex' => (int) $port['index'], 'interface_identity' => icct_backend_interface_identity($port),
        'available' => true, 'capacity_bps' => $speed > 0 ? $speed : null,
        'status' => (int) ($port['admin'] ?? 0) === 2 ? 'Disabled' :
            ((int) ($port['oper'] ?? 0) === 1 ? 'Up' : ((int) ($port['oper'] ?? 0) === 2 ? 'Down' : 'Unknown')),
        'collected' => $snapshot['collected'], 'collected_epoch' => $snapshot['collected_epoch'],
        'sample_seconds' => $port['sample_seconds'] ?? null,
        'sample_started' => $port['sample_started'] ?? null, 'sample_ended' => $port['sample_ended'] ?? null,
        'interval_seconds' => $snapshot['interval_seconds'], 'measurement_state' => $state,
        'measurement_message' => $port['measurement_message'] ?? ($state === 'valid' ? '' : ($state === 'counters_inaccessible'
            ? 'Counters inaccessible. Check the SNMP view and IF-MIB support.' : 'Waiting for the second sample.')),
    ]);
    foreach (['in', 'out'] as $direction) {
        $value = $port[$direction . '_bps'] ?? null;
        $result[$direction . '_bps'] = $state === 'valid' && is_numeric($value) &&
            is_finite((float) $value) && $value >= 0 ? (float) $value : null;
    }
    return $result;
}

/** Never infer a working cable from device reachability or a typed port label. */
function icct_nms_link_health(array $readings): string
{
    $states = array_column($readings, 'status');
    if (in_array('Down', $states, true)) return 'Down';
    if (in_array('Disabled', $states, true)) return 'Disabled';
    return $states === ['Up', 'Up'] ? 'Up' : 'Unknown';
}

function icct_nms_link_endpoints(array $link, array &$cache, array $hosts, array $devices = []): array
{
    $readings = [];
    foreach (['source', 'target'] as $end) {
        $id = $link[$end];
        $manual = !empty($link[$end . '_manual']);
        $index = (int) ($link[$end . '_ifindex'] ?? 0);
        $port = $link[$end . '_port'] ?? '';
        if (!empty($link[$end . '_inventory'])) {
            $reading = icct_nms_link_reading($id, $port, $index, '', true);
            $reading['ifindex'] = $index;
            $reading['measurement_message'] = 'Cacti inventory mapping. Select a currently collected interface to enable live link readings.';
            $readings[] = $reading;
            continue;
        }
        if (!$manual && ($port !== '' || $index)) {
            $cache[$id] ??= icct_nms_link_snapshot($id, $hosts);
        }
        $reading = icct_nms_link_reading($id, $port, $index,
            $link[$end . '_identity'] ?? '', $manual, $cache[$id] ?? null);
        if (!$manual && (empty($link[$end . '_identity']) || $reading['available'])) {
            $items = array_column($devices[$id]['ports']['items'] ?? [], null, 'index');
            $match = icct_nms_link_port($items, $reading['port'], $reading['ifindex'] ?? $index);
            if (str_starts_with($match['source'] ?? '', 'Cacti graph RRD') &&
                ($reading['available'] ? $reading['port'] === $match['name']
                    : in_array($port, ['', 'ifIndex ' . $index, $match['name']], true))) {
                $reading['status'] = match (true) {
                    empty($match['fresh']), !empty($match['display_state']['conflict']) => 'Unknown',
                    $match['admin'] === 2 => 'Disabled',
                    $match['oper'] === 1 => 'Up',
                    in_array($match['oper'], [2,7], true) => 'Down',
                    default => 'Unknown',
                };
            }
        }
        $readings[] = $reading;
    }
    return $readings;
}
