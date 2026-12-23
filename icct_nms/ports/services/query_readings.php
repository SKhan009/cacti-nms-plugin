<?php

require_once __DIR__ . '/../../shared/services/native_rrd.php';

/** Read the latest complete bucket. Never round an averaged transition to a link state. */
function icct_nms_port_rrd_sample(array $fetch, string $ds, string $field, int $now, int $step): ?array
{
    $column = array_search($ds, $fetch['data_source_names'] ?? [], true);
    if ($column === false || $step < 1) return null;
    $points = $fetch['values'][$column] ?? [];
    krsort($points, SORT_NUMERIC);
    $stamps = array_keys($points);
    if (count($stamps) > 1 && $stamps[0] - $stamps[1] !== $step) return null;
    foreach ($points as $stamp => $raw) {
        if ($stamp > $now) continue;
        if ($now - $stamp >= $step || !is_numeric($raw) || !is_finite((float)$raw) || $raw < 0) return null;
        $value = (float)$raw;
        if (in_array($field, ['ifOperStatus', 'ifAdminStatus'], true)) {
            $max = $field === 'ifOperStatus' ? 7 : 3;
            if ($value < 1 || $value > $max || floor($value) !== $value) return null;
            $value = (int)$value;
        } elseif (str_ends_with($field, 'Octets')) {
            $value *= 8;
            if (!is_finite($value)) return null;
        }
        return ['value'=>$value, 'time'=>(int)$stamp];
    }
    return null;
}

/** Use native query bindings, including 64-bit counters. Never infer identity from a graph title. */
function icct_nms_port_query_sources(array $host, bool $rates): array
{
    global $config;
    $id = (int)$host['id'];
    $scope = '';
    if (PHP_SAPI === 'cli') {
        if ((int)$host['poller_id'] !== (int)($config['poller_id'] ?? 0)) return [];
    } else {
        require_once __DIR__ . '/../../graphs/services/graph_service.php';
        $allowed = array_map('intval', array_column(icct_nms_device_graphs($id), 'local_graph_id'));
        if (!$allowed) return [];
        $scope = ' AND gl.id IN (' . implode(',', $allowed) . ')';
    }
    if (!$rates) $scope .= " AND q.snmp_field_name IN ('ifOperStatus','ifAdminStatus')";
    return db_fetch_assoc_prepared(
        "SELECT DISTINCT gl.id graph_id,gl.snmp_query_id,gl.snmp_index,d.id local_data_id,
            r.data_source_name,r.data_source_type_id,t.rrd_step,q.snmp_field_name,
            COALESCE(n.field_value,'') if_name,COALESCE(f.field_value,'') if_descr
         FROM graph_local gl
         JOIN host device ON device.id=gl.host_id AND device.deleted='' AND device.disabled=''
         JOIN host_snmp_query h ON h.host_id=gl.host_id AND h.snmp_query_id=gl.snmp_query_id
         JOIN graph_templates_item i ON i.local_graph_id=gl.id
         JOIN data_template_rrd r ON r.id=i.task_item_id
         JOIN data_local d ON d.id=r.local_data_id AND d.host_id=gl.host_id
            AND d.snmp_index=gl.snmp_index AND d.snmp_query_id=gl.snmp_query_id
         JOIN data_template_data t ON t.local_data_id=d.id AND t.active='on'
         JOIN poller_item p ON p.local_data_id=d.id AND p.host_id=device.id AND p.rrd_name=r.data_source_name
            AND p.poller_id=device.poller_id AND p.hostname=device.hostname AND p.snmp_port=device.snmp_port
            AND p.snmp_version=device.snmp_version
         JOIN snmp_query_graph_rrd q ON q.snmp_query_graph_id=gl.snmp_query_graph_id
            AND q.data_template_rrd_id=r.local_data_template_rrd_id
         JOIN host_snmp_cache c ON c.host_id=d.host_id AND c.snmp_query_id=d.snmp_query_id
            AND c.snmp_index=d.snmp_index AND c.field_name='ifIndex' AND c.present=1 AND c.field_value=d.snmp_index
         LEFT JOIN host_snmp_cache n ON n.host_id=c.host_id AND n.snmp_query_id=c.snmp_query_id
            AND n.snmp_index=c.snmp_index AND n.field_name='ifName' AND n.present=1
         LEFT JOIN host_snmp_cache f ON f.host_id=c.host_id AND f.snmp_query_id=c.snmp_query_id
            AND f.snmp_index=c.snmp_index AND f.field_name='ifDescr' AND f.present=1
         WHERE gl.host_id=? $scope ORDER BY d.id DESC, gl.id, q.snmp_field_name", [$id]) ?: [];
}

/** Only the graph's own interface may consume its RRD. Keep zero distinct from a gap. */
function icct_nms_port_graph_metrics(array $sources, string $name, int $now, int $base): array
{
    global $config;
    $metrics = [];
    foreach ($sources as $row) {
        if ($name === '' || !in_array($name, [$row['if_name'], $row['if_descr']], true)) continue;
        $field = $row['snmp_field_name'];
        $status = in_array($field, ['ifOperStatus','ifAdminStatus'], true);
        if (!$status && !preg_match('/^if(HC)?(In|Out)(Octets|Errors|Discards|UcastPkts|NUcastPkts|MulticastPkts|BroadcastPkts)$/D', $field)) continue;
        if (!in_array((int)$row['data_source_type_id'], $status ? [1] : [2,3], true)) continue;
        $step = (int)$row['rrd_step'];
        if ($step < 1) continue;
        $dataId = (int)$row['local_data_id'];
        $sample = null;
        try {
            require_once $config['base_path'] . '/lib/rrd.php';
            // Cacti Boost can print rrdtool acknowledgements while flushing pending updates.
            ob_start();
            try {
                $fetch = icct_nms_rrd_fetch($dataId, $now - 4 * max($step,$base), $now, $step);
            } finally {
                ob_end_clean();
            }
            $sample = icct_nms_port_rrd_sample($fetch, $row['data_source_name'], $field, $now, $step);
        } catch (Throwable $e) {
            // An unavailable archive must not take down the remaining interfaces.
        }
        if (isset($metrics[$field]) && ($metrics[$field]['time'] ?? 0) >= ($sample['time'] ?? 0)) continue;
        $metrics[$field] = [
            'graph_id'=>(int)$row['graph_id'], 'data_id'=>$dataId, 'query_id'=>(int)$row['snmp_query_id'],
            'time'=>$sample['time'] ?? null, 'value'=>$sample['value'] ?? null,
            'unit'=>$status ? 'state' : (str_ends_with($field,'Octets') ? 'bps' : '/s'),
        ];
        if ($status) $metrics[$field]['tone'] = icct_nms_port_field_tone($sample['value'] ?? null);
    }
    return $metrics;
}

function icct_nms_apply_port_graphs(array $port, array $metrics, bool $fresh, int $collected): array
{
    $port['graph_metrics'] = $metrics;
    if (!isset($metrics['ifOperStatus']) && !isset($metrics['ifAdminStatus'])) return $port;
    $times = [];
    foreach (['oper'=>'ifOperStatus', 'admin'=>'ifAdminStatus'] as $key=>$field) {
        if (isset($metrics[$field])) {
            $port[$key] = $metrics[$field]['value'];
            $times[$key] = $metrics[$field]['time'];
            unset($port['last_reported'][$key], $port['last_reported_at'][$key]);
        } else {
            // An ungraphed state remains a separate native IF-MIB observation.
            if (!$fresh) $port[$key] = null;
            $times[$key] = $fresh ? $collected : null;
        }
    }
    unset($port['oper_note'], $port['reported_operstate']);
    $both = isset($metrics['ifOperStatus'], $metrics['ifAdminStatus']);
    $port['source'] = $both ? 'Cacti graph RRD' : 'Cacti graph RRD + IF-MIB';
    $port['fresh'] = isset($times['oper'], $times['admin']) && (!$both || $times['oper'] === $times['admin']);
    $port['collected'] = $port['fresh'] ? min($times) : 0;
    if (!$port['fresh']) {
        // Partial samples remain visible in the tooltip, never as a combined live link.
        $port['admin'] = $port['oper'] = null;
        unset($port['last_reported'], $port['last_reported_at']);
    }
    $port['status'] = icct_backend_ports_status($port, $port['fresh']);
    $port['display_state'] = icct_nms_port_display_state($port, $port['fresh'], $port['collected']);
    $port['display_state']['reported_at'] = $times;
    $port['link_tone'] = $port['display_state']['tone'];
    return $port;
}

function icct_nms_query_ports_view(array $host, bool $rates = false): array
{
    if (!array_key_exists('snmp_version', $host)) {
        $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted=''", [(int)$host['id']]) ?: $host;
    }
    $view = icct_backend_ports_view($host);
    if ($view['source'] === 'SSH Linux interfaces') {
        require_once __DIR__.'/../../installation/services/ssh_interfaces.php';
        $query = icct_nms_ssh_interface_query();
        if (!$query || !$view['ports'] || !db_fetch_cell_prepared(
            'SELECT COUNT(*) FROM host_snmp_query WHERE host_id=? AND snmp_query_id=?',
            [(int)$host['id'],$query])) return $view;
        // Match both index and name. Never attach a predecessor's readings to a reused index.
        $names = db_fetch_assoc_prepared("SELECT n.snmp_index,n.field_value FROM host_snmp_cache n
            JOIN host_snmp_query q ON q.host_id=n.host_id AND q.snmp_query_id=n.snmp_query_id
            JOIN host_snmp_cache i ON i.host_id=n.host_id AND i.snmp_query_id=n.snmp_query_id
                AND i.snmp_index=n.snmp_index AND i.field_name='ifIndex' AND i.present=1 AND i.field_value=i.snmp_index
            WHERE n.host_id=? AND n.snmp_query_id=? AND n.present=1 AND n.field_name='ifName'",
            [(int)$host['id'],$query]);
        $byIndex = array_column($names ?: [], 'field_value', 'snmp_index');
        $view['ports'] = array_values(array_filter($view['ports'], static fn($port) =>
            ($byIndex[$port['index']] ?? null) === $port['name']));
        if (!$view['ports']) {
            $view['fresh'] = false;
            $view['message'] = 'Waiting for Cacti SSH interface discovery.';
        }
        return $view;
    }
    if (!empty($view['profile_changed']) || !empty($host['disabled']) || empty($host['snmp_version']) ||
        !icct_backend_protocol_enabled($host['id'], 'snmp') || $view['source'] !== 'SNMP IF-MIB / IF-X-MIB') return $view;
    $groups = [];
    foreach (icct_nms_port_query_sources($host, $rates) as $row) {
        $index = (int)$row['snmp_index'];
        if ($index > 0 && (string)$index === (string)$row['snmp_index']) $groups[$index][] = $row;
    }
    // Discovery can precede both graph creation and the first collector snapshot.
    // Only use the native cache for names and indexes, never for measured values.
    $ports = array_column($view['ports'], null, 'index');
    $inventory = db_fetch_assoc_prepared(
        "SELECT c.snmp_index,c.snmp_query_id,
                MAX(CASE WHEN c.field_name='ifName' THEN c.field_value END) AS if_name,
                MAX(CASE WHEN c.field_name='ifDescr' THEN c.field_value END) AS if_descr
         FROM host_snmp_cache c
         JOIN host_snmp_query h ON h.host_id=c.host_id AND h.snmp_query_id=c.snmp_query_id
         JOIN snmp_query sq ON sq.id=c.snmp_query_id
         WHERE sq.xml_path<>'<path_cacti>/resource/script_queries/icct_nms/ssh_interfaces.xml'
         AND c.host_id=? AND c.present=1 AND c.field_name IN ('ifName','ifDescr','ifIndex')
         GROUP BY c.snmp_query_id,c.snmp_index
         HAVING MAX(CASE WHEN c.field_name='ifIndex' THEN c.field_value END)=c.snmp_index",
        [(int)$host['id']]) ?: [];
    foreach ($inventory as $item) {
        $index = (int)$item['snmp_index'];
        $name = $item['if_name'] ?: $item['if_descr'];
        if (!$name || $index < 1 || (string)$index !== (string)$item['snmp_index']) continue;
        $ports[$index] ??= icct_backend_ports_normalize_name(['index'=>$index, 'name'=>$name, 'description'=>$item['if_descr'] ?? '',
            'admin'=>null, 'oper'=>null, 'status'=>'Unknown', 'fresh'=>false, 'collected'=>0]);
    }
    $view['ports'] = array_values($ports);
    if (!$groups) return $view;
    $now = time();
    $base = icct_nms_poller_seconds();
    foreach ($groups as $index=>$sources) {
        if (!isset($ports[$index])) continue;
        $port = $ports[$index];
        $metrics = icct_nms_port_graph_metrics($sources, $port['name'], $now, $base);
        if (!$metrics) continue;
        $ports[$index] = icct_nms_apply_port_graphs($port, $metrics, $view['fresh'], $view['collected']);
    }
    $view['ports'] = array_values($ports);
    return $view;
}
