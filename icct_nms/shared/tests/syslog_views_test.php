<?php

/** Render the shared preset/device fields and device-scoped history without a live DB. */
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$queries = [];
$binding = [
    'enabled' => 1,
    'source_address' => '192.0.2.85',
    'transport' => 'both',
    'severity_codes' => '[3,4]',
    'facility_codes' => '[16]',
    'match_strings' => '["link down"]',
];
$events = [
    [
        'event_time' => '2026-10-29 19:30:00',
        'severity_code' => 3,
        'source_ip' => '192.0.2.85',
        'transport' => 'tcp',
        'facility_code' => 16,
        'facility' => 'local0',
        'program' => 'sshd-session',
        'message' =>
            'pam_unix(sshd:session): session opened for user <script>unsafe</script>(uid=1000)',
        'timestamp_kind' => 'device',
        'alarm_key' => 'linked-alarm',
        'repeat_count' => 1,
        'last_seen' => '2026-10-29 19:30:00',
    ],
    [
        'event_time' => '2026-10-29 19:31:00',
        'severity_code' => 6,
        'source_ip' => '192.0.2.85',
        'transport' => 'tcp',
        'facility_code' => 3,
        'facility' => 'daemon',
        'program' => 'systemd',
        'event_origin' => 'syslog',
        'fingerprint' => 'restart-attempt-fingerprint',
        'message' =>
            'nms-diagnostic-runner.service: Scheduled restart job, restart counter is at 5938.',
        'timestamp_kind' => 'device',
        'repeat_count' => 1,
        'last_seen' => '2026-10-29 19:31:01',
    ],
];
function db_fetch_row_prepared($sql, $args)
{
    if (str_contains($sql, 'AS captured')) {
        return ['captured' => 2, 'rejected' => 0, 'attempts' => 2];
    }
    if (str_contains($sql, 'AS event_types')) {
        return [
            'event_types' => count($GLOBALS['events']),
            'messages' => count($GLOBALS['events']),
            'repeated' => 0,
        ];
    }
    return $GLOBALS['binding'];
}
function db_fetch_cell_prepared($sql, $args)
{
    if (str_contains($sql, 'SELECT name FROM poller')) {
        return 'Lab poller';
    }
    if (($args[0] ?? '') === 'protocol_defaults') {
        return '{"syslog":{"console_refresh_seconds":45}}';
    }
    $GLOBALS['queries'][] = [$sql, $args];
    return count($GLOBALS['events']);
}
function db_fetch_assoc_prepared($sql, $args)
{
    if (str_contains($sql, 'HAVING event_key IN') || str_contains($sql, 'GROUP BY e.fingerprint')) {
        return [['event_key' => end($args), 'occurrences' => 27]];
    }
    if (str_contains($sql, 'AS matches_filter')) {
        return [];
    }
    $GLOBALS['queries'][] = [$sql, $args];
    return $GLOBALS['events'];
}
function icct_backend_protocol_enabled($id, $protocol)
{
    return true;
}
function read_config_option($name, $uncached = false) { return 60; }
function icct_nms_h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
function icct_nms_display_time($value)
{
    return (string) $value;
}
function icct_nms_time_cell($value)
{
    return icct_nms_h($value);
}
function syslog_view_check($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}
require __DIR__ . '/../../protocols/syslog/services/backend/syslog.php';
require __DIR__ . '/../../protocols/shared/services/protocol_preset_service.php';
$syslogPortStatus = ['available' => true, 'syslog_port' => 1514];
$canManageSyslogPort = true;
$template = __DIR__ . '/../../protocols/syslog/templates/syslog.php';
$syslog = $binding;
$presetMode = true;
ob_start();
require $template;
$html = ob_get_clean();
syslog_view_check(
    !str_contains($html, 'name="source_address"') && str_contains($html, 'name="transport"'),
    'Preset exposes transport without a device endpoint',
);
syslog_view_check(
    str_contains($html, 'value="[3,4]"') && str_contains($html, 'value="[16]"'),
    'Preset severity and facility selections render the saved values',
);
syslog_view_check(
    !str_contains($html, 'Syslog Console'),
    'Preset has no standalone console action',
);
syslog_view_check(
    str_contains($html, 'name="console_refresh_seconds"') &&
    str_contains($html, 'name="receiver_port"'),
    'Preset exposes editable collector port and refresh fields',
);
function syslog_view_check_sender($html, $expected)
{
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $fields = (new DOMXPath($document))->query('//input[@data-syslog-device-ip and @readonly and not(@name)]');
    syslog_view_check($fields->length === 1 && $fields->item(0)->getAttribute('value') === $expected,
        'Device sender must display its inventory IP in a read-only field.');
}
$presetMode = false;
$syslog = [];
$id = 0;
ob_start();
require $template;
$html = ob_get_clean();
syslog_view_check_sender($html, '');
syslog_view_check(
    str_contains($html, 'Auto-refresh interval (seconds)') &&
    str_contains($html, 'Receiver port (TCP and UDP)') &&
    !str_contains($html, 'name="receiver_port"') &&
    !str_contains($html, 'name="console_refresh_seconds"') &&
    str_contains($html, 'value="45"') && str_contains($html, 'value="1514"'),
    'Device shows the saved collector settings without submitting global edits',
);
$host = ['hostname' => '192.0.2.85'];
ob_start();
require $template;
$html = ob_get_clean();
syslog_view_check_sender($html, '192.0.2.85');
$syslog = $binding;
ob_start();
require $template;
$html = ob_get_clean();
syslog_view_check(
    str_contains($html, 'value="[3,4]"') && !str_contains($html, 'Syslog Console'),
    'Device overrides are retained without a console action',
);
$id = 85;
$old = $host;
$_GET = [
    'syslog_search' => 'link down',
    'syslog_ack' => 'invalid',
    'event_alarm' => str_repeat('a', 64),
];
ob_start();
require __DIR__ . '/../../protocols/syslog/templates/device_view_syslog.php';
$html = ob_get_clean();
syslog_view_check(
    !str_contains($html, 'Receiver settings') &&
        str_contains($html, 'name="syslog-event-records"') &&
        str_contains($html, 'SSH session opened') &&
        str_contains($html, 'recorded a session opening') &&
        str_contains($html, '2026-10-29 19:30:00 (Reported by the device)') &&
        str_contains($html, 'Local 0') &&
        str_contains($html, 'Syslog Event History') &&
        str_contains($html, 'What happened') &&
        str_contains($html, '>Occurrences</small>27') &&
        !str_contains($html, 'aria-label="Syslog history views"') &&
        str_contains($html, 'Captured messages') &&
        str_contains($html, 'Rejected captures') &&
        str_contains($html, '<select name="syslog_page"') &&
        str_contains($html, 'aria-label="Download Syslog CSV"') &&
        str_contains($html, 'syslog=1&amp;syslog_search=link+down') &&
        str_contains($html, 'class="inventory-pagination"') &&
        str_contains($html, 'name="syslog_size"') &&
        str_contains($html, 'name="syslog_page"') &&
        str_contains($html, 'value="link down"'),
    'History shows an expandable event explanation and keeps the active search',
);
syslog_view_check(
    str_contains(
        $html,
        'scheduled automatic restart attempt 5938 for the older NMS diagnostics listener',
    ) &&
        str_contains($html, 'The outcome of that attempt is unknown from this entry.') &&
        !str_contains($html, 'Fix or recovery status') &&
        str_contains($html, 'Scheduled restart job, restart counter is at 5938.'),
    'History explains a systemd retry without claiming recovery and preserves the raw message',
);
syslog_view_check(
    str_contains($html, 'device-syslog-severity severity-major'),
    'Received messages show the correct severity badge',
);
syslog_view_check(
    !str_contains($html, 'Saved collection settings') &&
        preg_match('~<dt>Received via</dt>\s*<dd>TCP</dd>~', $html) === 1 &&
        !str_contains($html, '<dt>Program</dt>') &&
        !str_contains($html, 'Alarm status') &&
        str_contains($html, 'view=linked-alarm">View linked alarm') &&
        str_contains($html, 'data-syslog-live="1"') &&
        str_contains($html, 'Checking for readings every 60 seconds on page 1 · Lab poller') &&
        !str_contains($html, 'syslog_ack') &&
        !str_contains($html, 'event_alarm'),
    'History shows the assigned poller and links to a matched alarm without adding alarm controls',
);
syslog_view_check(
    str_contains($html, '&lt;script&gt;unsafe&lt;/script&gt;') &&
        !str_contains($html, '<script>unsafe'),
    'Received messages are escaped',
);
syslog_view_check(
    !str_contains($html, 'method="post"') && !str_contains($html, 'Ingest Worker'),
    'Device history has no configuration writes or standalone worker panel',
);
foreach ($queries as [$sql, $args]) {
    syslog_view_check(
        $args === [85, 85, '%link down%', '%link down%'] &&
            !str_contains($sql, 'plugin_icct_nms_alarms') &&
            !str_contains($sql, 'e.program LIKE') &&
            !str_contains($sql, 'e.alarm_key='),
        'Event queries keep device scope and return alarm links without joining the alarm log',
    );
}
// An observed rejection must appear in the same history without a fake original message.
$events = [array_replace($events[1], [
    'event_origin' => 'syslog_drop', 'program' => '', 'message' => 'Capture rejected: severity-filtered',
    'raw_message' => '', 'fingerprint' => 'reject-fingerprint',
])];
$_GET = ['syslog_tab' => 'incidents'];
ob_start();
require __DIR__ . '/../../protocols/syslog/templates/device_view_syslog.php';
$html = ob_get_clean();
syslog_view_check(
    str_contains($html, 'Not captured') && str_contains($html, 'Capture rejected: severity-filtered') &&
    !str_contains($html, 'Original message') && !str_contains($html, 'name="syslog_tab"'),
    'Legacy tab URLs show the combined history including actual rejected captures without rejected payloads',
);
$binding = [];
$events = [];
$_GET = ['syslog_search' => ['invalid']];
ob_start();
require __DIR__ . '/../../protocols/syslog/templates/device_view_syslog.php';
$html = ob_get_clean();
syslog_view_check(
    str_contains($html, 'No Syslog messages or recorded capture rejections'),
    'Unconfigured devices and malformed searches render safely',
);
echo "Syslog preset, device setup and read-only view rendering passed.\n";

$event = static fn($id, $time, $source, $message, $matches = 1, $repeats = 1) => [
    'id' => $id,
    'event_time' => '2026-11-12 ' . $time,
    'source_ip' => $source,
    'message' => $message,
    'matches_filter' => $matches,
    'repeat_count' => $repeats,
];
$incidents = icct_nms_syslog_link_incidents([
    $event(1, '09:00:00', '192.0.2.1', 'Interface Gi1/0/24 changed state to down'),
    $event(
        2,
        '09:00:10',
        '192.0.2.1',
        '%LINK-3-UPDOWN: Interface Gi1/0/24, changed state to down',
        1,
        2,
    ),
    $event(3, '09:00:20', '192.0.2.2', 'Interface Gi1/0/24 changed state to up', 0),
    $event(4, '09:00:30', '192.0.2.1', 'Interface Gi1/0/25 changed state to up', 0),
    $event(5, '09:02:00', '192.0.2.1', 'Interface Gi1/0/24 changed state to up', 0),
    $event(6, '09:03:00', '192.0.2.1', 'eth0: NIC Link is Down'),
    $event(7, '09:03:10', '192.0.2.1', 'The remote link went down'),
]);
syslog_view_check(
    count($incidents) === 2 &&
        $incidents[0]['recovery'] === null &&
        $incidents[1]['seconds'] === 120 &&
        $incidents[1]['occurrences'] === 3,
    'Incident correlation matches sender and interface, counts repeated downs once and preserves open incidents',
);

[$parsedFilters, $parsedTab] = icct_nms_syslog_history_request(85, [
    'syslog_tab' => 'incidents',
    'syslog_search' => ' icctqa ',
    'syslog_severity' => ['4'],
    'syslog_facility' => '22',
    'syslog_since' => '2026-11-12T19:56',
    'syslog_until' => '2026-11-12T19:57',
]);
syslog_view_check(
    $parsedTab === 'incidents' &&
        $parsedFilters === [
            'host_id' => 85,
            'search' => 'icctqa',
            'severity_codes' => [4],
            'facility_codes' => [22],
            'since' => '2026-11-12 19:56:00',
            'until' => '2026-11-12 19:57:59',
        ],
    'History and CSV share normalized filters and include the selected end minute',
);

$restartEvent = [
    'event_origin' => 'syslog',
    'program' => 'systemd',
    'source_ip' => '192.0.2.85',
    'facility_code' => 3,
    'severity_code' => 6,
    'fingerprint' => 'original',
    'message' => 'my-service.service: Scheduled restart job, restart counter is at 1.',
];
$restartKey = icct_nms_syslog_history_key($restartEvent);
syslog_view_check(
    icct_nms_syslog_history_key(
        array_replace($restartEvent, [
            'message' => 'my-service.service: Scheduled restart job, restart counter is at 2.',
            'fingerprint' => 'different',
        ]),
    ) === $restartKey &&
        icct_nms_syslog_history_key(array_replace($restartEvent, ['severity_code' => 4])) !==
            $restartKey &&
        icct_nms_syslog_history_key(array_replace($restartEvent, ['source_ip' => '192.0.2.86'])) !==
            $restartKey &&
        icct_nms_syslog_history_key(array_replace($restartEvent, ['program' => 'other'])) ===
            'original',
    'Restart attempts group by service and retain sender and severity boundaries',
);
