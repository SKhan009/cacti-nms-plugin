<?php
/** Keep the original receiver address on the event. Only the binding lookup uses this alias. */
function icct_nms_local_sshd_binding(array $record): string
{
    $source = $record['source_ip'];
    if ($source !== '127.0.0.1' || $record['transport'] !== 'tcp' ||
        !in_array($record['program'], ['sshd', 'sshd-session', 'sshd-auth'], true)) {
        return $source;
    }
    $file = '/etc/icct-nms-local-sshd.ip';
    if (!is_file($file) || is_link($file) || fileowner($file) !== 0 || (fileperms($file) & 0022)) {
        return $source;
    }
    $ip = trim((string) @file_get_contents($file, false, null, 0, 64));
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !function_exists('net_get_interfaces')) {
        return $source;
    }
    foreach (@net_get_interfaces() ?: [] as $interface) {
        foreach ($interface['unicast'] ?? [] as $address) {
            if (($address['address'] ?? '') === $ip) return $ip;
        }
    }
    return $source;
}
