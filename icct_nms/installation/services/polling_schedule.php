<?php
/** Read active systemd timers and their actual command, not just their unit names. */
function icct_nms_polling_timers(string $basePath, callable $run): array
{
    $raw = $run(['list-units', '--type=timer', '--state=active', '--all', '--output=json']);
    $units = json_decode($raw, true);
    if (!is_array($units)) return ['checked'=>false, 'timers'=>[]];
    $timers = [];
    foreach ($units as $unit) {
        $timer = $unit['unit'] ?? '';
        if (!is_string($timer) || !preg_match('/^[A-Za-z0-9_.@:-]+\.timer$/D', $timer)) continue;
        $targets = preg_split('/\s+/', trim($run(['show', $timer, '--property=Triggers', '--value'])));
        foreach ($targets as $service) {
            if (!preg_match('/^[A-Za-z0-9_.@:-]+\.service$/D', $service)) continue;
            $command = $run(['show', $service, '--property=ExecStart', '--value']);
            if (!str_contains($command, rtrim($basePath, '/') . '/poller.php')) continue;
            $timers[] = ['timer'=>$timer, 'service'=>$service,
                'schedule'=>trim($run(['show', $timer, '--property=TimersCalendar', '--value'])),
                'force'=>str_contains($command, '--force')];
        }
    }
    return ['checked'=>true, 'timers'=>$timers];
}
