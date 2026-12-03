<?php
require_once __DIR__ . '/../services/ntp_presets.php';
require_once __DIR__ . '/../../../fcaps/services/fcaps_service.php';
function syncCheck($ok,$message){if(!$ok)throw new RuntimeException($message);}
$rules=icct_nms_ntp_fault_starters(100);
$rules[0]['name']='Operator offset';$rules[0]['description']='Preserved description';$rules[0]['severity']='Major';
$rules[]=['source'=>'rrd','parameter'=>'unrelated','name'=>'Unrelated alarm'];
$values=['maximum_offset_ms'=>'100','maximum_delay_ms'=>'','alarm_unsynchronized'=>'1','expected_source'=>''];
syncCheck(icct_nms_ntp_update_alarm_controls($rules,$values,$values)===$rules,'Unchanged controls changed saved rules');
$changed=icct_nms_ntp_update_alarm_controls($rules,array_replace($values,['maximum_offset_ms'=>'125']),['maximum_offset_ms'=>'125']);
syncCheck($changed[0]['maximum']===125.0 && $changed[0]['name']===$rules[0]['name'] && $changed[0]['severity']==='Major' && $changed[0]['description']===$rules[0]['description'],'Limit update lost metadata');
syncCheck(array_slice($changed,1)===array_slice($rules,1),'Other alarms changed');
$cleared=icct_nms_ntp_update_alarm_controls($rules,array_replace($values,['maximum_offset_ms'=>'']),['maximum_offset_ms'=>'']);
syncCheck(!$cleared[0]['enabled'] && icct_nms_ntp_alarm_controls($cleared)['values']['maximum_offset_ms']==='','Cleared limit did not remain disabled after reload');
$duplicates=$rules;$duplicates[]=$rules[0];
syncCheck(icct_nms_ntp_alarm_controls($duplicates)['locked']['maximum_offset_ms'],'Multiple limits are ambiguous');
try{icct_nms_ntp_update_alarm_controls($duplicates,array_replace($values,['maximum_offset_ms'=>'22']),['maximum_offset_ms'=>'22']);throw new RuntimeException('Ambiguous edit accepted');}catch(InvalidArgumentException $e){}
$custom=$rules;$custom[0]['condition']='below';syncCheck(icct_nms_ntp_alarm_controls($custom)['locked']['maximum_offset_ms'],'Custom condition must use full alarm editor');
$normalized=icct_nms_ntp_form_values(['ntp_source_addressing'=>'dhcp','server_address'=>'old.example','expected_source'=>'192.0.2.1']);
syncCheck($normalized['server_address']==='old.example' && $normalized['expected_source']==='192.0.2.1' && !isset($normalized['ntp_source_addressing']),'Legacy addressing flag cleared the fixed server');
syncCheck(in_array('graphs',icct_nms_ntp_setting_fields(),true) && in_array('retention_days',icct_nms_ntp_setting_fields(),true),'Type settings omit graph/retention values');
echo "PASS: shared NTP settings, scoped FCAPS updates, no-op preservation, custom-rule protection and fixed server preservation.\n";

$_SERVER['SERVER_ADDR'] = '192.0.2.10';
syncCheck(icct_nms_ntp_form_server_address([]) === '192.0.2.10', 'Empty fixed server must default to Cacti');
syncCheck(icct_nms_ntp_form_server_address(['server_address'=>' time.example.test ']) === 'time.example.test', 'Explicit NTP server must be preserved');
