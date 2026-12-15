<?php
require_once dirname(__DIR__,2).'/protocols/snmp/services/cisco_alarm_presets.php';

/** Main poller only. Use local Cacti IDs and preserve edited presets on upgrades. */
function icct_install_ups_core(): int
{
    global $config;
    if ((int)($config['poller_id'] ?? 1) > 1) return 0;
    require_once $config['base_path'].'/include/global_form.php';
    require_once $config['base_path'].'/lib/data_query.php';
    require_once dirname(__DIR__,2).'/protocols/snmp/mibs/services/mib_repository_service.php';
    $profile = db_fetch_row("SELECT id,step,heartbeat FROM data_source_profiles WHERE `default`='on' LIMIT 1");
    $input = (int)db_fetch_cell('SELECT id FROM data_input WHERE type_id=3 ORDER BY id LIMIT 1');
    if (!$profile || !$input) throw new RuntimeException('UPS requires a default Cacti profile and indexed SNMP input.');
    if (!db_fetch_cell("SELECT GET_LOCK('icct_ups_core',10)")) throw new RuntimeException('UPS installation busy.');
    try {
        if (!db_execute('START TRANSACTION')) throw new RuntimeException('Cannot start UPS installation.');
        $hash = icct_ups_hash('host');
        $host = (int)db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?',[$hash]);
        if (!$host) {
            $name = 'UPS - SNMP Core';
            if (db_fetch_cell_prepared('SELECT id FROM host_template WHERE name=?',[$name])) {
                throw new RuntimeException('Existing unrelated template named '.$name);
            }
            $host = (int)sql_save(['id'=>0,'hash'=>$hash,'name'=>$name,'class'=>'ups'],'host_template');
            if (!$host) throw new RuntimeException('Cannot register UPS template.');
        }
        foreach (icct_ups_scalars() as $field=>$spec) {
            $graph = icct_ups_install_graph($profile,$field,$spec,0);
            icct_mib_write('INSERT IGNORE INTO host_template_graph(host_template_id,graph_template_id) VALUES(?,?)',[$host,$graph]);
        }
        foreach (icct_ups_lines() as $name=>[$table,$fields]) {
            $xml = icct_ups_line_xml($name,$table,$fields);
            $hash = icct_ups_hash('query:'.$name);
            $path = '<path_cacti>/resource/snmp_queries/icct_nms/'.hash('sha256',$xml).'.xml';
            icct_mib_write('UPDATE snmp_query SET xml_path=? WHERE hash=?',[$path,$hash]);
            $label = 'UPS - '.$name.' Lines';
            $query = icct_mib_native_query(['symbol'=>$label,'base_oid'=>'1.3.6.1.2.1.33.1.'.$table],$input,$xml);
            icct_mib_write('UPDATE snmp_query SET hash=?,name=? WHERE id=?',[$hash,$label,$query]);
            foreach ($fields as $field=>$spec) icct_ups_install_graph($profile,$field,$spec,$query);
            icct_mib_write('INSERT IGNORE INTO host_template_snmp_query(host_template_id,snmp_query_id) VALUES(?,?)',[$host,$query]);
        }
        if (!db_execute('COMMIT')) throw new RuntimeException('Could not commit UPS templates.');
        return $host;
    } catch (Throwable $e) {
        db_execute('ROLLBACK');
        throw $e;
    } finally {
        db_fetch_cell("SELECT RELEASE_LOCK('icct_ups_core')");
    }
}

function icct_ups_install_graph(array $profile, string $field, array $spec, int $query): int
{
    [$suffix,$label,$unit,$options] = $spec;
    $hash = icct_ups_hash('graph:'.$field);
    $title = 'UPS - '.$label;
    $graph = (int)db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?',[$hash]);
    if (!$graph) {
        $record = ['label'=>$title,'data_name'=>$title,'graph_name'=>$title,'units'=>$unit,
            'resolved_method'=>$query?'indexed':'get','oid'=>'.1.3.6.1.2.1.33.1.'.$suffix,
            'ds_type'=>$field==='line_bads'?2:1,'min'=>'U','max'=>'U',
            'profile_id'=>$profile['id'],'polling_interval'=>$profile['step'],'heartbeat'=>$profile['heartbeat'],
            'graph_type'=>4,'cf'=>1,'color'=>'0F62FE','legend'=>$label,'statistics'=>true,
            'threshold_low'=>'','threshold_high'=>''];
        $pair = icct_mib_native_metric($record,['data'=>true,'graph'=>true,'preserve_query'=>true],['snmp_query_id'=>$query]);
        $graph = (int)$pair['graph_template_id'];
        $data = $pair['data_template_id'];
        icct_mib_write('UPDATE graph_templates SET hash=? WHERE id=?',[$hash,$graph]);
        icct_mib_write('UPDATE data_template_rrd SET data_source_name=? WHERE data_template_id=? AND local_data_id=0',[$field,$data]);
        if ($query) {
            $type = $pair['snmp_query_graph_id'];
            icct_mib_write('UPDATE snmp_query_graph_rrd SET snmp_field_name=? WHERE snmp_query_graph_id=?',[$field,$type]);
            $pattern = '|host_description| - '.$title.' - Line |query_oidIndex|';
            icct_mib_write("INSERT INTO snmp_query_graph_sv(hash,snmp_query_graph_id,sequence,field_name,text) VALUES(?,?,1,'title',?)",
                [icct_ups_hash('title:'.$field),$type,$pattern]);
            icct_mib_write("INSERT INTO snmp_query_graph_rrd_sv(hash,snmp_query_graph_id,data_template_id,sequence,field_name,text) VALUES(?,?,?,1,'name',?)",
                [icct_ups_hash('name:'.$field),$type,$data,$pattern]);
        }
    }
    $metric = db_fetch_cell_prepared('SELECT r.id FROM graph_templates_item i
        JOIN data_template_rrd r ON r.id=i.task_item_id AND r.local_data_id=0
        WHERE i.local_graph_id=0 AND i.graph_template_id=? AND r.data_source_name=? LIMIT 1',[$graph,$field]);
    if (!$metric || ($query && !db_fetch_cell_prepared('SELECT g.id FROM snmp_query_graph g
        JOIN snmp_query_graph_rrd r ON r.snmp_query_graph_id=g.id WHERE g.snmp_query_id=?
        AND g.graph_template_id=? AND r.snmp_field_name=? AND r.data_template_rrd_id=?',[$query,$graph,$field,$metric]))) {
        throw new RuntimeException('Missing UPS graph binding for '.$field);
    }
    $rules = icct_core_alarm_rules([['name'=>$title,'hash'=>$hash,'graph_id'=>$graph,'metric_id'=>$metric,
        'data_source_name'=>$field,'units'=>$unit,'options'=>$options]],'ups');
    icct_mib_write('INSERT IGNORE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        ['graph_fault_presets_'.$graph,json_encode($rules,JSON_THROW_ON_ERROR)]);
    return $graph;
}
