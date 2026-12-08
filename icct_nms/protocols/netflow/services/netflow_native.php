<?php
require_once __DIR__ . '/netflow_templates.php';
require_once __DIR__ . '/netflow_query.php';
require_once __DIR__ . '/netflow_template_selection.php';
require_once __DIR__ . '/netflow_alarm_presets.php';
require_once __DIR__ . '/../../../shared/services/backend.php';
function icct_nms_netflow_native_bind(int $id): array
{
    $lock = 'icct_netflow_native_' . $id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) throw new RuntimeException('NetFlow graph provisioning is busy.');
    $GLOBALS['icct_nms_netflow_binding'][$id] = true;
    try {
        $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['netflow_template_selection_' . $id]);
        $selection = $raw ? json_decode($raw, true, 8, JSON_THROW_ON_ERROR) : icct_nms_netflow_default_selection();
        $native = icct_nms_netflow_provision($id, $selection);
        if (in_array(icct_nms_netflow_template_hash('query'),$selection['queries'],true) && $native['local_data_id']) icct_nms_netflow_bind_query($id, $native);
        icct_nms_protocol_attach_extra_templates($id, 'netflow', $selection);
        icct_nms_netflow_install_alarm_presets();
        icct_nms_netflow_seed_alarm_settings($id);
        icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
            ['netflow_native_' . $id, json_encode($native, JSON_THROW_ON_ERROR)]);
        return $native;
    } finally {
        unset($GLOBALS['icct_nms_netflow_binding'][$id]);
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
/** Add native Cacti objects without rewriting flow records, assignments or alarm history. */
function icct_nms_netflow_native_migrate(): void
{
    icct_nms_netflow_install_templates();
    // Version switching no longer loads a second preset. Assignments/types already
    // store complete settings; preserve the obsolete catalogue as migration provenance.
    icct_backend_category_execute("INSERT IGNORE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) SELECT 'netflow_legacy_versions_archive',meta_value,NOW() FROM plugin_icct_nms_meta WHERE meta_key='protocol_netflow_versions'");
    icct_backend_category_execute("DELETE FROM plugin_icct_nms_meta WHERE meta_key='protocol_netflow_versions'");
    foreach (db_fetch_assoc("SELECT d.host_id FROM plugin_icct_nms_netflow_devices d JOIN host h ON h.id=d.host_id WHERE h.deleted='' ORDER BY d.host_id") as $row) {
        icct_nms_netflow_native_bind((int) $row['host_id']);
    }
    icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['netflow_native_version', '1']);
}
