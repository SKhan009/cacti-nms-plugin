<?php
/** Group sibling data sources by the configured Cacti polling slot. */
function nms_ssh_cycle_state(int $host): string
{
    $interval = icct_nms_poller_seconds();
    $now = time();
    $start = $now - $now % $interval;
    $s = db_fetch_row_prepared('SELECT status, UNIX_TIMESTAMP(last_attempt) AS attempted,
        UNIX_TIMESTAMP(last_success) AS succeeded FROM plugin_icct_nms_ssh_state WHERE host_id=?', [$host]);
    if (!$s || (int)$s['attempted'] < $start || (int)$s['attempted'] > $now) return 'due';
    // A failed login must not be retried once per graph or replaced by last cycle's value.
    return $s['status'] === 'ok' && (int)$s['succeeded'] >= $start ? 'ok' : ($s['status'] === 'collecting' ? 'waiting' : 'failed');
}

/** Run only the installed input as the credential owner. No shell, password or command arguments. */
function nms_ssh_refresh_input(int $host, array $native): void
{
    $state = nms_ssh_cycle_state($host);
    if ($state === 'ok') return;
    if ($state === 'failed') throw new RuntimeException('SSH collection failed this cycle.');
    $budget = (int)read_config_option('script_timeout') - 2;
    if ($budget < 1) throw new RuntimeException('Insufficient SSH script timeout.');
    $command = ['/usr/bin/timeout', '-k', '1', (string)$budget, '/usr/bin/sudo', '-n',
        '-u', $native['user'], '-g', $native['group'], '--', $native['php'], '-q', __DIR__.'/native_poll.php'];
    $process = proc_open($command, [0=>['pipe','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']], $pipes, __DIR__);
    if (!is_resource($process)) throw new RuntimeException('SSH input unavailable.');
    fwrite($pipes[0], $host."\n");
    fclose($pipes[0]);
    if (proc_close($process) !== 0 || nms_ssh_cycle_state($host) !== 'ok') {
        throw new RuntimeException('SSH input did not complete.');
    }
}
