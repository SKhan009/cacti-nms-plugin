<?php
/** Device-scoped graph removal. Never delete shared graph definitions or RRD data. */
function icct_nms_indexed_graph_suppression_key(int $id, int $template): string
{
    return 'indexed_graph_removed_'.$id.'_'.$template;
}

function icct_nms_indexed_graph_is_suppressed(int $id, int $template): bool
{
    return (bool) db_fetch_cell_prepared(
        'SELECT COUNT(*) FROM plugin_icct_nms_meta WHERE meta_key=?',
        [icct_nms_indexed_graph_suppression_key($id,$template)]);
}

function icct_nms_clear_indexed_graph_suppression(int $id, int $template): void
{
    if (!db_execute_prepared('DELETE FROM plugin_icct_nms_meta WHERE meta_key=?',
        [icct_nms_indexed_graph_suppression_key($id,$template)])) {
        throw new RuntimeException('Could not clear the graph removal preference.');
    }
}

/** Called only after native device and graph-management permission checks. */
function icct_nms_remove_indexed_graphs(int $id, int $template, array $allowedIds, bool $inheritedDraft = false): string
{
    global $config;
    $lock = 'icct_query_graphs_'.$id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,0)',[$lock]) !== 1) {
        throw new RuntimeException('Another graph operation is running. Try again.');
    }
    try {
        $sql = 'SELECT id FROM graph_local WHERE host_id=? AND graph_template_id=?' .
            ($inheritedDraft ? '' : ' AND snmp_query_id>0');
        $ids = array_map('intval', array_column(db_fetch_assoc_prepared($sql,[$id,$template]),'id'));
        if (!$ids && !$inheritedDraft) throw new InvalidArgumentException('These graph instances no longer exist.');
        if (array_diff($ids,$allowedIds)) throw new RuntimeException('You do not have access to every graph in this group.');
        foreach (['api_aggregate','api_data_source','api_graph','utility'] as $lib) {
            require_once $config['base_path'].'/lib/'.$lib.'.php';
        }
        // Record intent before removal so the automatic Core query hook cannot recreate graphs.
        if (!db_execute_prepared('INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            [icct_nms_indexed_graph_suppression_key($id,$template),'1'])) {
            throw new RuntimeException('Could not save graph removal preference.');
        }
        // Cacti 1.2.30 delete_type=1 removes graph instances only, preserving historical data.
        if ($ids) api_delete_graphs($ids,'1');
        if (db_fetch_assoc_prepared($sql,[$id,$template])) {
            throw new RuntimeException('Cacti did not remove every selected graph. Reload and retry.');
        }
        if (db_fetch_cell_prepared('SELECT COUNT(*) FROM host_graph WHERE host_id=? AND graph_template_id=?',[$id,$template])) {
            api_device_gt_remove($id,$template);
        }
        return $inheritedDraft ? 'Inherited graph removed from this device. Data sources and history retained.'
            : 'Indexed graphs removed from this device. Data sources and history retained.';
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}

/** Instance exclusion uses the native query identity rather than a disposable graph id. */
function icct_nms_instance_suppression_key(int $id, int $template, int $query, int $type, string $index): string
{
    return 'indexed_instance_removed_'.$id.'_'.$template.'_'.$query.'_'.$type.'_'.hash('sha256',$index);
}
function icct_nms_instance_is_suppressed(int $id, int $template, int $query, int $type, string $index): bool
{
    return (bool) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_icct_nms_meta WHERE meta_key=?',
        [icct_nms_instance_suppression_key($id,$template,$query,$type,$index)]);
}
function icct_nms_clear_instance_suppression(int $id, int $template, int $query, int $type, string $index): void
{
    if (!db_execute_prepared('DELETE FROM plugin_icct_nms_meta WHERE meta_key=?',
        [icct_nms_instance_suppression_key($id,$template,$query,$type,$index)])) {
        throw new RuntimeException('Could not clear the graph instance removal preference.');
    }
}

/** Delete one authorized indexed graph only; retain all data sources and other instances. */
function icct_nms_remove_graph_instance(int $id, int $template, int $graphId, array $allowedIds): string
{
    global $config;
    if (!in_array($graphId,$allowedIds,true)) throw new RuntimeException('You do not have access to this graph.');
    $lock = 'icct_query_graphs_'.$id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,0)',[$lock]) !== 1) {
        throw new RuntimeException('Another graph operation is running. Try again.');
    }
    try {
        $row = db_fetch_row_prepared('SELECT id,snmp_query_id,snmp_query_graph_id,snmp_index FROM graph_local
            WHERE id=? AND host_id=? AND graph_template_id=? AND snmp_query_id>0',[$graphId,$id,$template]);
        if (!$row) throw new InvalidArgumentException('This indexed graph does not belong to this device and template.');
        foreach (['api_aggregate','api_data_source','api_graph','utility'] as $lib) {
            require_once $config['base_path'].'/lib/'.$lib.'.php';
        }
        $key=icct_nms_instance_suppression_key($id,$template,(int)$row['snmp_query_id'],(int)$row['snmp_query_graph_id'],(string)$row['snmp_index']);
        if (!db_execute_prepared('INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',[$key,'1'])) {
            throw new RuntimeException('Could not save graph instance removal preference.');
        }
        $ids=[$graphId];
        api_delete_graphs($ids,'1');
        if (db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE id=? AND host_id=? AND graph_template_id=?',[$graphId,$id,$template])) {
            throw new RuntimeException('Cacti could not remove this graph. Reload and retry.');
        }
        return 'Graph instance removed. Other graphs, data sources and history retained.';
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
