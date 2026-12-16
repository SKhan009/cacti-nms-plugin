<?php
require_once __DIR__.'/cisco_core.php';
require_once __DIR__.'/../../../fcaps/services/query_graph_presets.php';

/** Raw RRD units. State codes and configurable network policy presets are distinct from device-reported limits. */
function icct_cisco_alarm_options(string $field): array
{
    if (in_array($field, ['temp_state','volt_state','fan_state','power_state'], true)) {
        return [
            ['Warning','equals',null,2,'Warning'],
            ['Critical','equals',null,3,'Critical'],
            ['Shutdown','equals',null,4,'Critical'],
            ['Not present','equals',null,5,'Information'],
            ['Not functioning','equals',null,6,'Major'],
        ];
    }
    return [
        'bgpPeerState'=>[['Peer not established','not_equals',null,6,'Major']],
        'cisco_hsrp_state'=>[['Initial','equals',null,1,'Major'],['Learning','equals',null,2,'Warning']],
        'admin_status'=>[['Down','equals',null,2,'Information'],['Testing','equals',null,3,'Information']],
    ][$field] ?? [];
}


/** Editable, disabled monitoring-policy defaults. These are not hardware limits.
 * CPU policy is the configured five-level LNMS severity ladder; packet/traffic
 * defaults retain the prior Core preset values in native RRD units.
 */
function icct_core_policy_options(string $family, string $field, string $units): array
{
    if ($family === 'ups') {
        return $field === 'charge_left' && $units === '%' ? [['Low','below',20,null,'Major']] : [];
    }
    $options = [
        '5min_cpu'=>['%',[
            ['High','above',null,50,'Information'],['High','above',null,65,'Warning'],
            ['High','above',null,75,'Minor'],['High','above',null,85,'Major'],
            ['High','above',null,95,'Critical'],
        ]],
        'polling_time'=>['seconds',[['Slow response','above',null,5,'Warning']]],
        'uptime'=>['centiseconds',[['Recent restart','below',30000,null,'Information']]],
        'bgpPeerInUpdates'=>['updates/s',[['High incoming rate','above',null,100,'Warning']]],
        'bgpPeerOutUpdates'=>['updates/s',[['High outgoing rate','above',null,100,'Warning']]],
        'traffic_in'=>['bytes/s',[['High inbound traffic','above',null,100000000,'Warning']]],
        'traffic_out'=>['bytes/s',[['High outbound traffic','above',null,100000000,'Warning']]],
        'unicast_in'=>['packets/s',[['High inbound rate','above',null,10000,'Warning']]],
        'unicast_out'=>['packets/s',[['High outbound rate','above',null,10000,'Warning']]],
        'nonunicast_in'=>['packets/s',[['High inbound rate','above',null,10000,'Warning']]],
        'nonunicast_out'=>['packets/s',[['High outbound rate','above',null,10000,'Warning']]],
    ];
    return isset($options[$field]) && $options[$field][0] === $units ? $options[$field][1] : [];
}

/** Preserve the blank factory preset identity for its replacement warning/default. */
function icct_core_policy_legacy_key(string $family, string $hash, string $field): string
{
    $condition = $family === 'ups' && $field === 'charge_left' ? 'below' : 'above';
    return hash('sha256','icct_nms:'.$family.':alarm:v1:'.$hash.':'.$field.':'.$condition.':');
}

function icct_cisco_alarm_rules(array $metrics): array
{
    return icct_core_alarm_rules($metrics, 'cisco');
}

function icct_core_alarm_rules(array $metrics, string $family): array
{
    $rules = [];
    foreach ($metrics as $metric) {
        $field = $metric['data_source_name'];
        $units = $metric['units'];
        $label = $metric['name'];
        $options = $metric['options'] ?? icct_cisco_alarm_options($field);
        $policy = !$options ? icct_core_policy_options($family,$field,$units) : [];
        if ($policy) $options = $policy;
        if (!$options && $family === 'cisco' && !in_array($field, [
            'temperature','voltage','5min_cpu','polling_time','uptime','bgpPeerInUpdates','bgpPeerOutUpdates',
            'traffic_in','traffic_out','unicast_in','unicast_out','nonunicast_in','nonunicast_out',
        ],true)) continue;
        if (!$options) {
            $condition = match ($field) {
                'runtime_left','charge_left' => 'below',
                'voltage','battery_voltage','battery_current','output_freq','bypass_freq','input_freq',
                'input_voltage','output_voltage','bypass_voltage' => 'outside',
                default => 'above',
            };
            $options = [['Threshold',$condition,null,null,'Warning']];
        }
        foreach ($options as [$event,$condition,$min,$max,$severity]) {
            $state = in_array($condition,['equals','not_equals'],true);
            $unset = $min === null && $max === null;
            $limit = $state || $unset ? '' : ' ('.($min ?? $max).($condition==='outside'?'–'.$max:'').' '.$units.')';
            $key = $policy && ($field !== '5min_cpu' || $severity === 'Warning')
                ? icct_core_policy_legacy_key($family,$metric['hash'],$field)
                : hash('sha256','icct_nms:'.$family.':alarm:v1:'.$metric['hash'].':'.$field.':'.$condition.':'.($max ?? $min));
            $rule = [
                'preset_key'=>$key,
                'source'=>'rrd','template_id'=>(int)$metric['graph_id'],'metric_id'=>(int)$metric['metric_id'],
                'parameter'=>$field,'name'=>$label.' — '.$event.$limit,'units'=>$units,'oid'=>'','scale'=>1,
                'condition'=>$condition,'minimum'=>$min,'maximum'=>$max,'severity'=>$severity,
                'description'=>$state ? "Check the reported $label state for each graphed index."
                    : ($unset ? "Enter the approved limit in $units before enabling this alarm."
                        : ($policy ? "Editable LNMS monitoring preset in $units. Review against the device and network operating policy before enabling."
                            : "Evaluate the reported $label in $units.")),
                'corrective_action'=>$field==='voltage' ? 'Check the limits for this rail in millivolts.'
                    : 'Review the affected Cacti graph and check the device for the reported condition.',
                'email_recipients'=>'','enabled'=>false,'email'=>false,'audio'=>false,
            ];
            if ($policy) $rule['policy_default'] = true;
            $rules[] = $rule;
        }
    }
    return $rules;
}

/** Resolve native IDs through the verified Core graph and query links on this installation. */
function icct_cisco_seed_alarms(array $graphIds, array $queryIds): void
{
    foreach ($queryIds as $query) {
        foreach (db_fetch_assoc_prepared('SELECT graph_template_id FROM snmp_query_graph WHERE snmp_query_id=?',[$query]) as $row) {
            $graphIds[] = (int)$row['graph_template_id'];
        }
    }
    $units = ['uptime'=>'centiseconds','polling_time'=>'seconds','5min_cpu'=>'%',
        'bgpPeerInUpdates'=>'updates/s','bgpPeerOutUpdates'=>'updates/s',
        'traffic_in'=>'bytes/s','traffic_out'=>'bytes/s','unicast_in'=>'packets/s','unicast_out'=>'packets/s',
        'nonunicast_in'=>'packets/s','nonunicast_out'=>'packets/s'];
    foreach (icct_cisco_sensors() as [$table,$fields]) {
        foreach ($fields as $field=>[$column,$label,$unit]) $units[$field]=$unit;
    }
    foreach (array_unique($graphIds) as $id) {
        // Reuse the installed interface error and status policies when their exact hashes match.
        if (icct_nms_seed_query_graph_presets($id)) continue;
        $key = 'graph_fault_presets_'.$id;
        if (db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_icct_nms_meta WHERE meta_key=?',[$key])) continue;
        $metrics = db_fetch_assoc_prepared('SELECT DISTINCT g.id AS graph_id,g.hash,g.name,r.id AS metric_id,r.data_source_name
            FROM graph_templates g JOIN graph_templates_item i ON i.graph_template_id=g.id AND i.local_graph_id=0
            JOIN data_template_rrd r ON r.id=i.task_item_id AND r.local_data_id=0 WHERE g.id=? ORDER BY r.id',[$id]);
        foreach ($metrics as $index=>$row) $metrics[$index]['units']=$units[$row['data_source_name']] ?? 'State';
        $rules = icct_cisco_alarm_rules($metrics);
        if ($rules) icct_mib_write('INSERT IGNORE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
            [$key,json_encode($rules,JSON_THROW_ON_ERROR)]);
    }
}
