<?php

require_once __DIR__ . '/ntp_presets.php';
require_once __DIR__ . '/ntp_templates.php';
require_once __DIR__ . '/../../../presets/services/device_type_service.php';

/** Install once under the catalogue editor lock; retain operator edits on later upgrades. */
function icct_nms_ntp_seed_device_defaults(): void
{
    $marker = 'ntp_device_defaults_v1';
    if (db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$marker])) return;
    $lock = icct_nms_type_catalogue_lock();
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,5)', [$lock]) !== 1) throw new RuntimeException('Device type defaults are busy. Retry the upgrade.');
    try {
        if (db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$marker])) return;
        icct_backend_category_execute('START TRANSACTION');
        try {
            $template = (int) db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?', [icct_nms_ntp_template_hash('device')]);
            if (!$template) throw new RuntimeException('Install native NTP templates before seeding the device rule.');
            $settings = array_replace(icct_nms_ntp_new_device_defaults(), ['method'=>'udp']);
            $types = icct_nms_device_types();
            $before = $types;
            $typeId = null;
            $ruleId = 0;
            foreach ($types as $key => &$type) {
                if (($type['seed_key'] ?? '') !== 'inventory:ntp-server') continue;
                $typeId = $key;
                $type += ['protocols'=>['ntp'], 'configured_protocols'=>$type['protocols'] ?? ['ntp']];
                if (array_key_exists('automation_rule_ids', $type) || array_key_exists('automation_rule_id', $type)) {
                    $ruleId = icct_nms_type_selected_ids($type, 'automation_rule_ids', 'automation_rule_id')[0] ?? 0;
                } else {
                    // Append this specific identity rule without changing existing rule priority.
                    $ruleId = (int) db_fetch_cell_prepared(
                        'SELECT id FROM automation_templates WHERE host_template=? AND sysDescr=? AND sysName=? AND sysOid=? ORDER BY sequence,id LIMIT 1',
                        [$template, 'NTP', 'ntp', ''],
                    );
                    if (!$ruleId) {
                        $sequence = (int) db_fetch_cell('SELECT COALESCE(MAX(sequence),0)+10 FROM automation_templates');
                        $ruleId = (int) sql_save(['id'=>0,'host_template'=>$template,'availability_method'=>0,
                            'sysDescr'=>'NTP','sysName'=>'ntp','sysOid'=>'','sequence'=>$sequence], 'automation_templates');
                        if (!$ruleId) throw new RuntimeException('Could not save the NTP device rule.');
                    }
                    $type['automation_rule_id'] = $ruleId;
                    $type['automation_rule_ids'] = [$ruleId];
                }
                $type['protocol_settings']['ntp'] = ($type['protocol_settings']['ntp'] ?? []) +
                    array_intersect_key($settings, array_flip(icct_nms_ntp_setting_fields()));
                break;
            }
            unset($type);
            if ($typeId === null) throw new RuntimeException('Install the NTP Server inventory starter before its device rule.');
            $json = json_encode($types, JSON_THROW_ON_ERROR);
            if (strlen($json) > ICCT_NMS_TYPE_CATALOGUE_MAX_BYTES) throw new RuntimeException('Device type catalogue is full.');
            $links = ['device_type_id'=>$typeId, 'device_rule_id'=>$ruleId,
                'device_template_id'=>$template,
                'data_input_id'=>(int) db_fetch_cell_prepared('SELECT id FROM data_input WHERE hash=?', [icct_nms_ntp_template_hash('input')]),
                'data_template_id'=>(int) db_fetch_cell_prepared('SELECT id FROM data_template WHERE hash=?', [icct_nms_ntp_template_hash('data')]),
                'graph_template_ids'=>[]];
            foreach (array_keys(icct_nms_ntp_metrics()) as $metric) $links['graph_template_ids'][$metric] =
                (int) db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?', [icct_nms_ntp_template_hash('graph:'.$metric)]);
            if ($types !== $before) {
                icct_backend_category_execute('UPDATE plugin_icct_nms_meta SET meta_value=?,updated_at=NOW() WHERE meta_key=?',
                    [$json, 'device_type_profiles']);
            }
            icct_backend_category_execute(
                'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
                [$marker, json_encode($links, JSON_THROW_ON_ERROR)],
            );
            icct_backend_category_execute('COMMIT');
        } catch (Throwable $error) {
            icct_backend_category_execute('ROLLBACK');
            throw $error;
        }
    } finally { db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]); }
}
