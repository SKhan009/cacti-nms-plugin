<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../../installation/services/ssh_catalogue.php';
$health = simplexml_load_file(__DIR__.'/../../protocols/ssh/cacti/icct_nms_ssh_health_templates.xml');
$query = simplexml_load_file(__DIR__.'/../../installation/queries/ssh_health.xml');
$metrics = icct_nms_ssh_health_metrics();
$inputs = $data = $graphs = [];
foreach ($health->children() as $tag=>$node) {
    if (!str_starts_with((string)$node->name,'SSH - NMS ')) throw new Exception('Unexpected display name');
    if (isset($node->input_string)) $inputs[$tag] = base64_decode((string)$node->input_string,true);
    if (isset($node->ds)) {
        if (!isset($inputs[(string)$node->ds->data_input_id])) throw new Exception('Unknown input');
        $item = $node->items->children()[0];
        $metric = (string)$item->data_source_name;
        if ((string)$node->data->item_001->value !== $metric || (string)$query->fields->{$metric}->query_name !== $metric) throw new Exception('Query or input mismatch');
        $data[$item->getName()] = $metric;
    }
    if (isset($node->graph)) $graphs[] = $data[(string)$node->items->children()[0]->task_item_id];
}
if (count($inputs)!==1 || !str_ends_with(reset($inputs),'metrics.php <host_id> <metric>') ||
    $graphs!==array_keys($metrics) || count($data)!==count($metrics)) throw new Exception('SSH dependency mismatch');
echo "PASS: SSH input, query outputs, graph sources and alarm metrics match.\n";
