<?php

require_once __DIR__ . '/discovery_reuse.php';

/** CLI collector; scans never run inside a web request and never create monitored devices. */
function icct_nms_scan_stop($id, $deadline)
{
    if (microtime(true) > $deadline) {
        throw new RuntimeException(
            'Maximum scan runtime reached. Retry to continue pending addresses.',
        );
    }
    if (
        db_fetch_cell_prepared(
            'SELECT cancel_requested FROM plugin_icct_nms_scan_jobs WHERE id=?',
            [$id],
        )
    ) {
        throw new RuntimeException('Discovery cancelled.');
    }
    static $pulse = [];
    if (time() > ($pulse[$id] ?? 0)) {
        if (
            (int) db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory=?', [
                'icct_nms',
            ]) !== 1
        ) {
            throw new RuntimeException('ICCT NMS is disabled.');
        }
        $actor = (int) db_fetch_cell_prepared(
            'SELECT requested_by FROM plugin_icct_nms_scan_jobs WHERE id=?',
            [$id],
        );
        $_SESSION = ['sess_user_id' => $actor];
        if (
            !db_fetch_cell_prepared("SELECT id FROM user_auth WHERE id=? AND enabled='on'", [
                $actor,
            ]) ||
            !is_realm_allowed(23)
        ) {
            throw new RuntimeException('Requesting account no longer has discovery permission.');
        }
        icct_backend_category_execute(
            'UPDATE plugin_icct_nms_scan_jobs SET heartbeat=NOW() WHERE id=?',
            [$id],
        );
        $pulse[$id] = time();
    }
}
function icct_nms_scan_tcp($address, $v, $id, $deadline)
{
    $pipes = [];
    $python = is_executable('/usr/bin/python3') ? '/usr/bin/python3' : 'python3';
    $p = proc_open(
        [$python, __DIR__ . '/../cli/port_probe.py'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
        $pipes,
    );
    if (!is_resource($p)) {
        throw new RuntimeException('Python 3 port scanner could not start on this collector.');
    }
    fwrite(
        $pipes[0],
        json_encode(
            ['address' => $address, 'ports' => $v['ports'], 'timeout_ms' => $v['timeout_ms']],
            JSON_THROW_ON_ERROR,
        ),
    );
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    $output = '';
    try {
        while (true) {
            $output .= stream_get_contents($pipes[1]);
            $state = proc_get_status($p);
            if (!$state['running']) {
                break;
            }
            icct_nms_scan_stop($id, $deadline);
            usleep(100000);
        }
        $output .= stream_get_contents($pipes[1]);
        $result = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($result) || isset($result['error'])) {
            throw new RuntimeException('TCP probe failed on the assigned collector.');
        }
        return $result;
    } finally {
        if (proc_get_status($p)['running']) {
            proc_terminate($p);
        }
        fclose($pipes[1]);
        proc_close($p);
    }
}
/** Single-IP TCP checks use Cacti's native availability implementation. */
function icct_nms_scan_native_tcp($address, $v, $id, $deadline)
{
    global $config;
    require_once $config['base_path'] . '/lib/ping.php';
    if (!function_exists('socket_create')) throw new RuntimeException('Cacti TCP ping requires PHP sockets.');
    $open = $unconfirmed = [];
    foreach ($v['ports'] as $port) {
        icct_nms_scan_stop($id, $deadline);
        $ping = new Net_Ping();
        $ping->host['hostname'] = $address;
        $ping->port = (int) $port;
        if ($ping->ping(AVAIL_PING, PING_TCP, $v['timeout_ms'], 1)) $open[] = (int) $port;
        else $unconfirmed[] = (int) $port;
    }
    return ['open'=>$open, 'unconfirmed'=>$unconfirmed];
}

function icct_nms_scan_snmp($address, $v, $deadline = null)
{
    // Use native credential discovery rather than duplicating SNMP authentication or storing secrets in result JSON.
    $items = db_fetch_assoc_prepared(
        'SELECT * FROM automation_snmp_items WHERE snmp_id=? ORDER BY sequence',
        [$v['snmp_id']],
    );
    if (!$items) {
        throw new RuntimeException('SNMP credential set has no entries.');
    }
    $budget = 0;
    foreach ($items as $item) {
        $budget += (int) $item['snmp_timeout'] * ((int) $item['snmp_retries'] + 1);
    }
    if (count($items) > 32 || $budget > 60000) {
        throw new RuntimeException(
            'Limit the SNMP credential set to 32 entries and 60 seconds total probe timeout.',
        );
    }
    foreach ($items as $item) {
        $result = icct_nms_scan_snmp_attempt($address, $item, $deadline);
        if ($result['ok']) {
            return ['ok' => true, 'device' => $result['device'], 'credential' => $item];
        }
    }
    return ['ok' => false];
}

/** A fresh process prevents Net-SNMP from reusing another attempt's SNMPv3 USM keys. */
function icct_nms_scan_snmp_attempt($address, $item, $deadline)
{
    if ($deadline !== null && microtime(true) >= $deadline) {
        throw new RuntimeException('Native SNMP authentication exceeded its time budget.');
    }
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../cli/snmp_probe.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start isolated native SNMP authentication.');
    }
    // Credentials travel only through a private pipe, never command arguments, logs or result evidence.
    $input = json_encode(['address' => $address, 'credential' => $item], JSON_THROW_ON_ERROR);
    $limit =
        microtime(true) +
        5 +
        ((int) $item['snmp_timeout'] * ((int) $item['snmp_retries'] + 1)) / 1000;
    if ($deadline !== null) {
        $limit = min($limit, $deadline);
    }
    $output = '';
    $exit = -1;
    try {
        $written = 0;
        while ($written < strlen($input)) {
            $bytes = fwrite($pipes[0], substr($input, $written));
            if ($bytes === false || $bytes === 0) {
                throw new RuntimeException('Cannot deliver native SNMP credential.');
            }
            $written += $bytes;
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        do {
            $output .= stream_get_contents($pipes[1]);
            if (strlen($output) > 65536) {
                throw new RuntimeException('Native SNMP response exceeds the discovery limit.');
            }
            $state = proc_get_status($process);
            if (!$state['running']) {
                $exit = $state['exitcode'];
                $output .= stream_get_contents($pipes[1]);
                break;
            }
            if (microtime(true) >= $limit) {
                throw new RuntimeException('Native SNMP authentication exceeded its time budget.');
            }
            usleep(10000);
        } while (true);
        if ($exit !== 0) {
            throw new RuntimeException('Native SNMP authentication process failed.');
        }
        $result = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
        if (
            !is_array($result) ||
            !isset($result['ok']) ||
            !is_bool($result['ok']) ||
            ($result['ok'] && !is_array($result['device'] ?? null))
        ) {
            throw new RuntimeException('Native SNMP authentication returned an invalid response.');
        }
        return $result;
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }
        proc_close($process);
    }
}

function icct_nms_scan_probe($row, $v, $deadline)
{
    global $config;
    $address = $row['address'];
    $job = (int) $row['job_id'];
    $e = [
        'reachable' => false,
        'icmp' => null,
        'snmp' => false,
        'hostname' => $address,
        'neighbors' => [],
    ];
    $credential = 0;
    $suggested = 0;
    $neighborMethods = array_intersect($v['methods'], ['cdp', 'lldp', 'arp', 'fdb', 'routes']);
    $reuse = icct_nms_scan_reuse($address, $v, $deadline);
    if (in_array('icmp', $v['methods'], true)) {
        require_once $config['base_path'] . '/lib/ping.php';
        $ping = new Net_Ping();
        $ping->host['hostname'] = $address;
        $e['icmp'] = $reuse['icmp_owned'] ? $reuse['icmp'] :
            ($reuse['icmp'] ?? (bool) $ping->ping(AVAIL_PING, PING_ICMP, $v['timeout_ms'], 1));
        if ($reuse['icmp_owned'] && $e['icmp'] === null) $e['method_errors']['icmp'] = 'Native Cacti discovery returned no current ICMP evidence.';
        $e['reachable'] = $e['icmp'];
    }
    icct_nms_scan_stop($job, $deadline);
    $sshRequested = in_array('ssh', $v['methods'], true);
    if ($sshRequested || in_array('ports', $v['methods'], true)) {
        try {
            $e['ports'] = (!empty($v['manual_single']) || ($sshRequested && count($v['ports']) === 1))
                ? icct_nms_scan_native_tcp($address, $v, $job, $deadline)
                : icct_nms_scan_tcp($address, $v, $job, $deadline);
            if ($e['ports']['open']) $e['reachable'] = true;
        } catch (Throwable $error) {
            if (empty($v['manual_single']) && !$sshRequested) throw $error;
            $e['method_errors']['ports'] = 'Cacti TCP reachability check could not complete.';
        }
    }
    if ($sshRequested) {
        $port = (int)$v['ssh_port'];
        $e['ssh_state'] = icct_nms_discovery_ssh_state($reuse['host'] ?: null, $port,
            in_array($port, array_map('intval',$e['ports']['open'] ?? []), true), $v, $address, $deadline);
        if (($v['discovery_mode'] ?? '') === 'ssh') $e['reachable'] = false;
        if (in_array($e['ssh_state'], ['verified','detected'], true)) {
            $e['reachable'] = true;
            $e['ssh_port'] = $port;
            require_once __DIR__.'/../../../installation/services/ssh_catalogue.php';
            $links = json_decode((string)db_fetch_cell_prepared(
                'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['ssh_health_templates']), true);
            $suggested = (int)db_fetch_cell_prepared('SELECT id FROM host_template WHERE hash=?',
                [$links['devices'][0] ?? icct_nms_ssh_catalogue_id('device')]);
        }
    }
    if (empty($v['snmp_id'])) {
        foreach ($neighborMethods as $method) {
            $e['method_errors'][$method] = 'Awaiting collection method';
        }
    } elseif (in_array('snmp', $v['methods'], true) || $neighborMethods) {
        try {
            $s = $reuse['snmp'] ?? icct_nms_scan_snmp($address, $v, $deadline);
        } catch (Throwable $error) {
            $s = ['ok' => false];
            $e['method_errors']['snmp'] = 'SNMP probe failed. Check the saved credential set.';
        }
        $e['snmp'] = $s['ok'];
        if ($s['ok']) {
            $e['reachable'] = true;
            $d = $s['device'];
            $credential = (int) $s['credential']['id'];
            $e['credential_hash'] = hash(
                'sha256',
                json_encode($s['credential'], JSON_THROW_ON_ERROR),
            );
            foreach (
                ['sysName', 'sysDescr', 'sysObjectID', 'sysLocation', 'sysContact', 'sysUptime']
                as $field
            ) {
                $e[$field] = $d['snmp_' . $field] ?? '';
            }
            if ($e['sysName']) {
                $e['hostname'] = $e['sysName'];
            }
            $match = automation_find_os($e['sysDescr'], $e['sysObjectID'], $e['sysName']);
            $suggested = (int) ($match['host_template'] ?? 0) ?: $suggested;
            $e['device_type'] = $match['name'] ?? 'Unmatched';
            $host = $s['host'] ?? array_replace($s['credential'], [
                'id' => 0,
                'hostname' => $address,
                'disabled' => '',
                'poller_id' => (int) $config['poller_id'],
                'icct_backend_snmp_retries' => (int) $s['credential']['snmp_retries'],
            ]);
            foreach ($neighborMethods as $method) {
                icct_nms_scan_stop($job, $deadline);
                try {
                    $manual = !empty($v['manual_single']);
                    $methodDeadline = $manual ? min($deadline, microtime(true) + 25) : $deadline;
                    $data = icct_nms_scan_neighbours($host, $method, $methodDeadline, $manual);
                    $e['neighbors'][$method] = $data['neighbors'] ?? [];
                    if (!empty($v['manual_single'])) {
                        $e['observation_counts'][$method] = count($data['neighbors'] ?? []) + count($data['endpoints'] ?? []);
                    }
                    // Empty neighbor lists must retain the collector's explanation of missing tables.
                    if (!empty($data['warning'])) {
                        $e['method_errors'][$method] =
                            strtoupper($method) . ': ' . $data['warning'];
                    }
                } catch (Throwable $error) {
                    $e['method_errors'][$method] = 'Neighbour tables unavailable or timed out.';
                }
            }
        } elseif (!empty($v['manual_single'])) {
            foreach ($neighborMethods as $method) {
                $e['method_errors'][$method] = 'SNMP did not return identity evidence; table not checked.';
            }
        }
    }
    icct_nms_scan_stop($job, $deadline);
    $existing = icct_nms_scan_existing($address, $e);
    $e['matching_devices'] = $existing;
    icct_backend_category_execute(
        'UPDATE plugin_icct_nms_scan_results SET ' .
            'state=\'observed\',evidence_json=?,credential_id=?,suggested_template=?,host_id=?,error=\'\',observed_at=NOW() ' .
            'WHERE id=?',
        [
            json_encode($e, JSON_THROW_ON_ERROR),
            $credential,
            $suggested,
            count($existing) === 1 ? $existing[0] : 0,
            $row['id'],
        ],
    );
}
function icct_nms_scan_work($poller)
{
    $lock = 'icct_scan_collector_' . (int) $poller;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,0)', [$lock]) !== 1) {
        return 0;
    }
    try {
        // One collector lock owns recovery; pending results are resumable after a worker crash.
        $job = db_fetch_row_prepared(
            "SELECT * FROM plugin_icct_nms_scan_jobs WHERE poller_id=? AND state IN ('running','queued') ORDER BY id LIMIT 1",
            [(int) $poller],
        );
        if (!$job) {
            return 0;
        }
        $id = (int) $job['id'];
        if (!empty($job['cancel_requested'])) {
            icct_backend_category_execute("UPDATE plugin_icct_nms_scan_jobs SET state='cancelled',finished_at=NOW(),heartbeat=NOW(),last_error='Discovery cancelled.' WHERE id=?",[$id]);
            return $id;
        }
        $_SESSION = ['sess_user_id' => (int) $job['requested_by']];
        if (
            !db_fetch_cell_prepared("SELECT id FROM user_auth WHERE id=? AND enabled='on'", [
                $job['requested_by'],
            ]) ||
            !is_realm_allowed(23)
        ) {
            icct_backend_category_execute(
                'UPDATE plugin_icct_nms_scan_jobs SET ' .
                    'state=\'failed\',finished_at=NOW(),last_error=\'Requesting account no longer has discovery ' .
                    'permission.\' WHERE id=?',
                [$id],
            );
            return $id;
        }
        $v = json_decode($job['config_json'], true, 32, JSON_THROW_ON_ERROR);
        try {
            if (!empty($v['manual_single'])) {
                require_once __DIR__ . '/../../../shared/services/permissions.php';
                if (!is_realm_allowed(3) || !icct_nms_can('discovered', 'edit')) {
                    throw new RuntimeException('Requesting account no longer has manual discovery permission.');
                }
                $target = db_fetch_cell_prepared('SELECT address FROM plugin_icct_nms_scan_results WHERE job_id=?', [$id]);
                foreach (icct_nms_scan_existing($target) as $hostId) icct_backend_require_device_access($hostId);
            }
            $native = icct_nms_scan_native_context($job, $v);
            if ($native === null) return 0;
            if ($native) {
                $v['native_run'] = (int) $native['native_started'];
                icct_backend_category_execute('UPDATE plugin_icct_nms_scan_jobs SET config_json=? WHERE id=?',
                    [json_encode($v,JSON_THROW_ON_ERROR),$id]);
            }
            $v['native_context'] = $native;
            if ($native) icct_backend_category_execute(
                'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
                ['discovery_native_run_'.(int) $native['id'],$native['last_started']]);
        } catch (RuntimeException $error) {
            icct_backend_category_execute("UPDATE plugin_icct_nms_scan_jobs SET state=IF(cancel_requested=1,'cancelled','partial'),last_error=?,finished_at=NOW() WHERE id=?", [$error->getMessage(),$id]);
            return $id;
        }
        if (!empty($job['network_id']) && ($v['discovery_mode'] ?? '') === 'ssh') {
            icct_backend_category_execute("UPDATE automation_networks SET last_started=NOW(),up_hosts=0,snmp_hosts=0
                WHERE id=? AND poller_id=? AND snmp_id=0",[$job['network_id'],$poller]);
        }
        $deadline = microtime(true) + (int) $v['run_limit'];
        icct_backend_category_execute(
            "UPDATE plugin_icct_nms_scan_jobs SET state='running',started_at=COALESCE(started_at,NOW()),heartbeat=NOW() WHERE id=?",
            [$id],
        );
        try {
            while (
                $row = db_fetch_row_prepared(
                    "SELECT * FROM plugin_icct_nms_scan_results WHERE job_id=? AND state='pending' ORDER BY id LIMIT 1",
                    [$id],
                )
            ) {
                icct_nms_scan_stop($id, $deadline);
                try {
                    icct_nms_scan_probe($row, $v, $deadline);
                } catch (Throwable $e) {
                    icct_nms_scan_stop($id, $deadline);
                    icct_backend_category_execute(
                        "UPDATE plugin_icct_nms_scan_results SET state='failed',error=?,observed_at=NOW() WHERE id=?",
                        [substr($e->getMessage(), 0, 500), $row['id']],
                    );
                }
                icct_backend_category_execute(
                    'UPDATE plugin_icct_nms_scan_jobs SET completed=(SELECT COUNT(*) FROM ' .
                        'plugin_icct_nms_scan_results WHERE job_id=? AND state<>\'pending\'),heartbeat=NOW() WHERE ' .
                        'id=?',
                    [$id, $id],
                );
            }
            icct_nms_scan_stop($id, $deadline);
            if (!empty($job['network_id']) && ($v['discovery_mode'] ?? '') === 'ssh') {
                icct_backend_category_execute("UPDATE automation_networks SET up_hosts=(SELECT COUNT(*)
                    FROM plugin_icct_nms_scan_results WHERE job_id=? AND state='observed'
                    AND JSON_UNQUOTE(JSON_EXTRACT(evidence_json,'$.ssh_state')) IN ('detected','verified'))
                    WHERE id=? AND poller_id=? AND snmp_id=0",[$id,$job['network_id'],$poller]);
            }
            $failed = (int) db_fetch_cell_prepared(
                "SELECT COUNT(*) FROM plugin_icct_nms_scan_results WHERE job_id=? AND state='failed'",
                [$id],
            );
            icct_backend_category_execute(
                'UPDATE plugin_icct_nms_scan_jobs SET state=?,finished_at=NOW(),heartbeat=NOW(),last_error=? WHERE id=?',
                [
                    $failed ? 'partial' : 'completed',
                    $failed ? 'Some probes failed. Review results and retry.' : '',
                    $id,
                ],
            );
        } catch (Throwable $e) {
            icct_backend_category_execute(
                'UPDATE plugin_icct_nms_scan_jobs SET ' .
                    'state=IF(cancel_requested=1,\'cancelled\',\'partial\'),last_error=?,finished_at=NOW(),heartbeat=NOW() ' .
                    'WHERE id=?',
                [substr($e->getMessage(), 0, 500), $id],
            );
        }
        return $id;
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

/** Mirror native scheduled runs, retaining Cacti's scheduling, notifications and auto-add policy. */
function icct_nms_scan_native_runs($poller)
{
    global $config;
    require_once $config['base_path'].'/lib/api_automation.php';
    require_once __DIR__ . '/../../../configuration/services/network_configuration_service.php';
    $session = $_SESSION ?? [];
    $lock = 'icct_native_scan_' . (int) $poller;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,0)', [$lock]) !== 1) {
        return;
    }
    try {
        icct_nms_ssh_networks_due((int)$poller);
        foreach (
            db_fetch_assoc_prepared(
                "SELECT id,last_started FROM automation_networks WHERE poller_id=? AND enabled='on' AND last_started>'1970-01-01'",
                [(int) $poller],
            )
            as $n
        ) {
            $key = 'discovery_native_run_' . (int) $n['id'];
            $seen = (string) db_fetch_cell_prepared(
                'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
                [$key],
            );
            if ($seen === $n['last_started']) {
                continue;
            }
            $network = icct_nms_network_get($n['id']);
            if (($network['discovery_mode'] ?? '') === 'ssh') continue;
            if (empty($network['scan_methods']) || empty($network['scan_requested_by'])) {
                continue;
            }
            $job = db_fetch_row_prepared('SELECT id,config_json,UNIX_TIMESTAMP(created_at) AS created FROM plugin_icct_nms_scan_jobs WHERE network_id=? ORDER BY id DESC LIMIT 1',[$n['id']]);
            $settings = $job ? json_decode($job['config_json'],true) : [];
            $run = strtotime($n['last_started']);
            // Bind even a cancelled manual job to its run: cancellation must not queue it again.
            if ($job && (int) $job['created'] <= $run && isset($settings['native_after'],$settings['native_signature']) &&
                (int) $settings['native_after'] < $run && (!isset($settings['native_run']) || (int) $settings['native_run'] === $run) &&
                hash_equals($settings['native_signature'],icct_nms_scan_native_signature($network))) {
                $settings['native_run'] = $run;
                icct_backend_category_execute('UPDATE plugin_icct_nms_scan_jobs SET config_json=? WHERE id=?',
                    [json_encode($settings,JSON_THROW_ON_ERROR),$job['id']]);
                icct_backend_category_execute('INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',[$key,$n['last_started']]);
                continue;
            }
            // Active jobs attach themselves to the exact native run when the barrier opens.
            $_SESSION = ['sess_user_id' => (int) $network['scan_requested_by']];
            if (
                !db_fetch_cell_prepared(
                    "SELECT id FROM user_auth WHERE id=? AND enabled='on'",
                    [$network['scan_requested_by']],
                ) ||
                !is_realm_allowed(23)
            ) {
                continue;
            }
            if (
                !db_fetch_cell_prepared(
                    "SELECT id FROM plugin_icct_nms_scan_jobs WHERE network_id=? AND state IN ('queued','running') LIMIT 1",
                    [$n['id']],
                )
            ) {
                try {
                    icct_nms_scan_queue([
                        'name' => $network['name'],
                        'ranges' => $network['subnet_range'],
                        'discovery_mode' => $network['discovery_mode'] ?? null,
                        'ssh_port' => $network['ssh_port'] ?? null,
                        'methods' => $network['scan_methods'],
                        'ports' => $network['scan_ports'] ?? '',
                        'timeout_ms' => $network['scan_timeout'] ?? 500,
                        'run_limit' => min(14400, (int) $network['run_limit']),
                        'poller_id' => $poller,
                        'site_id' => $network['site_id'],
                        'snmp_id' => $network['snmp_id'],
                        'network_id' => $n['id'],
                        'native_run' => strtotime($n['last_started']),
                    ]);
                } catch (IcctNmsSupplementalScanLimit $limit) {
                    cacti_log('ICCT supplemental discovery skipped for network ' . (int) $n['id'] . ': ' . $limit->getMessage(), false, 'ICCT NMS');
                }
            } else {
                continue;
            }
            icct_backend_category_execute(
                'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                    'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
                [$key, $n['last_started']],
            );
        }
    } finally {
        $_SESSION = $session;
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

/** Cacti skips native networks with no SNMP set. Reuse its due-date logic and the existing queue. */
function icct_nms_ssh_networks_due(int $poller): void
{
    $rows = db_fetch_assoc_prepared("SELECT n.id FROM automation_networks n
        JOIN plugin_icct_nms_meta m ON m.meta_key=CONCAT('discovery_network_',n.id)
        WHERE n.enabled='on' AND n.poller_id=? AND n.snmp_id=0 AND n.sched_type<>1
        AND NOT EXISTS (SELECT 1 FROM plugin_icct_nms_scan_jobs j WHERE j.network_id=n.id AND j.state IN ('queued','running'))",
        [$poller]);
    foreach ($rows ?: [] as $row) {
        $id = (int)$row['id'];
        try {
            $network = icct_nms_network_get($id);
            if (($network['discovery_mode'] ?? '') !== 'ssh' || empty($network['scan_requested_by'])) continue;
            $user = (int)$network['scan_requested_by'];
            $_SESSION = ['sess_user_id'=>$user];
            if (!db_fetch_cell_prepared("SELECT id FROM user_auth WHERE id=? AND enabled='on'",[$user]) ||
                !is_realm_allowed(23)) continue;
            if (api_automation_is_time_to_start($id)) icct_nms_network_run($id);
        } catch (Throwable $error) {
            cacti_log('SSH discovery network '.$id.': '.$error->getMessage(),false,'ICCT NMS');
        }
    }
}
