<?php
/** Resolve choices from installed Cacti objects; stable hashes survive imports. */
function icct_nms_protocol_template_catalogue(): array
{
    global $config;
    $out=['data'=>[], 'graphs'=>[], 'queries'=>[]];
    foreach (['data'=>['data_template','data_templates.php?action=template_edit'],
        'graphs'=>['graph_templates','graph_templates.php?action=template_edit'],
        'queries'=>['snmp_query','data_queries.php?action=edit']] as $kind=>[$table,$path]) {
        foreach (db_fetch_assoc('SELECT id,hash,name FROM '.$table." WHERE hash<>'' ORDER BY name,id") as $row) {
            $out[$kind][$row['hash']]=['id'=>(int)$row['id'],'name'=>$row['name'], 'url'=>$config['url_path'].$path.'&id='.(int)$row['id'],'requires'=>[]];
        }
    }
    foreach (db_fetch_assoc('SELECT DISTINCT gt.hash AS graph_hash,dt.hash AS data_hash FROM graph_templates gt JOIN graph_templates_item gi ON gi.graph_template_id=gt.id AND gi.local_graph_id=0 JOIN data_template_rrd r ON r.id=gi.task_item_id JOIN data_template dt ON dt.id=r.data_template_id') as $row) {
        if (isset($out['graphs'][$row['graph_hash']],$out['data'][$row['data_hash']])) $out['graphs'][$row['graph_hash']]['requires'][]=$row['data_hash'];
    }
    $query=md5('icct_nms:netflow:native:v1:query');
    if (isset($out['queries'][$query])) $out['queries'][$query]['requires']=[md5('icct_nms:netflow:native:v1:data')];
    return $out;
}
function icct_nms_protocol_validate_template_selection($json): array
{
    if (!is_string($json) || strlen($json)>131072) throw new InvalidArgumentException('Invalid template selection.');
    try { $values=json_decode($json,true,8,JSON_THROW_ON_ERROR); } catch (JsonException $e) { throw new InvalidArgumentException('Invalid template selection.'); }
    if (!is_array($values) || count($values)!==3) throw new InvalidArgumentException('Choose valid template groups.');
    $catalogue=icct_nms_protocol_template_catalogue(); $out=[];
    foreach ($catalogue as $kind=>$items) {
        if (!isset($values[$kind]) || !is_array($values[$kind]) || count($values[$kind])>1024) throw new InvalidArgumentException('Invalid template group.');
        foreach ($values[$kind] as $hash) if (!is_string($hash) || !isset($items[$hash])) throw new InvalidArgumentException('A selected Cacti template is unavailable. Reload the preset.');
        $out[$kind]=array_values(array_unique($values[$kind]));
    }
    foreach (['graphs','queries'] as $kind) foreach ($out[$kind] as $hash) {
        if (array_diff($catalogue[$kind][$hash]['requires'],$out['data'])) throw new InvalidArgumentException('Include the data templates required by '.$catalogue[$kind][$hash]['name'].'.');
    }
    return $out;
}
function icct_nms_protocol_default_template_selection(string $protocol): array
{
    $hash='icct_nms_'.$protocol.'_template_hash'; $metrics='icct_nms_'.$protocol.'_metrics';
    require_once __DIR__.'/../../'.$protocol.'/services/'.$protocol.'_templates.php';
    return ['data'=>[$hash('data')], 'graphs'=>array_map(static fn($metric)=>$hash('graph:'.$metric),array_keys($metrics())),
        'queries'=>$protocol==='netflow' ? [$hash('query')] : []];
}
/** Native Cacti associations are additive. Indexed data sources are created from query rows. */
function icct_nms_protocol_attach_extra_templates(int $id,string $protocol,array $selection): void
{
    global $config;
    require_once $config['base_path'].'/lib/api_device.php';
    require_once $config['base_path'].'/lib/api_automation.php';
    require_once $config['base_path'].'/lib/template.php';
    require_once $config['base_path'].'/include/global_form.php';
    $catalogue=icct_nms_protocol_template_catalogue();
    $native=icct_nms_protocol_default_template_selection($protocol);
    foreach (array_diff($selection['queries'],$native['queries']) as $hash) {
        if (!isset($catalogue['queries'][$hash])) throw new RuntimeException('An assigned data query is no longer installed.');
        $query=$catalogue['queries'][$hash]['id'];
        if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_query WHERE host_id=? AND snmp_query_id=?',[$id,$query])) api_device_dq_add($id,$query,2);
    }
    foreach (in_array($protocol,['netflow','ntp'],true) ? [] : array_diff($selection['graphs'],$native['graphs']) as $hash) {
        if (!isset($catalogue['graphs'][$hash])) throw new RuntimeException('An assigned graph template is no longer installed.');
        $graph=$catalogue['graphs'][$hash]['id'];
        if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM host_graph WHERE host_id=? AND graph_template_id=?',[$id,$graph])) {
            icct_backend_category_execute('INSERT INTO host_graph(host_id,graph_template_id) VALUES(?,?)',[$id,$graph]);
            automation_hook_graph_template($id,$graph);
        }
    }
    $pending=[];
    foreach (array_diff($selection['data'],$native['data']) as $hash) {
        if (!isset($catalogue['data'][$hash])) throw new RuntimeException('An assigned data template is no longer installed.');
        $data=$catalogue['data'][$hash]['id'];
        if (db_fetch_cell_prepared('SELECT id FROM data_local WHERE host_id=? AND data_template_id=?',[$id,$data])) continue;
        $indexed=db_fetch_cell_prepared('SELECT di.type_id FROM data_template_data td JOIN data_input di ON di.id=td.data_input_id WHERE td.data_template_id=? AND td.local_data_id=0',[$data]);
        $custom=(int)db_fetch_cell_prepared("SELECT COUNT(*) FROM data_template_data td JOIN data_input_fields f ON f.data_input_id=td.data_input_id AND f.input_output='in' LEFT JOIN data_input_data v ON v.data_template_data_id=td.id AND v.data_input_field_id=f.id WHERE td.data_template_id=? AND td.local_data_id=0 AND f.type_code='' AND f.allow_nulls<>'on' AND (v.value IS NULL OR v.value='' OR v.t_value='on')",[$data]);
        if (in_array((int)$indexed,[3,4,6],true) || $custom) { $pending[]=['template_id'=>$data,'name'=>$catalogue['data'][$hash]['name'],'reason'=>'Select a discovered query row or complete required Cacti data-source inputs.']; continue; }
        $profile=db_fetch_row_prepared('SELECT * FROM data_source_profiles WHERE step=? ORDER BY `default` DESC,id LIMIT 1',[max(1,(int)read_config_option('poller_interval'))]);
        if (!$profile) throw new RuntimeException('No matching data source profile.');
        $source=(int)sql_save(['id'=>0,'host_id'=>$id,'data_template_id'=>$data,'snmp_query_id'=>0,'snmp_index'=>''],'data_local');
        change_data_template($source,$data,$profile); push_out_host($id,$source); update_data_source_title_cache($source); update_poller_cache($source,true);
    }
    icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',[$protocol.'_template_pending_'.$id,json_encode($pending,JSON_THROW_ON_ERROR)]);
}

/** Associate protocol graphs and queries while preserving the existing Cacti template associations. */
function icct_nms_apply_protocol_device_template(int $id, array $selection): void
{
    $current = (int) db_fetch_cell_prepared('SELECT host_template_id FROM host WHERE id=? FOR UPDATE', [$id]);
    $selected = (int) db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?', [$selection['devices'][0]]);
    if (!$selected) throw new RuntimeException('The selected protocol Device Template is no longer installed.');

    $base = db_fetch_row_prepared('SELECT * FROM host_template WHERE id=?', [$current ?: $selected]);
    if (!$base) throw new RuntimeException('The existing Cacti Device Template is unavailable.');

    $template = (int) $base['id'];
    $associations = [];
    $needsChanges = false;
    foreach ([
        'graphs' => ['host_template_graph', 'graph_template_id', 'graph_templates'],
        'queries' => ['host_template_snmp_query', 'snmp_query_id', 'snmp_query'],
    ] as $kind => [$association, $column, $catalog]) {
        $existing = array_map('intval', array_column(db_fetch_assoc_prepared(
            "SELECT $column FROM $association WHERE host_template_id=?",
            [$template],
        ), $column));
        $wanted = [];
        foreach ($selection[$kind] ?? [] as $hash) {
            $item = (int) db_fetch_cell_prepared("SELECT id FROM $catalog WHERE hash=?", [$hash]);
            if (!$item) throw new RuntimeException('A selected protocol graph or data query is no longer installed.');
            $wanted[] = $item;
        }
        $missing = array_diff($wanted, $existing);
        $needsChanges = $needsChanges || (bool) $missing;
        $associations[$association] = [$column, array_merge($existing, $missing)];
    }
    if ($needsChanges) {
        // The copy is device-owned so subsequent protocol provisioning can safely extend it.
        $ownedHash = md5('icct_nms:device-protocols:v1:' . $id);
        $owned = (int) db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?', [$ownedHash]);
        if ($owned !== $template ||
            (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM host WHERE host_template_id=? AND deleted=''", [$template]) !== 1) {
            $hash = $owned ? md5($ownedHash . ':' . $base['hash']) : $ownedHash;
            $template = (int) db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?', [$hash]);
            if (!$template) {
                $base['id'] = 0;
                $base['hash'] = $hash;
                $base['name'] = mb_substr($base['name'], 0, 100) . ' + protocol graphs (Device ' . $id . ')';
                $template = (int) sql_save($base, 'host_template');
                if (!$template) throw new RuntimeException('Could not create the combined Cacti Device Template.');
            }
        }
        foreach ($associations as $association => [$column, $ids]) {
            foreach ($ids as $item) {
                icct_backend_category_execute("INSERT IGNORE INTO $association(host_template_id,$column) VALUES(?,?)", [$template, $item]);
            }
        }
    }
    if ($current !== $template) {
        // The individual provisioners attach the selected graphs/queries. Do not run
        // Cacti's full template replacement, which can remove unrelated host associations.
        icct_backend_category_execute('UPDATE host SET host_template_id=? WHERE id=?', [$template, $id]);
    }
}
