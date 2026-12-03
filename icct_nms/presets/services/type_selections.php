<?php

/** Legacy single selections remain readable until the next save. */
function icct_nms_type_selected_ids(array $type, string $key, string $legacy): array
{
    return array_values(array_unique(array_filter(array_map('intval',
        $type[$key] ?? [($type[$legacy] ?? 0)]), static fn($id) => $id > 0)));
}

function icct_nms_type_validate_selection($values, string $table): array
{
    icct_backend_require_management(23);
    if (!in_array($table, ['automation_templates', 'automation_graph_rules', 'automation_snmp'], true) ||
        !is_array($values) || count($values) > 500) {
        throw new InvalidArgumentException('Choose at most 500 saved entries.');
    }
    $ids = [];
    foreach ($values as $value) {
        $id = icct_backend_topology_integer($value, 1, 2147483647, 'Selection');
        if (!db_fetch_cell_prepared("SELECT id FROM $table WHERE id=?", [$id])) {
            throw new InvalidArgumentException('A selected entry was removed. Reload the device type.');
        }
        $ids[$id] = $id;
    }
    if ($table === 'automation_snmp' && count($ids) > 1) {
        throw new InvalidArgumentException('Choose one SNMP preset per device type.');
    }
    return array_values($ids);
}

/** Preserve all references; a single-device form still needs one default. */
function icct_nms_type_store_selections(array $type, array $input): array
{
    foreach ([
        'automation_rule_ids'=>['automation_rule_id','automation_templates'],
        'graph_rule_ids'=>['graph_rule_id','automation_graph_rules'],
        'snmp_ids'=>['snmp_id','automation_snmp'],
    ] as $key=>[$legacy,$table]) {
        if (!isset($input[$key.'_present'])) continue;
        $ids = icct_nms_type_validate_selection($input[$key] ?? [], $table);
        if ($key === 'snmp_ids' && !in_array('snmp', $type['configured_protocols'] ?? $type['protocols'], true)) $ids = [];
        $type[$key] = $ids;
        $type[$legacy] = $ids[0] ?? 0;
    }
    return $type;
}

function icct_nms_type_save_selected_edits(array $type, array $input): void
{
    foreach (['device_rule_edits'=>'automation_rule_ids', 'graph_rule_edits'=>'graph_rule_ids'] as $key=>$selection) {
        $edits = json_decode($input[$key] ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($edits) || count($edits) > 500) throw new InvalidArgumentException('Invalid rule changes.');
        foreach ($edits as $id=>$edit) {
            if (!in_array((int) $id, $type[$selection], true)) continue;
            if (!is_array($edit)) throw new InvalidArgumentException('Invalid rule changes.');
            if ($key === 'device_rule_edits') icct_nms_save_type_rule(array_replace($edit, ['rule_choice'=>(string) $id]));
            else icct_nms_save_graph_rule(json_encode(array_replace($edit, ['choice'=>(string) $id]), JSON_THROW_ON_ERROR));
        }
    }
    $sets = $input['core_option_sets'] ?? [];
    if (!is_array($sets) || count($sets) > 500) throw new InvalidArgumentException('Invalid SNMP changes.');
    foreach ($sets as $id=>$changes) {
        if (in_array((int) $id, $type['snmp_ids'], true)) icct_nms_update_type_snmp_options((int) $id, $changes);
    }
}

/** Native Cacti accepts one option-set ID: combine selected sources in polling order. */
function icct_nms_type_snmp_bundle(string $typeId, array $type): int
{
    $ids = $type['snmp_ids'] ?? [(int) ($type['snmp_id'] ?? 0)];
    if (isset($type['configured_protocols']) && !in_array('snmp', $type['protocols'], true)) return 0;
    if (count($ids) < 2) return (int) ($ids[0] ?? 0);
    $key = 'type_snmp_bundle_' . $typeId;
    $saved = json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]) ?: '{}', true);
    $rows = []; $seen = []; $budget = 0;
    foreach ($ids as $id) {
        foreach (db_fetch_assoc_prepared('SELECT * FROM automation_snmp_items WHERE snmp_id=? ORDER BY sequence,id', [$id]) as $row) {
            unset($row['id'], $row['snmp_id'], $row['sequence']);
            $hash = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
            if (isset($seen[$hash])) continue;
            $seen[$hash] = true;
            $rows[] = $row;
            $budget += (int) $row['snmp_timeout'] * ((int) $row['snmp_retries'] + 1);
        }
    }
    if (count($rows) > 32 || $budget > 60000) throw new InvalidArgumentException('Selected SNMP presets must total at most 32 options and 60 seconds of probe timeout.');
    $hash = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    $id = (int) ($saved['id'] ?? 0);
    if ($id && !db_fetch_cell_prepared('SELECT id FROM automation_snmp WHERE id=?', [$id])) $id = 0;
    if ($id && ($saved['hash'] ?? '') === $hash) return $id;
    if (!$id) {
        $id = (int) sql_save(['id'=>0, 'name'=>mb_substr('ICCT combined: '.$type['name'], 0, 100)], 'automation_snmp');
        if (!$id) throw new RuntimeException('Could not create combined Cacti SNMP options.');
    }
    icct_backend_category_execute('DELETE FROM automation_snmp_items WHERE snmp_id=?', [$id]);
    foreach ($rows as $index=>$row) {
        if (!sql_save($row + ['id'=>0, 'snmp_id'=>$id, 'sequence'=>$index+1], 'automation_snmp_items')) {
            throw new RuntimeException('Could not save combined Cacti SNMP options.');
        }
    }
    icct_backend_category_execute('INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
        [$key, json_encode(['id'=>$id,'hash'=>$hash], JSON_THROW_ON_ERROR)]);
    return $id;
}

/** Refresh copied native options when a source preset changes outside this editor. */
function icct_nms_type_refresh_snmp_bundles(): void
{
    global $config;
    if ((int) ($config['poller_id'] ?? 1) !== 1) return;
    $lock = icct_nms_type_catalogue_lock();
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,0)', [$lock]) !== 1) return;
    try {
        foreach (icct_nms_device_types() as $id=>$type) {
            if (count($type['snmp_ids'] ?? []) < 2) continue;
            icct_backend_category_execute('START TRANSACTION');
            try {
                $bundle = icct_nms_type_snmp_bundle((string) $id, $type);
                if ($bundle !== (int) $type['snmp_id']) throw new RuntimeException('Reopen and save the device type to restore its removed SNMP bundle.');
                icct_backend_category_execute('COMMIT');
            } catch (Throwable $error) {
                icct_backend_category_execute('ROLLBACK');
                cacti_log('ICCT SNMP preset refresh: '.$error->getMessage(), false, 'ICCT NMS');
            }
        }
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
