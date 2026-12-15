<?php
require_once __DIR__ . '/../../../shared/services/native_rrd.php';

/** Resolve a permitted interface graph, never a device-wide traffic total. */
function icct_nms_traffic_candidates(array $rows, int $index, string $port): array
{
    $matches = [];
    $indexes = [];
    foreach ($rows as $row) {
        $i = (int) $row['snmp_index'];
        if ($i < 1 || (string) $i !== (string) $row['snmp_index']) continue;
        if ($index > 0 && $index !== $i) continue;
        $labels = array_filter([$row['if_name'], $row['if_descr']], 'strlen');
        $named = $port !== '' && strcasecmp($port, 'ifIndex ' . $i) !== 0;
        if ($named && $labels && !in_array($port, $labels, true)) continue;
        if (!$index && (!$named || !in_array($port, $labels, true))) continue;
        $indexes[$i] = true;
        $matches[$row['local_data_id']] = $row;
    }
    return count($indexes) === 1 ? array_values($matches) : [];
}

/** Cacti stores interface octet counters as bytes per second in AVERAGE archives. */
function icct_nms_traffic_sample(array $fetch, int $now, int $interval): ?array
{
    $sample = [];
    foreach (['in', 'out'] as $direction) {
        $column = array_search('traffic_' . $direction, $fetch['data_source_names'] ?? [], true);
        if ($column === false) return null;
        $points = $fetch['values'][$column] ?? [];
        krsort($points, SORT_NUMERIC);
        foreach ($points as $stamp => $value) {
            if ($stamp > $now) continue;
            // Skip only RRDtool's future bucket. An unknown completed bucket is a gap.
            if ($now - $stamp > 2 * $interval || !is_numeric($value) || $value < 0 ||
                !is_finite((float) $value * 8) || ($sample['sample_ended'] ?? $stamp) !== $stamp) return null;
            $sample['sample_ended'] = (int) $stamp;
            $sample[$direction . '_bps'] = (float) $value * 8;
            break;
        }
        if (!isset($sample[$direction . '_bps'])) return null;
    }
    $stamps = array_keys($points);
    $step = count($stamps) > 1 ? (int) $stamps[0] - (int) $stamps[1] : $interval;
    if ($step <= 0 || $step > $interval) return null;
    $sample['sample_seconds'] = $step;
    $sample['sample_started'] = $sample['sample_ended'] - $sample['sample_seconds'];
    return $sample;
}

// While Cacti writes the next bucket, show at most one preceding complete pair.
// Keep its real timestamp and never treat it as a current observation.
function icct_nms_previous_traffic_sample(array $fetch, int $now, int $interval): ?array
{
    if ($interval <= 0) return null;
    $boundary = $now - $now % $interval;
    foreach (['traffic_in', 'traffic_out'] as $name) {
        $column = array_search($name, $fetch['data_source_names'] ?? [], true);
        if ($column === false) return null;
        $points = $fetch['values'][$column] ?? [];
        if (array_key_exists($boundary, $points) && !in_array($points[$boundary], ['U', null, 'NaN', 'nan'], true)) return null;
    }
    $previous = icct_nms_traffic_sample($fetch, $boundary - 1, $interval);
    if (!$previous || $previous['sample_ended'] !== $boundary - $interval ||
        $previous['sample_seconds'] !== $interval) return null;
    return $previous + ['measurement_state' => 'previous',
        'measurement_message' => 'Last complete sample. Waiting for the next graph reading.'];
}

function icct_nms_graph_bandwidth(array $link, string $end, array $reading): array
{
    global $config;
    if (!empty($link[$end . '_manual'])) return $reading;
    // A saved fingerprint must still match before using the index of a managed port.
    if (!empty($link[$end . '_identity']) && empty($reading['available'])) return $reading;
    $host = (int) $link[$end];
    $index = (int) ($reading['ifindex'] ?? $link[$end . '_ifindex'] ?? 0);
    $port = ($reading['available'] ?? false) ? $reading['port'] : ($link[$end . '_port'] ?? '');
    if (!$index && preg_match('/^ifIndex ([1-9][0-9]*)$/iD', $port, $m)) $index = (int) $m[1];
    if (!$index && $port === '') return $reading;
    $graphs = array_filter(array_map('intval', array_column(icct_nms_device_graphs($host), 'local_graph_id')));
    if (!$graphs) {
        if (($reading['measurement_state'] ?? '') !== 'valid') {
            $reading['measurement_message'] = 'No accessible traffic graph for this interface.';
        }
        return $reading;
    }
    $ids = implode(',', $graphs);
    $rows = db_fetch_assoc_prepared(
        "SELECT d.id AS local_data_id,d.snmp_index,MIN(gl.id) AS graph_id,
                COALESCE(MAX(CASE WHEN c.field_name='ifName' THEN c.field_value END),'') AS if_name,
                COALESCE(MAX(CASE WHEN c.field_name='ifDescr' THEN c.field_value END),'') AS if_descr,
                MAX(CASE WHEN c.field_name='ifSpeed' THEN c.field_value END) AS speed,
                MAX(CASE WHEN c.field_name='ifHighSpeed' THEN c.field_value END) AS high_speed
         FROM graph_local gl
         JOIN graph_templates_item g ON g.local_graph_id=gl.id
         JOIN data_template_rrd r ON r.id=g.task_item_id
         JOIN data_local d ON d.id=r.local_data_id AND d.host_id=gl.host_id
         JOIN host_snmp_query h ON h.host_id=d.host_id AND h.snmp_query_id=d.snmp_query_id
         JOIN data_template_data t ON t.local_data_id=d.id AND t.active='on'
         JOIN host_snmp_cache c ON c.host_id=d.host_id AND c.present=1 AND c.snmp_query_id=d.snmp_query_id
              AND c.snmp_index=d.snmp_index AND c.field_name IN ('ifName','ifDescr','ifSpeed','ifHighSpeed')
         WHERE gl.host_id=? AND gl.id IN ($ids) AND d.snmp_query_id=gl.snmp_query_id AND d.snmp_index=gl.snmp_index AND d.snmp_query_id>0
              AND r.data_source_name IN ('traffic_in','traffic_out') AND r.data_source_type_id IN (2,3)
         GROUP BY d.id,d.snmp_index HAVING COUNT(DISTINCT r.data_source_name)=2
         ORDER BY d.id DESC", [$host]);
    $sources = icct_nms_traffic_candidates($rows, $index, $port);
    if ($sources) {
        // A missing graph sample must not silently switch the tooltip to discovery counters.
        $reading['in_bps'] = $reading['out_bps'] = null;
        $reading['measurement_state'] = 'waiting_for_graph';
        $reading['bandwidth_source'] = 'Cacti graph RRD';
        unset($reading['sample_started'], $reading['sample_ended'], $reading['sample_seconds']);
    }
    $now = time();
    $best = null;
    foreach ($sources as $row) {
        try {
            require_once $config['base_path'] . '/lib/rrd.php';
            $id = (int) $row['local_data_id'];
            $interval = icct_nms_rrd_cadence($id, icct_nms_poller_seconds());
            $fetch = icct_nms_rrd_fetch($id, $now - 4 * $interval, $now, $interval);
            $sample = icct_nms_traffic_sample($fetch, $now, $interval);
            if (!$sample || $now - $sample['sample_ended'] >= $interval) {
                $sample = icct_nms_previous_traffic_sample($fetch, $now, $interval);
            }
        } catch (Throwable $failure) {
            continue;
        }
        if (!$sample || ($best && $sample['sample_ended'] <= $best['sample_ended'])) continue;
        $speed = (float) $row['high_speed'] * 1000000 ?: (float) $row['speed'];
        $best = $sample + [
            'available' => true, 'measurement_state' => 'valid', 'measurement_message' => '',
            'bandwidth_source' => 'Cacti graph RRD', 'graph_id' => (int) $row['graph_id'],
            'ifindex' => (int) $row['snmp_index'], 'port' => $row['if_name'] ?: ($row['if_descr'] ?: $port),
            'capacity_bps' => $reading['capacity_bps'] ?? ($speed > 0 ? $speed : null),
            'collected' => icct_nms_display_time(date('Y-m-d H:i:s', $sample['sample_ended'])),
            'collected_epoch' => $sample['sample_ended'], 'interval_seconds' => $interval,
            'status' => $reading['status'] ?? 'Unknown',
        ];
    }
    if ($best) return array_replace($reading, $best);
    if (($reading['measurement_state'] ?? '') !== 'valid') {
        $reading['measurement_message'] = $sources
            ? 'Waiting for a fresh traffic sample from the interface graph.'
            : 'No matching interface traffic graph is available for this port.';
    }
    return $reading;
}
