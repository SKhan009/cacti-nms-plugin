<?php
/** RFC 1628 UPS-MIB. RRD values and alarm limits use the native wire units. */
function icct_ups_hash(string $key): string
{
    return md5('icct_nms:ups-mib:v1:'.$key);
}

// Suffix relative to upsObjects, label, unit, example alarm conditions.
function icct_ups_scalars(): array
{
    return [
        'battery_status'=>['2.1.0','Battery Status','State',[
            ['Unknown','equals',null,1,'Warning'],['Low','equals',null,3,'Major'],['Depleted','equals',null,4,'Critical']]],
        'on_battery'=>['2.2.0','Time on Battery','seconds',[['On battery','above',null,0,'Warning']]],
        'runtime_left'=>['2.3.0','Estimated Runtime','minutes',[['Low','below',10,null,'Major']]],
        'charge_left'=>['2.4.0','Battery Charge','%',[['Low','below',20,null,'Major']]],
        'battery_voltage'=>['2.5.0','Battery Voltage','0.1 V DC',[['Low','below',110,null,'Major']]],
        'battery_current'=>['2.6.0','Battery Current','0.1 A DC',[['Outside range','outside',-100,100,'Warning']]],
        'battery_temp'=>['2.7.0','Battery Temperature','°C',[['High','above',null,40,'Major']]],
        'line_bads'=>['3.1.0','Input Line Fault Rate','events/s',[['Line fault','above',null,0,'Warning']]],
        'output_source'=>['4.1.0','Output Source','State',[
            ['No output','equals',null,2,'Critical'],['Bypass','equals',null,4,'Major'],['Battery','equals',null,5,'Warning'],
            ['Booster','equals',null,6,'Information'],['Reducer','equals',null,7,'Information']]],
        'output_freq'=>['4.2.0','Output Frequency','0.1 Hz',[['Outside range','outside',490,510,'Warning']]],
        'bypass_freq'=>['5.1.0','Bypass Frequency','0.1 Hz',[['Outside range','outside',490,510,'Warning']]],
        'alarms_present'=>['6.1.0','Active Alarms','alarms',[['Active','above',null,0,'Major']]],
        'test_result'=>['7.3.0','Self Test Result','State',[
            ['Warning','equals',null,2,'Warning'],['Failed','equals',null,3,'Major'],['Aborted','equals',null,4,'Warning']]],
    ];
}

function icct_ups_lines(): array
{
    $lines = [];
    foreach (['Input'=>'3.3','Output'=>'4.4','Bypass'=>'5.3'] as $name=>$table) {
        $key = strtolower($name);
        $column = 2;
        $fields = [];
        if ($name === 'Input') {
            $fields['input_freq'] = [$column++,'Input Frequency','0.1 Hz',[['Outside range','outside',490,510,'Warning']]];
        }
        $fields[$key.'_voltage'] = [$column++,$name.' Voltage','V RMS',[['Outside range','outside',207,253,'Major']]];
        $fields[$key.'_current'] = [$column++,$name.' Current','0.1 A RMS',[['High','above',null,100,'Warning']]];
        $fields[$key.'_power'] = [$column++,$name.' Power','W',[['High','above',null,1800,'Warning']]];
        if ($name === 'Output') {
            $fields['output_load'] = [$column,'Output Load','%',[['High','above',null,80,'Warning'],['Overload','above',null,100,'Critical']]];
        }
        $lines[$name] = [$table,$fields];
    }
    return $lines;
}

function icct_ups_line_xml(string $name, string $table, array $fields): string
{
    $base = '.1.3.6.1.2.1.33.1.'.$table.'.1';
    // Line indexes are not accessible. Extract the suffix of each measured voltage OID.
    $voltage = $base.'.'.$fields[strtolower($name).'_voltage'][0];
    $pattern = 'OID/REGEXP:^\\.?'.preg_quote(substr($base,1),'/').'\\.[0-9]+\\.([0-9]+)$';
    $xml = "<query><name>UPS - $name Lines</name><description>RFC 1628 UPS-MIB</description>
        <oid_index>$voltage</oid_index><oid_index_parse>$pattern</oid_index_parse><index_order>oidIndex</index_order><index_order_type>numeric</index_order_type>
        <index_title_format>|query_oidIndex|</index_title_format><fields>
        <oidIndex><name>Line</name><method>walk</method><source>$pattern</source><direction>input</direction><oid>$voltage</oid></oidIndex>";
    foreach ($fields as $field=>[$column,$label,$unit]) {
        $xml .= "<$field><name>$label ($unit)</name><method>walk</method><source>value</source><direction>input-output</direction><oid>$base.$column</oid></$field>";
    }
    return $xml.'</fields></query>';
}
