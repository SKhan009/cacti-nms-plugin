<?php
require_once __DIR__ . '/../services/ntp_collector.php';
require_once __DIR__ . '/../../../fcaps/services/fcaps_service.php';
function icct_nms_id($value) { return (int) $value; }
function parameterCheck($condition, $message) { if (!$condition) throw new RuntimeException($message); }
$peer = <<<'TXT'
Remote address  : 192.0.2.1 (C0000201)
Remote port     : 123
Local address   : 192.0.2.2 (C0000202)
Leap status     : Normal
Version         : 4
Mode            : Server
Stratum         : 2
Poll interval   : 6 (64 seconds)
Precision       : -25 (0.000000030 seconds)
Root delay      : 0.020000 seconds
Root dispersion : 0.003000 seconds
Reference ID    : 47505300 (GPS)
Reference time  : Wed Dec 02 16:30:28 2026
Offset          : -0.001500 seconds
Peer delay      : 0.004000 seconds
Peer dispersion : 0.000002 seconds
Response time   : 0.000020 seconds
Jitter asymmetry: -0.50
NTP tests       : 111 111 1101
Interleaved     : No
Authenticated   : Yes
TX timestamping : Kernel
RX timestamping : Hardware
Total TX        : 52
Total RX        : 49
Total valid RX  : 48
Total good RX   : 45
Total kernel TX : 52
Total kernel RX : 0
Total HW TX     : 0
Total HW RX     : 49
TXT;
$csv = 'C0000201,192.0.2.1,3,' . (time()-10) . ',0.001,-0.002,0.003,1,0,2,0.004,0.005,64,Normal';
$sample = icct_nms_ntp_observe(static fn($kind) => ['tracking'=>$csv,'jitter'=>'192.0.2.1,29,13,120,0.1,0.2,-0.003,0.004','delay'=>$peer][$kind]);
parameterCheck($sample['peer_offset_ms'] === -1.5 && $sample['peer_root_delay_ms'] === 20.0 && $sample['peer_dispersion_ms'] === 0.002, 'Peer units or offset sign lost');
parameterCheck($sample['ntp_tests_passed'] === 0 && $sample['authenticated'] === 1 && $sample['interleaved'] === 0, 'Peer flags incorrect');
parameterCheck($sample['total_kernel_rx'] === 0.0 && $sample['total_hw_rx'] === 49.0 && $sample['rx_timestamping'] === 'Hardware', 'Timestamp diagnostics incorrect');
parameterCheck($sample['jitter_runs'] === 13 && $sample['source_offset_ms'] === -3.0 && $sample['source_frequency_ppm'] === 0.1, 'Source statistics incomplete');
parameterCheck($sample['peer_details']['Total good RX'] === '45', 'Raw reported fields not retained');
$current = ['status'=>'Synchronized','sample'=>$sample,'attempted_epoch'=>time()];
$values = icct_nms_ntp_fault_values($current);
parameterCheck($values['reference_age_s'] >= 10 && $values['reference_age_s'] < 12 && $values['total_valid_rx'] === 48.0, 'Expanded alarm values not exposed');
$parameters = icct_nms_ntp_fault_parameters();
foreach (icct_nms_ntp_reading_parameters() as $key=>$unused) {
    if ($key !== 'collection_ok') parameterCheck(isset($parameters[$key]), 'Alarm parameter missing: ' . $key);
}
$starters = icct_nms_ntp_fault_default_preset();
foreach (array_diff_key(icct_nms_ntp_reading_parameters(), icct_nms_ntp_metrics()) as $key=>$unused) parameterCheck(!$starters[$key]['enabled'], 'New alarm enabled without user choice');
$rule = array_replace($starters['total_valid_rx'], ['enabled'=>true,'condition'=>'below','minimum'=>50]);
parameterCheck(icct_nms_fault_state($rule, $values['total_valid_rx']) === 'Warning', 'Expanded threshold did not trigger');
$missing = icct_nms_ntp_fault_values(array_replace($current,['status'=>'Unavailable','sample'=>null]));
parameterCheck($missing['authenticated'] === null && $missing['total_tx'] === null && $missing['collection_available'] === 0, 'Missing details fabricated');
foreach (['Jitter asymmetry: -0.50'=>'Jitter asymmetry: 0.6','Total HW TX     : 0'=>'Total HW TX     : NaN','Authenticated   : Yes'=>'Authenticated   : Maybe'] as $from=>$to) {
    try { icct_nms_ntp_peer_details(str_replace($from,$to,$peer),'192.0.2.1'); throw new LogicException('Invalid peer field accepted'); }
    catch (RuntimeException $expected) {}
}
echo 'PASS: ' . count(icct_nms_ntp_reading_parameters()) . " reading parameters, complete peer metadata, units, flags, alarms and missing-value semantics.\n";
