#!/usr/bin/env php
<?php
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../../../../../include/cli_check.php';
require_once __DIR__ . '/../../../shared/services/bootstrap.php';
require_once __DIR__ . '/../services/netflow_service.php';
require_once __DIR__ . '/../services/netflow_collector.php';
require_once __DIR__ . '/../services/netflow_faults.php';
$options = getopt('', ['root:', 'once', 'follow']);
$root = $options['root'] ?? '/var/lib/icct-nms/netflow';
if (!str_starts_with($root, '/') || str_contains($root, '..')) {
    fwrite(STDERR, "Use an absolute collector root.\n");
    exit(2);
}
$children = [];
$lastMaintenance = 0;
try {
    icct_nms_backend();
    date_default_timezone_set('Asia/Kolkata');
    if (
        (int) db_fetch_cell_prepared('SELECT GET_LOCK(?,0)', [
            'icct_netflow_worker_' . icct_backend_inventory_collector_id(),
        ]) !== 1
    ) {
        throw new RuntimeException('A NetFlow worker is already running.');
    }
    if (!is_dir($root) && !mkdir($root, 0700, true)) {
        throw new RuntimeException('Cannot create collector root.');
    }
    do {
        $cycleStarted = hrtime(true);
        $assignments = icct_nms_netflow_assignments();
        $configurationErrors = [];
        $assignments = icct_nms_netflow_worker_assignments($assignments, $configurationErrors);
        $errors = [];
        foreach ($configurationErrors as $id => $message) {
            $errors[] = 'Device ' . $id . ': ' . $message;
            icct_backend_category_execute(
                "INSERT INTO plugin_icct_nms_netflow_state(host_id,status,last_attempt,last_error,top_json,updated_at) " .
                "VALUES(?,'error',NOW(),?,'{}',NOW()) ON DUPLICATE KEY UPDATE " .
                "status='error',last_attempt=NOW(),last_error=VALUES(last_error),updated_at=NOW()",
                [$id, substr($message, 0, 500)],
            );
        }
        $listeners = [];
        foreach ($assignments as $a) {
            $id = (int) $a['host_id'];
            if (!icct_backend_protocol_enabled($id, 'netflow')) {
                continue;
            }
            $port = (($a['transport'] ?? 'udp') === 'tcp' ? 'tcp-' : '') . (int) $a['port'];
            $dir = $root . '/' . $port . '/host-' . $id;
            if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
                throw new RuntimeException('Cannot create device capture directory.');
            }
            $listeners[$port][] = [$id, $a['exporter_address'], $dir];
        }
        $failedPorts = [];
        if (!isset($options['once'])) {
            foreach ($children as $port => $child) {
                $hash = hash('sha256', json_encode($listeners[$port] ?? []));
                $running = proc_get_status($child['process'])['running'];
                if (!$running || $child['hash'] !== $hash) {
                    if (!$running) {
                        $failedPorts[] = $port;
                    }
                    if ($running) {
                        proc_terminate($child['process']);
                    }
                    proc_close($child['process']);
                    unset($children[$port]);
                }
            }
            foreach ($listeners as $port => $sources) {
                if (isset($children[$port])) {
                    continue;
                }
                $tcp = str_starts_with((string) $port, 'tcp-');
                $socketPort = $tcp ? (int) substr($port, 4) : (int) $port;
                $ipv6 = false;
                $ipv4 = false;
                $loopbackOnly = true;
                foreach ($sources as $source) {
                    $address = $source[1];
                    $isIpv6 = str_contains($address, ':');
                    $ipv6 = $ipv6 || $isIpv6;
                    $ipv4 = $ipv4 || !$isIpv6;
                    $loopbackOnly = $loopbackOnly && icct_nms_netflow_is_loopback($address);
                }
                // A port used solely by same-family local exporters needs no network-facing listener.
                $bind =
                    $loopbackOnly && !($ipv4 && $ipv6)
                        ? ($ipv6
                            ? '::1'
                            : '127.0.0.1')
                        : ($ipv6
                            ? '::'
                            : '0.0.0.0');
                $args = [
                    '/usr/bin/nfcapd',
                    $ipv6 ? '-6' : '-4',
                    '-p',
                    (string) $socketPort,
                    '-b',
                    $bind,
                    '-t',
                    '60',
                    '-s',
                    '1',
                ];
                foreach ($sources as [$id, $ip, $dir]) {
                    if ($ipv6 && !str_contains($ip, ':')) {
                        $ip = '::ffff:' . $ip;
                    }
                    array_push($args, '-n', 'host-' . $id . ',' . $ip . ',' . $dir);
                }
                if ($tcp) {
                    $args = ['/usr/bin/python3', __DIR__ . '/ipfix_tcp.py', '--bind', $bind, '--port', (string) $socketPort, '--sources', json_encode($sources, JSON_THROW_ON_ERROR)];
                }
                $pipes = [];
                $process = proc_open(
                    $args,
                    [
                        0 => ['file', '/dev/null', 'r'],
                        1 => ['file', '/dev/null', 'a'],
                        2 => ['file', $root . '/listener-' . $port . '.log', 'a'],
                    ],
                    $pipes,
                    null,
                    ['TZ' => 'Asia/Kolkata', 'PATH' => '/usr/bin:/usr/sbin:/bin'],
                );
                if (!is_resource($process)) {
                    throw new RuntimeException('Cannot start collector on port ' . $port);
                }
                $children[$port] = [
                    'process' => $process,
                    'bind' => $bind,
                    'hash' => hash('sha256', json_encode($sources)),
                ];
            }
        }
        $imported = 0;
        foreach ($assignments as $a) {
            $id = (int) $a['host_id'];
            $tcp = ($a['transport'] ?? 'udp') === 'tcp';
            $dir = $root . '/' . ($tcp ? 'tcp-' : '') . (int) $a['port'] . '/host-' . $id;
            try {
                $captureErrors = [];
                foreach (glob($dir . ($tcp ? '/ipfix.*.json' : '/nfcapd.20*')) ?: [] as $file) {
                    if (
                        !preg_match($tcp ? '/^ipfix\.[a-f0-9]{32}\.json$/D' : '/^nfcapd\.\d{12}(?:\d{2})?$/D', basename($file)) ||
                        time() - filemtime($file) < 2
                    ) {
                        continue;
                    }
                    try {
                        $imported += icct_nms_netflow_import_file($a, $file);
                        if ($tcp) unlink($file); // SQL import is committed; release the bounded TCP spool.
                    } catch (Throwable $error) {
                        $captureErrors[] = basename($file) . ': ' . $error->getMessage();
                    }
                }
                if ($tcp && is_file($dir . '/tcp-status.json')) {
                    $tcpStatus = json_decode(file_get_contents($dir . '/tcp-status.json'), true);
                    if (!empty($tcpStatus['error']) && time() - (int) ($tcpStatus['time'] ?? 0) < 600) $captureErrors[] = 'TCP: ' . $tcpStatus['error'];
                }
                icct_nms_netflow_anomalies($id);
                if ($captureErrors) {
                    throw new RuntimeException(implode('; ', $captureErrors));
                }
            } catch (Throwable $e) {
                $errors[] = 'Device ' . $id . ': ' . $e->getMessage();
                icct_backend_category_execute(
                    'INSERT INTO ' .
                        'plugin_icct_nms_netflow_state(host_id,status,last_attempt,last_error,top_json,updated_at) ' .
                        'VALUES(?,\'error\',NOW(),?,\'{}\',NOW()) ON DUPLICATE KEY UPDATE ' .
                        'status=\'error\',last_attempt=NOW(),last_error=VALUES(last_error),updated_at=NOW()',
                    [$id, substr($e->getMessage(), 0, 500)],
                );
            }
        }
        try {
            icct_nms_netflow_sync_faults();
        } catch (Throwable $error) {
            $errors[] = 'Fault journal: ' . $error->getMessage();
        }
        $status = [
            'heartbeat' => time(),
            'ports' => array_keys($listeners),
            'listener_bindings' => (object) array_map(
                static fn($child) => $child['bind'],
                array_filter($children, static fn($child) => proc_get_status($child['process'])['running']),
            ),
            'devices' => count($assignments),
            'errors' => $errors,
            'failed_ports' => $failedPorts,
        ];
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            [
                'netflow_worker_' . icct_backend_inventory_collector_id(),
                json_encode($status, JSON_THROW_ON_ERROR),
            ],
        );
        if (time() - $lastMaintenance > 3600) {
            // Keep active findings while their alarms may still need investigation.
            foreach (
                [
                    'flows' => 'received_at',
                    'files' => 'imported_at',
                    'buckets' => 'bucket_start',
                    'metrics' => 'bucket_start',
                    'events' => 'updated_at',
                ]
                as $table => $column
            ) {
                icct_backend_category_execute(
                    'DELETE FROM plugin_icct_nms_netflow_' .
                        $table .
                        ' WHERE ' .
                        $column .
                        '<DATE_SUB(NOW(),INTERVAL 30 DAY)' .
                        ($table === 'events' ? " AND state='Resolved'" : ''),
                    [],
                );
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if (
                    $file->isFile() &&
                    preg_match('/^nfcapd\.\d{12}(?:\d{2})?$/D', $file->getFilename()) &&
                    time() - $file->getMTime() > 172800
                ) {
                    unlink($file->getPathname());
                }
            }
            $lastMaintenance = time();
        }
        if (isset($options['once'])) {
            echo json_encode(['imported' => $imported, 'errors' => $errors], JSON_THROW_ON_ERROR) .
                "\n";
            break;
        }
        if ($errors) {
            fwrite(STDERR, implode("\n", $errors) . "\n");
        }
        icct_nms_worker_wait($cycleStarted);
    } while (true);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} finally {
    foreach ($children as $child) {
        proc_terminate($child['process']);
        proc_close($child['process']);
    }
}
