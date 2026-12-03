<?php

require_once __DIR__ . '/ntp_presets.php';
require_once __DIR__ . '/ntp_templates.php';
require_once __DIR__ . '/../../../presets/services/device_type_service.php';

/** Convert active settings to Direct NTP while retaining observations and native RRD identities. */
function icct_nms_ntp_direct_migrate(): void
{
    $marker = 'ntp_direct_only_v1';
    if (db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$marker])) return;
    $lock = icct_nms_type_catalogue_lock();
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) throw new RuntimeException('NTP settings are busy; retry the upgrade.');
    try {
        foreach (db_fetch_assoc('SELECT host_id FROM plugin_icct_nms_ntp_monitors ORDER BY host_id') as $item) {
            $id = (int) $item['host_id'];
            $deviceLock = 'icct_ntp_' . $id;
            if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$deviceLock]) !== 1) throw new RuntimeException('NTP device is busy; retry the upgrade.');
            try {
                $device = icct_nms_ntp_assignment($id);
                if (!$device) continue;
                $binding = icct_nms_ntp_binding($id);
                // Keep the target identity; never substitute the collector for a remote device.
                $address = trim((string) ($device['server_address'] ?: $device['hostname']));
                $settings = array_replace($binding['settings'] ?? [], [
                    'method' => 'udp', 'server_address' => $address, 'expected_source' => '',
                    'graphs' => array_keys(icct_nms_ntp_graph_groups()),
                ]);
                icct_backend_category_execute('START TRANSACTION');
                try {
                    icct_backend_category_execute("UPDATE plugin_icct_nms_ntp_monitors SET method='udp',revision=revision+1,updated_at=NOW() WHERE host_id=? AND method<>'udp'", [$id]);
                    icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['ntp_server_' . $id, $address]);
                    $native = icct_nms_ntp_provision($id, $settings);
                    icct_backend_category_execute('UPDATE plugin_icct_nms_ntp_bindings SET settings_json=?,local_data_id=?,graph_ids=? WHERE host_id=?',
                        [json_encode($settings, JSON_THROW_ON_ERROR), $native['local_data_id'], json_encode($native['graph_ids'], JSON_THROW_ON_ERROR), $id]);
                    icct_backend_category_execute('COMMIT');
                } catch (Throwable $error) {
                    icct_backend_category_execute('ROLLBACK');
                    throw $error;
                }
            } finally { db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$deviceLock]); }
        }
        icct_backend_category_execute('START TRANSACTION');
        try {
            foreach (['protocol_defaults', 'device_type_profiles'] as $key) {
                $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]);
                if (!$raw) continue;
                $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
                if ($key === 'protocol_defaults') {
                    if (isset($value['ntp'])) $value['ntp'] = array_replace($value['ntp'], ['method' => 'udp', 'expected_source' => '']);
                } else {
                    foreach ($value as &$type) {
                        if (isset($type['protocol_settings']['ntp'])) {
                            $type['protocol_settings']['ntp'] = array_replace($type['protocol_settings']['ntp'], ['method' => 'udp', 'expected_source' => '']);
                        }
                    }
                    unset($type);
                }
                icct_backend_category_execute('UPDATE plugin_icct_nms_meta SET meta_value=?,updated_at=NOW() WHERE meta_key=?', [json_encode($value, JSON_THROW_ON_ERROR), $key]);
            }
            icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', [$marker, '1']);
            icct_backend_category_execute('COMMIT');
        } catch (Throwable $error) {
            icct_backend_category_execute('ROLLBACK');
            throw $error;
        }
    } finally { db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]); }
}
