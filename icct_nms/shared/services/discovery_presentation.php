<?php

/** Identify an OS only from the discovered device's own system description.
 * Cacti's automation_devices.os contains a matched device-template name, which
 * may describe hardware or an SNMP agent rather than an operating system.
 */
function icct_nms_discovery_operating_system(array $row): string
{
    $description = trim((string) ($row['sysDescr'] ?? ''));
    if ($description === '' && !empty($row['evidence_json'])) {
        $evidence = json_decode($row['evidence_json'], true);
        $description = is_array($evidence) && is_string($evidence['sysDescr'] ?? null)
            ? trim($evidence['sysDescr']) : '';
    }
    if ($description === '' || preg_match('/^(?:SNMP error|No such |Timeout|No response)/i', $description)) {
        return '';
    }
    // Specific distributions take precedence over the generic Linux kernel.
    foreach ([
        '/\b(?:Red Hat Enterprise Linux|RHEL)\b/i' => 'Red Hat Enterprise Linux (RHEL)',
        '/\bUbuntu\b/i' => 'Ubuntu Linux',
        '/\bDebian\b/i' => 'Debian Linux',
        '/\bRocky Linux\b/i' => 'Rocky Linux',
        '/\bAlmaLinux\b/i' => 'AlmaLinux',
        '/\bCentOS\b/i' => 'CentOS Linux',
        '/\b(?:SUSE|openSUSE)\b/i' => 'SUSE Linux',
        '/\bFedora\b/i' => 'Fedora Linux',
        '/\bWindows(?: Server)?\b/i' => 'Windows',
        '/\b(?:macOS|Mac OS X|Darwin)\b/i' => 'macOS / Darwin',
        '/\bFreeBSD\b/i' => 'FreeBSD',
        '/\b(?:SunOS|Solaris)\b/i' => 'Solaris / SunOS',
        '/\b(?:Cisco IOS[ -]?XE|IOS[ -]XE)\b/i' => 'Cisco IOS XE',
        '/\b(?:Cisco IOS[ -]?XR|IOS[ -]XR)\b/i' => 'Cisco IOS XR',
        '/\b(?:Cisco NX-OS|NX-OS)\b/i' => 'Cisco NX-OS',
        '/\b(?:Cisco IOS|Cisco Internetwork Operating System)\b/i' => 'Cisco IOS',
        '/\bJUNOS\b/i' => 'Junos OS',
        '/\bRouterOS\b/i' => 'RouterOS',
        '/\bLinux\b/i' => 'Linux',
    ] as $pattern => $label) {
        if (preg_match($pattern, $description)) return $label;
    }
    return '';
}

/** Use the discovered hostname for a device name, otherwise its address. */
function icct_nms_discovery_device_name(array $evidence, string $address): string
{
    foreach (['sysName', 'hostname'] as $field) {
        $value = $evidence[$field] ?? '';
        if (!is_string($value)) continue;
        $value = trim($value);
        if (in_array(strtolower($value), ['', '-', '—', 'unknown', 'unknown hostname', 'not detected', 'not reported'], true)) continue;
        if ($value === $address || filter_var($value, FILTER_VALIDATE_IP)) continue;
        return $value;
    }
    return trim($address);
}
