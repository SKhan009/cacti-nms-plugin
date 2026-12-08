<?php

/** Add selectable severity alternatives without changing saved thresholds or enabled states. */
function icct_nms_seed_graph_alarm_severities(array $defaultRule): void
{
    $key = 'graph_fault_presets_' . $defaultRule['template_id'];
    $stored = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]);
    $rules = $stored === false || $stored === null
        ? [$defaultRule]
        : json_decode($stored, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($rules) || array_values($rules) !== $rules) {
        throw new RuntimeException('Invalid stored graph alarm presets.');
    }
    $original = $rules;
    $covered = [];
    foreach ($rules as $rule) {
        if ((int) ($rule['metric_id'] ?? 0) === $defaultRule['metric_id']) {
            $covered[$rule['severity'] ?? ''] = true;
        }
    }
    foreach (['Information', 'Minor', 'Warning', 'Major', 'Critical'] as $severity) {
        if (isset($covered[$severity])) {
            continue;
        }
        $rules[] = array_replace($defaultRule, [
            'preset_key' => hash('sha256', $defaultRule['preset_key'] . ':severity:' . $severity),
            'name' => $defaultRule['name'] . ' (' . $severity . ')',
            'severity' => $severity,
            'enabled' => false,
            'description' => ($defaultRule['description'] ?? '') . ' This is an alternate severity for the same threshold.',
        ]);
    }
    $json = json_encode($rules, JSON_THROW_ON_ERROR);
    if ($stored === false || $stored === null) {
        icct_backend_category_execute(
            'INSERT IGNORE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
            [$key, $json],
        );
    } elseif ($rules !== $original) {
        icct_backend_category_execute(
            'UPDATE plugin_icct_nms_meta SET meta_value=?,updated_at=NOW() WHERE meta_key=? AND BINARY meta_value=BINARY ?',
            [$json, $key, $stored],
        );
    }
}
