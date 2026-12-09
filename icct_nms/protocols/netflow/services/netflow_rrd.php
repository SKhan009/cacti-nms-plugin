<?php
require_once __DIR__ . '/../../../shared/services/native_rrd.php';
require_once __DIR__ . '/netflow_metrics.php';
require_once __DIR__ . '/../../../shared/services/polling_cadence.php';

/** Select one completed RRD interval; never fill missing fields from another sample. */
function icct_nms_netflow_rrd_sample(array $fetch, int $now, int $step, bool $requireFresh = true): array
{
    $times = [];
    foreach ($fetch['values'] ?? [] as $points) {
        foreach ($points as $at => $value) {
            if ((int)$at <= $now && is_numeric($value) && is_finite((float)$value)) $times[(int)$at] = true;
        }
    }
    if (!$times) return ['values'=>[], 'observed_epoch'=>null];
    $at = max(array_keys($times));
    if ($requireFresh && $now - $at > 2 * $step + 30) return ['values'=>[], 'observed_epoch'=>$at];
    $values = [];
    foreach (icct_nms_netflow_metrics() as $name => $definition) {
        $column = array_search($name, $fetch['data_source_names'] ?? [], true);
        $value = $column === false ? null : ($fetch['values'][$column][$at] ?? null);
        $values[$name] = is_numeric($value) && is_finite((float)$value) ? (float)$value : null;
    }
    return ['values'=>$values, 'observed_epoch'=>$at];
}

function icct_nms_netflow_rrd_current(int $id, int $step, bool $requireFresh = true): array
{
    global $config;
    require_once $config['base_path'] . '/lib/rrd.php';
    $source = (int)db_fetch_cell_prepared('SELECT dl.id FROM data_local dl JOIN data_template dt ON dt.id=dl.data_template_id WHERE dl.host_id=? AND dt.hash=? ORDER BY dl.id LIMIT 1',
        [$id, md5('icct_nms:netflow:native:v1:data')]);
    if (!$source) return ['values'=>[], 'observed_epoch'=>null];
    $now = time();
    $cadence = icct_nms_effective_poll_interval(icct_nms_poller_seconds(), $step);
    return icct_nms_netflow_rrd_sample(icct_nms_rrd_fetch($source, $now - 4*$cadence, $now, $step, true, null, 'AVERAGE') ?: [], $now, $cadence, $requireFresh);
}

/** Keep the Cacti archive timestamps and unknown values without mixing intervals. */
function icct_nms_netflow_rrd_intervals(array $fetch, array $metrics, int $start, int $end): array
{
    $rows = [];
    $times = [];
    foreach ($fetch['data_source_names'] ?? [] as $column => $metric) {
        if (!isset($metrics[$metric])) continue;
        foreach ($fetch['values'][$column] ?? [] as $time => $value) {
            $time = (int) $time;
            $times[$time] = true;
            if ($time > $start && $time <= $end && is_numeric($value) && is_finite((float) $value)) {
                $rows[$time][$metric] = (float) $value;
            }
        }
    }
    $interval = null;
    if (count($times) > 1) {
        $times = array_keys($times);
        sort($times, SORT_NUMERIC);
        $interval = $times[1] - $times[0];
    }
    krsort($rows, SORT_NUMERIC);
    return ['interval'=>$interval, 'rows'=>$rows];
}

/** Match enabled rules to the exact visible graph template and data field. */
function icct_nms_netflow_archive_alarm_rules(array $rules, array $graphSources, array $metrics): array
{
    $graphMetrics = [];
    foreach ($graphSources as $source) {
        if (isset($source['metric_id'], $metrics[$source['data_source_name']])) {
            $graphMetrics[$source['graph_template_id'] . ':' . $source['metric_id']] = $source['data_source_name'];
        }
    }
    $byMetric = [];
    foreach ($rules as $rule) {
        if (empty($rule['enabled']) || ($rule['source'] ?? 'rrd') !== 'rrd') continue;
        $metric = $graphMetrics[$rule['template_id'] . ':' . $rule['metric_id']] ?? null;
        if ($metric !== null) $byMetric[$metric][] = $rule;
    }
    return $byMetric;
}

/** Use the assigned graph data source, scoped to graphs the operator can view. */
function icct_nms_netflow_rrd_report(
    int $id, int $start, int $end, ?string $metric = null, ?int $page = 1, string $severity = '',
): array
{
    global $config;
    require_once __DIR__ . '/../../../graphs/services/graph_service.php';
    require_once __DIR__ . '/../../../shared/services/presentation.php';
    require_once __DIR__ . '/netflow_templates.php';
    require_once $config['base_path'] . '/lib/rrd.php';
    if ($severity !== '' && $severity !== 'any_alarm' && !isset(icct_nms_severity_colors()[$severity])) {
        throw new InvalidArgumentException('Choose a valid archive alarm severity.');
    }
    $empty = ['metrics'=>[], 'interval'=>null, 'rows'=>[], 'page'=>1, 'pages'=>1, 'total'=>0, 'latest_epoch'=>null];
    $source = (int) db_fetch_cell_prepared(
        'SELECT dl.id FROM data_local dl JOIN data_template dt ON dt.id=dl.data_template_id
         WHERE dl.host_id=? AND dt.hash=? ORDER BY dl.id LIMIT 1',
        [$id, icct_nms_netflow_template_hash('data')],
    );
    if (!$source) return $empty;
    $visible = array_column(icct_nms_device_graphs($id), 'local_graph_id');
    if (!$visible) return $empty;
    $mapped = db_fetch_assoc_prepared(
        'SELECT DISTINCT g.graph_template_id, original.id AS metric_id, dtr.data_source_name
         FROM graph_templates_item gi JOIN graph_local g ON g.id=gi.local_graph_id
         JOIN data_template_rrd dtr ON dtr.id=gi.task_item_id
         LEFT JOIN data_template_rrd original ON original.local_data_id=0
             AND original.data_template_id=dtr.data_template_id AND original.data_source_name=dtr.data_source_name
         WHERE dtr.local_data_id=? AND gi.local_graph_id IN (' .
         implode(',', array_fill(0, count($visible), '?')) . ')',
        array_merge([$source], $visible),
    );
    $metrics = array_intersect_key(icct_nms_netflow_metrics(), array_fill_keys(array_column($mapped ?: [], 'data_source_name'), true));
    if ($metric !== null) $metrics = array_intersect_key($metrics, [$metric=>true]);
    if (!$metrics) return $empty;

    $fetch = icct_nms_rrd_fetch($source, $start, $end, 0, true, null, 'AVERAGE');
    $archive = icct_nms_netflow_rrd_intervals($fetch ?: [], $metrics, $start, $end);
    $rows = $archive['rows'];
    $rulesByMetric = [];
    if ($rows && ($page !== null || $severity !== '')) {
        require_once __DIR__ . '/../../../fcaps/services/fcaps_service.php';
        $rulesByMetric = icct_nms_netflow_archive_alarm_rules(icct_nms_fault_rules($id), $mapped ?: [], $metrics);
    }
    if ($severity !== '') {
        $rows = array_filter($rows, static function (array $values) use ($severity, $rulesByMetric): bool {
            $matches = icct_nms_fault_threshold_matches($values, $rulesByMetric);
            return $severity === 'any_alarm' ? (bool) $matches : in_array($severity, array_column($matches, 'severity'), true);
        });
    }
    $total = count($rows);
    $latest = array_key_first($rows);
    $size = 10;
    $pages = max(1, (int) ceil($total / $size));
    $current = min($pages, max(1, $page ?? 1));
    if ($page !== null) $rows = array_slice($rows, ($current - 1) * $size, $size, true);
    $result = [];
    foreach ($rows as $epoch => $values) {
        $result[] = ['epoch'=>$epoch, 'values'=>$values,
            'alarms'=>$rulesByMetric ? icct_nms_fault_threshold_matches($values, $rulesByMetric) : []];
    }
    return ['metrics'=>$metrics, 'interval'=>$archive['interval'], 'rows'=>$result, 'page'=>$current,
        'pages'=>$pages, 'total'=>$total, 'latest_epoch'=>$latest];
}
