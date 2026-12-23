<?php

/** Read-only wizard template associations and saved query details. */
require dirname(__DIR__, 2) . '/shared/services/auth.php';
require_once $config['base_path'] . '/include/global_form.php';
require_once dirname(__DIR__, 2) . '/shared/services/bootstrap.php';
require_once dirname(__DIR__, 2) . '/shared/services/forms.php';
require_once dirname(__DIR__, 2) . '/inventory/services/inventory.php';
require_once dirname(__DIR__, 2) . '/graphs/services/graph_service.php';
require_once dirname(__DIR__, 2) . '/graphs/services/data_query_service.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    icct_nms_backend();
    icct_backend_require_management(3);
    if (isset($_GET['query_id'])) {
        $id = icct_nms_id($_GET['host_id'] ?? 0);
        $queryId = icct_nms_id($_GET['query_id']);
        $host = icct_nms_device($id);
        $options = icct_nms_query_graph_options($id, $queryId);
        require_once $config['base_path'] . '/lib/data_query.php';
        $xml = get_data_query_array($queryId);
        $values = $fields = $columns = $existing = $incomplete = $graphStates = [];
        require_once dirname(__DIR__, 2).'/installation/services/ssh_interfaces.php';
        $sshInterfaces = (int)$queryId === icct_nms_ssh_interface_query();
        foreach (db_fetch_assoc_prepared(
            'SELECT snmp_index,field_name,field_value FROM host_snmp_cache WHERE host_id=? AND snmp_query_id=?' . ($sshInterfaces ? ' AND present=1' : ''),
            [$id, $queryId]
        ) as $cell) {
            $values[$cell['snmp_index']][$cell['field_name']] = $cell['field_value'];
            $fields[$cell['field_name']] = true;
        }
        foreach ($xml['fields'] ?? [] as $key => $field) {
            if (isset($fields[$key]) && in_array($field['direction'] ?? '', ['input', 'input-output'], true)) {
                $columns[$key] = $field['name'] ?? $key;
            }
        }
        if (isset($fields['ifIndex'], $fields['ifDescr']) && !$sshInterfaces) {
            require_once dirname(__DIR__, 2) . '/ports/services/interface_label.php';
            foreach ($values as $key => $row) {
                if (!isset($row['ifDescr'], $row['ifIndex'])) continue;
                $values[$key]['ifDescr'] = icct_nms_interface_label([
                    'index'=>$row['ifIndex'], 'description'=>$row['ifDescr'],
                    'name'=>$row['ifName'] ?? '', 'alias'=>$row['ifAlias'] ?? '',
                ]);
            }
        }
        // Match step 6 for graphed state fields. Leave Cacti's other XML columns intact.
        if (isset($fields['ifIndex']) && (isset($fields['ifOperStatus']) || isset($fields['ifAdminStatus']))) {
            foreach (icct_nms_query_ports_view($host)['ports'] as $port) {
                $index = $port['index'];
                foreach (['ifOperStatus', 'ifAdminStatus'] as $field) {
                    $sample = $port['graph_metrics'][$field] ?? null;
                    if (($sample['query_id'] ?? null) !== $queryId || !isset($values[$index][$field])) continue;
                    $graphStates[$index][$field] = $sample['graph_id'];
                    $values[$index][$field] = $sample['value'] === null ? 'Unknown'
                        : ucfirst(strtolower(icct_nms_port_state_label($sample['value'])));
                }
            }
        }
        foreach ($options['existing'] as $graph) {
            if (!empty($graph['bound'])) {
                $existing[$graph['snmp_index']][] = (int) $graph['snmp_query_graph_id'];
            } else {
                $incomplete[$graph['snmp_index']][] = (int) $graph['snmp_query_graph_id'];
            }
        }
        // Add live SSH readings only to the matching native Cacti query.
        if ($sshInterfaces) {
            try {
                $live = icct_nms_ssh_interface_rows((int)$host['id']);
            } catch (Throwable $error) {
                $live = [];
            }
            $options['indexes'] = array_values(array_filter($options['indexes'], static fn($item) =>
                isset($values[$item['snmp_index']]['ifIndex'])));
            foreach ($xml['fields'] ?? [] as $field=>$definition) {
                if (($definition['direction'] ?? '') !== 'output') continue;
                $columns[$field] = $definition['name'];
                foreach ($options['indexes'] as $item) {
                    $key = $item['snmp_index'];
                    $values[$key][$field] = isset($live[$key]) && $live[$key]['ifName'] === ($values[$key]['ifName'] ?? null)
                        ? ($live[$key][$field] ?? null) : null;
                }
            }
        }
        ob_start();
        require dirname(__DIR__, 2) . '/graphs/templates/query_instances.php';
        echo json_encode(['ok' => true, 'html' => ob_get_clean()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    $templateId = icct_nms_id($_GET['template_id'] ?? 0);
    if (
        $templateId &&
        !db_fetch_cell_prepared('SELECT id FROM host_template WHERE id=?', [$templateId])
    ) {
        throw new InvalidArgumentException('Device template not found.');
    }
    $id = 0;
    $host = icct_nms_defaults();
    $graphAssociations = db_fetch_assoc_prepared(
        'SELECT gt.id,gt.name,ht.name AS device_template_name FROM host_template_graph htg JOIN ' .
            'graph_templates gt ON gt.id=htg.graph_template_id JOIN host_template ht ON ' .
            'ht.id=htg.host_template_id WHERE htg.host_template_id=? ORDER BY gt.name',
        [$templateId],
    );
    foreach ($graphAssociations as &$template) {
        $template['draft_inherited'] = true;
        $template['graphs'] = [];
        $template['details'] = [];
        $template['parameters'] = icct_nms_graph_parameters((int) $template['id'], 0);
    }
    unset($template);
    $availableGraphTemplates = [];
    $dataQueryAssociations = db_fetch_assoc_prepared(
        'SELECT sq.id,sq.name,0 AS reindex_method,0 AS item_count,0 AS row_count FROM ' .
            'host_template_snmp_query htq JOIN snmp_query sq ON sq.id=htq.snmp_query_id WHERE ' .
            'htq.host_template_id=? ORDER BY sq.name',
        [$templateId],
    );
    $availableDataQueries = [];
    $dataQueryMethods = icct_nms_data_query_methods($host);
    $defaultDataQueryMethod = 0;
    ob_start();
    require dirname(__DIR__, 2) . '/graphs/templates/graphs.php';
    $graphs = ob_get_clean();
    ob_start();
    require dirname(__DIR__, 2) . '/graphs/templates/data_queries.php';
    $queries = ob_get_clean();
    echo json_encode(
        ['ok' => true, 'graphs' => $graphs, 'queries' => $queries],
        JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
    );
} catch (Throwable $error) {
    http_response_code(400);
    echo json_encode(
        ['ok' => false, 'error' => $error->getMessage()],
        JSON_INVALID_UTF8_SUBSTITUTE,
    );
}
