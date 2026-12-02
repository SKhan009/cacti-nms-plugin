<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../services/discovery_presentation.php';

$cases = [
    [['sysDescr' => 'Red Hat Enterprise Linux release 9.8 (Plow)'], 'Red Hat Enterprise Linux (RHEL)'],
    [['evidence_json' => json_encode(['sysDescr' => 'Linux node Red Hat Enterprise Linux 9'])], 'Red Hat Enterprise Linux (RHEL)'],
    [['sysDescr' => 'Linux rhel9.local 5.14.0-570.el9.aarch64'], 'Linux'],
    [['sysDescr' => 'Linux node Ubuntu 24.04'], 'Ubuntu Linux'],
    [['sysDescr' => 'Cisco IOS XE Software, Version 17.12'], 'Cisco IOS XE'],
    [['sysDescr' => 'Hardware: Intel64 Family 6 - Software: Windows Server 2022'], 'Windows'],
    [['os' => 'Net-SNMP Device', 'reporter' => 'RHEL Server'], ''],
    [['evidence_json' => '{invalid'], ''],
    [['evidence_json' => json_encode(['sysDescr' => ['Linux']])], ''],
    [['sysDescr' => 'No response from Linux device'], ''],
    [[], ''],
];
foreach ($cases as [$row, $expected]) {
    $actual = icct_nms_discovery_operating_system($row);
    if ($actual !== $expected) {
        throw new RuntimeException('OS detection mismatch: ' . json_encode([$row, $expected, $actual]));
    }
}
echo "PASS: Reported OS, scan evidence, generic Linux, absent/invalid data and reporter isolation\n";

foreach ([
    [['sysName'=>'  router.example  ', 'hostname'=>'other'], 'router.example'],
    [['sysName'=>'', 'hostname'=>'dns.example'], 'dns.example'],
    [['sysName'=>'Unknown hostname', 'hostname'=>'-'], '192.0.2.1'],
    [['sysName'=>'192.0.2.1', 'hostname'=>'dns.example'], 'dns.example'],
    [['sysName'=>['invalid']], '192.0.2.1'],
    [[], '192.0.2.1'],
] as [$evidence, $expected]) {
    if (icct_nms_discovery_device_name($evidence, '192.0.2.1') !== $expected) {
        throw new RuntimeException('Discovery device name fallback failed');
    }
}
if (icct_nms_discovery_device_name([], '2001:db8::1') !== '2001:db8::1') throw new RuntimeException('IPv6 fallback failed');
echo "PASS: hostname priority, DNS fallback, blank/placeholder names and IPv4/IPv6 fallback.\n";
