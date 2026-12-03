<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../../presets/services/type_selections.php';
$meta = []; $items = []; $writes = []; $serial = 90;
function icct_backend_require_management($realm) { if ($realm !== 23) throw new Exception('Wrong realm'); }
function icct_backend_topology_integer($value,$min,$max,$label) {
    if (!is_scalar($value) || !ctype_digit((string)$value) || (int)$value<$min || (int)$value>$max) throw new InvalidArgumentException($label);
    return (int)$value;
}
function db_fetch_cell_prepared($sql,$args) {
    if (strpos($sql,'SELECT meta_value') === 0) return $GLOBALS['meta'][$args[0]] ?? '';
    return in_array((int)$args[0], [1,2,3,91],true) ? $args[0] : false;
}
function db_fetch_assoc_prepared($sql,$args) { return $GLOBALS['items'][$args[0]] ?? []; }
function sql_save($row,$table) { $GLOBALS['writes'][]=[$table,$row]; return ++$GLOBALS['serial']; }
function icct_backend_category_execute($sql,$args=[]) {
    if (strpos($sql,'INSERT INTO plugin_icct_nms_meta') === 0) $GLOBALS['meta'][$args[0]]=$args[1];
    $GLOBALS['writes'][]=[$sql,$args];
}
function checkSelection($ok,$why) { if (!$ok) throw new RuntimeException($why); }
checkSelection(icct_nms_type_selected_ids(['automation_rule_id'=>2],'automation_rule_ids','automation_rule_id') === [2], 'Legacy choice retained');
$input=['automation_rule_ids_present'=>1,'automation_rule_ids'=>['2','1','2'],
    'graph_rule_ids_present'=>1,'graph_rule_ids'=>['1','3'], 'snmp_ids_present'=>1,'snmp_ids'=>['1']];
$type=icct_nms_type_store_selections(['protocols'=>['snmp']],$input);
checkSelection($type['automation_rule_ids'] === [2,1] && $type['graph_rule_ids'] === [1,3] && $type['snmp_ids'] === [1], 'All selections saved without duplicates');
checkSelection($type['automation_rule_id'] === 2, 'First selection supplies single-device fallback');
checkSelection(icct_nms_type_store_selections($type, ['automation_rule_ids_present'=>1])['automation_rule_ids'] === [], 'Clear is persisted');
checkSelection(icct_nms_type_store_selections($type, []) === $type, 'Omitted control retains selections');
foreach ([['999'], ['1 OR 1=1'], '1', [[1]]] as $bad) {
    try { icct_nms_type_validate_selection($bad,'automation_templates'); throw new RuntimeException('Invalid selection accepted'); }
    catch (InvalidArgumentException $e) {}
}
$items=[1=>[['id'=>4,'snmp_id'=>1,'sequence'=>1,'snmp_version'=>2,'snmp_timeout'=>500,'snmp_retries'=>1,'snmp_community'=>'test-a']],
    2=>[['id'=>5,'snmp_id'=>2,'sequence'=>1,'snmp_version'=>2,'snmp_timeout'=>500,'snmp_retries'=>1,'snmp_community'=>'test-b']]];
$type['name']='Test';
$disabled = icct_nms_type_store_selections(['protocols'=>[], 'configured_protocols'=>['snmp']], $input);
checkSelection($disabled['snmp_ids'] === [1], 'Disabled SNMP retains selected options');
checkSelection(icct_nms_type_snmp_bundle('disabled',$disabled) === 0 && !$writes, 'Disabled SNMP cannot enable native polling');

try {
    icct_nms_type_validate_selection(['1','2'], 'automation_snmp');
    throw new RuntimeException('Multiple SNMP presets accepted');
} catch (InvalidArgumentException $expected) {}
checkSelection(icct_nms_type_snmp_bundle('single', $type) === 1, 'Single preset should use the native ID');
// Previously saved bundles remain readable without an unsolicited data migration.
$type['snmp_ids'] = [1,2];
checkSelection(icct_nms_type_snmp_bundle('test',$type) === 91, 'Combined native set created');
$saved=array_values(array_filter($writes,static fn($row)=>$row[0]==='automation_snmp_items'));
checkSelection(count($saved)===2 && $saved[0][1]['snmp_community']==='test-a' && $saved[1][1]['snmp_community']==='test-b', 'Both credential sets reach native polling');
checkSelection($saved[0][1]['sequence']===1 && $saved[1][1]['sequence']===2, 'Polling order retained');
$count=count($writes); icct_nms_type_snmp_bundle('test',$type);
checkSelection(count($writes)===$count, 'Unchanged sources do not rewrite credentials');
$items[2][0]['snmp_community']='test-updated'; icct_nms_type_snmp_bundle('test',$type);
checkSelection(count($writes)>$count, 'Changes in source presets refresh native bundle');
echo "PASS: Multiple selections, legacy fallback, clear, validation and combined native SNMP refresh.\n";
