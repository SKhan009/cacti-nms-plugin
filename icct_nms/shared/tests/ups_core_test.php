<?php
require_once __DIR__.'/../../installation/services/ups_core.php';
function upsCheck($ok, $detail) {
    if (!$ok) throw new RuntimeException($detail);
}
$metrics = icct_ups_scalars();
upsCheck(count($metrics)===13 && $metrics['alarms_present'][0]==='6.1.0','UPS scalars');
foreach (icct_ups_lines() as $name=>[$table,$fields]) {
    $xml = simplexml_load_string(icct_ups_line_xml($name,$table,$fields));
    $prefix = '.1.3.6.1.2.1.33.1.'.['Input'=>'3.3.1.3','Output'=>'4.4.1.2','Bypass'=>'5.3.1.2'][$name];
    upsCheck((string)$xml->oid_index===$prefix,'Voltage index '.$name);
    $pattern = '/'.str_replace('OID/REGEXP:', '', (string)$xml->oid_index_parse).'/';
    foreach ($fields as $key=>[$column]) {
        $node=$xml->fields->$key;
        upsCheck((string)$node->direction==='input-output' && (string)$node->oid===".1.3.6.1.2.1.33.1.$table.1.$column",$key);
        foreach ([$node->oid,ltrim((string)$node->oid,'.')] as $oid) {
            upsCheck(preg_match($pattern,$oid.'.3',$m) && $m[1]==='3','Phase '.$key);
        }
    }
    $metrics += $fields;
}
upsCheck(count($metrics)===24 && $metrics['output_load'][0]===5,'UPS metrics');
$keys=[];
foreach ($metrics as $field=>[$suffix,$name,$units,$options]) {
    upsCheck(strlen($field)<=19,$field);
    $rules = icct_core_alarm_rules([['name'=>$name,'hash'=>icct_ups_hash('graph:'.$field),'graph_id'=>17,'metric_id'=>34,
        'data_source_name'=>$field,'units'=>$units,'options'=>$options]],'ups');
    upsCheck(count($rules)>0,$field);
    foreach ($rules as $rule) {
        upsCheck(!$rule['enabled'] && $rule['source']==='rrd' && $rule['metric_id']===34 && $rule['template_id']===17,$name);
        upsCheck(!isset($keys[$rule['preset_key']]),'Repeated rule '.$name);
        $keys[$rule['preset_key']]=true;
    }
}
echo count($keys)." distinct UPS alarm presets verified.\n";
