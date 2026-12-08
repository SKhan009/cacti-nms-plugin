<?php
require_once __DIR__ . '/../../../shared/services/native_rrd.php';
require_once __DIR__ . '/netflow_metrics.php';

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
    return icct_nms_netflow_rrd_sample(icct_nms_rrd_fetch($source, $now - 4*$step, $now, $step, true, null, 'AVERAGE') ?: [], $now, $step, $requireFresh);
}
