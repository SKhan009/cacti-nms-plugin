<?php

require_once __DIR__ . '/graph_origin.php';
require_once __DIR__ . '/indexed_graph_removal.php';
/** Read graph ownership and visibility through Cacti's native authorization service. */
function icct_nms_device_graphs($id)
{
    global $config;
    require_once $config['base_path'] . '/lib/auth.php';
    icct_backend_require_device_access($id);
    $total = 0;
    return get_allowed_graphs('gl.host_id=' . (int) $id, 'gtg.title_cache', '', $total);
}

/** Match the native device editor's eligible, unassociated graph templates. */
function icct_nms_available_graph_templates($id)
{
    require_once __DIR__ . '/../../protocols/netflow/services/netflow_templates.php';
    $standalone = db_fetch_assoc_prepared(
        "SELECT DISTINCT gt.id,gt.name FROM graph_templates gt\n        LEFT JOIN snmp_query_graph " .
            "sqg ON sqg.graph_template_id=gt.id\n        LEFT JOIN snmp_query sq ON sq.id=sqg.snmp_query_id\n        JOIN graph_templates_item gti ON " .
            "gti.graph_template_id=gt.id\n        JOIN data_template_rrd dtr ON " .
            "gti.task_item_id=dtr.id\n        JOIN data_template_data dtd ON " .
            "dtd.data_template_id=dtr.data_template_id\n        WHERE (sqg.name IS NULL OR sq.hash=?) AND " .
            "gti.local_graph_id=0 AND dtr.local_data_id=0\n        AND gt.id NOT IN (SELECT " .
            'graph_template_id FROM host_graph WHERE host_id=?) ORDER BY gt.name',
        [icct_nms_netflow_template_hash('query'), $id],
    );
    if (!$id) return $standalone;
    // Only native query options already associated with this device are eligible.
    // An option with no graph or an uncovered discovered index can be added/retried.
    $indexed = db_fetch_assoc_prepared(
        "SELECT DISTINCT gt.id,gt.name FROM host_snmp_query hsq
         JOIN snmp_query_graph sqg ON sqg.snmp_query_id=hsq.snmp_query_id
         JOIN graph_templates gt ON gt.id=sqg.graph_template_id
         JOIN snmp_query sq ON sq.id=hsq.snmp_query_id
         WHERE hsq.host_id=? AND sq.hash<>? AND (
           NOT EXISTS(SELECT 1 FROM graph_local gl WHERE gl.host_id=hsq.host_id
             AND gl.snmp_query_id=hsq.snmp_query_id AND gl.graph_template_id=gt.id)
           OR EXISTS(SELECT 1 FROM host_snmp_cache hsc
             WHERE hsc.host_id=hsq.host_id AND hsc.snmp_query_id=hsq.snmp_query_id AND hsc.snmp_index<>''
               AND NOT EXISTS(SELECT 1 FROM graph_local gl WHERE gl.host_id=hsq.host_id
                 AND gl.snmp_query_id=hsq.snmp_query_id AND gl.graph_template_id=gt.id
                 AND gl.snmp_index=hsc.snmp_index))
         ) ORDER BY gt.name", [$id, icct_nms_netflow_template_hash('query')]
    );
    $templates = array_column(array_merge($standalone, $indexed), null, 'id');
    uasort($templates, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return array_values($templates);
}

function icct_nms_graph_associations($id)
{
    $allowed = icct_nms_device_graphs($id);
    $templates = db_fetch_assoc_prepared(
        "SELECT gt.id,gt.name,COALESCE(ht.name,'') AS device_template_name,
         EXISTS(SELECT 1 FROM host_graph hg WHERE hg.host_id=h.id AND hg.graph_template_id=gt.id) AS removable,
         (SELECT COUNT(*) FROM graph_local gl WHERE gl.host_id=h.id AND gl.graph_template_id=gt.id AND gl.snmp_query_id>0) AS indexed_count
         FROM host h JOIN graph_templates gt ON (
           EXISTS(SELECT 1 FROM host_graph hg WHERE hg.host_id=h.id AND hg.graph_template_id=gt.id)
           OR EXISTS(SELECT 1 FROM graph_local gl WHERE gl.host_id=h.id AND gl.graph_template_id=gt.id AND gl.snmp_query_id>0))
         LEFT JOIN host_template_graph htg ON htg.host_template_id=h.host_template_id AND htg.graph_template_id=gt.id
         LEFT JOIN host_template ht ON ht.id=htg.host_template_id
         WHERE h.id=? ORDER BY gt.name", [$id]
    );
    $graphRows = db_fetch_assoc_prepared("SELECT gl.id,gl.graph_template_id,gl.snmp_query_id,gl.snmp_index,
        (SELECT COALESCE(MAX(CASE WHEN c.field_name='sensorName' THEN NULLIF(c.field_value,'') END),
            MAX(CASE WHEN c.field_name='ifDescr' THEN NULLIF(c.field_value,'') END),
            MAX(CASE WHEN c.field_name='ifName' THEN NULLIF(c.field_value,'') END),
            MAX(CASE WHEN c.field_name='sensorDescr' THEN NULLIF(c.field_value,'') END))
         FROM host_snmp_cache c WHERE c.host_id=gl.host_id AND c.snmp_query_id=gl.snmp_query_id AND c.snmp_index=gl.snmp_index
           AND c.field_name IN ('sensorName','ifDescr','ifName','sensorDescr')) AS instance_name
        FROM graph_local gl WHERE gl.host_id=?", [$id]);
    $graphTemplateIds = array_column($graphRows, 'graph_template_id', 'id');
    $indexedIds = array_column($graphRows, 'snmp_query_id', 'id');
    foreach ($templates as &$template) {
        $template['graphs'] = array_values(
            array_filter($allowed, function ($graph) use ($template, $graphTemplateIds) {
                return (int) ($graphTemplateIds[$graph['local_graph_id']] ?? 0) ===
                    (int) $template['id'];
            }),
        );
        $visibleIndexed = count(array_filter($template['graphs'], static fn($graph) =>
            (int) ($indexedIds[$graph['local_graph_id']] ?? 0) > 0));
        $template['indexed_removable'] = (int) $template['indexed_count'] > 0 &&
            $visibleIndexed === (int) $template['indexed_count'] && is_realm_allowed(5);
    }
    unset($template);
    $templates = array_values(array_filter($templates, static fn($template) => $template['removable'] || $template['graphs']));
    foreach ($templates as &$template) {
        $template['parameters'] = icct_nms_graph_parameters((int) $template['id'], 0);
        $template['details'] = [];
        foreach ($template['graphs'] as $graph) {
            $graphId = (int) $graph['local_graph_id'];
            $template['details'][] = icct_nms_graph_parameters((int) $template['id'], $graphId);
        }
    }
    unset($template);
    return icct_nms_graph_list_rows($templates, array_column($graphRows,null,'id'), is_realm_allowed(5));
}

/** Preserve standalone/template suggestions, but list each visible indexed instance independently. */
function icct_nms_graph_list_rows(array $templates, array $graphRows, bool $canDelete): array
{
    $rows = [];
    foreach ($templates as $template) {
        $indexed = $standalone = [];
        foreach ($template['details'] as $detail) {
            $graph = $graphRows[$detail['graph_id']] ?? [];
            if (empty($graph['snmp_query_id'])) { $standalone[] = $detail; continue; }
            $row = $template;
            $row['template_name'] = $template['name'];
            $row['instance_id'] = (int)$detail['graph_id'];
            $row['instance_removable'] = $canDelete;
            $label = trim((string)($graph['instance_name'] ?? ''));
            $index = (string)$graph['snmp_index'];
            if ($label === '') $label = trim((string)($detail['settings']['title_cache'] ?? ''));
            $row['name'] = $template['name'] . ($label !== '' && $label !== $template['name'] ? ' — '.$label : '') . ' (Index '.$index.')';
            $row['details'] = [$detail];
            $row['indexed_removable'] = false;
            $indexed[] = $row;
        }
        if (!$indexed) { $rows[] = $template; continue; }
        if ($standalone) {
            $template['details'] = $standalone;
            $template['indexed_removable'] = false;
            $rows[] = $template;
        }
        array_push($rows,...$indexed);
    }
    return $rows;
}

/** Called only for an associated template or an ACL-filtered graph on this device. */
function icct_nms_graph_parameters($templateId, $graphId)
{
    $parameters = db_fetch_row_prepared(
        'SELECT * FROM graph_templates_graph WHERE graph_template_id=? AND local_graph_id=?',
        [$templateId, $graphId],
    );
    $items = db_fetch_assoc_prepared(
        'SELECT gti.*, ' .
            'dtr.data_source_name,dtr.rrd_minimum,dtr.rrd_maximum,dtr.rrd_heartbeat,dtr.data_source_type_id,c.hex ' .
            'AS color_hex, dt.name AS data_template_name, cd.name AS cdef_name, vd.name AS ' .
            'vdef_name, gp.name AS gprint_name FROM graph_templates_item gti LEFT JOIN ' .
            'data_template_rrd dtr ON dtr.id=gti.task_item_id LEFT JOIN colors c ON ' .
            'c.id=gti.color_id LEFT JOIN data_template dt ON dt.id=dtr.data_template_id LEFT JOIN ' .
            'cdef cd ON cd.id=gti.cdef_id LEFT JOIN vdef vd ON vd.id=gti.vdef_id LEFT JOIN ' .
            'graph_templates_gprint gp ON gp.id=gti.gprint_id WHERE gti.graph_template_id=? AND ' .
            'gti.local_graph_id=? ORDER BY gti.sequence',
        [$templateId, $graphId],
    );
    return ['graph_id' => $graphId, 'settings' => $parameters, 'items' => $items];
}

/** Preserve native device-editor semantics: removing an association never deletes its graphs. */
function icct_nms_save_graph_association($id, $input)
{
    global $config;
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    $templateId = icct_nms_id($input['graph_template_id'] ?? 0);
    require_once $config['base_path'] . '/lib/api_device.php';
    if (($input['action'] ?? '') === 'remove_graph_template') {
        if (isset($input['graph_instance_id'])) {
            icct_backend_require_management(5);
            $graphId = icct_nms_id($input['graph_instance_id']);
            if (!$graphId) throw new InvalidArgumentException('Select a saved graph instance.');
            $allowedIds = array_map('intval', array_column(icct_nms_device_graphs($id), 'local_graph_id'));
            return icct_nms_remove_graph_instance((int)$id, $templateId, $graphId, $allowedIds);
        }
        if (($input['delete_inherited'] ?? '') === '1') {
            // The new-device preview is materialized by Cacti during Basic Save.
            // Only explicitly excluded inherited graph types on this host may be cleaned up.
            icct_backend_require_management(5);
            if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM host h JOIN host_template_graph htg ON htg.host_template_id=h.host_template_id WHERE h.id=? AND htg.graph_template_id=?', [$id,$templateId])) {
                throw new InvalidArgumentException('Graph does not belong to the selected device template.');
            }
            $allowedIds = array_map('intval', array_column(icct_nms_device_graphs($id), 'local_graph_id'));
            return icct_nms_remove_indexed_graphs((int)$id, $templateId, $allowedIds, true);
        }
        if (($input['delete_indexed'] ?? '') === '1') {
            icct_backend_require_management(5);
            $allowedIds = array_map('intval', array_column(icct_nms_device_graphs($id), 'local_graph_id'));
            return icct_nms_remove_indexed_graphs((int)$id, $templateId, $allowedIds);
        }
        if (
            !db_fetch_cell_prepared(
                'SELECT COUNT(*) FROM host_graph WHERE host_id=? AND graph_template_id=?',
                [$id, $templateId],
            )
        ) {
            throw new InvalidArgumentException('Graph template association no longer exists.');
        }
        api_device_gt_remove($id, $templateId);
        return 'Graph template association removed.';
    }
    if (
        !in_array(
            $templateId,
            array_map('intval', array_column(icct_nms_available_graph_templates($id), 'id')),
            true,
        )
    ) {
        throw new InvalidArgumentException('Choose an available graph template.');
    }
    $indexedOptions = db_fetch_assoc_prepared(
        'SELECT sqg.id,sqg.snmp_query_id FROM host_snmp_query hsq
         JOIN snmp_query_graph sqg ON sqg.snmp_query_id=hsq.snmp_query_id
         JOIN snmp_query sq ON sq.id=hsq.snmp_query_id
         WHERE hsq.host_id=? AND sqg.graph_template_id=? AND sq.hash<>?
         ORDER BY (EXISTS(SELECT 1 FROM graph_local gl WHERE gl.host_id=hsq.host_id
          AND gl.snmp_query_id=hsq.snmp_query_id AND gl.snmp_query_graph_id=sqg.id)) DESC,sqg.id',
        [$id, $templateId, icct_nms_netflow_template_hash('query')]
    );
    if ($indexedOptions) {
        require_once __DIR__ . '/data_query_service.php';
        $host = db_fetch_row_prepared('SELECT * FROM host WHERE id=?', [$id]);
        return icct_nms_add_indexed_graph_template((int)$id, $host, $indexedOptions);
    }
    require_once $config['base_path'] . '/lib/api_automation.php';
    db_execute_prepared('REPLACE INTO host_graph(host_id,graph_template_id) VALUES(?,?)', [
        $id,
        $templateId,
    ]);
    if (icct_nms_indexed_graph_is_suppressed((int)$id, $templateId)) {
        icct_nms_clear_indexed_graph_suppression((int)$id, $templateId);
    }
    // Native automation may create the graph; activation is idempotent and also
    // covers MIB graph-only templates without a generated device template.
    automation_hook_graph_template($id, $templateId);
    icct_backend_device_activate_imported_templates(
        $id,
        (int) db_fetch_cell_prepared('SELECT host_template_id FROM host WHERE id=?', [$id]),
        $templateId,
    );
    api_plugin_hook_function('add_graph_template_to_host', [
        'host_id' => $id,
        'graph_template_id' => $templateId,
    ]);
    require_once __DIR__ . '/../../fcaps/services/query_graph_presets.php';
    try {
        icct_nms_seed_query_graph_presets($templateId);
    } catch (Throwable $error) {
        cacti_log('ICCT NMS graph preset installation failed: ' . $error->getMessage(), false, 'ICCT NMS');
    }
    return 'Graph template associated.';
}
