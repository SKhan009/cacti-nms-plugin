<?php
require_once __DIR__ . '/netflow_native.php';
require_once __DIR__ . '/netflow_service.php';
require_once __DIR__ . '/../../../inventory/discovery/services/onboarding_snapshot.php';

/** Native selections use the same validated defaults as Protocol Config, once only. */
function icct_nms_netflow_activate_selection(int $id): void
{
    static $active = [];
    if (isset($active[$id]) || !empty($GLOBALS['icct_nms_netflow_binding'][$id]) || icct_nms_protocol_hook_deferred($id, 'netflow')) return;
    $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted=''", [$id]);
    if (!$host) throw new RuntimeException('NetFlow device is unavailable.');
    $active[$id] = true;
    try {
        if (!db_fetch_cell_prepared('SELECT host_id FROM plugin_icct_nms_netflow_devices WHERE host_id=?', [$id])) {
            // store_assignment derives exporter identity, collector and transport defaults;
            // it also respects the saved protocol enabled/disabled state.
            icct_nms_netflow_store_assignment($id, $host, []);
        } else {
            icct_nms_netflow_native_bind($id);
        }
    } finally { unset($active[$id]); }
}

function icct_nms_netflow_query_associated($data)
{
    $id = (int)($data['host_id'] ?? 0);
    $query = (int)($data['snmp_query_id'] ?? 0);
    if ($id && $query && db_fetch_cell_prepared('SELECT hash FROM snmp_query WHERE id=?', [$query]) === icct_nms_netflow_template_hash('query')) {
        icct_nms_netflow_activate_selection($id);
    }
    return $data;
}
/** Native device-template association shares all NetFlow graphs on a single data source. */
function icct_nms_netflow_template_associated($data)
{
    static $active = [];
    $id = (int) ($data['host_id'] ?? 0);
    $template = (int) ($data['graph_template_id'] ?? 0);
    if (!$id || !$template || isset($active[$id])) return $data;
    $hash = db_fetch_cell_prepared('SELECT hash FROM graph_templates WHERE id=?', [$template]);
    $hashes = array_map(static fn($metric) => icct_nms_netflow_template_hash('graph:' . $metric), array_keys(icct_nms_netflow_metrics()));
    if (!in_array($hash, $hashes, true)) return $data;
    $active[$id] = true;
    try { icct_nms_netflow_activate_selection($id); }
    finally { unset($active[$id]); }
    return $data;
}
