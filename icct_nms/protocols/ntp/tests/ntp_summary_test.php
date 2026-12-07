<?php
require_once __DIR__.'/../services/ntp_service.php';
$d=['method'=>'local','hostname'=>'target'];
$s=['collection_method'=>'local','measured_host'=>'target','source_address'=>'192.0.2.1','synchronized'=>true,'target_clock_epoch'=>1700000000,'source_clock_epoch'=>1700000001,'reference_epoch'=>1699999900];
$r=icct_nms_ntp_summary($s,[],$d);
if($r['target_time']!=='14-11-2023 10:13:20 PM UTC / 15-11-2023 03:43:20 AM Asia/Kolkata'||$r['source_time']!=='14-11-2023 10:13:21 PM UTC / 15-11-2023 03:43:21 AM Asia/Kolkata')throw new Exception('Clock formatting failed');
$r=icct_nms_ntp_summary(null,[],$d);
if($r['target_time']!=='Not reported'||$r['source_time']!=='Not reported')throw new Exception('Missing clock fabricated');
$s=['collection_method'=>'udp','server_sent_epoch'=>1700000000,'reference_epoch'=>1699999900];
$r=icct_nms_ntp_summary($s,[],['method'=>'udp','hostname'=>'server']);
if($r['source_time']!=='Not reported'||$r['target_time']==='Not reported')throw new Exception('Upstream reference confused with current clock');
echo "PASS: snapshot clocks, UTC formatting, missing readings and Direct NTP upstream semantics.\n";

$failed = icct_nms_ntp_summary(null, ['method'=>'udp','measured_host'=>'old-ntp.example','error'=>'UDP timeout'], ['method'=>'local','hostname'=>'new-target']);
if ($failed['target'] !== 'old-ntp.example' || $failed['explanation'] !== 'UDP timeout' ||
    $failed['target_time'] !== 'Not reported') throw new Exception('Failed historical attempt lost its target or diagnostic');
