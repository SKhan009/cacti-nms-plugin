<?php

require_once __DIR__ . '/ntp_presets.php';
require_once __DIR__ . '/ntp_overview.php';
require_once __DIR__ . '/ntp_templates.php';

/** Filter an already ACL-authorized list; never add graphs or change native objects. */
function icct_nms_ntp_filter_device_graphs(int $id, array $graphs): array
{
    if (!$graphs) return [];
    $binding = icct_nms_ntp_binding($id);
    if (!$binding) return $graphs;
    $selected = array_fill_keys(array_map('intval', json_decode($binding['graph_ids'], true, 16, JSON_THROW_ON_ERROR)), true);
    $hashes = array_map(static fn($metric) => icct_nms_ntp_template_hash('graph:' . $metric), array_keys(icct_nms_ntp_metrics()));
    $native = array_fill_keys(array_map('intval', array_column(db_fetch_assoc_prepared(
        'SELECT gl.id FROM graph_local gl JOIN graph_templates gt ON gt.id=gl.graph_template_id ' .
        'WHERE gl.host_id=? AND gt.hash IN (' . implode(',', array_fill(0, count($hashes), '?')) . ')',
        array_merge([$id], $hashes),
    ), 'id')), true);
    $visible = [];
    foreach ($graphs as $graph) {
        $graphId = (int) $graph['local_graph_id'];
        if (isset($native[$graphId])) {
            if (!isset($selected[$graphId])) continue;
            $graph['ntp_graph'] = true;
        }
        $visible[] = $graph;
    }
    return $visible;
}

function icct_nms_ntp_graph_ranges(): array
{
    return ['1h' => ['1 hour', 3600], '24h' => ['24 hours', 86400], '7d' => ['7 days', 604800], '30d' => ['30 days', 2592000]];
}

/** Load the device's bound RRD and map only graphs visible to the operator. */
function icct_nms_ntp_graph_archive(int $id, int $start, int $end): array
{
    global $config;
    require_once __DIR__ . '/../../../graphs/services/graph_service.php';
    require_once __DIR__ . '/../../../shared/services/native_rrd.php';
    require_once $config['base_path'] . '/lib/rrd.php';
    $binding = icct_nms_ntp_binding($id);
    $sourceId = (int) ($binding['local_data_id'] ?? 0);
    if (!$sourceId) {
        return [];
    }
    $graphs = icct_nms_ntp_filter_device_graphs($id, icct_nms_device_graphs($id));
    $visible = array_column(array_filter($graphs, static fn ($graph) => !empty($graph['ntp_graph'])), 'local_graph_id');
    if (!$visible) {
        return [];
    }
    $metrics = db_fetch_assoc_prepared(
        'SELECT dtr.data_source_name, MIN(gti.local_graph_id) AS graph_id FROM graph_templates_item gti ' .
        'JOIN data_template_rrd dtr ON dtr.id=gti.task_item_id ' .
        'JOIN data_local dl ON dl.id=dtr.local_data_id AND dl.host_id=? ' .
        'JOIN data_template_data dtd ON dtd.local_data_id=dl.id ' .
        'JOIN data_input di ON di.id=dtd.data_input_id AND di.hash=? ' .
        'WHERE dtr.local_data_id=? AND gti.local_graph_id IN (' .
        implode(',', array_fill(0, count($visible), '?')) . ') GROUP BY dtr.data_source_name',
        array_merge([$id, icct_nms_ntp_template_hash('input'), $sourceId], $visible),
    );
    if (!$metrics) {
        return [];
    }

    $path = get_data_source_path($sourceId, true);
    if (!$path) {
        return [];
    }
    $fetch = icct_nms_rrd_fetch($sourceId, $start, $end, 0, true, $path);
    $archive = [];
    $definitions = icct_nms_ntp_metrics();
    foreach ($metrics as $mapping) {
        $metric = $mapping['data_source_name'];
        if (!isset($definitions[$metric])) {
            continue;
        }
        $column = array_search($metric, $fetch['data_source_names'] ?? [], true);
        $archive[$metric] = [
            'graph_id' => (int) $mapping['graph_id'],
            'points' => icct_nms_ntp_graph_points($column === false ? [] : ($fetch['values'][$column] ?? []), $start, $end),
        ];
    }
    return array_replace(array_intersect_key($definitions, $archive), $archive);
}

/** Cacti's graph image endpoint honors the supplied interval. */
function icct_nms_ntp_graph_image_url(int $graphId, int $start, int $end): string
{
    global $config;
    return $config['url_path'] . 'graph_image.php?' . http_build_query([
        'local_graph_id' => $graphId,
        'rra_id' => 0,
        'graph_start' => $start,
        'graph_end' => $end,
    ]);
}

/** Summarize the visible native graph data source in the selected time window. */
function icct_nms_ntp_graph_readings(int $id, string $range): array
{
    $end = time();
    $start = $end - (icct_nms_ntp_graph_ranges()[$range][1] ?? 3600);
    $archive = icct_nms_ntp_graph_archive($id, $start, $end);
    $readings = [];
    $definitions = icct_nms_ntp_metrics();
    foreach ($archive as $metric => $series) {
        $unit = $definitions[$metric][1];
        $format = static fn ($value): string => trim(sprintf('%.3F', $value) . ' ' . $unit);
        $points = $series['points'];
        $points = array_filter($points, static fn ($point) => $point !== null);
        $lastInRange = array_key_last($points);
        $readings[$metric] = [
            'graph_id' => $series['graph_id'],
            'graph_url' => icct_nms_ntp_graph_image_url($series['graph_id'], $start, $end),
            'value' => $lastInRange === null ? null : $points[$lastInRange],
            'last_recorded' => $lastInRange === null ? 'Unavailable' : $format($points[$lastInRange]),
            'recorded_at' => icct_nms_ntp_report_time($lastInRange),
            'minimum' => $points ? $format(min($points)) : '—',
            'average' => $points ? $format(array_sum($points) / count($points)) : '—',
            'maximum' => $points ? $format(max($points)) : '—',
        ];
    }
    return $readings;
}

/** Explain the last archived value without turning a missing or averaged state into a success. */
function icct_nms_ntp_graph_value_label(string $metric, array $reading, bool $direct): string
{
    $value = $reading['value'];
    if ($value === null) {
        return 'No reading recorded';
    }
    if ($metric === 'synchronized' || $metric === 'collection_ok') {
        if ($value > 0 && $value < 1) {
            return 'Status varied in this interval';
        }
        return $metric === 'synchronized'
            ? ($value === 1.0 ? 'Synchronized' : 'Out of sync')
            : ($value === 1.0 ? 'Reading received' : 'Collection failed');
    }
    if ($metric === 'stratum' && floor($value) === $value) {
        return 'Stratum ' . (int) $value;
    }
    if ($metric === 'offset_ms' && $direct) {
        $difference = round(abs($value), 3);
        return $difference === 0.0 ? 'Less than 0.001 ms apart'
            : sprintf('NTP server %.3F ms %s Cacti', $difference, $value > 0 ? 'ahead of' : 'behind');
    }
    return $reading['last_recorded'];
}

function icct_nms_ntp_graph_page_url(int $graphId): string
{
    global $config;
    return $config['url_path'] . 'graph.php?' . http_build_query(['action' => 'view', 'local_graph_id' => $graphId]);
}

function icct_nms_ntp_graph_points(array $points, int $start, int $end): array
{
    $points = array_filter($points, static fn ($time) => $time >= $start && $time <= $end, ARRAY_FILTER_USE_KEY);
    ksort($points, SORT_NUMERIC);
    return array_map(static fn ($value) => is_numeric($value) && is_finite((float) $value) ? (float) $value : null, $points);
}
