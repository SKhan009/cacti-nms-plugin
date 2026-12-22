<?php

/** Resolve saved template metric IDs to the actual graph RRD data sources on this device. */
function icct_nms_fault_graph_sources(int $id, array $rule): array
{
    return db_fetch_assoc_prepared(
        'SELECT DISTINCT gl.id AS graph_id,gt.hash AS template_hash,gtg.title_cache,dtr.local_data_id,dtr.data_source_name,dtd.active,dtd.rrd_step,
         (SELECT MAX(pi.rrd_step) FROM poller_item pi WHERE pi.local_data_id=dtr.local_data_id AND pi.host_id=gl.host_id AND pi.rrd_name=dtr.data_source_name AND pi.present=1) AS poller_step
         FROM graph_local gl JOIN graph_templates gt ON gt.id=gl.graph_template_id JOIN graph_templates_graph gtg ON gtg.local_graph_id=gl.id
         JOIN graph_templates_item gti ON gti.local_graph_id=gl.id
         JOIN data_template_rrd dtr ON dtr.id=gti.task_item_id
         JOIN data_template_data dtd ON dtd.local_data_id=dtr.local_data_id
         JOIN data_template_rrd origin ON origin.id=? AND origin.local_data_id=0 AND origin.data_template_id=dtr.data_template_id
         AND origin.data_source_name=dtr.data_source_name
         WHERE gl.host_id=? AND gl.graph_template_id=? AND dtr.local_data_id>0 AND EXISTS (SELECT 1 FROM data_local dl WHERE dl.id=dtr.local_data_id AND dl.host_id=gl.host_id) AND (?=0 OR gl.id=?) ORDER BY gl.id,dtr.local_data_id,dtr.data_source_name',
        [$rule['metric_id'], $id, $rule['template_id'], $rule['limit_graph_id'] ?? 0, $rule['limit_graph_id'] ?? 0]
    );
}

/** Saved RRD rules with no graph cannot be evaluated; distinguish them from awaiting samples. */
function icct_nms_fault_graph_readiness(int $id, array $rules, array $observations): array
{
    $result = ['missing' => [], 'awaiting' => 0, 'active' => 0];
    $cache = [];
    foreach ($rules as $number => $rule) {
        if (empty($rule['enabled']) || ($rule['source'] ?? 'rrd') !== 'rrd') continue;
        $key = (int) $rule['template_id'] . ':' . (int) $rule['metric_id'] . ':' . ($rule['limit_graph_id'] ?? 0);
        if (!isset($cache[$key])) $cache[$key] = icct_nms_fault_graph_sources($id, $rule);
        if (!$cache[$key]) {
            $result['missing'][] = (string) $rule['name'];
            continue;
        }
        $graphIds = array_unique(array_map('intval', array_column($cache[$key], 'graph_id')));
        $fresh = [];
        foreach ($observations as $reading) {
            if (($reading['rule'] ?? null) === $number && is_numeric($reading['value'] ?? null) &&
                is_finite((float) $reading['value']) && !empty($reading['sample_time'])) {
                $fresh[] = (int) ($reading['graph_id'] ?? 0);
            }
        }
        if (!array_diff($graphIds, $fresh)) $result['active']++;
        else $result['awaiting']++;
    }
    return $result;
}



/** Evaluate one actual graph instance using the same native cadence and sample as Current Readings. */
function icct_nms_fault_graph_observation(array $rule, int $number, array $source, int $base, array &$cache, ?int $now = null): array
{
    $interval = icct_nms_effective_poll_interval($base, (int) (($source['poller_step'] ?? 0) ?: ($source['rrd_step'] ?? 0)));
    $value = null;
    $sample = 0;
    if ($source['active'] === 'on') {
        $reading = icct_nms_rrd_current_sample((int)$source['local_data_id'], $source['data_source_name'], $now ?? time(), $interval, $cache);
        $sample = $reading['sample_time'];
        if ($reading['status'] === 'Fresh' && $reading['value'] !== null &&
            icct_core_valid_sample($source['template_hash'], $reading['value'])) {
            $value = $reading['value'];
        }
    }
    return ['rule'=>$number, 'graph_id'=>(int)$source['graph_id'], 'graph'=>$source['title_cache'],
        'value'=>$value, 'sample_time'=>$sample, 'state'=>icct_nms_fault_state($rule, $value)];
}
