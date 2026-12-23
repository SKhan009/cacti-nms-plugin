<?php
/** Only server-generated event names and authenticated Cacti identity enter device history. */
function icct_nms_terminal_event(int $host, string $event, string $session = ''): void
{
    if (!in_array($event, ['Terminal opened','Connection requested','Connected','Connection failed',
        'Credential test succeeded','Credential test failed'], true)) throw new InvalidArgumentException();
    $actor = icct_backend_current_user_id();
    $record = [
        'host_id'=>$host, 'user_id'=>$actor,
        'user'=>(string)db_fetch_cell_prepared('SELECT username FROM user_auth WHERE id=?', [$actor]),
        'time'=>date(DATE_ATOM), 'source_ip'=>filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: '',
        'event'=>$event,
    ];
    if ($session !== '') $record['reference'] = hash('sha256', $session);
    $key = 'ssh-terminal-'.$host.'-'.sprintf('%020d', (int)(microtime(true)*1000000)).'-'.bin2hex(random_bytes(6));
    icct_backend_category_execute(
        'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        [$key,json_encode($record, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)]);
}
