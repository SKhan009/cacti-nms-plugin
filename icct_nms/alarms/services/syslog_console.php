<?php

require_once __DIR__ . '/../../protocols/syslog/services/syslog_history_report.php';
require_once __DIR__ . '/../../protocols/shared/services/protocol_preset_service.php';

function icct_nms_alarm_syslog_url($console, $overrides = []): string
{
    return 'alarms/controllers/alarms.php?' . http_build_query(array_replace(
        ['tab' => 'syslog', 'size' => $console['size']], $console['params'], $overrides,
    ));
}

function icct_nms_alarm_syslog_console(array $input)
{
    $devices = array_column(icct_nms_inventory(), null, 'id');
    $params = array_intersect_key($input, array_flip([
        'syslog_search', 'syslog_facility', 'syslog_severity', 'syslog_since',
    ]));
    foreach ($params as $key => $value) {
        if ($value === '' || $value === ['']) {
            unset($params[$key]);
        }
    }
    [$filters] = icct_nms_syslog_history_request(0, $params);
    unset($filters['host_id']);
    // Match device history: real received Syslog and observed capture rejections.
    $ids = array_keys($devices);
    if (($input['device'] ?? '') !== '') {
        $device = icct_nms_id($input['device']);
        $ids = isset($devices[$device]) ? [$device] : [];
        $params['device'] = $device;
    }
    if (($input['sort'] ?? '') === 'oldest') {
        $params['sort'] = 'oldest';
        $filters['oldest_first'] = true;
    }
    $size = is_scalar($input['size'] ?? '') ? (int) ($input['size'] ?? 10) : 10;
    $size = in_array($size, [10, 25, 50, 100], true) ? $size : 10;
    $page = is_scalar($input['page'] ?? '') ? max(1, min(1000000, (int) ($input['page'] ?? 1))) : 1;
    $total = 0;
    $read = static function ($page) use ($ids, $filters, $size, &$total) {
        $events = icct_backend_syslog_events($ids, $filters, $size, ($page - 1) * $size, $total, false, true, true);
        if ($events === false) {
            throw new RuntimeException('Unable to load Syslog readings.');
        }
        return $events;
    };
    $events = $read($page);
    $pages = max(1, (int) ceil($total / $size));
    if ($page > $pages) {
        $page = $pages;
        $events = $read($page);
    }
    $notice = '';
    if ($ids && !array_filter($events, static fn($event) => $event['event_origin'] === 'syslog')) {
        $received = db_fetch_cell_prepared(
            "SELECT 1 FROM plugin_icct_nms_syslog_events WHERE event_origin='syslog' AND transport IN ('udp','tcp') AND host_id IN (" .
            implode(',', array_fill(0, count($ids), '?')) . ') LIMIT 1',
            $ids,
        );
        if (!$received) {
            $notice = 'No received Syslog messages for the selected devices.';
        }
    }
    // Only show worker-wide health to managers; never expose other devices' raw records.
    if ($ids && function_exists('is_realm_allowed') && is_realm_allowed(3)) {
        $heartbeat = db_fetch_row_prepared(
            'SELECT meta_value,TIMESTAMPDIFF(SECOND,updated_at,NOW()) AS age_seconds FROM plugin_icct_nms_meta WHERE meta_key=?',
            ['syslog_worker_status'],
        );
        $health = icct_backend_syslog_health($heartbeat);
        $notice = match ($health['state']) {
            'stale' => 'Syslog worker heartbeat is missing or stale. Check the Syslog worker service.',
            'paused' => 'Syslog worker is paused while ICCT NMS is disabled.',
            'starting' => 'Syslog worker is starting.',
            'waiting-for-spool' => 'Syslog worker is waiting for the receiver spool.',
            'retrying' => 'Syslog worker is retrying ingestion or alarm synchronization.',
            'running' => $notice,
            default => 'Syslog worker state is unavailable. Check worker diagnostics.',
        };
        // Historical/global drops (including unknown senders) do not imply rejection
        // by the selected devices. Actual mapped capture rejections are already rows.
    }
    return compact('devices', 'events', 'params', 'size', 'page', 'pages', 'total', 'notice');
}

/** Display capture result without adding new columns or inventing device events. */
function icct_nms_alarm_syslog_transport_label(array $event): string
{
    $transport = strtoupper((string) ($event['transport'] ?? ''));
    return $transport . ' · ' . (($event['event_origin'] ?? '') === 'syslog_drop' ? 'Not captured' : 'Captured');
}
