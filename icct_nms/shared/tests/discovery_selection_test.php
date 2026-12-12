<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../../inventory/discovery/services/discovery_selection.php';
function checkSelection($ok) { if (!$ok) throw new RuntimeException('Selection assertion failed'); }
checkSelection(icct_nms_discovery_selection_ids(['12','13','12']) === [12,13]);
foreach ([[], '12', [['12']], ['1x'], ['0'], ['-1'], ['4294967296'], array_fill(0, 101, '1')] as $bad) {
    try { icct_nms_discovery_selection_ids($bad); throw new RuntimeException('Invalid selection accepted'); }
    catch (InvalidArgumentException $e) {}
}
function icct_nms_defaults() { return ['device_threads'=>1, 'notes'=>'', 'poller_id'=>1]; }
function icct_nms_scan_wizard_values($id) { return ['hostname'=>'192.0.2.'.$id, 'description'=>'', 'poller_id'=>$id, 'site_id'=>3, 'device_type'=>'Router', 'category_id'=>2]; }
$a=icct_nms_discovery_selection_values(12);$b=icct_nms_discovery_selection_values(13);
checkSelection($a['poller_id']===12 && $b['poller_id']===13 && $a['discovery_result']===12);
checkSelection($a['description']==='192.0.2.12' && $a['device_type']==='Router' && $a['rack_id']===0);
checkSelection(!isset($a['new_device_protocols'])); // Bulk additions inherit the network's Device Type.
echo "PASS: selection bounds, malformed IDs, deduplication and per-device defaults.\n";

checkSelection(count(icct_nms_discovery_selection_ids(range(1, 100))) === 100);
function db_fetch_cell_prepared($sql, $args) { return str_contains($sql,'host_template') ? 'Linux template' : 'Location '.$args[0]; }
function icct_nms_display_time($time) { return $time; }
$d=icct_nms_discovery_selection_details([
    'evidence'=>['icmp'=>true, 'snmp'=>true, 'ports'=>['open'=>[22,443]], 'sysDescr'=>'Red Hat Enterprise Linux 9', 'credential_hash'=>'SECRET', 'snmp_community'=>'SECRET'],
    'observed_at'=>'2026-12-01 20:00:00',
], ['network_id'=>1,'name'=>'Lab','config_json'=>'{"methods":["icmp","snmp","ports"]}'], ['host_template_id'=>2,'poller_id'=>1,'site_id'=>1,'onboard_protocols'=>['snmp','ntp']]);
checkSelection($d['Discovery protocols']==='ICMP / SNMP / TCP');
checkSelection($d['Configured protocols']==='SNMP / NTP');
checkSelection($d['Device template']==='Linux template' && $d['Operating system']==='Red Hat Enterprise Linux (RHEL)');
checkSelection(!str_contains(json_encode($d),'SECRET'));
checkSelection($d['System contact']==='-' && $d['Open TCP ports']==='22, 443');
echo "PASS: 100-device selection, protocol evidence, template/OS names, missing fields and secret exclusion.\n";

define('PING_ICMP', 1);
define('PING_TCP', 2);
define('PING_TCP_CLOSED', 3);
define('PING_UDP', 4);
define('PING_SNMP', 5);
checkSelection(icct_nms_native_discovery_protocols(['snmp' => 0, 'ping_method' => PING_ICMP]) === 'Configured: ICMP');
checkSelection(icct_nms_native_discovery_protocols(['snmp' => 1, 'ping_method' => PING_SNMP]) === 'SNMP');
checkSelection(icct_nms_native_discovery_protocols([]) === 'No detection reported');
function db_fetch_assoc_prepared($sql, $args) {
    if ($args === [4]) return [['host_template'=>3, 'name'=>'Windows Device', 'availability_method'=>1]];
    return [];
}
checkSelection(icct_nms_native_discovery_template([], ['automation_rule_ids'=>[4]])['name'] === 'Windows Device');
checkSelection(icct_nms_native_discovery_template([], []) === []);
echo "PASS: native discovery labels and the selected device type's template.\n";
