<?php

function icct_nms_graph_criteria_fields(string $group, int $query): array
{
    global $config;
    require_once $config['base_path'] . '/lib/api_automation.php';
    require_once $config['base_path'] . '/lib/data_query.php';
    if ($group === 'devices') {
        return get_query_fields('host_template', ['id', 'hash']) + get_query_fields('host', ['id', 'host_template_id']);
    }
    $fields = [];
    foreach (get_data_query_array($query)['fields'] ?? [] as $key => $field) {
        if (in_array($field['direction'] ?? '', ['input', 'input-output'], true)) {
            $fields[$key] = $key . ' - ' . ($field['name'] ?? $key);
        }
    }
    return $fields;
}

function icct_nms_graph_criteria_source(string $group): array
{
    return $group === 'devices'
        ? ['automation_match_rule_items', ' AND rule_type=' . (int) AUTOMATION_RULE_TYPE_GRAPH_MATCH]
        : ['automation_graph_rule_items', ''];
}

function icct_nms_graph_rule(int $id, bool $lock = false): array
{
    $suffix = $lock ? ' FOR UPDATE' : '';
    $rule = db_fetch_row_prepared('SELECT id,name,snmp_query_id,graph_type_id,enabled FROM automation_graph_rules WHERE id=?' . $suffix, [$id]);
    if (!$rule) return [];
    foreach (['devices','graphs'] as $group) {
        [$table, $filter] = icct_nms_graph_criteria_source($group);
        $rule[$group] = db_fetch_assoc_prepared("SELECT id,operation,field,operator,pattern,sequence FROM $table
            WHERE rule_id=? $filter ORDER BY sequence,id" . $suffix, [$id]);
    }
    $rule['revision'] = hash('sha256', json_encode($rule, JSON_THROW_ON_ERROR));
    return $rule;
}

/** Called inside the device type catalogue transaction. Cacti owns the rules and both criteria tables. */
function icct_nms_save_graph_rule($payload): int
{
    icct_backend_require_management(23);
    $draft = is_string($payload) ? json_decode($payload, true, 16, JSON_THROW_ON_ERROR) : null;
    if (!is_array($draft) || !isset($draft['choice'])) throw new InvalidArgumentException('Choose a graph rule.');
    if ($draft['choice'] === '') return 0;
    $id = $draft['choice'] === 'new' ? 0 : icct_backend_topology_integer($draft['choice'], 1, 16777215, 'Graph Rule');
    $old = $id ? icct_nms_graph_rule($id, true) : [];
    if ($id && !$old) throw new InvalidArgumentException('The graph rule was deleted. Reload the device type.');
    if ($id && empty($draft['edited'])) return $id;
    if ($id && $old['revision'] !== ($draft['revision'] ?? '')) throw new InvalidArgumentException('The graph rule changed in Cacti. Reload the device type before editing it.');
    $name = $draft['name'] ?? '';
    if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 255) throw new InvalidArgumentException('Enter a graph rule name of up to 255 characters.');
    $query = icct_backend_topology_integer($draft['snmp_query_id'] ?? '', 1, 65535, 'Data Query');
    $type = icct_backend_topology_integer($draft['graph_type_id'] ?? 0, 0, 65535, 'Graph Type');
    if (!db_fetch_cell_prepared('SELECT id FROM snmp_query WHERE id=?', [$query]) ||
        ($type && !db_fetch_cell_prepared('SELECT id FROM snmp_query_graph WHERE id=? AND snmp_query_id=?', [$type,$query]))) {
        throw new InvalidArgumentException('Choose a graph type belonging to the selected Cacti data query.');
    }
    $saved = sql_save(['id'=>$id, 'name'=>$name, 'snmp_query_id'=>$query, 'graph_type_id'=>$type,
        'enabled'=>($draft['enabled'] ?? '') === 'on' ? 'on' : ''], 'automation_graph_rules');
    if (!$saved) throw new RuntimeException('Cacti could not save the graph rule.');
    foreach (['devices','graphs'] as $group) {
        [$table, $filter] = icct_nms_graph_criteria_source($group);
        $rows = $draft[$group] ?? null;
        if (!is_array($rows)) throw new InvalidArgumentException('Missing graph rule criteria.');
        $fields = icct_nms_graph_criteria_fields($group, $query);
        $remaining = array_column($old[$group] ?? [], null, 'id');
        foreach (array_values($rows) as $index => $row) {
            $rowId = icct_backend_topology_integer($row['id'] ?? 0, 0, 16777215, 'Criterion');
            $op = icct_backend_topology_integer($row['operation'] ?? '', 0, 65535, 'Operation');
            $operator = icct_backend_topology_integer($row['operator'] ?? '', 0, 65535, 'Operator');
            $field = $row['field'] ?? '';
            $pattern = $row['pattern'] ?? '';
            if (($rowId && !isset($remaining[$rowId])) || !isset($GLOBALS['automation_oper'][$op]) ||
                !isset($GLOBALS['automation_op_array']['display'][$operator]) || !is_string($field) ||
                ($field !== '' && !isset($fields[$field]) && ($remaining[$rowId]['field'] ?? null) !== $field) ||
                !is_string($pattern) || mb_strlen($pattern) > 255) throw new InvalidArgumentException('Choose valid graph rule criteria.');
            $item = ['id'=>$rowId, 'rule_id'=>$saved, 'sequence'=>$index+1, 'operation'=>$op,
                'field'=>$field, 'operator'=>$operator, 'pattern'=>$pattern];
            if ($group === 'devices') $item['rule_type'] = AUTOMATION_RULE_TYPE_GRAPH_MATCH;
            if (!sql_save($item, $table)) throw new RuntimeException('Cacti could not save the graph rule criterion.');
            unset($remaining[$rowId]);
        }
        foreach ($remaining as $removed) {
            icct_backend_category_execute("DELETE FROM $table WHERE id=? AND rule_id=? $filter", [$removed['id'],$saved]);
        }
    }
    return (int) $saved;
}

function icct_nms_graph_preview(array $rule, string $group, int $page): array
{
    global $config;
    require_once $config['base_path'] . '/lib/api_automation.php';
    require_once $config['base_path'] . '/lib/data_query.php';
    $pageSize = 10;
    $limit = ' LIMIT ' . ($pageSize + 1) . ' OFFSET ' . ((min($page, 100000000) - 1) * $pageSize);
    if ($group === 'hosts') {
        $columns = ['description'=>__('Description'), 'hostname'=>__('Hostname'), 'status'=>__('Status'),
            'template'=>__('Device Template Name'), 'id'=>__('ID'), 'graphs'=>__('Graphs'), 'sources'=>__('Data Sources')];
        $filter = build_matching_objects_filter($rule['id'], AUTOMATION_RULE_TYPE_GRAPH_MATCH);
        $rows = db_fetch_assoc('SELECT h.id,h.hostname,h.description,h.status,h.disabled,ht.name AS template,
            (SELECT COUNT(*) FROM graph_local WHERE host_id=h.id) AS graphs,
            (SELECT COUNT(*) FROM data_local WHERE host_id=h.id) AS sources
            FROM host h LEFT JOIN host_template ht ON ht.id=h.host_template_id
            WHERE h.deleted="" AND (' . $filter . ') ORDER BY h.description,h.id' . $limit);
    } else {
        $columns = ['automation_host'=>__('Hostname'), 'status'=>__('Device Status')];
        $fields = array_column(get_field_names($rule['snmp_query_id']), 'field_name');
        foreach (get_data_query_array($rule['snmp_query_id'])['fields'] ?? [] as $key=>$field) {
            if (in_array($key, $fields, true) && in_array($field['direction'], ['input','input-output'], true)) {
                $columns[$key] = $field['name'];
            }
        }
        $rows = [];
        if ($rule['graph_type_id'] && !array_diff(array_filter(array_column($rule['graphs'], 'field')), $fields)) {
            $filter = build_rule_item_filter($rule['graphs'], ' a.');
            $rows = db_fetch_assoc('SELECT * FROM (' . build_data_query_sql($rule) . ') AS a ' .
                ($filter !== '' ? 'WHERE (' . $filter . ')' : '') . ' ORDER BY automation_host,host_id,snmp_index' . $limit);
        }
        $created = $rows ? get_created_graphs($rule) : [];
    }
    $results = [];
    foreach (array_slice($rows, 0, $pageSize) as $row) {
        $row['status'] = strip_tags(get_colored_device_status($row['disabled'] === 'on', $row['status']));
        $results[] = ['cells'=>array_map(static fn($key) => $row[$key] ?? '', array_keys($columns)),
            'pending'=>$group === 'graphs' && !isset($created[$row['host_id']][$row['snmp_index']])];
    }
    return ['columns'=>array_values($columns), 'rows'=>$results, 'more'=>count($rows) > $pageSize];
}
