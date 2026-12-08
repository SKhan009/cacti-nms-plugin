<?php
require __DIR__ . '/../services/netflow_automatic.php';
function db_fetch_row_prepared($sql, $args) {
    return str_contains($sql, 'FROM host ')
        ? ['id'=>$args[0], 'hostname'=>'192.0.2.10', 'poller_id'=>3]
        : ['id'=>3, 'name'=>'Branch collector', 'hostname'=>'collector.example.test'];
}
function verifyAutomatic($ok, $message) { if (!$ok) throw new RuntimeException($message); }
$native = icct_nms_netflow_native_context(7, ['collector'=>'wrong.test','exporter_address'=>'203.0.113.99','sampling_rate'=>100,'port'=>22066]);
verifyAutomatic($native['collector']==='collector.example.test' && $native['exporter_address']==='192.0.2.10' && $native['port']===22066, 'Native identity and existing listener must win.');
verifyAutomatic($native['sampling_rate']===1 && $native['lan_cidrs']==='', 'No manual scaling or prefix inference.');
$known=[2=>'Gi0/2',3=>'Gi0/3',4=>'Gi0/4'];
$roles=icct_nms_netflow_validate_roles(['netflow_role'=>[2=>'LAN',3=>'LAN',4=>'WAN'],'netflow_role_name'=>$known],$known);
$effective=icct_nms_netflow_effective_roles($roles,$known);
verifyAutomatic(icct_nms_netflow_interface_scope(['input_if'=>2,'output_if'=>3],$effective)==='LAN','Both known LAN ends classify LAN.');
verifyAutomatic(icct_nms_netflow_interface_scope(['input_if'=>2,'output_if'=>4],$effective)==='WAN','WAN role classifies WAN.');
verifyAutomatic(icct_nms_netflow_interface_scope(['input_if'=>2,'output_if'=>0],$effective)==='LAN','Single reported LAN interface classifies observed-link traffic.');
verifyAutomatic(icct_nms_netflow_interface_scope(['input_if'=>0,'output_if'=>0],$effective)==='Unknown','Missing indexes must stay unknown.');
verifyAutomatic(!isset(icct_nms_netflow_effective_roles($roles,[2=>'Renamed',3=>'Gi0/3'])[2]),'Changed interface identity must invalidate its role.');
foreach ([['netflow_role'=>[99=>'WAN'],'netflow_role_name'=>[99=>'Fake']], ['netflow_role'=>[2=>'DMZ'],'netflow_role_name'=>$known], ['netflow_role'=>[2=>'LAN'],'netflow_role_name'=>[2=>'Changed']]] as $bad) {
 try {icct_nms_netflow_validate_roles($bad,$known);throw new RuntimeException('Invalid role accepted');} catch(InvalidArgumentException $expected) {}
}
echo "PASS: native collector/device identity, installed port, no fallback, explicit LAN/WAN and changed-interface rejection.\n";
$port=['index'=>2,'name'=>'enp0s8','type'=>6,'addresses'=>[['address'=>'192.168.56.10']]];
verifyAutomatic(icct_nms_netflow_detect_port($port,true)['role']==='LAN','Private interface address infers LAN.');
verifyAutomatic(icct_nms_netflow_detect_port($port,false)['role']==='Unknown','Stale evidence cannot classify.');
verifyAutomatic(icct_nms_netflow_detect_port(array_replace($port,['type'=>24]),true)['role']==='Loopback','Loopback is separate.');
verifyAutomatic(icct_nms_netflow_detect_port(array_replace($port,['alias'=>'WAN Internet']),true)['role']==='WAN','Explicit WAN label wins over private addressing.');
verifyAutomatic(icct_nms_netflow_detect_port(array_replace($port,['alias'=>'LAN WAN']),true)['role']==='Unknown','Conflicting labels are unknown.');
verifyAutomatic(icct_nms_netflow_detect_port(array_replace($port,['addresses'=>[['address'=>'8.8.8.8']]]),true)['role']==='Unknown','Public IP must not invent a WAN boundary.');
verifyAutomatic(icct_nms_netflow_detect_port(array_replace($port,['addresses'=>[]]),true)['role']==='Unknown','Missing addresses cannot invent LAN.');
echo "PASS: automatic network role evidence, stale/conflicting observations, loopback and WAN labels.\n";
$destination=icct_nms_netflow_destination('192.0.2.50','4739');
$native=icct_nms_netflow_native_context(7,$destination);
verifyAutomatic($native['collector']==='192.0.2.50' && $native['port']===4739 && $native['exporter_address']==='192.0.2.10','Explicit destination must persist without changing exporter identity.');
foreach ([['',2055],['http://collector',2055],['host',0],['host',65536],[['host'],2055]] as [$address,$port]) {
 try {icct_nms_netflow_destination($address,$port);throw new RuntimeException('Invalid destination accepted');} catch(InvalidArgumentException $expected) {}
}
echo "PASS: editable destination persistence, native exporter identity and destination validation.\n";
verifyAutomatic(icct_nms_netflow_transport('tcp','10')===['transport'=>'tcp','expected_version'=>10], 'IPFIX/TCP selection failed');
foreach ([['tcp',5],['tcp',9],['sctp',10],['udp',8],['udp',[]]] as [$transport,$version]) {
 try {icct_nms_netflow_transport($transport,$version);throw new RuntimeException('Invalid transport/version accepted');} catch(InvalidArgumentException $expected) {}
}
echo "PASS: TCP/IPFIX and transport-version validation.\n";
