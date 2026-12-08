<?php
require_once __DIR__ . '/../services/netflow_detection.php';
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
$config = ['udp_pps_threshold'=>10000, 'icmp_pps_threshold'=>1000];
$rows = [
    ['dst_addr'=>'192.0.2.1','protocol'=>17,'packets'=>3000000,'sources'=>4,'example_source'=>'198.51.100.1'],
    ['dst_addr'=>'192.0.2.2','protocol'=>1,'packets'=>299999,'sources'=>1,'example_source'=>'198.51.100.2'],
    ['dst_addr'=>'2001:db8::1','protocol'=>58,'packets'=>300000,'sources'=>1,'example_source'=>'2001:db8::2'],
];
$findings = icct_nms_netflow_flood_findings($rows, $config);
check(count($findings) === 2, 'Boundary and below-threshold flood checks failed.');
check(str_contains($findings['flood_17_192.0.2.1'][1], 'distributed UDP') && str_contains($findings['flood_17_192.0.2.1'][1], '192.0.2.1'), 'Distributed flood must locate the victim.');
check(str_contains($findings['flood_58_2001:db8::1'][1], 'ICMPv6'), 'IPv6 flood evidence missing.');
check(icct_nms_netflow_flood_findings([], $config) === [], 'Empty traffic must not create findings.');
$ips = icct_nms_netflow_validate_threat_ips("198.51.100.1\n2001:0db8::1,198.51.100.1");
check($ips === ['198.51.100.1','2001:db8::1'], 'Indicators must canonicalize and deduplicate.');
foreach ([['bad'], 'not-an-ip', '1.2.3.4 OR 1=1'] as $bad) {
    try { icct_nms_netflow_validate_threat_ips($bad); throw new RuntimeException('Invalid indicator accepted.'); }
    catch (InvalidArgumentException $expected) {}
}
$flows = [
    ['src_addr'=>'10.0.0.1','dst_addr'=>'198.51.100.1','flows'=>2,'packets'=>100,'bytes'=>5000],
    ['src_addr'=>'10.0.0.2','dst_addr'=>'203.0.113.1','flows'=>1,'packets'=>100,'bytes'=>5000],
];
$matches = icct_nms_netflow_indicator_findings($flows, $ips);
check(count($matches) === 1, 'Only actual indicator matches may raise malware findings.');
$message = array_values($matches)[0][1];
check(str_contains($message, '10.0.0.1') && str_contains($message, '198.51.100.1') && str_contains($message, 'does not confirm virus infection'), 'Malware evidence must locate peers and retain uncertainty.');
check(icct_nms_netflow_indicator_findings($flows, []) === [], 'Without indicators, no malware finding.');
echo "PASS: UDP/ICMP thresholds, distributed victims, IPv6, malicious-IP validation and evidence.\n";
