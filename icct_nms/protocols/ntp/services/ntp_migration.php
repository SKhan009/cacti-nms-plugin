<?php

require_once __DIR__ . '/ntp_presets.php';
require_once __DIR__ . '/ntp_templates.php';

/** Additive, resumable lifecycle migration. Existing observations and alarm keys are untouched. */
function icct_nms_ntp_native_migrate(): void
{
    global $config;
    require_once __DIR__ . '/../../../shared/services/backend.php';
    require_once __DIR__ . '/../../shared/services/protocol_preset_service.php';
    $lock = 'icct_ntp_native_migration';
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) throw new RuntimeException('NTP upgrade is busy.');
    try {
        icct_backend_category_execute('CREATE TABLE IF NOT EXISTS plugin_icct_nms_ntp_bindings (
            host_id MEDIUMINT UNSIGNED NOT NULL, settings_json MEDIUMTEXT NOT NULL,
            local_data_id MEDIUMINT UNSIGNED NULL, graph_ids TEXT NOT NULL,
            PRIMARY KEY(host_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        require_once __DIR__ . '/ntp_settings_migration.php';
        icct_nms_ntp_remove_presets();
        if (!db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_ntp_monitor_history LIKE 'context_json'")) {
            icct_backend_category_execute('ALTER TABLE plugin_icct_nms_ntp_monitor_history ADD context_json MEDIUMTEXT NULL');
        }
        icct_nms_ntp_install_templates();
        require_once __DIR__ . '/ntp_default_catalogue.php';
        icct_nms_ntp_seed_device_defaults();
        foreach (db_fetch_assoc('SELECT host_id FROM plugin_icct_nms_ntp_monitors ORDER BY host_id') as $row) {
            $id = (int) $row['host_id'];
            if (icct_nms_ntp_binding($id)) continue;
            $hostLock = 'icct_ntp_' . $id;
            if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$hostLock]) !== 1) throw new RuntimeException('NTP device ' . $id . ' is busy; retry the upgrade.');
            try {
                $assignment = icct_nms_ntp_assignment($id);
                if (!$assignment) continue;
                $settings = array_intersect_key($assignment, array_flip(array_merge(icct_nms_ntp_fields(), icct_nms_ntp_optional_fields()))) + icct_nms_ntp_options([]);
                // Snapshot exact FCAPS rules for provenance, but retain their original identities and live policy.
                $rules = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['fault_rules_' . $id]);
                $settings['migrated_alarm_rules'] = array_values(array_filter($rules ? json_decode($rules, true, 64, JSON_THROW_ON_ERROR) : [], static fn($r) => ($r['source'] ?? '') === 'ntp'));
                icct_backend_category_execute('START TRANSACTION');
                try {
                    $native = icct_nms_ntp_provision($id, $settings);
                    icct_backend_category_execute('INSERT INTO plugin_icct_nms_ntp_bindings(host_id,settings_json,local_data_id,graph_ids) VALUES(?,?,?,?)',
                        [$id, json_encode($settings, JSON_THROW_ON_ERROR), $native['local_data_id'], json_encode($native['graph_ids'], JSON_THROW_ON_ERROR)]);
                    icct_backend_category_execute('COMMIT');
                } catch (Throwable $e) {
                    icct_backend_category_execute('ROLLBACK');
                    throw $e;
                }
            } finally { db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$hostLock]); }
        }
        icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['ntp_native_version', '1']);
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
