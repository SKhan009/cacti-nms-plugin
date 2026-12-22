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
        return ['.'.$cursor.'.1'=>(object)['type'=>130,'value'=>'']];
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
