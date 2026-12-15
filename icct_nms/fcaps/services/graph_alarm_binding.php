<?php

/** Resolve saved template metric IDs to the actual graph RRD data sources on this device. */
function icct_nms_fault_graph_sources(int $id, array $rule): array
{
    return db_fetch_assoc_prepared(
        'SELECT DISTINCT gl.id AS graph_id,gtg.title_cache,dtr.local_data_id,dtr.data_source_name
         FROM graph_local gl JOIN graph_templates_graph gtg ON gtg.local_graph_id=gl.id
         JOIN graph_templates_item gti ON gti.local_graph_id=gl.id
         JOIN data_template_rrd dtr ON dtr.id=gti.task_item_id
         JOIN data_template_rrd origin ON origin.id=? AND origin.data_template_id=dtr.data_template_id
         AND origin.data_source_name=dtr.data_source_name
         WHERE gl.host_id=? AND gl.graph_template_id=? AND dtr.local_data_id>0',
        [$rule['metric_id'], $id, $rule['template_id']]
    );
}

/** Saved RRD rules with no graph cannot be evaluated; distinguish them from awaiting samples. */
function icct_nms_fault_graph_readiness(int $id, array $rules, array $observations): array
{
    $result = ['missing' => [], 'awaiting' => 0, 'active' => 0];
    $cache = [];
    foreach ($rules as $number => $rule) {
        if (empty($rule['enabled']) || ($rule['source'] ?? 'rrd') !== 'rrd') continue;
        $key = (int) $rule['template_id'] . ':' . (int) $rule['metric_id'];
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

