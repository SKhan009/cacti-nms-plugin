<?php

require_once __DIR__ . '/ntp_presets.php';
require_once __DIR__ . '/ntp_templates.php';
require_once __DIR__ . '/../../../shared/services/backend.php';

require_once __DIR__ . '/../../../inventory/discovery/services/onboarding_snapshot.php';
require_once __DIR__ . '/../../shared/services/protocol_preset_service.php';

/** Cacti has just created the first graph; attach the rest before it creates more sources. */
function icct_nms_ntp_template_associated($data)
{
    static $prepared = [];
    $id = (int) ($data['host_id'] ?? 0);
    $template = (int) ($data['graph_template_id'] ?? 0);
    if (!$id || !$template || isset($prepared[$id]) || !icct_nms_ntp_ready()) return $data;
    $hash = db_fetch_cell_prepared('SELECT hash FROM graph_templates WHERE id=?', [$template]);
    $hashes = array_map(static fn($metric) => icct_nms_ntp_template_hash('graph:' . $metric), array_keys(icct_nms_ntp_metrics()));
    if (!in_array($hash, $hashes, true) || icct_nms_protocol_hook_deferred($id, 'ntp')) return $data;
    $lock = 'icct_ntp_' . $id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,5)', [$lock]) !== 1) throw new RuntimeException('NTP graph provisioning is busy. Retry the template association.');
    try {
        $binding = icct_nms_ntp_binding($id);
        $values = $binding['settings'] ?? icct_nms_device_protocol_preset($id, 'ntp');
        if (!$values) throw new RuntimeException('Install NTP default presets before associating their templates.');
        icct_nms_ntp_provision($id, $values);
        $prepared[$id] = true;
        // Assignment, alarms and state are written only by the explicit protocol save/onboarding.
    } finally { db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]); }
    return $data;
}
