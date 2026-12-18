<?php
require_once __DIR__ . '/../../inventory/services/configured_readings.php';
function icct_nms_snmp_oid($oid): string {
    $oid = ltrim(trim((string)$oid), '.');
    return preg_match('/^[0-9]+(?:\.[0-9]+)+$/D', $oid) ? $oid : '';
}
function check_readings($condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
check_readings(icct_nms_reading_oid('.1.3.06.1.0') === '.1.3.6.1.0', 'canonical OID');
check_readings(icct_nms_reading_oid('not an OID') === '', 'invalid OID');
$fetch = ['data_source_names'=>['value'], 'values'=>[[1000=>null, 940=>15, 1060=>60]]];
check_readings(icct_nms_reading_latest($fetch,'value',1000,60)['status'] === 'No data', 'latest unknown must not reuse older good sample');
$fetch['values'][0][1000] = 0;
check_readings(icct_nms_reading_latest($fetch,'value',1000,60)['value'] === 0.0, 'zero is a real sample');
$fetch['values'][0] = [700=>12];
check_readings(icct_nms_reading_latest($fetch,'value',1000,60)['status'] === 'Stale', 'stale at one-minute polling');
check_readings(icct_nms_reading_latest($fetch,'value',1000,300)['status'] === 'Fresh', 'five-minute source has its own cadence');
$rows = [];
$base = ['key'=>'.1.3.6.1.0','status'=>'No data','sample_time'=>900,'raw_value'=>null,'raw_time'=>0];
$configuration = ['graph_id'=>1,'local_data_id'=>10,'metric'=>'value'];
icct_nms_merge_configured_reading($rows,$base,$configuration,[1=>['state'=>'Unknown']]);
$fresh = array_replace($base,['status'=>'Fresh','sample_time'=>1000,'value'=>42.0]);
icct_nms_merge_configured_reading($rows,$fresh,['graph_id'=>2,'local_data_id'=>11,'metric'=>'value'],[1=>['state'=>'Normal'],2=>['state'=>'Warning']]);
check_readings(count($rows)===1 && count($rows[$base['key']]['configurations'])===2, 'same full OID dedups across graph aliases');
check_readings(count($rows[$base['key']]['rules'])===2 && $rows[$base['key']]['status']==='Fresh', 'distinct rules retained');
icct_nms_merge_configured_reading($rows,array_replace($fresh,['key'=>'.1.3.6.1.2']),$configuration,[]);
check_readings(count($rows)===2, 'different indexed OIDs stay distinct');
echo "Configured readings tests passed\n";
