<?php

/** Identity is the full instance OID, never a threshold name or a query's root OID. */
function icct_nms_reading_oid($value): string
{
    $oid = icct_nms_snmp_oid($value);
    return $oid === '' ? '' : '.' . implode('.', array_map(static fn($part) => ltrim($part, '0') ?: '0', explode('.', $oid)));
}

function icct_nms_reading_latest(array $fetch, string $name, int $now, int $interval): array
{
    $column = array_search($name, $fetch['data_source_names'] ?? [], true);
    $points = $column === false ? [] : ($fetch['values'][$column] ?? []);
    krsort($points, SORT_NUMERIC);
    foreach ($points as $timestamp => $point) {
        $timestamp = (int) $timestamp;
        if ($timestamp > $now) continue;
        if ($now - $timestamp > 2 * $interval) return ['value'=>null, 'sample_time'=>$timestamp, 'status'=>'Stale'];
        if (!is_numeric($point) || !is_finite((float) $point)) return ['value'=>null, 'sample_time'=>$timestamp, 'status'=>'No data'];
        return ['value'=>(float) $point, 'sample_time'=>$timestamp, 'status'=>'Fresh'];
    }
    return ['value'=>null, 'sample_time'=>0, 'status'=>'No data'];
}

/** All instantiated, authorized graph DS items, including those with no alarm. */
function icct_nms_configured_graph_sources(int $id, array $graphIds): array
{
    if (!$graphIds) return [];
    $marks = implode(',', array_fill(0, count($graphIds), '?'));
    return db_fetch_assoc_prepared(
        "SELECT DISTINCT gl.id AS graph_id, gl.graph_template_id AS template_id, gl.snmp_query_id,
            gl.snmp_index, gt.name AS template_name, gt.hash AS template_hash,
            gg.title_cache AS graph_name, gg.vertical_label AS graph_units, sq.name AS query_name,
            dtr.local_data_id, dtr.data_source_name, dtr.data_source_type_id,
            origin.id AS metric_id, dt.name AS data_template_name, dtd.name_cache AS data_name,
            dtd.rrd_step, dtd.active, di.type_id AS input_type, di.name AS input_name,
            pi.action AS poller_action, pi.arg1 AS poller_oid, pi.rrd_step AS poller_step,
            CASE WHEN dl.snmp_query_id=0 AND di.type_id=2 THEN
                (SELECT did.value FROM data_input_data did JOIN data_input_fields dif ON dif.id=did.data_input_field_id
                 WHERE did.data_template_data_id IN (dtd.id, dtd.local_data_template_data_id)
                   AND dif.data_input_id=dtd.data_input_id AND dif.type_code='snmp_oid' AND did.value<>''
                 ORDER BY (did.data_template_data_id=dtd.id) DESC LIMIT 1) ELSE NULL END AS configured_oid
         FROM graph_local gl
         LEFT JOIN graph_templates gt ON gt.id=gl.graph_template_id
         JOIN graph_templates_graph gg ON gg.local_graph_id=gl.id
         JOIN graph_templates_item gti ON gti.local_graph_id=gl.id
         JOIN data_template_rrd dtr ON dtr.id=gti.task_item_id
         JOIN data_local dl ON dl.id=dtr.local_data_id AND dl.host_id=gl.host_id
         JOIN data_template_data dtd ON dtd.local_data_id=dl.id
         LEFT JOIN data_template dt ON dt.id=dtr.data_template_id
         LEFT JOIN data_template_rrd origin ON origin.local_data_id=0
             AND origin.data_template_id=dtr.data_template_id AND origin.data_source_name=dtr.data_source_name
         LEFT JOIN data_input di ON di.id=dtd.data_input_id
         LEFT JOIN snmp_query sq ON sq.id=gl.snmp_query_id
         LEFT JOIN poller_item pi ON pi.local_data_id=dl.id AND pi.host_id=gl.host_id
             AND pi.rrd_name=dtr.data_source_name AND pi.present=1
         WHERE gl.host_id=? AND gl.id IN ($marks)
         ORDER BY gl.id, dtr.local_data_id, dtr.data_source_name",
        array_merge([$id], $graphIds)
    ) ?: [];
}

function icct_nms_reading_rule(array $rule, $value): array
{
    $fields = icct_nms_fault_summary_fields($rule, []);
    return ['name'=>$rule['name'] ?? $rule['parameter'] ?? 'Alarm',
        'condition'=>$fields['condition'], 'threshold'=>$fields['threshold'], 'units'=>$fields['units'],
        'enabled'=>!empty($rule['enabled']), 'state'=>icct_nms_fault_state($rule, $value)];
}

/** Merge multiple graphs and rules without collapsing different indexed OIDs or script outputs. */
function icct_nms_merge_configured_reading(array &$rows, array $row, array $configuration, array $alarms): void
{
    $key = $row['key'];
    if (!isset($rows[$key])) {
        $rows[$key] = $row + ['configurations'=>[], 'rules'=>[]];
    } else {
        $old = $rows[$key];
        // Prefer usable/newer observations; keep the selected row's reading metadata together.
        $rank = static fn($r) => $r['status'] === 'Fresh' ? 2 : ($r['status'] === 'Stale' ? 1 : 0);
        if ($rank($row) > $rank($old) || ($rank($row) === $rank($old) && $row['sample_time'] > $old['sample_time'])) {
            $rows[$key] = $row + ['configurations'=>$old['configurations'], 'rules'=>$old['rules']];
        }

    }
    $configKey = $configuration['graph_id'] . ':' . $configuration['local_data_id'] . ':' . $configuration['metric'];
    $rows[$key]['configurations'][$configKey] = $configuration;
    foreach ($alarms as $index => $alarm) {
        // A template rule can match multiple aliases; list it once, retaining the worst state.
        $previous = $rows[$key]['rules'][$index] ?? null;
        $severity = ['Critical'=>6,'Major'=>5,'Minor'=>4,'Warning'=>3,'Info'=>2,'Informational'=>2,'Normal'=>1,'Unknown'=>0,'Disabled'=>-1];
        if (!$previous || ($severity[$alarm['state']] ?? 0) > ($severity[$previous['state']] ?? 0)) {
            $rows[$key]['rules'][$index] = $alarm;
        }
    }
}

function icct_nms_configured_readings(array $host, array $rules, array $observations, int $base): array
{
    global $config;
    require_once $config['base_path'] . '/lib/rrd.php';
    $id = (int) $host['id'];
    $allowed = array_map('intval', array_column(icct_nms_device_graphs($id), 'local_graph_id'));
    $sources = icct_nms_configured_graph_sources($id, $allowed);
    $now = time();
    $cache = [];
    $rows = [];
    $ruleMap = [];
    foreach ($rules as $index => $rule) {
        if (($rule['source'] ?? 'rrd') !== 'rrd') continue;
        $ruleMap[(int)$rule['template_id'] . ':' . (int)$rule['metric_id']][$index] = $rule;
    }
    foreach ($sources as $source) {
        $ds = (int) $source['local_data_id'];
        $name = (string) $source['data_source_name'];
        $graphId = (int) $source['graph_id'];
        // Indexed OIDs must come from the native poller item, not a
        // reconstructed XML root/index string. A scalar source can also
        // have an explicit numeric OID saved in Cacti's data input.
        $nativeSnmp = $source['poller_action'] === null || (string)$source['poller_action'] === '0';
        $oid = $nativeSnmp ? icct_nms_reading_oid($source['poller_oid'] ?? '') : '';
        if ($nativeSnmp && $source['poller_action'] === null && (int)$source['input_type'] === 2 &&
            (int)$source['snmp_query_id'] === 0) {
            $oid = icct_nms_reading_oid($source['configured_oid'] ?? '');
        }
        $oidExpected = (string)$source['poller_action'] === '0' || in_array((int)$source['input_type'], [2, 3], true);
        $interval = icct_nms_effective_poll_interval($base, (int)($source['poller_step'] ?: $source['rrd_step']));
        $key = $oid ?: 'ds:' . $ds . ':' . $name;
        $sample = ['value'=>null, 'sample_time'=>0, 'status'=>'No data'];
        $reason = '';
        if ($host['disabled'] !== '' || $source['active'] !== 'on') {
            $sample['status'] = 'Disabled';
            $reason = 'Device or data source polling is disabled.';
        } else {
            try {
                if (!array_key_exists($ds, $cache)) {
                    $cache[$ds] = icct_nms_rrd_fetch($ds, $now - 4 * $interval, $now, $interval, true, null, 'AVERAGE');
                }
                $sample = icct_nms_reading_latest(is_array($cache[$ds]) ? $cache[$ds] : [], $name, $now, $interval);
                if ($sample['value'] !== null && !icct_core_valid_sample((string)$source['template_hash'], $sample['value'])) {
                    $sample['value'] = null;
                    $sample['status'] = 'No data';
                    $reason = 'Latest RRD sample does not represent a discrete state.';
                }
            } catch (Throwable $error) {
                $cache[$ds] = null;
            }
            if (!$reason && $sample['status'] !== 'Fresh') $reason = 'No fresh Cacti RRD sample. Check Data Source Debug and the poller.';
        }
        $matched = [];
        $units = [];
        foreach ($ruleMap[(int)$source['template_id'] . ':' . (int)$source['metric_id']] ?? [] as $index => $rule) {
            if (!empty($rule['limit_graph_id']) && (int)$rule['limit_graph_id'] !== $graphId) continue;
            $matched[$index] = icct_nms_reading_rule($rule, $sample['value']);
            if (!empty($rule['units'])) $units[] = $rule['units'];
        }
        $units = array_unique($units);
        $unit = count($units) === 1 ? reset($units) : 'RRD units';
        $stateLabels = icct_core_state_labels((string)$source['template_hash']);
        if ($stateLabels) $unit = 'State';
        $value = $sample['value'];
        $label = $value !== null && $stateLabels ? ($stateLabels[(int)$value] ?? '') : '';
        $display = $value === null ? '—' : ($label ? $label . ' (' . $value . ')' : (string)round($value, 6));
        $category = $source['query_name'] ?: 'Graph templates';
        $measurement = $source['template_name'] ?: ($source['data_template_name'] ?: $source['graph_name']);
        if ($name !== 'value') $measurement .= ' · ' . str_replace('_', ' ', $name);
        $row = $sample + ['key'=>$key, 'source'=>'Cacti', 'name'=>$measurement,
            'category'=>$category, 'instance'=>(string)$source['snmp_index'], 'oid'=>$oid,
            'reading'=>$display, 'units'=>$unit, 'reason'=>$reason, 'interval'=>$interval,
            'oid_expected'=>$oidExpected,
            'graph_url'=>$config['url_path'] . 'graph.php?action=view&local_graph_id=' . $graphId,
            'graph_image'=>$config['url_path'] . 'graph_image.php?local_graph_id=' . $graphId . '&rra_id=0'];
        $configuration = ['oid'=>$oid, 'graph_id'=>$graphId, 'graph_name'=>$source['graph_name'], 'template'=>$source['template_name'],
            'query'=>$source['query_name'] ?? '', 'instance'=>$source['snmp_index'], 'local_data_id'=>$ds,
            'data_source'=>$source['data_name'], 'metric'=>$name, 'input'=>$source['input_name'],
            'graph_units'=>$source['graph_units'], 'interval'=>$interval, 'reading'=>$display, 'status'=>$sample['status']];
        icct_nms_merge_configured_reading($rows, $row, $configuration, $matched);
    }
    // Direct SNMP alarm rules may refer to the same OID as a Cacti graph. Preserve the
    // rule, but do not create a second measurement or initiate a separate poll.
    $byRule = [];
    foreach ($observations as $obs) if (isset($obs['rule'])) $byRule[$obs['rule']][] = $obs;
    foreach ($rules as $index => $rule) {
        if (($rule['source'] ?? '') !== 'snmp') continue;
        $oid = icct_nms_reading_oid($rule['oid'] ?? '');
        if (!$oid) continue;
        $obs = $byRule[$index][0] ?? [];
        $value = $obs['value'] ?? null;
        $timestamp = (int)($obs['sample_time'] ?? 0);
        $fresh = $host['disabled'] === '' && $timestamp > 0 && $timestamp <= $now && $now - $timestamp <= 2 * $base && is_numeric($value) && is_finite((float)$value);
        if (!isset($rows[$oid]) || ($rows[$oid]['source'] === 'SNMP' && $fresh && $timestamp > $rows[$oid]['sample_time'])) {
            $savedRules = $rows[$oid]['rules'] ?? [];
            $rows[$oid] = ['key'=>$oid, 'source'=>'SNMP', 'name'=>$rule['parameter'] ?: $oid, 'category'=>'Direct SNMP',
                'oid'=>$oid, 'instance'=>'', 'units'=>$rule['units'] ?: '—', 'reading'=>$fresh ? (string)$value : '—',
                'status'=>$host['disabled'] !== '' ? 'Disabled' : ($fresh ? 'Fresh' : ($timestamp ? 'Stale' : 'No data')),
                'sample_time'=>$timestamp, 'interval'=>$base, 'configurations'=>[], 'rules'=>$savedRules];
        }
        $rows[$oid]['rules'][$index] = icct_nms_reading_rule($rule, $fresh ? $value : null);
    }
    foreach ($rows as &$row) {
        $row['configurations'] = array_values($row['configurations']);
        $row['rules'] = array_values($row['rules']);
        $row['alarm_enabled'] = array_filter($row['rules'], static fn($r) => $r['enabled']) ? 'Yes' : 'No';
        $row['alarm_active'] = (bool)array_filter($row['rules'], static fn($r) => $r['enabled'] && !in_array($r['state'], ['Normal','Unknown','Disabled'], true));
    }
    unset($row);
    return array_values($rows);
}
