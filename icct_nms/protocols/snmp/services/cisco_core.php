<?php
require_once __DIR__.'/ups_core.php';
require_once dirname(__DIR__,3).'/graphs/services/indexed_graph_removal.php';
/** Direct native references from the two Cisco SNMP Core exports. */
function icct_cisco_core_templates(): array
{
    static $templates;
    return $templates ??= json_decode(file_get_contents(__DIR__.'/cisco_core.json'), true, 16, JSON_THROW_ON_ERROR);
}

// CISCO-ENVMON-MIB uses independent indexes for each table. Fan is state, not RPM.
function icct_cisco_sensors(): array
{
    return [
        'Temperature' => [3, ['temperature'=>[3,'Temperature','°C'], 'temp_state'=>[6,'Temperature Status','State']]],
        'Voltage' => [2, ['voltage'=>[3,'Voltage','mV'], 'volt_state'=>[7,'Voltage Status','State']]],
        'Fan' => [4, ['fan_state'=>[3,'Fan Status','State']]],
        'Power Supply' => [5, ['power_state'=>[3,'Power Supply Status','State']]],
    ];
}

function icct_cisco_hash(string $key): string
{
    return md5('icct_nms:cisco-envmon:v1:'.$key);
}

function icct_cisco_sensor_xml(string $name, int $table, array $fields): string
{
    $base = '.1.3.6.1.4.1.9.9.13.1.'.$table.'.1';
    // The index column can be inaccessible. Extract the suffix from the description OID.
    $pattern = 'OID/REGEXP:^\\.?'.preg_quote(substr($base,1),'/').'\\.[0-9]+\\.([0-9]+)$';
    $xml = "<query><name>Cisco - $name Sensors</name><description>CISCO-ENVMON-MIB</description>
        <oid_index>$base.2</oid_index><oid_index_parse>$pattern</oid_index_parse>
        <index_order>oidIndex</index_order><index_order_type>numeric</index_order_type>
        <index_title_format>|query_sensorName|</index_title_format><fields>
        <oidIndex><name>Index</name><method>walk</method><source>$pattern</source><direction>input</direction><oid>$base.2</oid></oidIndex>
        <sensorName><name>Sensor</name><method>walk</method><source>value</source><direction>input</direction><oid>$base.2</oid></sensorName>";
    foreach ($fields as $field=>[$column,$label,$unit]) {
        $xml .= "<$field><name>$label ($unit)</name><method>walk</method><source>value</source><direction>input-output</direction><oid>$base.$column</oid></$field>";
    }
    return $xml.'</fields></query>';
}

/** Run after native template association or successful Cacti re-indexing, including automation. */
function icct_snmp_core_associated(array $data): void
{
    global $config;
    static $active = [];
    $id = (int)($data['host_id'] ?? 0);
    $qid = (int)($data['snmp_query_id'] ?? 0);
    $gid = (int)($data['graph_template_id'] ?? 0);
    if (!$id || (!$qid && !$gid) || isset($active[$id])) return;
    $lock = 'icct_query_graphs_'.$id;
    try {
        $host = db_fetch_row_prepared("SELECT t.hash,h.snmp_version FROM host h JOIN host_template t ON t.id=h.host_template_id
            WHERE h.id=? AND h.deleted='' AND h.disabled=''",[$id]);
        $ups = ($host['hash'] ?? '') === icct_ups_hash('host');
        $template = $ups ? ['graph_templates'=>array_map(static fn($field)=>icct_ups_hash('graph:'.$field), array_keys(icct_ups_scalars()))]
            : icct_cisco_core_templates()[$host['hash'] ?? ''] ?? null;
        $hashFor = $ups ? 'icct_ups_hash' : 'icct_cisco_hash';
        if (!$template) return;
        require_once __DIR__.'/../../shared/services/backend/protocol_state.php';
        $snmp = (int)$host['snmp_version'] > 0 && icct_backend_protocol_enabled($id,'snmp');
        $jobs = [];
        if ($qid) {
            if (!$snmp) return;
            $hash = db_fetch_cell_prepared('SELECT hash FROM snmp_query WHERE id=?',[$qid]);
            foreach (($ups ? icct_ups_lines() : icct_cisco_sensors()) as $name=>[$table,$fields]) {
                if ($hash !== $hashFor('query:'.$name)) continue;
                $rows = db_fetch_assoc_prepared("SELECT DISTINCT c.snmp_index,c.field_name,g.id,g.graph_template_id,t.hash
                    FROM host_snmp_cache c JOIN host_snmp_query h ON h.host_id=c.host_id AND h.snmp_query_id=c.snmp_query_id
                    JOIN snmp_query_graph g ON g.snmp_query_id=c.snmp_query_id
                    JOIN snmp_query_graph_rrd r ON r.snmp_query_graph_id=g.id AND r.snmp_field_name=c.field_name
                    JOIN graph_templates t ON t.id=g.graph_template_id
                    WHERE c.host_id=? AND c.snmp_query_id=? AND c.present=1 AND c.field_value<>''",[$id,$qid]);
                foreach ($rows as $row) {
                    $field = $row['field_name'];
                    if (!isset($fields[$field]) || $row['hash'] !== $hashFor('graph:'.$field) ||
                        !ctype_digit((string)$row['snmp_index'])) continue;
                    $jobs[] = [(int)$row['graph_template_id'],['snmp_query_id'=>$qid,'snmp_query_graph_id'=>(int)$row['id'],
                        'snmp_index_on'=>'oidIndex','snmp_index'=>(string)$row['snmp_index']]];
                }
            }
        } else {
            $hash = db_fetch_cell_prepared('SELECT hash FROM graph_templates WHERE id=?',[$gid]);
            if (in_array($hash,$template['graph_templates'],true) && ($snmp || (!$ups && $hash === $template['graph_templates'][0]))) {
                $jobs[] = [$gid,null];
            }
        }
        if (!$jobs || !(int)db_fetch_cell_prepared('SELECT GET_LOCK(?,5)',[$lock])) return;
        $active[$id] = true;
        foreach (['api_automation','api_data_source','api_graph','template','poller','utility','data_query'] as $lib) {
            require_once $config['base_path'].'/lib/'.$lib.'.php';
        }
        foreach ($jobs as [$graph,$query]) {
            if (icct_nms_indexed_graph_is_suppressed($id, (int)$graph)) continue;
            if ($query && icct_nms_instance_is_suppressed($id,(int)$graph,$qid,
                (int)$query['snmp_query_graph_id'],(string)$query['snmp_index'])) continue;
            if (db_fetch_cell_prepared("SELECT id FROM graph_local WHERE host_id=? AND graph_template_id=?
                AND snmp_query_id=? AND (snmp_query_id=0 OR snmp_index=?) LIMIT 1",[$id,$graph,$qid,$query['snmp_index'] ?? ''])) continue;
            $values = [];
            $result = create_complete_graph_from_template($graph,$id,$query,$values);
            if (empty($result['local_graph_id'])) throw new RuntimeException('Failed to create graph template '.$graph);
            foreach ((array)($result['local_data_id'] ?? []) as $local) {
                if ((int)$local > 0) push_out_host($id,(int)$local);
            }
        }
    } catch (Throwable $e) {
        cacti_log('ICCT SNMP Core template on device '.$id.': '.$e->getMessage(),false,'ICCT NMS');
    } finally {
        if (isset($active[$id])) {
            unset($active[$id]);
            db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }
}
