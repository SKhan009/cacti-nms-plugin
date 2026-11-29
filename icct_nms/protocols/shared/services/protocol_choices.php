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

function icct_nms_device_type_protocol_choices(): array
{
    return array_diff_key(icct_nms_protocol_choices(), ['cdp' => true, 'lldp' => true]);
}
