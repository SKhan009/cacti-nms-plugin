<?php
require __DIR__.'/../services/polling_schedule.php';
function expectSchedule($ok,$why){if(!$ok)throw new RuntimeException($why);}
$run=static function($args){
 if($args[0]==='list-units')return json_encode([['unit'=>'cacti-poller.timer'],['unit'=>'other.timer']]);
 if($args[2]==='--property=Triggers')return str_replace('.timer','.service',$args[1]);
 if($args[2]==='--property=ExecStart')return $args[1]==='cacti-poller.service'?'{ path=/usr/bin/php ; argv[]=/usr/bin/php /var/www/html/cacti/poller.php --force ; }':'/another/cacti/poller.php';
 return 'OnCalendar=*:0/5';
};
$result=icct_nms_polling_timers('/var/www/html/cacti',$run);
expectSchedule($result['checked']&&count($result['timers'])===1&&$result['timers'][0]['force'],'Detect matching forced timer without unrelated installations');
expectSchedule(icct_nms_polling_timers('/var/www/html/cacti',fn($args)=>'[]')===['checked'=>true,'timers'=>[]],'Empty active inventory');
expectSchedule(icct_nms_polling_timers('/var/www/html/cacti',fn($args)=>'')===['checked'=>false,'timers'=>[]],'Unavailable systemd must remain unchecked');
echo "PASS: matching Cacti timers, unrelated installations and unavailable systemd\n";
