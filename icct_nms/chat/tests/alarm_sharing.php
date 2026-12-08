<?php
require __DIR__.'/../services/alarms.php';
$realm=true;$queries=[];$alarmRows=[];$historyRows=[];
function api_user_realm_auth($file) { global $realm; return $realm && $file==='alarms.php'; }
function icct_nms_inventory() { return [['id'=>7,'description'=>'Allowed router','hostname'=>'192.0.2.7','snmp_community'=>'never expose']]; }
function icct_nms_device_graphs($id) { return [['local_graph_id'=>19],['local_graph_id'=>23]]; }
function db_fetch_assoc_prepared($sql,$params) { global $queries,$alarmRows,$historyRows; $queries[]=[$sql,$params]; return str_contains($sql,'FROM plugin_icct_nms_alarms WHERE')?$alarmRows:$historyRows; }
function check($ok,$message) { if(!$ok)throw new RuntimeException($message); }
function denied($call) { try{$call();}catch(InvalidArgumentException $e){return;}throw new RuntimeException('Expected rejection'); }
$realm=false;denied(fn()=>icct_chat_alarm_listing(0,'All'));check(!$queries,'Denied realm must not query alarms');
$realm=true;$data=icct_chat_alarm_listing(0,'All');
check(count($data['devices'])===1 && !isset($data['devices'][0]['snmp_community']),'Return only public picker fields');
denied(fn()=>icct_chat_alarm_listing(8,'All'));check(!$queries,'Unauthorized device must not query alarms');
denied(fn()=>icct_chat_alarm_listing(7,'invalid'));
for($i=0;$i<501;$i++)$alarmRows[]=['alarm_key'=>str_pad((string)$i,64,'0',STR_PAD_LEFT),'name'=>'Test alarm','acknowledged'=>0,'escalated'=>0];
$data=icct_chat_alarm_listing(7,'Raised');
check($queries[0][1]===[7],'Device must be a bound parameter');
check(str_contains($queries[0][0],'(graph_id=0 OR graph_id IN (19,23))'),'Restrict graph alarms to allowed graphs');
check(str_contains($queries[0][0],'AND escalated=1'),'Raised filter must apply before the result limit');
check(count($data['alarms'])===500 && $data['truncated'],'Bound output and report truncation');
check(count($queries[1][1])===500 && !in_array($alarmRows[500]['alarm_key'],$queries[1][1],true),'History must be scoped only to returned authorized alarms');
$queries=[];icct_chat_alarm_listing(7,'NotRaised');check(str_contains($queries[0][0],'AND escalated=0'),'Not raised filter');
$queries=[];icct_chat_alarm_listing(7,'All');check(!str_contains($queries[0][0],'AND escalated=') && !str_contains($queries[0][0],"state='Active'"),'All tickets includes all alarm states');
$alarmRows=[['alarm_key'=>'current','acknowledged'=>1,'escalated'=>1],['alarm_key'=>'recurred','acknowledged'=>1,'escalated'=>1],['alarm_key'=>'reset','acknowledged'=>0,'escalated'=>0]];
$event=fn($key,$id,$type,$name,$snapshot=null)=>['alarm_key'=>$key,'id'=>$id,'event'=>$type,'actor_id'=>4,'actor_name'=>$name,'note'=>'Operator note','created_at'=>'2026-12-05 20:00:00','snapshot_json'=>json_encode($snapshot)];
$historyRows=[
    $event('current',12,'Ticket progress','Operator',['ticket'=>['name'=>'Router outage','severity'=>'High','remarks'=>'Investigate','secret'=>'omit']]),
    $event('current',11,'Acknowledged','Reviewer'),$event('current',10,'Escalated','Operator'),$event('current',9,'Raised',''),
    $event('recurred',8,'Raised',''),$event('recurred',7,'Acknowledged','Old reviewer'),$event('recurred',6,'Escalated','Old operator'),
    $event('reset',5,'Acknowledged','Reviewer'),$event('reset',4,'Escalated','Operator')
];
$data=icct_chat_alarm_listing(7,'All');
check($data['alarms'][0]['acknowledgement']['actor']==='Reviewer','Acknowledgement actor');
check($data['alarms'][0]['escalation']['note']==='Operator note','Escalation remarks');
check($data['alarms'][0]['ticket_details']['name']==='Router outage' && !isset($data['alarms'][0]['ticket_details']['secret']),'Ticket metadata is projected explicitly');
foreach([1,2] as $i)check($data['alarms'][$i]['acknowledgement']===null && $data['alarms'][$i]['escalation']===null && $data['alarms'][$i]['ticket_details']===null,'Do not expose stale workflow details after recurrence or reset');
$historyRows=[$event('current',13,'Automatically acknowledged','')];$historyRows[0]['actor_id']=0;
$data=icct_chat_alarm_listing(7,'All');check($data['alarms'][0]['acknowledgement']['actor']==='Automatic (port monitor)','Automatic acknowledgement label');
echo "PASS: permissions, device/graph scope, ticket filters, bounded history, workflow metadata, recurrence and automatic acknowledgement\n";
