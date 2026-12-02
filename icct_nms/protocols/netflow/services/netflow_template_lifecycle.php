<?php
require_once __DIR__ . '/netflow_native.php';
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
    try { icct_nms_netflow_native_bind($id); }
    finally { unset($active[$id]); }
    return $data;
}
