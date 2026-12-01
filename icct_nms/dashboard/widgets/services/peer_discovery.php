<?php

/** Parse only resolved IPv4 advertisements for the ICCT service. */
function icct_nms_peer_discovery_parse(string $output): array
{
    $peers = [];
    foreach (explode("\n", $output) as $line) {
        $fields = explode(';', $line, 10);
        if (count($fields) < 9 || $fields[0] !== '=' || $fields[2] !== 'IPv4' ||
            $fields[4] !== '_icct-nms._tcp') continue;
        $address = $fields[7];
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $peers[$address] = ['address' => $address];
        }
    }
    ksort($peers, SORT_NATURAL);
    return array_slice(array_values($peers), 0, 100);
}

/** Discover opted-in ICCT NMS servers through the local Avahi daemon. */
function icct_nms_discover_peers(): array
{
    if (!function_exists('proc_open') || !is_executable('/usr/bin/avahi-browse') ||
        !is_executable('/usr/bin/timeout')) {
        throw new RuntimeException('Cacti server discovery requires avahi-tools, coreutils and PHP process execution.');
    }
    $errors = tmpfile();
    if ($errors === false) throw new RuntimeException('Unable to create the discovery diagnostic file.');
    try {
        $process = proc_open(
            ['/usr/bin/timeout', '-k', '1', '6', '/usr/bin/avahi-browse', '-l', '-krpt', '_icct-nms._tcp'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $errors],
            $pipes,
        );
        if (!is_resource($process)) throw new RuntimeException('Unable to start local discovery.');
        $output = stream_get_contents($pipes[1], 65537);
        fclose($pipes[1]);
        $status = proc_close($process);
        rewind($errors);
        $diagnostic = strtolower((string) stream_get_contents($errors, 8192));
        if ($status !== 0) {
            if ($status === 124 || $status === 137) {
                throw new RuntimeException('Cacti server discovery timed out. Check Avahi and local multicast connectivity, then retry.');
            }
            if (strpos($diagnostic, 'daemon not running') !== false) {
                throw new RuntimeException('Avahi is not running. Start avahi-daemon on this Cacti server.');
            }
            throw new RuntimeException('Cacti cannot access Avahi. Check avahi-daemon and D-Bus; on RHEL enable the SELinux setting httpd_dbus_avahi.');
        }
        if ($output === false || strlen($output) > 65536) {
            throw new RuntimeException('The discovery response exceeded its size limit.');
        }
        return icct_nms_peer_discovery_parse($output);
    } finally {
        fclose($errors);
    }
}
