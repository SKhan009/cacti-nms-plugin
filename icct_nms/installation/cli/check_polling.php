#!/usr/bin/env php
<?php
/** Read-only timing audit. Does not change cron, data sources or historical RRDs. */
if (PHP_SAPI !== 'cli') exit(1);
try {
    require dirname(__DIR__, 4) . '/include/cli_check.php';
    require_once dirname(__DIR__, 2) . '/shared/services/polling_cadence.php';
    require_once $config['base_path'] . '/lib/api_data_source.php';
    require_once $config['base_path'] . '/lib/utility.php';
    $base = icct_nms_poller_seconds();
    $cron = (int) read_config_option('cron_interval', true);
    $report = ['poller_id'=>(int) $config['poller_id'], 'poller_seconds'=>$base,
        'cron_seconds'=>$cron, 'poller_enabled'=>read_config_option('poller_enabled', true) === 'on',
        'cron_files'=>[], 'native_sources'=>[], 'issues'=>[]];
    if ($cron < $base || $cron % $base !== 0) {
        $report['issues'][] = 'Cacti cron interval must be at least the poller interval and an exact multiple of it.';
    }
    // Report only readable system cron entries for this Cacti installation.
    // Per-user crontabs and systemd timers must also be checked by the administrator.
    foreach (glob('/etc/cron.d/*') ?: [] as $file) {
        if (!is_file($file) || !is_readable($file)) continue;
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\s*#/', $line) || !str_contains($line, $config['base_path'] . '/poller.php')) continue;
            $report['cron_files'][] = ['file'=>$file, 'entry'=>$line];
            $parts = preg_split('/\s+/', trim($line));
            $minutes = $parts[0] === '*' ? 1 : (preg_match('/^\*\/([1-9][0-9]*)$/D', $parts[0], $m) ? (int) $m[1] : null);
            if ($minutes !== null && array_slice($parts, 1, 4) === ['*','*','*','*'] && $minutes * 60 !== $cron) {
                $report['issues'][] = $file . ': scheduler runs every ' . ($minutes * 60) . ' seconds, but Cacti cron_interval is ' . $cron . '.';
            }
        }
    }
    if (count($report['cron_files']) > 1) $report['issues'][] = 'Multiple system cron entries target this installation; check for duplicate polling.';
    $report['scheduler_note'] = 'Also verify user crontabs, cactid/systemd timers and remote poller schedules. An empty cron_files list does not prove no scheduler exists.';
    require_once dirname(__DIR__) . '/services/polling_schedule.php';
    $timers = icct_nms_polling_timers($config['base_path'], static function (array $args): string {
        if (!is_callable('shell_exec')) return '';
        return (string) shell_exec('timeout 5s systemctl --no-pager ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>/dev/null');
    });
    $report['systemd_timer_check'] = $timers['checked'];
    $report['systemd_timers'] = $timers['timers'];
    if (count($report['cron_files']) + count($timers['timers']) > 1) {
        $report['issues'][] = 'Multiple cron/timer schedulers target this installation. Keep one scheduler; forced overlapping runs can cause collection locks.';
    }
    $sources = db_fetch_assoc_prepared(
        'SELECT dl.id,dl.host_id,dt.name,d.rrd_step,h.disabled,
            COUNT(r.id) AS fields,MIN(r.rrd_heartbeat) AS minimum_heartbeat
         FROM data_local dl JOIN host h ON h.id=dl.host_id
         JOIN data_template dt ON dt.id=dl.data_template_id
         JOIN data_template_data d ON d.local_data_id=dl.id
         JOIN data_template_rrd r ON r.local_data_id=dl.id
         WHERE h.deleted=\'\' AND h.poller_id=? AND dt.hash IN (?,?) GROUP BY dl.id',
        [(int) $config['poller_id'], md5('icct_nms:netflow:native:v1:data'), md5('icct_nms:ntp:native:v1:data')],
    );
    foreach ($sources as $source) {
        $source['effective_seconds'] = icct_nms_effective_poll_interval($base, (int) $source['rrd_step']);
        $source['rrd_path'] = get_data_source_path((int) $source['id'], true);
        $report['native_sources'][] = $source;
        if ((int) $source['rrd_step'] < 1 || (int) $source['minimum_heartbeat'] < $source['effective_seconds']) {
            $report['issues'][] = 'Data source ' . $source['id'] . ': step/heartbeat does not support the effective polling interval.';
        }
        if (str_contains($source['name'], 'NetFlow') && (int) $source['fields'] < 19) {
            $report['issues'][] = 'Host ' . $source['host_id'] . ': NetFlow has ' . $source['fields'] . ' of 19 fields. Run protocols/netflow/cli/migrate_graphs.php in dry-run mode first.';
        }
    }
    $report['archive_note'] = 'Existing RRD steps are preserved. A poller setting change does not resample historical archives; use Cacti data-source migration when changing stored resolution.';
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
