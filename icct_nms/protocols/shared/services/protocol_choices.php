<?php

function icct_nms_protocol_choices(): array
{
    return [
    'cdp' => 'CDP (Cisco Discovery Protocol)',
    'lldp' => 'LLDP (Link Layer Discovery Protocol)',
    'snmp' => 'SNMP',
    'ssh' => 'SSH',
    'serial' => 'Serial Communication',
    'syslog' => 'Syslog',
    'netflow' => 'Netflow',
    'ntp' => 'NTP',
    'tacacs' => 'TACACS+',
];
}
