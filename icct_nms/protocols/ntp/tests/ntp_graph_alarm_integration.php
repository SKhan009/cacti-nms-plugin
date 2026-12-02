<?php
// The native fixture verifies the explicitly marked disposable Cacti root/database.
require __DIR__ . '/ntp_native_integration.php';
require_once __DIR__ . '/../../../shared/services/bootstrap.php';
require_once __DIR__ . '/../../../graphs/services/graph_service.php';
$catalogue=icct_nms_fault_catalogue();
$metric=array_values(array_filter($catalogue,fn($r)=>$r['protocol']==='ntp' && $r['data_source_name']==='absolute_offset_ms'))[0]??[];
nativeCheck((bool)$metric,'NTP graph/data source absent from shared alarm catalogue');
$existing=icct_nms_fault_rules($id);
$rule=['source'=>'rrd','template_id'=>(int)$metric['template_id'],'metric_id'=>(int)$metric['metric_id'],
 'name'=>'QA NTP graph offset','parameter'=>'absolute_offset_ms','units'=>'ms','condition'=>'above','maximum'=>10,
 'scale'=>1,'severity'=>'Warning','enabled'=>true,'email'=>false,'audio'=>false];
icct_nms_save_faults($id,['fault_source'=>'rrd','fault_rules'=>json_encode([$rule])]);
$withGraph=icct_nms_fault_rules($id);$index=array_key_last($withGraph);$rule=$withGraph[$index];
nativeCheck($rule['source']==='rrd','Graph alarm was stored using a separate NTP path');
nativeCheck(array_slice($withGraph,0,count($existing))===$existing,'Saving graph alarm changed existing NTP rules');
// Recreate only this disposable fixture RRD to exercise measured high/healthy/unknown values
// at the same current interval, without waiting for three real polling cycles.
$writeFixture=function($offset)use($path,$source,$values,$step,$root){
 nativeCheck(str_starts_with(realpath(dirname($path)),realpath($root).'/'),'Refusing to alter an RRD outside disposable Cacti');
 if(is_file($path))unlink($path);
 $sample=array_map(fn($v)=>$v===null?'U':$v,$values);$sample['absolute_offset_ms']=$offset;
 $at=intdiv(time(),$step)*$step;
 rrdtool_function_update([$path=>['local_data_id'=>$source,'times'=>[$at-3*$step=>$sample,$at-2*$step=>$sample,$at-$step=>$sample,$at=>$sample]]]);
};
$observe=function()use($id,$index){
 // Each fixture observation represents a new poller request.
 $GLOBALS['icct_nms_rrd_fetches']=[];
 icct_backend_collect_faults();
 $snapshot=json_decode(db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['fault_status_'.$id]),true);
 $rows=array_values(array_filter($snapshot['results']??[],fn($r)=>(int)$r['rule']===$index));
 nativeCheck(count($rows)===1 && $rows[0]['graph_id']>0,'Graph rule did not bind to one local graph');
 return $rows[0];
};
$writeFixture(25);$high=$observe();nativeCheck($high['state']==='Warning' && abs($high['value']-25)<0.001,'RRD threshold did not raise');
icct_nms_alarm_record($host,$rule,$high);$key=icct_nms_alarm_key($host,$rule,$high);
nativeCheck(db_fetch_cell_prepared('SELECT state FROM plugin_icct_nms_alarms WHERE alarm_key=?',[$key])==='Active','Graph alarm not active');
$preview=icct_nms_fault_rrd_read($host,$rule['template_id'],$rule['metric_id']);nativeCheck(abs($preview[0]['value']-25)<0.001,'Shared data source preview differs from alarm');
$writeFixture('U');$unknown=$observe();nativeCheck($unknown['value']===null && $unknown['state']==='Unknown','Unknown graph value treated as zero');
icct_nms_alarm_record($host,$rule,$unknown);nativeCheck(db_fetch_cell_prepared('SELECT state FROM plugin_icct_nms_alarms WHERE alarm_key=?',[$key])==='Active','Missing graph data resolved an active alarm');
$writeFixture(0);$healthy=$observe();nativeCheck($healthy['state']==='Normal' && is_numeric($healthy['value']) && (float)$healthy['value']===0.0,'Real zero did not recover graph rule');
nativeCheck(icct_nms_alarm_key($host,$rule,$healthy)===$key,'Graph alarm identity changed');icct_nms_alarm_record($host,$rule,$healthy);
nativeCheck(db_fetch_cell_prepared('SELECT state FROM plugin_icct_nms_alarms WHERE alarm_key=?',[$key])==='Resolved','Graph alarm did not resolve');
$journal=db_fetch_assoc_prepared('SELECT event FROM plugin_icct_nms_alarm_history WHERE alarm_key=? ORDER BY id',[$key]);
nativeCheck(array_column($journal,'event')===['Raised','Resolved'],'Graph alarm journal incorrect');
echo "PASS: NTP graph → data source → shared RRD alarm save, preview, threshold, unknown-data preservation and recovery; existing reading rules retained.\n";
