<?php

/** Seed the graph's starter choices once, including disabled severity alternatives. */
function icct_nms_seed_graph_alarm_severities(array $defaultRule): void
{
    $key = 'graph_fault_presets_' . $defaultRule['template_id'];
    $stored = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]);
    if ($stored !== false && $stored !== null) {
        // A saved list can intentionally omit a severity or contain no rules at all.
        return;
    }

    $rules = [$defaultRule];
    foreach (['Information', 'Minor', 'Warning', 'Major', 'Critical'] as $severity) {
        if ($severity === $defaultRule['severity']) continue;
        $rules[] = array_replace($defaultRule, [
            'preset_key' => hash('sha256', $defaultRule['preset_key'] . ':severity:' . $severity),
            'name' => $defaultRule['name'] . ' (' . $severity . ')',
            'severity' => $severity,
            'enabled' => false,
            'description' => ($defaultRule['description'] ?? '') . ' This is an alternate severity for the same threshold.',
        ]);
    }
    icct_backend_category_execute(
        'INSERT IGNORE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        [$key, json_encode($rules, JSON_THROW_ON_ERROR)],
    );
}
