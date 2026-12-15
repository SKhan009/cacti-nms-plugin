<?php
require_once __DIR__.'/../../protocols/snmp/services/cisco_core.php';

$templates = array_column(icct_cisco_core_templates(), null, 'class');
if (count($templates['router']['graph_templates']) !== 3 ||
    $templates['router']['graph_templates'] !== $templates['switch']['graph_templates'] ||
    count($templates['router']['data_queries']) !== 3 ||
    $templates['switch']['data_queries'] !== [$templates['router']['data_queries'][0]]) {
    throw new RuntimeException('Cisco SNMP Core export associations changed');
}

$expected = [
    'temperature'=>'3.1.3', 'temp_state'=>'3.1.6', 'voltage'=>'2.1.3',
    'volt_state'=>'2.1.7', 'fan_state'=>'4.1.3', 'power_state'=>'5.1.3',
];
foreach (icct_cisco_sensors() as $name=>[$table,$fields]) {
    $query = simplexml_load_string(icct_cisco_sensor_xml($name,$table,$fields));
    $pattern = '/'.str_replace('OID/REGEXP:', '', (string)$query->oid_index_parse).'/';
    foreach ($fields as $field=>$spec) {
        $node = $query->fields->$field;
        if ((string)$node->oid !== '.1.3.6.1.4.1.9.9.13.1.'.$expected[$field] ||
            (string)$node->direction !== 'input-output') {
            throw new RuntimeException("Incorrect binding for $field");
        }
        foreach ([$query->oid_index,$node->oid] as $oid) {
            foreach ([(string)$oid,ltrim((string)$oid,'.')] as $prefix) {
                if (!preg_match($pattern,$prefix.'.103',$m) || $m[1] !== '103') {
                    throw new RuntimeException("Cannot resolve $field sensor index");
                }
            }
        }
        unset($expected[$field]);
    }
}
if ($expected) throw new RuntimeException('Missing Cisco sensor definitions');
echo "Cisco query bindings OK\n";

require_once __DIR__.'/../../protocols/snmp/services/cisco_alarm_presets.php';
$bindings = [];
foreach (icct_cisco_sensors() as [$table,$fields]) {
    foreach ($fields as $field=>[$column,$label,$unit]) {
        $bindings[] = ['data_source_name'=>$field,'units'=>$unit,'name'=>$label,
            'hash'=>icct_cisco_hash('graph:'.$field),'graph_id'=>100+count($bindings),'metric_id'=>200+count($bindings)];
    }
}
$rules = icct_cisco_alarm_rules($bindings);
if (count($rules)!==24 || count(array_unique(array_column($rules,'preset_key')))!==24) {
    throw new RuntimeException('Expected distinct environmental alarms');
}
foreach ($rules as $rule) {
    if ($rule['enabled'] || $rule['email'] || $rule['audio'] || $rule['source']!=='rrd' ||
        $rule['metric_id']!==100+$rule['template_id']) throw new RuntimeException('Unexpected preset defaults');
}
foreach ($bindings as &$binding) {
    $binding['graph_id']+=10;
    $binding['metric_id']+=10;
}
unset($binding);
if (array_column($rules,'preset_key')!==array_column(icct_cisco_alarm_rules($bindings),'preset_key')) {
    throw new RuntimeException('Changing local IDs changed preset identity');
}
echo "Cisco sensor alarm defaults OK\n";
