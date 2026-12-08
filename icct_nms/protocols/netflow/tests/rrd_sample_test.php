<?php
require __DIR__.'/../services/netflow_rrd.php';
function check($ok,$message) { if (!$ok) throw new RuntimeException($message); }
$fetch=['data_source_names'=>['bandwidth','collector_ok','flows'], 'values'=>[
    [900=>2,1200=>0,1500=>null], [900=>1,1200=>1,1500=>null], [900=>10,1200=>null,1500=>null]]];
$sample=icct_nms_netflow_rrd_sample($fetch,1300,300);
check($sample['observed_epoch']===1200 && $sample['values']['bandwidth']===0.0,'Zero must remain a reading');
check($sample['values']['flows']===null,'Do not backfill from an older interval');
check(icct_nms_netflow_rrd_sample($fetch,2000,300)['values']===[],'Stale intervals must not appear current');
check(icct_nms_netflow_rrd_sample([],1300,300)['values']===[],'No RRD must not produce zero');
$fetch['values'][0][1800]=99;
check(icct_nms_netflow_rrd_sample($fetch,1300,300)['observed_epoch']===1200,'Future interval must be excluded');
echo "PASS RRD timestamps, zero, unknown, stale and future readings\n";

$intervals = icct_nms_netflow_rrd_intervals(
    ['data_source_names'=>['bandwidth','flows','port_util_peak'], 'values'=>[
        [900=>5,1200=>0,1500=>'U',1800=>9], [900=>6,1200=>4.25,1500=>'U',1800=>42], [1200=>18],
    ]],
    ['bandwidth'=>true,'flows'=>true], 900, 1700,
);
check($intervals === ['interval'=>300, 'rows'=>[1200=>['bandwidth'=>0.0,'flows'=>4.25]]],
    'Archive must preserve zero and fractional averages, exclude unselected metrics and omit unusable intervals');
check(icct_nms_netflow_rrd_intervals([], ['bandwidth'=>true], 900, 1700) === ['interval'=>null, 'rows'=>[]],
    'No archive must produce an empty report');
echo "PASS paginated graph source values retain timestamps, scope, and unknown readings\n";

require_once __DIR__ . '/../../../fcaps/services/fcaps_service.php';
$warning = ['enabled'=>true, 'source'=>'rrd', 'template_id'=>4, 'metric_id'=>9, 'condition'=>'above',
    'minimum'=>null, 'maximum'=>3, 'severity'=>'Warning', 'name'=>'Bandwidth warning'];
$critical = array_replace($warning, ['maximum'=>10,'severity'=>'Critical','name'=>'Bandwidth critical']);
$unselected = array_replace($critical, ['template_id'=>5,'maximum'=>1,'name'=>'Other graph']);
$disabled = array_replace($critical, ['enabled'=>false,'maximum'=>0,'name'=>'Disabled graph rule']);
$mapped = [
    ['graph_template_id'=>4,'metric_id'=>9,'data_source_name'=>'bandwidth'],
    ['graph_template_id'=>5,'metric_id'=>9,'data_source_name'=>'flow_age'],
];
$alarmRules = icct_nms_netflow_archive_alarm_rules([$warning,$critical,$disabled,$unselected], $mapped, ['bandwidth'=>true]);
check($alarmRules === ['bandwidth'=>[$warning,$critical]], 'Only enabled rules on the selected graph template and field may highlight readings');
check(icct_nms_fault_threshold_matches(['bandwidth'=>12], $alarmRules) ===
    ['bandwidth'=>['severity'=>'Critical','rule'=>'Bandwidth critical']], 'Use the highest matching severity');
check(icct_nms_fault_threshold_matches(['bandwidth'=>3], $alarmRules) === [] &&
    icct_nms_fault_threshold_matches(['bandwidth'=>null], $alarmRules) === [],
    'A strict boundary and missing values must remain uncolored');
echo "PASS NetFlow archive alarm severity, graph scope and unknown readings\n";
