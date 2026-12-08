<?php

require_once __DIR__ . '/../../../fcaps/services/fcaps_service.php';
require_once __DIR__ . '/../../../shared/services/presentation.php';

/** Match enabled policies to the same NTP data fields used by FCAPS. */
function icct_nms_ntp_poll_alarm_rules(int $id, array $metrics): array
{
    $rules = icct_nms_fault_rules($id);
    $graphMetrics = [];
    foreach (db_fetch_assoc_prepared(
        'SELECT DISTINCT g.graph_template_id, original.id AS metric_id, reading.data_source_name
         FROM plugin_icct_nms_ntp_bindings b
         JOIN graph_local g ON g.host_id=b.host_id
         JOIN graph_templates_item i ON i.local_graph_id=g.id
         JOIN data_template_rrd reading ON reading.id=i.task_item_id AND reading.local_data_id=b.local_data_id
         JOIN data_template_rrd original ON original.local_data_id=0
            AND original.data_template_id=reading.data_template_id AND original.data_source_name=reading.data_source_name
         WHERE b.host_id=?',
        [$id],
    ) ?: [] as $binding) {
        $graphMetrics[$binding['graph_template_id'] . ':' . $binding['metric_id']] = $binding['data_source_name'];
    }

    $byMetric = [];
    foreach ($rules as $rule) {
        if (empty($rule['enabled'])) continue;
        $source = $rule['source'] ?? 'rrd';
        $metric = match ($source) {
            'ntp' => $rule['parameter'] === 'collection_available' ? 'collection_ok' : $rule['parameter'],
            'rrd' => $graphMetrics[$rule['template_id'] . ':' . $rule['metric_id']] ?? '',
            default => '',
        };
        if (isset($metrics[$metric])) $byMetric[$metric][] = $rule;
    }
    return $byMetric;
}

/** Replay thresholds against one observation without publishing a historical alarm. */
function icct_nms_ntp_poll_alarm_matches(array $values, array $rulesByMetric): array
{
    return icct_nms_fault_threshold_matches($values, $rulesByMetric);
}
