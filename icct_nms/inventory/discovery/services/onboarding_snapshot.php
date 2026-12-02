<?php

/** A discovery preset is copied once. Subsequent catalogue edits belong to new devices. */
function icct_nms_onboarding_snapshot(int $id): array
{
    if (!$id) return [];
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
        ['automation_preset_' . $id]);
    return $raw ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : [];
}

/** Only use the snapshot while the device still has its original classification. */
function icct_nms_onboarding_type(int $id, array $classification): ?array
{
    $type = icct_nms_onboarding_snapshot($id)['type'] ?? null;
    return $type && (int) $type['category_id'] === (int) ($classification['category_id'] ?? 0)
        && $type['name'] === ($classification['device_type'] ?? '') ? $type : null;
}

function icct_nms_onboarding_insert_meta(string $key, $value): void
{
    icct_backend_category_execute(
        'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())
         ON DUPLICATE KEY UPDATE meta_key=VALUES(meta_key)', [$key, $value]);
}

/** Explicit removal is a device override too; do not re-add it on the next wizard load. */
function icct_nms_removed_protocols(int $id): array
{
    if (!$id) return [];
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['device_removed_protocols_' . $id]);
    return $raw ? json_decode($raw, true, 32, JSON_THROW_ON_ERROR) : [];
}

function icct_nms_onboarding_stage_saved(int $id, string $action, array $input): void
{
    $protocol = $action === 'remove_protocol' || $action === 'toggle_protocol' ? ($input['protocol'] ?? '')
        : ($action === 'discovery' ? ($input['discovery_protocol'] ?? '') : $action);
    $supported = ['snmp','ssh','serial','syslog','netflow','ntp','cdp','lldp','diagnostics'];
    if (!in_array($protocol, $supported, true)) return;
    $removed = icct_nms_removed_protocols($id);
    $removed = array_values(array_diff($removed, [$protocol]));
    if ($action === 'remove_protocol') $removed[] = $protocol;
    icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        ['device_removed_protocols_' . $id, json_encode($removed, JSON_THROW_ON_ERROR)]);
    if ($action === 'toggle_protocol') return; // A switch alone does not supply missing connection settings.
    $key = 'automation_onboarding_' . $id;
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]);
    if (!$raw) return;
    $status = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    unset($status['pending'][$protocol]);
    $stage = in_array($protocol, ['cdp','lldp'], true) ? 'neighbours' : $protocol;
    $status['done'][$stage] = true;
    $status['errors'] = array_values(array_diff($status['errors'] ?? [], [$stage]));
    $status['complete'] = !$status['errors'];
    icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        [$key, json_encode($status, JSON_THROW_ON_ERROR)]);
}
