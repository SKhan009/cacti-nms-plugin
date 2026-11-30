<?php

/** Discover opted-in ICCT NMS servers through the local Avahi daemon. */
function icct_nms_discover_peers(): array
{
    if (!function_exists('proc_open') || !is_executable('/usr/bin/avahi-browse')) {
        throw new RuntimeException('Install Avahi tools and start avahi-daemon on this server.');
    }
    $process = proc_open(
        ['/usr/bin/timeout', '-k', '1', '6', '/usr/bin/avahi-browse', '-l', '-rpt', '_icct-nms._tcp'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start local discovery.');
    }

    $output = stream_get_contents($pipes[1], 65537);
    fclose($pipes[1]);
    $status = proc_close($process);
    if ($status !== 0 || $output === false || strlen($output) > 65536) {
        throw new RuntimeException('Discovery failed. Check that avahi-daemon is running and accessible to Cacti.');
    }

    $peers = [];
    foreach (explode("\n", $output) as $line) {
        $fields = explode(';', $line, 10);
        if (count($fields) < 9 || $fields[0] !== '=' || $fields[2] !== 'IPv4') {
            continue;
        }
        $address = $fields[7];
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            continue;
        }
        $peers[$address] = ['address' => $address];
    }
    ksort($peers, SORT_NATURAL);
    return array_slice(array_values($peers), 0, 100);
}
