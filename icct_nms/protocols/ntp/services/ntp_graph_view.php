<?php

require_once __DIR__ . '/ntp_presets.php';
require_once __DIR__ . '/ntp_templates.php';

/** Filter an already ACL-authorized list; never add graphs or change native objects. */
function icct_nms_ntp_filter_device_graphs(int $id, array $graphs): array
{
    if (!$graphs) return [];
    $binding = icct_nms_ntp_binding($id);
    if (!$binding) return $graphs;
    $selected = array_fill_keys(array_map('intval', json_decode($binding['graph_ids'], true, 16, JSON_THROW_ON_ERROR)), true);
    $hashes = array_map(static fn($metric) => icct_nms_ntp_template_hash('graph:' . $metric), array_keys(icct_nms_ntp_metrics()));
    $native = array_fill_keys(array_map('intval', array_column(db_fetch_assoc_prepared(
        'SELECT gl.id FROM graph_local gl JOIN graph_templates gt ON gt.id=gl.graph_template_id ' .
        'WHERE gl.host_id=? AND gt.hash IN (' . implode(',', array_fill(0, count($hashes), '?')) . ')',
        array_merge([$id], $hashes),
    ), 'id')), true);
    $visible = [];
    foreach ($graphs as $graph) {
        $graphId = (int) $graph['local_graph_id'];
        if (isset($native[$graphId])) {
            if (!isset($selected[$graphId])) continue;
            $graph['ntp_graph'] = true;
        }
        $visible[] = $graph;
    }
    return $visible;
}
