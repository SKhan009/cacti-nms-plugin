<?php

require_once __DIR__ . '/indexed_graph_removal.php';

/** Device data query associations use Cacti's native cache and query APIs. */
function icct_nms_data_query_methods($host)
{
    global $reindex_types;
    $methods = $reindex_types;
    if ((int) $host['snmp_version'] === 0) {
        unset($methods[1]);
    }
    return $methods;
}
function icct_nms_available_data_queries($id, $host)
{
    icct_backend_require_device_access($id);
    return db_fetch_assoc_prepared(
        'SELECT q.id,q.name FROM snmp_query q JOIN data_input di ON di.id=q.data_input_id ' .
            'WHERE NOT EXISTS (SELECT 1 FROM host_snmp_query h WHERE h.host_id=? AND h.snmp_query_id=q.id)' .
            ((int) $host['snmp_version'] === 0 ? ' AND di.type_id != 3' : '') .
            ' ORDER BY q.name',
        [$id],
    );
}
function icct_nms_data_query_associations($id)
{
    icct_backend_require_device_access($id);
    return db_fetch_assoc_prepared(
        'SELECT sq.id,sq.name,hsq.reindex_method,COUNT(hsc.snmp_index) AS ' .
            'item_count,COUNT(DISTINCT hsc.snmp_index) AS row_count FROM host_snmp_query hsq JOIN ' .
            'snmp_query sq ON sq.id=hsq.snmp_query_id LEFT JOIN host_snmp_cache hsc ON ' .
            'hsc.host_id=hsq.host_id AND hsc.snmp_query_id=hsq.snmp_query_id WHERE hsq.host_id=? ' .
            'GROUP BY sq.id,sq.name,hsq.reindex_method ORDER BY sq.name',
        [$id],
    );
}
// Render from Cacti's persisted associations without reloading the device wizard.
function icct_nms_saved_query_table(int $id, array $host, array $input): string
{
    global $reindex_types_tips;
    $dataQueryAssociations = icct_nms_data_query_associations($id);
    $saved = array_column($dataQueryAssociations, null, 'id')[(int) $input['snmp_query_id']] ?? null;
    $removing = $input['action'] === 'remove_data_query';
    if ($removing !== ($saved === null) ||
        (in_array($input['action'], ['add_data_query', 'change_data_query'], true) &&
            (int) $saved['reindex_method'] !== (int) $input['reindex_method'])) {
        throw new RuntimeException('Cacti could not confirm the data query change. Reload the device to check it.');
    }
    $availableDataQueries = icct_nms_available_data_queries($id, $host);
    $dataQueryMethods = icct_nms_data_query_methods($host);
    $defaultDataQueryMethod = (int) read_config_option('reindex_method');
    ob_start();
    try {
        require __DIR__ . '/../templates/data_queries.php';
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

function icct_nms_save_data_query($id, $host, $input)
{
    global $config;
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    $queryId = icct_nms_id($input['snmp_query_id'] ?? 0);
    $action = $input['action'] ?? '';
    $actions = [
        'add_data_query',
        'change_data_query',
        'remove_data_query',
        'reload_data_query',
        'verbose_data_query',
    ];
    if (!in_array($action, $actions, true)) {
        throw new InvalidArgumentException('Unknown data query action.');
    }
    $associated = (bool) db_fetch_cell_prepared(
        'SELECT COUNT(*) FROM host_snmp_query WHERE host_id=? AND snmp_query_id=?',
        [$id, $queryId],
    );
    if ($action === 'add_data_query') {
        $query = db_fetch_row_prepared(
            'SELECT q.id,di.type_id FROM snmp_query q JOIN data_input di ON di.id=q.data_input_id WHERE q.id=?',
            [$queryId],
        );
        if (!$query) throw new InvalidArgumentException('Choose an available data query.');
        if (!$associated && (int) $query['type_id'] === 3 && (int) $host['snmp_version'] === 0) {
            throw new InvalidArgumentException('Enable SNMP in Protocol Config and save before adding an SNMP data query.');
        }
    } elseif (!$associated) {
        throw new InvalidArgumentException('Data query association no longer exists.');
    }
    if (in_array($action, ['add_data_query', 'change_data_query'], true)) {
        $raw = (string) ($input['reindex_method'] ?? '');
        if (
            !ctype_digit($raw) ||
            !array_key_exists((int) $raw, icct_nms_data_query_methods($host))
        ) {
            throw new InvalidArgumentException('Choose a valid re-index method.');
        }
        $method = (int) $raw;
    }
    require_once $config['base_path'] . '/lib/api_device.php';
    require_once $config['base_path'] . '/lib/data_query.php';
    switch ($action) {
        case 'add_data_query':
            // The template or another request may already have associated it since page load.
            if ($associated) {
                api_device_dq_change($id, $queryId, $method);
                return 'Data query already associated; re-index method saved.';
            }
            api_device_dq_add($id, $queryId, $method);
            return 'Data query associated.';
        case 'change_data_query':
            api_device_dq_change($id, $queryId, $method);
            return 'Re-index method saved.';
        case 'remove_data_query':
            api_device_dq_remove($id, $queryId);
            return 'Data query association removed. Existing graphs and data sources remain saved.';
        default:
            debug_log_clear('data_query');
            $success = run_data_query($id, $queryId);
            if ($action === 'verbose_data_query') {
                return trim(
                    html_entity_decode(
                        strip_tags(
                            str_replace(
                                ['<br>', '<br/>', '<br />'],
                                "\n",
                                debug_log_return('data_query'),
                            ),
                        ),
                        ENT_QUOTES,
                        'UTF-8',
                    ),
                ) ?:
                    'No verbose output was returned by Cacti.';
            }
            return $success
                ? 'Data query reloaded.'
                : 'Data query did not complete. Check the device status and query configuration.';
    }
}

/** Present native query graph types and discovered instances, without polling on page load. */
function icct_nms_query_graph_options(int $id, int $queryId): array
{
    icct_backend_require_device_access($id);
    if (!db_fetch_cell_prepared(
        'SELECT COUNT(*) FROM host_snmp_query WHERE host_id=? AND snmp_query_id=?',
        [$id, $queryId]
    )) {
        throw new InvalidArgumentException('Save the data query association first.');
    }
    $types = db_fetch_assoc_prepared(
        'SELECT sqg.id,sqg.graph_template_id,sqg.name,gt.name AS template_name FROM snmp_query_graph sqg
         JOIN graph_templates gt ON gt.id=sqg.graph_template_id WHERE sqg.snmp_query_id=? ORDER BY sqg.name',
        [$queryId]
    );
    $indexes = db_fetch_assoc_prepared(
        "SELECT snmp_index,COALESCE(MAX(CASE WHEN field_name='ifDescr' THEN field_value END),
         MAX(CASE WHEN field_name='ifName' THEN field_value END),
         MAX(CASE WHEN field_name='sensorName' THEN field_value END),
         MAX(CASE WHEN field_name='sensorDescr' THEN field_value END),'') AS label
         FROM host_snmp_cache WHERE host_id=? AND snmp_query_id=? AND snmp_index<>''
         GROUP BY snmp_index ORDER BY snmp_index",
        [$id, $queryId]
    );
    $existing = db_fetch_assoc_prepared(
        'SELECT gl.id AS graph_id,gl.snmp_query_graph_id,gl.snmp_index,gtg.title_cache,
         EXISTS(SELECT 1 FROM graph_templates_item gti JOIN data_template_rrd dtr ON dtr.id=gti.task_item_id
            JOIN data_local dl ON dl.id=dtr.local_data_id AND dl.host_id=gl.host_id
            WHERE gti.local_graph_id=gl.id AND dtr.local_data_id>0) AS bound
         FROM graph_local gl LEFT JOIN graph_templates_graph gtg ON gtg.local_graph_id=gl.id
         WHERE gl.host_id=? AND gl.snmp_query_id=? ORDER BY gtg.title_cache,gl.id',
        [$id, $queryId]
    );
    return ['types' => $types, 'indexes' => $indexes, 'existing' => $existing];
}

/** Create the explicitly selected indexed graphs through the same native API as Cacti automation. */
function icct_nms_generate_query_graphs(int $id, array $host, array $input, ?array &$summary = null): string
{
    global $config;
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    if (!$id || (int) ($host['id'] ?? 0) !== $id || ($host['disabled'] ?? '') !== '') {
        throw new InvalidArgumentException('Save and enable this device before creating graphs.');
    }
    $queryId = icct_nms_id($input['snmp_query_id'] ?? 0);
    $options = icct_nms_query_graph_options($id, $queryId);
    $typeIds = $input['query_graph_type_ids'] ?? [];
    $indexes = $input['query_indexes'] ?? [];
    if (!is_array($typeIds) || !is_array($indexes) || !$typeIds || !$indexes ||
        count($typeIds) * count($indexes) > 100) {
        throw new InvalidArgumentException('Select graph types and instances (up to 100 graphs per request).');
    }
    $types = array_column($options['types'], 'graph_template_id', 'id');
    $validIndexes = array_map('strval', array_column($options['indexes'], 'snmp_index'));
    $selectedTypes = [];
    foreach ($typeIds as $typeId) {
        if (!is_scalar($typeId) || !ctype_digit((string) $typeId) || !isset($types[(int) $typeId])) {
            throw new InvalidArgumentException('A selected graph type does not belong to this data query.');
        }
        $selectedTypes[(int) $typeId] = (int) $types[(int) $typeId];
    }
    $selectedIndexes = [];
    foreach ($indexes as $index) {
        if (!is_string($index) || !in_array($index, $validIndexes, true)) {
            throw new InvalidArgumentException('A selected index is not in the device query cache. Reload the query.');
        }
        if (!in_array($index, $selectedIndexes, true)) $selectedIndexes[] = $index;
    }
    // Honor disabled SNMP even if cached indexes still exist. Script-based queries are not SNMP.
    $inputType = (int) db_fetch_cell_prepared(
        'SELECT di.type_id FROM snmp_query sq JOIN data_input di ON di.id=sq.data_input_id WHERE sq.id=?',
        [$queryId]
    );
    if (in_array($inputType, [2, 3], true) &&
        ((int) ($host['snmp_version'] ?? 0) < 1 || !icct_backend_protocol_enabled($id, 'snmp'))) {
        throw new InvalidArgumentException('Enable and save SNMP before creating SNMP query graphs.');
    }

    require_once $config['base_path'] . '/lib/api_automation.php';
    // Native automation loads its helper library internally; this endpoint calls
    // the graph/data source APIs directly, so load their dependencies explicitly.
    require_once $config['base_path'] . '/lib/api_automation_tools.php';
    require_once $config['base_path'] . '/lib/snmp.php';
    require_once $config['base_path'] . '/lib/api_data_source.php';
    require_once $config['base_path'] . '/lib/api_graph.php';
    require_once $config['base_path'] . '/lib/template.php';
    require_once $config['base_path'] . '/lib/poller.php';
    require_once $config['base_path'] . '/lib/utility.php';
    require_once $config['base_path'] . '/lib/data_query.php';
    $lock = 'icct_query_graphs_' . $id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
        throw new RuntimeException('Another graph creation request is running for this device. Try again.');
    }
    require_once __DIR__ . '/../../fcaps/services/query_graph_presets.php';
    $created = $existing = $failed = $incomplete = $presetCount = 0;
    $completedTypes = [];
    $graphIds = [];
    $failures = [];
    $recordFailure = static function (int $type, string $index, string $reason) use (&$failures, &$failed): void {
        $failed++;
        $failures[] = ['type_id'=>$type, 'index'=>$index, 'reason'=>$reason];
    };
    try {
        // Existing graphs can be verified even if Cacti cannot currently resolve an index field.
        $indexField = null;
        foreach ($selectedTypes as $typeId => $templateId) {
            foreach ($selectedIndexes as $index) {
                // Native indexed identity, not just template ID or display name.
                $present = db_fetch_cell_prepared(
                    'SELECT id FROM graph_local WHERE host_id=? AND snmp_query_id=? AND snmp_query_graph_id=? AND snmp_index=? LIMIT 1',
                    [$id, $queryId, $typeId, $index]
                );
                if ($present) {
                    // Never duplicate or delete an existing graph, including an incomplete one.
                    $bound = db_fetch_cell_prepared(
                        'SELECT COUNT(*) FROM graph_templates_item gti JOIN data_template_rrd dtr
                         ON dtr.id=gti.task_item_id JOIN data_local dl ON dl.id=dtr.local_data_id
                         WHERE gti.local_graph_id=? AND dl.host_id=? AND dtr.local_data_id>0',
                        [(int) $present, $id]
                    );
                    if ($bound) {
                        if (icct_nms_instance_is_suppressed($id,$templateId,$queryId,$typeId,$index))
                            icct_nms_clear_instance_suppression($id,$templateId,$queryId,$typeId,$index);
                        $existing++; $completedTypes[$templateId] = true;
                        $graphIds[] = (int)$present;
                    }
                    else { $recordFailure($typeId, $index, 'Existing graph has no bound data source'); $incomplete++; }
                    continue;
                }
                if ($indexField === null) $indexField = get_best_data_query_index_type($id, $queryId) ?: '';
                if (!$indexField) {
                    $recordFailure($typeId, $index, 'Cacti could not resolve the query index field; reload the query');
                    continue;
                }
                $query = ['snmp_query_id' => $queryId, 'snmp_query_graph_id' => $typeId,
                    'snmp_index_on' => $indexField, 'snmp_index' => $index];
                try {
                    if (!test_data_sources($templateId, $id, $queryId, $index)) {
                        $recordFailure($typeId, $index, 'Cacti rejected the data source; verify that the device supports the selected OIDs');
                        continue;
                    }
                    $suggested = [];
                    $result = create_complete_graph_from_template($templateId, $id, $query, $suggested);
                    if (!is_array($result) || empty($result['local_graph_id']) || !is_array($result['local_data_id'] ?? null) || !array_filter($result['local_data_id'])) {
                        $recordFailure($typeId, $index, 'Native Cacti graph creation did not return a graph and data source');
                        continue;
                    }
                    // Register each data source with the native poller, as create_dq_graphs does.
                    foreach (array_unique($result['local_data_id']) as $dataId) {
                        if ((int) $dataId > 0) push_out_host($id, (int) $dataId);
                    }
                    $savedGraph = db_fetch_cell_prepared(
                        'SELECT id FROM graph_local WHERE host_id=? AND snmp_query_id=? AND snmp_query_graph_id=? AND snmp_index=? LIMIT 1',
                        [$id, $queryId, $typeId, $index]
                    );
                    $bound = $savedGraph && db_fetch_cell_prepared(
                        'SELECT COUNT(*) FROM graph_templates_item gti JOIN data_template_rrd dtr
                         ON dtr.id=gti.task_item_id JOIN data_local dl ON dl.id=dtr.local_data_id
                         WHERE gti.local_graph_id=? AND dl.host_id=? AND dtr.local_data_id>0',
                        [(int)$savedGraph, $id]
                    );
                    if ((int)$savedGraph !== (int)$result['local_graph_id'] || !$bound) {
                        $recordFailure($typeId, $index, 'Graph or its device data source could not be verified after creation');
                        continue;
                    }
                    if (icct_nms_instance_is_suppressed($id,$templateId,$queryId,$typeId,$index))
                        icct_nms_clear_instance_suppression($id,$templateId,$queryId,$typeId,$index);
                    $created++;
                    $graphIds[] = (int)$savedGraph;
                    $completedTypes[$templateId] = true;
                } catch (Throwable $error) {
                    $recordFailure($typeId, $index, 'Native graph creation error; see Cacti log');
                    cacti_log('ICCT NMS indexed graph creation failed for host ' . $id .
                        ', query ' . $queryId . ', type ' . $typeId . ': ' . $error->getMessage(), false, 'ICCT NMS');
                }
            }
        }
        foreach (array_keys($completedTypes) as $templateId) {
            // An explicit successful addition reverses a previous removal preference.
            if (icct_nms_indexed_graph_is_suppressed($id, (int)$templateId)) {
                icct_nms_clear_indexed_graph_suppression($id, (int)$templateId);
            }
            try {
                $presetCount += icct_nms_seed_query_graph_presets((int) $templateId);
            } catch (Throwable $error) {
                cacti_log('ICCT NMS graph preset installation failed: ' . $error->getMessage(), false, 'ICCT NMS');
            }
        }
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
    $summary = compact('created', 'existing', 'failed', 'incomplete', 'presetCount', 'failures', 'graphIds');
    $message = "$created graphs created, $existing already existed, $failed not completed.";
    if ($graphIds) {
        $message .= ' Cacti graph IDs: ' . implode(', ', array_slice($graphIds, 0, 10)) . (count($graphIds) > 10 ? '…' : '') . '.';
    }
    if ($incomplete) {
        $message .= " $incomplete existing graph(s) have no bound data source. They were retained to avoid duplication or loss; inspect the graph/data source configuration.";
    }
    if ($failed > $incomplete) {
        $message .= ' Check Cacti graph/data source configuration and log; reload the query and retry missing graphs.';
    }
    if ($failures) {
        $examples = array_slice($failures, 0, 5);
        $message .= ' ' . implode('; ', array_map(static fn($f) => 'Index ' . $f['index'] . ': ' . $f['reason'], $examples)) . '.';
        if (count($failures) > count($examples)) $message .= ' Additional failed rows are listed in the response.';
    }
    return $message . ' ' . $presetCount . ' new disabled alarm presets; existing presets preserved. Alarms use fresh Cacti readings after collection.';
}

/** Step 4 Add Graph: use the existing query associations only as an internal index source. */
function icct_nms_add_indexed_graph_template(int $id, array $host, array $options): string
{
    global $config;
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    if (!$id || (int)($host['id'] ?? 0) !== $id || ($host['disabled'] ?? '') !== '') {
        throw new InvalidArgumentException('Save and enable this device before creating graphs.');
    }
    require_once $config['base_path'] . '/lib/data_query.php';
    $seen = [];
    $jobs = [];
    foreach ($options as $option) {
        $query = (int)$option['snmp_query_id'];
        if (isset($seen[$query])) continue; // One native option per query/template; prefer existing option.
        $seen[$query] = true;
        $inputType = (int) db_fetch_cell_prepared(
            'SELECT di.type_id FROM snmp_query sq JOIN data_input di ON di.id=sq.data_input_id WHERE sq.id=?', [$query]
        );
        if (in_array($inputType, [2,3], true) &&
            ((int)($host['snmp_version'] ?? 0) < 1 || !icct_backend_protocol_enabled($id, 'snmp'))) {
            throw new InvalidArgumentException('Enable and save SNMP before adding this graph.');
        }
        $available = icct_nms_query_graph_options($id, $query);
        if (!$available['indexes']) {
            run_data_query($id, $query);
            $available = icct_nms_query_graph_options($id, $query);
        }
        $indexes = array_map('strval', array_column($available['indexes'], 'snmp_index'));
        if ($indexes) $jobs[] = [$query, (int)$option['id'], $indexes];
    }
    if (!$jobs) throw new RuntimeException('No readings or discovered instances are available for this graph. Verify the device and reload its query in Step 5.');
    $created = $existing = $failed = $presetCount = 0;
    foreach ($jobs as [$query, $typeId, $indexes]) {
        foreach (array_chunk($indexes, 100) as $batch) {
            $result = null;
            icct_nms_generate_query_graphs($id, $host, [
                'snmp_query_id'=>$query, 'query_graph_type_ids'=>[(string)$typeId], 'query_indexes'=>$batch,
            ], $result);
            $created += $result['created'];
            $existing += $result['existing'];
            $failed += $result['failed'];
            $presetCount += $result['presetCount'];
        }
    }
    if (!$created && !$existing) throw new RuntimeException('No graph could be created. Check the native Cacti data source and poller configuration.');
    return "$created graphs created, $existing already existed, $failed not completed. $presetCount new disabled alarm presets.";
}
