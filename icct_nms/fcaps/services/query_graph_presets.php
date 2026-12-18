<?php

/** Resolve factory drafts using the native graph and data-template hashes, not guessed IDs. */
function icct_nms_query_graph_preset_candidates(int $templateId): array
{
    static $metrics;
    $metrics ??= json_decode(file_get_contents(__DIR__ . '/query_graph_presets.json'), true, 64, JSON_THROW_ON_ERROR);
    $rows = db_fetch_assoc_prepared(
        'SELECT DISTINCT gt.hash AS graph_hash,dtr.hash AS metric_hash,dtr.id AS metric_id,dtr.data_source_name
         FROM graph_templates gt JOIN graph_templates_item gti ON gti.graph_template_id=gt.id AND gti.local_graph_id=0
         JOIN data_template_rrd dtr ON dtr.id=gti.task_item_id AND dtr.local_data_id=0 WHERE gt.id=?',
        [$templateId]
    );
    $rules = [];
    foreach ($rows as $row) {
        $matched = false;
        foreach ($metrics as $metric) {
            if ($row['graph_hash'] !== $metric['graph_hash'] || $row['metric_hash'] !== $metric['metric_hash'] ||
                $row['data_source_name'] !== $metric['data_source_name']) continue;
            $matched = true;
            foreach ($metric['rules'] as $rule) {
                $rules[$rule['preset_key']] = $rule + ['template_id'=>$templateId, 'metric_id'=>(int)$row['metric_id']];
            }
        }
        if (!$matched) {
            // Custom/native imported templates may have different hashes. Offer an
            // editable draft from the actual metric, never invent a numerical bound.
            $key = hash('sha256', 'query-metric-draft:' . $row['graph_hash'] . ':' . $row['metric_hash']);
            $parameter = mb_strcut((string)$row['data_source_name'], 0, 100, 'UTF-8');
            $rules[$key] = [
                'preset_key'=>$key, 'source'=>'rrd', 'template_id'=>$templateId,
                'metric_id'=>(int)$row['metric_id'], 'parameter'=>$parameter,
                'name'=>$parameter . ' — Threshold', 'units'=>'', 'oid'=>'', 'scale'=>1,
                'condition'=>'above', 'minimum'=>null, 'maximum'=>null, 'severity'=>'Warning',
                'description'=>'Set a threshold appropriate to this configured data source.',
                'corrective_action'=>'Review the measured value and configure an appropriate threshold.',
                'email_recipients'=>'', 'enabled'=>false, 'email'=>false, 'audio'=>false,
            ];
        }
    }
    return array_values($rules);
}

/** Install editable, disabled draft presets for known native RRD metric identities only. */
function icct_nms_seed_query_graph_presets(int $templateId): int
{
    $key = 'graph_fault_presets_' . $templateId;
    // An existing list (including an explicitly empty list) belongs to the administrator.
    if (db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_icct_nms_meta WHERE meta_key=?', [$key])) return 0;
    $rules = icct_nms_query_graph_preset_candidates($templateId);
    if (!$rules) return 0;
    // INSERT IGNORE also protects simultaneous configuration requests from overwriting presets.
    if (db_execute_prepared('INSERT IGNORE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        [$key, json_encode($rules, JSON_THROW_ON_ERROR)]) === false) {
        throw new RuntimeException('Could not save graph alarm presets.');
    }
    return count($rules);
}
