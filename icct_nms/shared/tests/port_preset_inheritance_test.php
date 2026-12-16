<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../../ports/services/backend/ports.php';
require __DIR__ . '/../../ports/services/port_monitoring_service.php';
set_error_handler(static function ($n, $m, $f, $l) { throw new ErrorException($m, 0, $n, $f, $l); });
$meta = [];
function db_fetch_cell_prepared($sql, $args) { return $GLOBALS['meta'][$args[0]] ?? ''; }
function db_fetch_row_prepared($sql, $args) { return ['category_id'=>1, 'device_type'=>'Switch']; }
function verifyPort($ok, $message) { if (!$ok) throw new RuntimeException($message); }
$rule = ['name'=>'Port 1', 'alarm'=>true, 'cnms'=>false, 'oper_severity'=>'Critical', 'admin_severity'=>'Warning'];
$type = icct_nms_validate_type_ports(json_encode(['enabled'=>true, 'ports'=>[
    'slot:1'=>$rule, 'slot:2'=>array_replace($rule, ['name'=>'Port 2','oper_severity'=>'Major']),
]]), 12);
$meta['device_type_profiles'] = json_encode([['category_id'=>1,'name'=>'Switch','port_settings'=>$type]]);
$view = ['ports'=>[
    ['index'=>101,'name'=>'Gi1/0/1','type'=>6,'admin'=>1,'oper'=>2],
    ['index'=>102,'name'=>'Gi1/0/2','type'=>6,'admin'=>2,'oper'=>2],
]];
$settings = icct_nms_port_monitoring(7, $view);
verifyPort($settings['ports'][101]['oper_severity'] === 'Critical', 'Physical slot must map to discovered ifIndex');
verifyPort($settings['ports'][101]['name'] === 'Gi1/0/1', 'Discovered identity must be retained');
verifyPort(icct_nms_port_fault_state($view['ports'][0], $settings['ports'][101], true) === 'Critical', 'Operational down uses preset severity');
verifyPort(icct_nms_port_fault_state($view['ports'][1], $settings['ports'][102], true) === 'Warning', 'Admin down uses preset severity');
$meta['port_monitoring_7'] = json_encode(['enabled'=>false, 'ports'=>[
    101=>array_replace($settings['ports'][101], ['oper_severity'=>'Minor']),
]]);
$settings = icct_nms_port_monitoring(7, $view);
verifyPort(!$settings['enabled'], 'Device monitoring toggle must not be overwritten');
verifyPort($settings['ports'][101]['oper_severity'] === 'Minor', 'Device override must win');
verifyPort($settings['ports'][102]['oper_severity'] === 'Major', 'Newly discovered port must inherit despite another port override');
$ambiguous = icct_nms_port_type_defaults($type, [
    ['index'=>101,'name'=>'Gi1/0/1','type'=>6], ['index'=>201,'name'=>'Gi2/0/1','type'=>6],
]);
verifyPort($ambiguous['ports'] === [], 'Ambiguous stack port numbers must not receive guessed rules');
$meta['automation_preset_7'] = json_encode(['type'=>['category_id'=>1, 'name'=>'Switch', 'port_settings'=>$type]]);
$meta['device_type_profiles'] = '[]';
$settings = icct_nms_port_monitoring(7, $view);
verifyPort($settings['ports'][102]['oper_severity'] === 'Major', 'Discovery snapshot survives catalogue deletion');
verifyPort($settings['ports'][101]['oper_severity'] === 'Minor', 'Device override still wins over frozen preset');
verifyPort(icct_nms_onboarding_type(7, ['category_id'=>1,'device_type'=>'Other']) === null, 'Changed classification does not inherit old port preset');
echo "PASS: manual slot presets, discovered identities, alarm severities, device overrides and ambiguous mappings.\n";

$corrected = icct_nms_port_correct_rule_names(['enabled'=>true, 'ports'=>[
    1=>array_replace($rule, ['name'=>'a']),
    2=>array_replace($rule, ['name'=>'unrelated']),
]], [
    ['index'=>1,'name'=>'GigabitEthernet1/0/1','reported_name'=>'a'],
    ['index'=>2,'name'=>'GigabitEthernet1/0/2','reported_name'=>'b'],
]);
verifyPort($corrected['ports'][1]['name']==='GigabitEthernet1/0/1' &&
    $corrected['ports'][1]['alarm'] && $corrected['ports'][1]['oper_severity']==='Critical',
    'Name correction must preserve existing alarm settings');
verifyPort($corrected['ports'][2]['name']==='unrelated', 'Unrelated interface overrides must not migrate');
