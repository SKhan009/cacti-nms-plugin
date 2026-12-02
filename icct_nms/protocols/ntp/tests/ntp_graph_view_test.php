<?php
require_once __DIR__ . '/../services/ntp_graph_view.php';
$binding = ['graph_ids' => '[11,13,99]', 'settings_json' => '{}'];
$queries = 0;
function db_fetch_row_prepared($sql, $args) { return $GLOBALS['binding']; }
function db_fetch_assoc_prepared($sql, $args) {
    $GLOBALS['queries']++;
    if ($args[0] !== 2 || count($args) !== 18) throw new RuntimeException('Graph lookup must be device-scoped with all 17 native template hashes.');
    return [['id'=>11],['id'=>12],['id'=>13],['id'=>99]];
}
function checkGraphView($condition, $message) { if (!$condition) throw new RuntimeException($message); }
$authorized = [
    ['local_graph_id'=>1,'title_cache'=>'CPU'],
    ['local_graph_id'=>11,'title_cache'=>'Offset'],
    ['local_graph_id'=>12,'title_cache'=>'Unsupported or unselected'],
    ['local_graph_id'=>13,'title_cache'=>'Delay'],
];
$visible = icct_nms_ntp_filter_device_graphs(2, $authorized);
checkGraphView(array_column($visible, 'local_graph_id') === [1,11,13], 'Must preserve non-NTP graphs and selected NTP graphs; never add unauthorized graph 99.');
checkGraphView(!isset($visible[0]['ntp_graph']) && $visible[1]['ntp_graph'] && $visible[2]['ntp_graph'], 'Only NTP cards should enable NTP refresh.');
$binding['graph_ids'] = '[]';
checkGraphView(array_column(icct_nms_ntp_filter_device_graphs(2,$authorized),'local_graph_id') === [1], 'Empty selection must not expose hidden native graphs.');
$binding = [];
checkGraphView(icct_nms_ntp_filter_device_graphs(2,$authorized) === $authorized, 'Devices without NTP bindings must be unchanged.');
checkGraphView(icct_nms_ntp_filter_device_graphs(2,[]) === [] && $queries === 2, 'Empty authorized list must remain empty without more graph queries.');
echo "PASS: NTP graph selection, ACL intersection, non-NTP preservation and empty/unbound cases.\n";
