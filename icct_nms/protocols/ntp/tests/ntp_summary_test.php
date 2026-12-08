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

foreach ([
    ['offset_ms', 1.038, 'NTP server 1.038 ms ahead of Cacti'],
    ['offset_ms', -2.435, 'NTP server 2.435 ms behind Cacti'],
    ['offset_ms', 0.0, 'Less than 0.001 ms apart'],
    ['synchronized', 1.0, 'Synchronized'],
    ['synchronized', 0.0, 'Out of sync'],
    ['synchronized', 0.5, 'Status varied in this interval'],
    ['collection_ok', 0.0, 'Collection failed'],
    ['stratum', 3.0, 'Stratum 3'],
    ['jitter_ms', 2.992, '2.992 ms'],
    ['jitter_ms', null, 'No reading recorded'],
] as [$metric, $value, $expected]) {
    $reading = ['value' => $value, 'last_recorded' => sprintf('%.3F ms', $value)];
    if (icct_nms_ntp_graph_value_label($metric, $reading, true) !== $expected) {
        throw new RuntimeException('Unexpected chart reading label for ' . $metric);
    }
}
echo "PASS: Inline graph labels explain direction, state, stratum and missing readings.\n";
