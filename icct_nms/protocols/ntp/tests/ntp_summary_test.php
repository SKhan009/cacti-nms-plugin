<?php
require_once __DIR__.'/../services/ntp_service.php';
date_default_timezone_set('Asia/Kolkata');
$d=['method'=>'local','hostname'=>'target'];
$s=['collection_method'=>'local','measured_host'=>'target','source_address'=>'192.0.2.1','synchronized'=>true,'target_clock_epoch'=>1700000000,'source_clock_epoch'=>1700000001,'reference_epoch'=>1699999900];
$r=icct_nms_ntp_summary($s,[],$d);
if($r['target_time']!=='15 Nov 2023, 03:43:20 IST'||$r['source_time']!=='15 Nov 2023, 03:43:21 IST')throw new Exception('Clock formatting failed');
$r=icct_nms_ntp_summary(null,[],$d);
if($r['target_time']!=='Not reported'||$r['source_time']!=='Not reported')throw new Exception('Missing clock fabricated');
$s=['collection_method'=>'udp','server_sent_epoch'=>1700000000,'reference_epoch'=>1699999900];
$r=icct_nms_ntp_summary($s,[],['method'=>'udp','hostname'=>'server']);
if($r['source_time']!=='Not reported'||$r['target_time']==='Not reported')throw new Exception('Upstream reference confused with current clock');
echo "PASS: snapshot clocks, Cacti time zone formatting, missing readings and Direct NTP upstream semantics.\n";

$failed = icct_nms_ntp_summary(null, ['method'=>'udp','measured_host'=>'old-ntp.example','error'=>'UDP timeout'], ['method'=>'local','hostname'=>'new-target']);
if ($failed['target'] !== 'old-ntp.example' || $failed['explanation'] !== 'UDP timeout' ||
    $failed['target_time'] !== 'Not reported') throw new Exception('Failed historical attempt lost its target or diagnostic');

require_once __DIR__ . '/../services/ntp_overview.php';
require_once __DIR__ . '/../services/ntp_graph_view.php';
$overview = icct_nms_ntp_overview_values([
    'status' => 'Synchronized',
    'attempted_epoch' => 1700000000,
    'sample' => [
        'collection_method' => 'udp',
        'server_sent_epoch' => 1700000000.002,
        'reference_epoch' => 1699999988,
        'server_address' => '192.0.2.10',
        'stratum' => 3,
        'offset_ms' => 2.0,
        'peer_delay_ms' => 1.28,
        'poll_exponent' => 6,
    ],
], ['method' => 'udp']);
if ($overview['device_time'] !== '15 Nov 2023, 03:43:20 IST' ||
    $overview['offset'] !== '+2.000 ms' || $overview['delay'] !== '1.280 ms' ||
    $overview['poll'] !== '64 seconds' || $overview['reference_age'] !== '12 seconds before the reported device time' ||
    $overview['jitter'] !== 'Not reported' || $overview['source_time'] !== 'Not reported' ||
    $overview['endpoint_status'] !== 'Responded') {
    throw new RuntimeException('NTP overview lost a recorded value or implied an unmeasured field.');
}
if (icct_nms_ntp_graph_points([300 => 9, 200 => 'U', 100 => '0', 50 => 20], 100, 200) !== [100 => 0.0, 200 => null]) {
    throw new RuntimeException('Graph readings lost zero, used out-of-range points, or changed an unknown reading.');
}
$_SESSION['sess_php_tz'] = 'America/New_York';
if (icct_nms_ntp_clock_time(1700000000) !== '14 Nov 2023, 17:13:20 EST' ||
    icct_nms_ntp_clock_time(null, '—') !== '—') {
    throw new RuntimeException('NTP clock display lost the Cacti server zone or rendered a missing time.');
}
unset($_SESSION['sess_php_tz']);
echo "PASS: NTP overview measurements, server time zone and in-range graph readings.\n";

$config['url_path'] = '/cacti/';
$rangeGraph = icct_nms_ntp_graph_image_url(173, 1700000000, 1700003600);
if ($rangeGraph !== '/cacti/graph_image.php?local_graph_id=173&rra_id=0&graph_start=1700000000&graph_end=1700003600') {
    throw new RuntimeException('The graph link did not preserve the archive window.');
}

$poll = icct_nms_ntp_poll_reading([
    'status' => 'Synchronized',
    'observed_at' => '2026-12-08 18:20:08',
    'sample' => ['observed_epoch'=>1796734208.4, 'offset_ms'=>0.0, 'jitter_ms'=>2.992,
        'synchronized'=>true, 'source_address'=>'192.0.2.1', 'duration_ms'=>45.0],
    'context' => ['attempted_epoch'=>1796734207,'duration_ms'=>48.0],
]);
if ($poll['time'] !== 1796734207 || $poll['source'] !== '192.0.2.1' ||
    $poll['values']['offset_ms'] !== 0.0 || $poll['values']['jitter_ms'] !== 2.992 ||
    $poll['values']['synchronized'] !== 1 || $poll['values']['duration_ms'] !== 45.0 ||
    $poll['values']['peer_delay_ms'] !== null || $poll['values']['age_seconds'] !== null) {
    throw new RuntimeException('Poll readings must preserve the original time, numeric values and missing fields.');
}
$failedPoll = icct_nms_ntp_poll_reading([
    'status'=>'Unavailable', 'observed_at'=>'2026-12-08 18:25:05',
    'sample'=>null, 'context'=>['duration_ms'=>5000],
]);
if ($failedPoll['time'] !== '2026-12-08 18:25:05' || $failedPoll['source'] !== null ||
    $failedPoll['values']['collection_ok'] !== 0 || $failedPoll['values']['synchronized'] !== null ||
    $failedPoll['values']['offset_ms'] !== null || $failedPoll['values']['age_seconds'] !== null ||
    $failedPoll['values']['duration_ms'] !== 5000) {
    throw new RuntimeException('Failed polls must retain unavailable measurements and recorded context.');
}
echo "PASS: Poll table preserves raw numeric observations, actual attempt times and missing readings.\n";

require_once __DIR__ . '/../services/ntp_poll_alarms.php';
$warning = ['enabled'=>true, 'condition'=>'above', 'minimum'=>null, 'maximum'=>5, 'severity'=>'Warning', 'name'=>'Jitter warning'];
$critical = array_replace($warning, ['maximum'=>10, 'severity'=>'Critical', 'name'=>'Jitter critical']);
$disabled = array_replace($critical, ['enabled'=>false, 'maximum'=>0, 'name'=>'Disabled alarm']);
$syncAlarm = array_replace($warning, ['condition'=>'equals', 'maximum'=>0, 'name'=>'Time source unsynchronized']);
$alarmRules = ['jitter_ms'=>[$warning,$critical,$disabled], 'synchronized'=>[$syncAlarm]];
$alarms = icct_nms_ntp_poll_alarm_matches(['jitter_ms'=>12, 'synchronized'=>0], $alarmRules);
if (($alarms['jitter_ms'] ?? null) !== ['severity'=>'Critical','rule'=>'Jitter critical'] ||
    ($alarms['synchronized'] ?? null) !== ['severity'=>'Warning','rule'=>'Time source unsynchronized'] ||
    icct_nms_ntp_poll_alarm_matches(['jitter_ms'=>5, 'synchronized'=>1], $alarmRules) ||
    icct_nms_ntp_poll_alarm_matches([], $alarmRules)) {
    throw new RuntimeException('Historical poll highlighting lost severity priority or flagged a missing, disabled or in-range reading.');
}
echo "PASS: NTP poll highlights use the highest enabled severity and preserve unknowns.\n";
