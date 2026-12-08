<?php

require_once __DIR__ . '/../../../fcaps/services/graph_alarm_severities.php';

require_once __DIR__ . '/ntp_templates.php';

/** Draft graph thresholds. Existing NTP policies can already monitor these readings. */
function icct_nms_ntp_install_graph_alarm_presets(): void
{
    $thresholds = [
        'offset_ms' => ['outside', -50, 50, 'Major'],
        'absolute_offset_ms' => ['above', null, 50, 'Major'],
        'rms_offset_ms' => ['above', null, 25, 'Warning'],
        'jitter_ms' => ['above', null, 20, 'Warning'],
        'peer_delay_ms' => ['above', null, 50, 'Minor'],
        'root_delay_ms' => ['above', null, 100, 'Minor'],
        'root_dispersion_ms' => ['above', null, 100, 'Warning'],
        'system_offset_ms' => ['outside', -50, 50, 'Major'],
        'frequency_ppm' => ['outside', -100, 100, 'Information'],
        'residual_freq_ppm' => ['outside', -10, 10, 'Information'],
        'skew_ppm' => ['above', null, 100, 'Warning'],
        'update_interval_s' => ['above', null, 1024, 'Information'],
        'stratum' => ['above', null, 8, 'Warning'],
        'synchronized' => ['equals', null, 0, 'Critical'],
        'collection_ok' => ['equals', null, 0, 'Major'],
        'age_seconds' => ['above', null, 900, 'Warning'],
        'duration_ms' => ['above', null, 1000, 'Minor'],
    ];
    foreach (icct_nms_ntp_metrics() as $metric => [$label, $unit]) {
        [$condition, $minimum, $maximum, $severity] = $thresholds[$metric];
        $binding = db_fetch_row_prepared(
            'SELECT g.id AS graph_id, r.id AS metric_id
             FROM graph_templates g
             JOIN graph_templates_item i ON i.graph_template_id=g.id AND i.local_graph_id=0
             JOIN data_template_rrd r ON r.id=i.task_item_id AND r.local_data_id=0
             WHERE g.hash=? AND r.data_source_name=? LIMIT 1',
            [icct_nms_ntp_template_hash('graph:' . $metric), $metric],
        );
        if (!$binding) {
            throw new RuntimeException('NTP alarm graph source is missing: ' . $metric);
        }
        $rule = [
            'preset_key' => hash('sha256', 'icct_nms:ntp:graph-alarm:v1:' . $metric),
            'source' => 'rrd',
            'template_id' => (int) $binding['graph_id'],
            'metric_id' => (int) $binding['metric_id'],
            'parameter' => $metric,
            'name' => match ($metric) {
                'synchronized' => 'NTP not synchronized',
                'collection_ok' => 'NTP collection unavailable',
                default => 'NTP ' . $label,
            },
            'units' => $unit,
            'oid' => '',
            'scale' => 1,
            'condition' => $condition,
            'minimum' => $minimum,
            'maximum' => $maximum,
            'severity' => $severity,
            'description' => 'Draft threshold for the Cacti NTP graph reading.',
            'corrective_action' => 'Check the NTP source and compare the reading with its normal range.',
            'email_recipients' => '',
            'enabled' => false,
            'email' => false,
            'audio' => false,
        ];
        icct_nms_seed_graph_alarm_severities($rule);
    }
}
