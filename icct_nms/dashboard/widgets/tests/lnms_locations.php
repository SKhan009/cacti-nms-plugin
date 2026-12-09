<?php
require __DIR__.'/../../map/services/map_service.php';
require __DIR__.'/../services/lnms_service.php';
$meta=[];$writes=[];
function db_fetch_cell_prepared($sql,$params){global $meta;return $meta[$params[0]]??null;}
function db_fetch_assoc($sql){return strpos($sql,'poller')!==false?[['id'=>1],['id'=>3]]:[['id'=>7]];}
function db_execute($sql){return true;}
function icct_backend_require_management($realm){}
function icct_backend_category_execute($sql,$params){global $meta,$writes;$meta[$params[0]]=$params[1];$writes[]=$params;}
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
function denied($call){try{$call();}catch(InvalidArgumentException $e){return;}throw new RuntimeException('Expected rejection');}
$input=['poller_sites'=>[1=>7,3=>7],'poller_coordinates'=>[1=>['latitude'=>'','longitude'=>''],3=>['latitude'=>'28.65','longitude'=>'77.23']]];
icct_nms_lnms_save_sites($input);
check(icct_nms_lnms_site_assignments()===[1=>7,3=>7],'Both collectors must retain the same site');
check(icct_nms_lnms_location_overrides()===[3=>[28.65,77.23]],'Only explicit collector position must override site');
$before=count($writes);$bad=$input;$bad['poller_coordinates'][3]['latitude']=91;denied(fn()=>icct_nms_lnms_save_sites($bad));
$bad=$input;$bad['poller_coordinates'][3]['longitude']='';denied(fn()=>icct_nms_lnms_save_sites($bad));
$bad=$input;$bad['poller_coordinates'][3]['latitude']=['invalid'];denied(fn()=>icct_nms_lnms_save_sites($bad));
$bad=$input;$bad['poller_sites'][3]=0;denied(fn()=>icct_nms_lnms_save_sites($bad));
check(count($writes)===$before,'Invalid position must not change assignments');
$nodes=[['id'=>1,'status'=>'Online'],['id'=>3,'status'=>'Online']];$links=icct_nms_lnms_links($nodes,[],[]);
check(count($links)===1 && $links[0]['status']==='Up' && $links[0]['protocol']==='cacti','Collectors with no devices still have a logical connection');
$nodes[1]['status']='Offline';check(icct_nms_lnms_links($nodes,[],[])[0]['status']==='Down','Offline collector connection');
$nodes[1]['status']='Disabled';check(icct_nms_lnms_links($nodes,[],[])[0]['status']==='Disabled','Disabled collector connection');
check(icct_nms_lnms_links([$nodes[1]],[],[])===[],'Do not invent a primary outside the selected scope');
echo "PASS: shared site, distinct coordinates, invalid inputs, atomic validation and native collector connections\n";

foreach ([10,30,60,300,600] as $interval) {
    $now=time();
    check(icct_nms_lnms_poller_status(['last_update'=>date('Y-m-d H:i:s',$now-$interval)],$interval,$now)==='Online','Current collector heartbeat');
    check(icct_nms_lnms_poller_status(['last_update'=>date('Y-m-d H:i:s',$now-3*$interval-1)],$interval,$now)==='Offline','Expired heartbeat follows configured cadence');
}
echo "PASS: collector heartbeat follows configured cadence\n";
