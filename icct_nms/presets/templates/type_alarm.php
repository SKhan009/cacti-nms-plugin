<?php
require_once __DIR__ . '/../../shared/services/presentation.php';
$alarmGraphs = [];
foreach (db_fetch_assoc('SELECT host_template_id, graph_template_id FROM host_template_graph UNION SELECT htsq.host_template_id, sqg.graph_template_id FROM host_template_snmp_query htsq JOIN snmp_query_graph sqg ON sqg.snmp_query_id=htsq.snmp_query_id') as $link) {
    $alarmGraphs[$link['host_template_id']][] = (int) $link['graph_template_id'];
}
$alarmQueries = [];
foreach (db_fetch_assoc('SELECT DISTINCT htsq.host_template_id,sqg.graph_template_id FROM host_template_snmp_query htsq JOIN snmp_query_graph sqg ON sqg.snmp_query_id=htsq.snmp_query_id') as $link) {
    $alarmQueries[$link['host_template_id']][] = (int) $link['graph_template_id'];
}
$savedTemplate = empty($editingType['automation_rule_id']) ? 0 : (int) db_fetch_cell_prepared(
    'SELECT host_template FROM automation_templates WHERE id=?', [$editingType['automation_rule_id']]);
?>
<script type="application/json" id="alarm-template-links"><?= json_encode(['graphs'=>$alarmGraphs, 'queryGraphs'=>$alarmQueries, 'saved'=>$savedTemplate], JSON_THROW_ON_ERROR) ?></script>
<?php
(static function ($typeAlarms, $retry) {
    $id = 0;
    foreach (['fault_rules','passive_rules','netflow_rules'] as $key) {
        if (isset($retry[$key]) && is_string($retry[$key])) {
            $rows = json_decode($retry[$key], true);
            if (is_array($rows)) $typeAlarms[$key] = $rows;
        }
        $typeAlarms[$key] ??= [];
    }
    require __DIR__ . '/../../fcaps/templates/fcaps.php';
})($editingType['alarms'] ?? [], $typeValues['type_alarms'] ?? []);
