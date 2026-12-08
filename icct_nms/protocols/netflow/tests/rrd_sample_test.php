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
