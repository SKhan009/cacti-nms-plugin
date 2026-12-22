<?php
require __DIR__.'/../../protocols/snmp/services/backend/discovery_snmp.php';
require __DIR__.'/../../inventory/services/direct_device_readings.php';
function checkDirect($ok,$message) { if (!$ok) throw new RuntimeException($message); }
class DirectFixture {
    public function __construct(private array $rows) {}
    public function getErrno() { return 0; }
    public function getnext($requested) {
        $cursor=ltrim($requested[0],'.');
        foreach ($this->rows as $oid=>$value) {
            if (icct_backend_nd_oid_compare($oid,$cursor)>0) return ['.'.$oid=>(object)$value];
        }
        return ['.'.$cursor=>(object)['type'=>130,'value'=>'']];
    }
}
$defs=icct_nms_direct_standard_definitions();
$defs['1.3.6.1.4.1.424242.1.1']=['symbol'=>'EXAMPLE-MIB::fanSpeed','category'=>'Fan','units'=>'RPM'];
$fixture = [
    '1.3.6.1.2.1.1.5.0'=>['type'=>4,'value'=>'actual-host'],
    '1.3.6.1.2.1.2.2.1.8.12'=>['type'=>2,'value'=>'2'],
    '1.3.6.1.2.1.99.1.1.1.1.17'=>['type'=>2,'value'=>'8'],
    '1.3.6.1.2.1.99.1.1.1.4.17'=>['type'=>2,'value'=>'421'],
    '1.3.6.1.4.1.424242.1.1.3'=>['type'=>66,'value'=>'3300'],
    '1.3.6.1.4.1.424242.1.2.7'=>['type'=>70,'value'=>'18446744073709551615'],
];
$session=new DirectFixture($fixture);
$a=icct_nms_direct_walk_page($session,'all','',$defs,3,1);
$b=icct_nms_direct_walk_page($session,'all',$a['next'],$defs,10,1);
$rows=array_merge($a['rows'],$b['rows']);
checkDirect(!$a['complete'] && $b['complete'] && count($rows)===6,'Bounded continuation must preserve every fixture OID');
checkDirect(array_column($rows,'oid')===array_keys($fixture),'No duplicate or guessed OIDs');
checkDirect($rows[1]['index']==='12' && $rows[1]['enum_label']==='down','Interface index and actual enumeration');
checkDirect($rows[2]['enum_label']==='celsius' && $rows[3]['value']==='421','Actual sensor type and raw value');
checkDirect($rows[4]['category']==='Fan' && $rows[4]['value']==='3300','Vendor fan definition and actual raw reading');
checkDirect($rows[5]['name']==='' && $rows[5]['value']==='18446744073709551615','Unknown OID and exact 64-bit counter');
$c=icct_nms_direct_walk_page($session,'enterprise','',$defs,10,1);
checkDirect($c['complete'] && count($c['rows'])===2,'Enterprise scope');
$d=icct_nms_direct_walk_page($session,'sensors','',$defs,10,1);
checkDirect($d['complete'] && count($d['rows'])===2,'Hardware sensor scope');
try { icct_nms_direct_walk_page($session,'enterprise','1.3.6.1.2.1.1',$defs); throw new LogicException('accepted foreign cursor'); }
catch (InvalidArgumentException $expected) {}
echo "Direct SNMP fixture: standard, enterprise, sensor, pagination and exact readings passed\n";

// The actual bundled RFC1213/IP-MIB/IF-MIB metadata must resolve the screenshot OIDs offline.
[$bundled, $warnings] = icct_nms_direct_bundled_definitions();
checkDirect(count($bundled)>100, 'Bundled MIB catalog must be loaded, not just the small built-in list: '.implode('; ', $warnings));
foreach ($bundled as $object) icct_nms_direct_merge_definition($defs,$object);
$cases = [
    ['1.3.6.1.2.1.3.1.1.1.1.127.0.0.1',2,'1','atIfIndex','Index'],
    ['1.3.6.1.2.1.3.1.1.2.1.127.0.0.1',4,'a','atPhysAddress','Not applicable'],
    ['1.3.6.1.2.1.3.1.1.3.1.127.0.0.1',64,'127.0.0.1','atNetAddress','Not applicable'],
    ['1.3.6.1.2.1.4.1.0',2,'1','ipForwarding','Enumeration'],
    ['1.3.6.1.2.1.4.2.0',2,'1','ipDefaultTTL','hops'],
    ['1.3.6.1.2.1.2.2.1.19.1',65,'1','ifOutDiscards','packets'],
    ['1.3.6.1.2.1.2.2.1.20.1',65,'1','ifOutErrors','packets'],
    ['1.3.6.1.2.1.2.2.1.21.1',66,'1','ifOutQLen','packets'],
];
foreach ($cases as [$oid,$type,$value,$name,$unit]) {
    $row=icct_nms_direct_row($oid,['type'=>$type,'value'=>$value],$defs,1);
    checkDirect($row['name']===$name && $row['units']===$unit && $row['value']===$value,
        'Live definition mismatch: '.json_encode($row));
    checkDirect($row['index']!=='' && $row['mib']!=='','Resolved MIB and exact index are required.');
}
$unknown=icct_nms_direct_row('1.3.6.1.4.1.424242.99.1',['type'=>65,'value'=>'1'],$defs,1);
checkDirect($unknown['priority']==='mib' && $unknown['units']==='Not declared' && $unknown['value']==='1','Unknown metadata must not fabricate readings or units.');
$fan=icct_nms_direct_row('1.3.6.1.4.1.9.9.91.1.1.1.1.4.17',['type'=>2,'value'=>'3300'],$defs,1);
checkDirect($fan['name']==='entSensorValue' && $fan['priority']==='high','Bundled Cisco sensor metadata must resolve actual OID: '.json_encode($fan));
echo "Bundled standard/Cisco names, exact indices, units, priority, and unknown metadata passed\n";
