<?php
/** Additive installation. Never import over Cacti's shared interface, CPU or routing definitions. */
function icct_install_cisco_core(bool $optional = true): void
{
    global $config;
    if ((int)($config['poller_id'] ?? 1) > 1) return;
    require_once $config['base_path'].'/include/global_form.php';
    require_once $config['base_path'].'/lib/data_query.php';
    require_once dirname(__DIR__,2).'/protocols/snmp/services/cisco_alarm_presets.php';
    require_once dirname(__DIR__,2).'/protocols/snmp/mibs/services/mib_repository_service.php';
    $templates = icct_cisco_core_templates();
    $refs = [];
    foreach ($templates as $template) {
        foreach (['graph_templates'=>'graph_templates','data_queries'=>'snmp_query'] as $list=>$table) {
            foreach ($template[$list] as $hash) {
                $id = db_fetch_cell_prepared("SELECT id FROM $table WHERE hash=?",[$hash]);
                if (!$id && $table === 'snmp_query' && $hash === 'd75e406fdeca4fcef45b8be3a9a63cbc') {
                    $matches = db_fetch_assoc_prepared(
                        'SELECT q.id FROM snmp_query q JOIN data_input di ON di.id=q.data_input_id WHERE q.name=? AND di.type_id=3',
                        ['SNMP - Interface Statistics']
                    );
                    if (count($matches) === 1) $id = $matches[0]['id'];
                }
                if (!$id) {
                    // Older or customized Cacti databases may omit stock definitions.
                    // Install the independent ENVMON queries and link the native definitions that exist.
                    $message = "Cisco SNMP Core: missing native Cacti $table dependency $hash; skipped this association.";
                    if (!$optional) throw new RuntimeException($message);
                    if (PHP_SAPI === 'cli') fwrite(STDERR, $message.PHP_EOL);
                    else cacti_log($message, false, 'ICCT NMS');
                    continue;
                }
                $refs[$hash] = (int)$id;
            }
        }
    }
    $profile = db_fetch_row("SELECT id,step,heartbeat FROM data_source_profiles WHERE `default`='on' LIMIT 1");
    $input = (int)db_fetch_cell('SELECT id FROM data_input WHERE type_id=3 ORDER BY id LIMIT 1');
    if (!$profile || !$input) throw new RuntimeException('Default data source profile and indexed SNMP input required.');
    if (!db_fetch_cell("SELECT GET_LOCK('icct_cisco_core',10)")) throw new RuntimeException('Cisco installation busy.');
    try {
        if (!db_execute('START TRANSACTION')) throw new RuntimeException('Cannot start installation.');
        $queries = [];
        foreach (icct_cisco_sensors() as $name=>[$table,$fields]) {
            $xml = icct_cisco_sensor_xml($name,$table,$fields);
            $queryHash = icct_cisco_hash('query:'.$name);
            // Keep native query IDs and graph bindings when the generated XML changes.
            $path = '<path_cacti>/resource/snmp_queries/icct_nms/'.hash('sha256',$xml).'.xml';
            icct_mib_write('UPDATE snmp_query SET xml_path=? WHERE hash=?',[$path,$queryHash]);
            $query = icct_mib_native_query(['symbol'=>'Cisco - '.$name.' Sensors','base_oid'=>'1.3.6.1.4.1.9.9.13.1.'.$table],$input,$xml);
            $queries[] = $query;
            icct_mib_write('UPDATE snmp_query SET hash=?,name=? WHERE id=?',[$queryHash,'Cisco - '.$name.' Sensors',$query]);
            foreach ($fields as $field=>[$column,$label,$unit]) {
                $hash = icct_cisco_hash('graph:'.$field);
                $title = 'Cisco - '.$label;
                $graph = db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?',[$hash]);
                if (!$graph) {
                    $record = ['label'=>$label,'data_name'=>$title,'graph_name'=>$title,'units'=>$unit,
                        'resolved_method'=>'indexed','ds_type'=>1,'min'=>$unit==='State'?'1':'U','max'=>$unit==='State'?'6':'U',
                        'profile_id'=>$profile['id'],'polling_interval'=>$profile['step'],'heartbeat'=>$profile['heartbeat'],
                        'graph_type'=>4,'cf'=>1,'color'=>'0F62FE','legend'=>$label,'statistics'=>true,
                        'threshold_low'=>'','threshold_high'=>''];
                    $pair = icct_mib_native_metric($record,['data'=>true,'graph'=>true,'preserve_query'=>true],['snmp_query_id'=>$query]);
                    $graph = $pair['graph_template_id'];
                    $type = $pair['snmp_query_graph_id'];
                    $data = $pair['data_template_id'];
                    icct_mib_write('UPDATE graph_templates SET hash=? WHERE id=?',[$hash,$graph]);
                    icct_mib_write('UPDATE snmp_query_graph_rrd SET snmp_field_name=? WHERE snmp_query_graph_id=?',[$field,$type]);
                    icct_mib_write('UPDATE data_template_rrd SET data_source_name=? WHERE data_template_id=? AND local_data_id=0',[$field,$data]);
                    $pattern = '|host_description| - '.$label.' - |query_sensorName| [|query_oidIndex|]';
                    icct_mib_write("INSERT INTO snmp_query_graph_sv(hash,snmp_query_graph_id,sequence,field_name,text) VALUES(?,?,1,'title',?)",
                        [icct_cisco_hash('title:'.$field),$type,$pattern]);
                    icct_mib_write("INSERT INTO snmp_query_graph_rrd_sv(hash,snmp_query_graph_id,data_template_id,sequence,field_name,text) VALUES(?,?,?,1,'name',?)",
                        [icct_cisco_hash('name:'.$field),$type,$data,$pattern]);
                }
                if (!db_fetch_cell_prepared('SELECT g.id FROM snmp_query_graph g JOIN snmp_query_graph_rrd r ON r.snmp_query_graph_id=g.id
                    JOIN data_template_rrd d ON d.id=r.data_template_rrd_id WHERE g.snmp_query_id=? AND g.graph_template_id=? AND r.snmp_field_name=? AND d.data_source_name=?',
                    [$query,$graph,$field,$field])) throw new RuntimeException('Incomplete sensor binding for '.$field);
            }
        }
        foreach ($templates as $hash=>$template) {
            $id = (int)db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?',[$hash]);
            if (!$id) {
                if (db_fetch_cell_prepared('SELECT id FROM host_template WHERE name=?',[$template['name']])) throw new RuntimeException('Conflicting template name: '.$template['name']);
                $id = (int)sql_save(['id'=>0,'hash'=>$hash,'class'=>$template['class'],'name'=>$template['name']],'host_template');
                if (!$id) throw new RuntimeException('Cannot register '.$template['name']);
            }
            foreach ($template['graph_templates'] as $ref) {
                if (!isset($refs[$ref])) continue;
                icct_mib_write('INSERT IGNORE INTO host_template_graph(host_template_id,graph_template_id) VALUES(?,?)',[$id,$refs[$ref]]);
            }
            $ids = array_merge(array_values(array_intersect_key($refs, array_flip($template['data_queries']))),$queries);
            foreach ($ids as $qid) {
                icct_mib_write('INSERT IGNORE INTO host_template_snmp_query(host_template_id,snmp_query_id) VALUES(?,?)',[$id,$qid]);
            }
            icct_cisco_seed_alarms(array_values(array_intersect_key($refs, array_flip($template['graph_templates']))),$ids);
            if (PHP_SAPI === 'cli') echo $template['name'].' #'.$id.' linked to '.count($ids)." queries.\n";
        }
        if (!db_execute('COMMIT')) throw new RuntimeException('Could not commit Cisco templates.');
    } catch (Throwable $e) {
        db_execute('ROLLBACK');
        throw $e;
    } finally {
        db_fetch_cell("SELECT RELEASE_LOCK('icct_cisco_core')");
    }
}
