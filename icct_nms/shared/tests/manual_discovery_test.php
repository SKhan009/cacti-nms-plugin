<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../../inventory/discovery/services/manual_discovery.php';
require __DIR__ . '/../services/permissions.php';
function checkManual($condition, $why) { if (!$condition) throw new RuntimeException($why); }
foreach (['192.0.2.10/24','192.0.2.1-192.0.2.4','192.0.2.1,192.0.2.2','example.org','', ['192.0.2.1']] as $invalid) {
    try { icct_nms_manual_input(['address'=>$invalid]); throw new RuntimeException('Invalid target accepted'); }
    catch (InvalidArgumentException $e) {}
}
$v = icct_nms_manual_input(['address'=>' 192.0.2.10 ', 'poller_id'=>'2','snmp_id'=>'5','discovery_mode'=>'snmp','network_id'=>7]);
checkManual($v['ranges']==='192.0.2.10' && $v['manual_single'] && $v['poller_id']==='2' && !isset($v['network_id']), 'Exactly one IP; no native network mutation');
checkManual($v['methods']===['snmp','cdp','lldp','arp','fdb','routes'], 'Reuse all discovery methods');
checkManual(icct_nms_manual_input(['address'=>'2001:0db8::1','discovery_mode'=>'ssh','ssh_port'=>'2201'])['methods']===['ssh'], 'IPv6, optional credentials');
checkManual(icct_nms_manual_input(['address'=>'2001:0db8::1','discovery_mode'=>'ssh','ssh_port'=>'2201'])['ranges']==='2001:db8::1', 'Canonical IPv6');
checkManual(icct_nms_request_section('topology_configuration.php',['tab'=>'manual-discovery'])==='discovered', 'Existing discovery view realm');
checkManual(icct_nms_operation_section('topology_configuration.php','POST',['tab'=>'manual-discovery'],['action'=>'manual_scan'])==='discovered', 'Existing discovery edit realm');
checkManual(icct_nms_manual_outcome(['state'=>'queued'],['state'=>'pending'])[0]==='In progress', 'Queued is not negative');
checkManual(icct_nms_manual_outcome(['state'=>'partial'],['state'=>'failed'])[0]==='Incomplete / failed', 'Errors are not no response');
$r=['state'=>'observed','evidence'=>['reachable'=>true,'neighbors'=>['lldp'=>[]], 'method_errors'=>['cdp'=>'Not readable']]];
checkManual(icct_nms_manual_outcome(['state'=>'completed'],$r)[0]==='Discovered', 'Positive response');
checkManual(icct_nms_manual_method_result('lldp',$v,$r)[0]==='No entries reported', 'Empty table not unsupported');
checkManual(icct_nms_manual_method_result('cdp',$v,$r)[0]==='Unconfirmed', 'Errors are visible');
checkManual(icct_nms_manual_method_result('arp',['methods'=>['icmp']],$r)[0]==='Not checked', 'No credential is not a failure');
$range = icct_nms_discovery_plan(['snmp_id'=>'9','discovery_mode'=>'snmp',
    'scan_methods'=>['lldp','routes','fdb','arp']],false);
checkManual(!array_diff(['lldp','routes','arp','fdb'], $range['methods']), 'Range topology methods');
foreach ([true,false] as $single) {
    $input = ['snmp_id'=>'99','ssh_port'=>'2122','scan_methods'=>['cdp','lldp']];
    $ssh = icct_nms_discovery_plan(['discovery_mode'=>'ssh']+$input,$single);
    checkManual($ssh['methods']===['ssh'] && $ssh['snmp_id']===0 && $ssh['ssh_port']===2122,'SSH isolation');
    $snmp = icct_nms_discovery_plan(['discovery_mode'=>'snmp']+$input,$single);
    checkManual(!in_array('ssh',$snmp['methods'],true) && $snmp['ssh_port']===null,'SNMP isolation');
    $both = icct_nms_discovery_plan(['discovery_mode'=>'both']+$input,$single);
    checkManual(!array_diff(['ssh','snmp'],$both['methods']) && $both['snmp_id']===99,'Combined plan');
    foreach ([['discovery_mode'=>'bad'], ['discovery_mode'=>'both','snmp_id'=>0],
        ['discovery_mode'=>'ssh','ssh_port'=>'65536'], ['discovery_mode'=>'ssh','ssh_port'=>[]]] as $bad) {
        try {icct_nms_discovery_plan($bad+$input,$single); throw new Exception('Bad plan accepted');}
        catch (InvalidArgumentException $ok) {}
    }
}
checkManual(icct_nms_discovery_address_key('::ffff:192.0.2.9')==='192.0.2.9','Mapped IPv4 duplicate');
checkManual(icct_nms_discovery_address_key('2001:0db8:0:0::1')==='2001:db8::1','IPv6 duplicate');
echo "PASS: single-IP input, core discovery methods, ACL mapping and evidence states.\n";
