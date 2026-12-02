<?php

/** Flatten legacy references before removing their schema. Safe to resume after any DDL. */
function icct_nms_ntp_remove_presets(): void
{
    $exists = db_fetch_cell("SHOW TABLES LIKE 'plugin_icct_nms_ntp_presets'");
    if ($exists) {
        $presets = [];
        foreach (db_fetch_assoc('SELECT id,settings_json FROM plugin_icct_nms_ntp_presets') as $row) {
            $presets[(int) $row['id']] = json_decode($row['settings_json'], true, 64, JSON_THROW_ON_ERROR);
        }
        $resolve = static function (array $settings, int $id) use ($presets): array {
            if ($id && !isset($presets[$id])) throw new RuntimeException('Missing legacy NTP settings reference ' . $id);
            $settings = array_replace($presets[$id] ?? [], $settings);
            unset($settings['ntp_preset_id']);
            return $settings;
        };
        icct_backend_category_execute('START TRANSACTION');
        try {
            foreach (db_fetch_assoc('SELECT * FROM plugin_icct_nms_ntp_bindings') as $binding) {
                $settings = $resolve(json_decode($binding['settings_json'], true, 64, JSON_THROW_ON_ERROR), (int) ($binding['preset_id'] ?? 0));
                icct_backend_category_execute('UPDATE plugin_icct_nms_ntp_bindings SET settings_json=? WHERE host_id=?', [json_encode($settings, JSON_THROW_ON_ERROR), $binding['host_id']]);
            }
            $defaults = icct_nms_protocol_presets();
            $id = (int) db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['ntp_default_preset_id']);
            // The selected default was authoritative for new devices before this migration.
            $defaults['ntp'] = $id ? $resolve([], $id) : ($defaults['ntp'] ?? []);
            unset($defaults['ntp']['ntp_preset_id']);
            $typesRaw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['device_type_profiles']);
            $types = $typesRaw ? json_decode($typesRaw, true, 64, JSON_THROW_ON_ERROR) : [];
            foreach ($types as &$type) {
                if (isset($type['protocol_settings']['ntp'])) {
                    $settings = $type['protocol_settings']['ntp'];
                    $type['protocol_settings']['ntp'] = $resolve($settings, (int) ($settings['ntp_preset_id'] ?? 0));
                }
            }
            unset($type);
            foreach (['protocol_defaults'=>$defaults, 'device_type_profiles'=>$types] as $key=>$value) {
                icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', [$key,json_encode($value, JSON_THROW_ON_ERROR)]);
            }
            $marker = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['ntp_device_defaults_v1']);
            if ($marker) {
                $links = json_decode($marker, true, 64, JSON_THROW_ON_ERROR);
                unset($links['preset_id']);
                icct_backend_category_execute('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?', [json_encode($links, JSON_THROW_ON_ERROR), 'ntp_device_defaults_v1']);
            }
            icct_backend_category_execute('DELETE FROM plugin_icct_nms_meta WHERE meta_key=?', ['ntp_default_preset_id']);
            icct_backend_category_execute('COMMIT');
        } catch (Throwable $error) {
            icct_backend_category_execute('ROLLBACK');
            throw $error;
        }
        icct_backend_category_execute('DROP TABLE plugin_icct_nms_ntp_presets');
    }
    foreach (['preset_id', 'preset_revision'] as $column) {
        if (db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_ntp_bindings LIKE '$column'")) {
            icct_backend_category_execute("ALTER TABLE plugin_icct_nms_ntp_bindings DROP COLUMN $column");
        }
    }
}
