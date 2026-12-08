<?php
require __DIR__.'/../services/netflow_automatic.php';
function checkPhysical($ok, $why) { if (!$ok) throw new RuntimeException($why); }
foreach ([['index'=>2,'type'=>6],['index'=>3,'connector'=>1]] as $p) checkPhysical(icct_nms_netflow_physical_port($p),'Reported physical connector excluded');
foreach ([['index'=>1,'type'=>24],['index'=>2,'type'=>135],['index'=>3,'type'=>131],['index'=>4,'type'=>6,'hardware'=>true],['index'=>5,'type'=>6,'placeholder'=>true],['index'=>6],['index'=>7,'type'=>6,'interface_kind'=>'Software']] as $p) checkPhysical(!icct_nms_netflow_physical_port($p),'Non-physical port included');
function db_fetch_assoc_prepared($q,$a) { return [['event_key'=>'port_2_'.substr(hash('sha256','eth0'),0,16),'severity'=>'Major']]; }
function db_fetch_row_prepared($q,$a) { return ['id'=>$a[0]]; }
function icct_backend_ports_view($host) {return ['ports'=>[['index'=>2,'name'=>'eth0','type'=>6,'status'=>'Down'],['index'=>1,'name'=>'lo','type'=>24]],'fresh'=>true];}
function icct_nms_port_monitoring($id,$view) {return $GLOBALS['monitor'];}
function icct_nms_port_faults($host) {return [['rule'=>'port:2','state'=>'Critical']];}
$GLOBALS['monitor']=['enabled'=>true,'ports'=>[2=>['name'=>'eth0','alarm'=>true]]];
$v=icct_nms_netflow_port_monitoring(2);checkPhysical(count($v)===1 && $v[2]['alarm']==='Critical' && $v[2]['status']==='Down','Shared port alarm or physical identity lost');
checkPhysical($v[2]['utilization_alarm']==='Major','Utilization event not linked to physical port');
$GLOBALS['monitor']['enabled']=false;
checkPhysical(icct_nms_netflow_port_monitoring(2)[2]['alarm']==='Not enabled','Disabled setting ignored');
$GLOBALS['monitor']['enabled']=true;$GLOBALS['monitor']['ports'][2]['name']='old';
checkPhysical(icct_nms_netflow_port_monitoring(2)[2]['alarm']==='Unknown','Reused interface received stale severity');
$GLOBALS['monitor']['ports']=[];
checkPhysical(icct_nms_netflow_port_monitoring(2)[2]['monitoring']==='Not configured','Missing rules fabricated');
echo "PASS: shared physical-port identity, alarm severity, disabled rules and changed identity.\n";
