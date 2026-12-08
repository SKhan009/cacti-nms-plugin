<?php
require_once __DIR__ . '/netflow_templates.php';
require_once __DIR__ . '/../../shared/services/template_selection.php';

/** Compatibility follows data-source dependencies, never display names. */
function icct_nms_netflow_template_catalogue(): array
{
    global $config;
    $out=icct_nms_protocol_template_catalogue();
    $data=icct_nms_netflow_template_hash('data');
    foreach ($out['data'] as $hash=>&$item) $item['compatible']=$hash===$data;
    unset($item);
    foreach ($out['graphs'] as &$item) $item['compatible']=count($item['requires'])>0 && !array_diff($item['requires'],[$data]);
    unset($item);
    foreach ($out['queries'] as $hash=>&$item) {
        $path=(string)db_fetch_cell_prepared('SELECT xml_path FROM snmp_query WHERE id=?',[$item['id']]);
        // Interface discovery supports port correlation; flow measurements use the native script query.
        $item['compatible']=$hash===icct_nms_netflow_template_hash('query') || preg_match('~(?:^|/)snmp_queries/interface\.xml$~',$path)===1;
    }
    unset($item);
    $out['devices']=[];
    foreach (db_fetch_assoc("SELECT id,hash,name FROM host_template WHERE hash<>'' ORDER BY name,id") as $row) {
        $graphs=db_fetch_assoc_prepared('SELECT gt.hash FROM host_template_graph h JOIN graph_templates gt ON gt.id=h.graph_template_id WHERE h.host_template_id=?',[$row['id']]);
        $queries=db_fetch_assoc_prepared('SELECT q.hash FROM host_template_snmp_query h JOIN snmp_query q ON q.id=h.snmp_query_id WHERE h.host_template_id=?',[$row['id']]);
        $compatible=count($graphs)>0;
        foreach ($graphs as $graph) $compatible=$compatible && ($out['graphs'][$graph['hash']]['compatible'] ?? false);
        foreach ($queries as $query) $compatible=$compatible && ($out['queries'][$query['hash']]['compatible'] ?? false);
        $out['devices'][$row['hash']]=['id'=>(int)$row['id'],'name'=>$row['name'],'url'=>$config['url_path'].'host_templates.php?action=edit&id='.(int)$row['id'],'requires'=>[],'compatible'=>$compatible];
    }
    foreach ($out as &$items) foreach ($items as &$item) {
        $item['reason']=$item['compatible'] ? '' : 'Not compatible with NetFlow collection';
    }
    unset($items,$item);
    return $out;
}
function icct_nms_netflow_default_selection(): array
{
    return ['devices'=>[icct_nms_netflow_template_hash('device')],
        'data'=>[icct_nms_netflow_template_hash('data')],
        'graphs'=>array_map(static fn($metric)=>icct_nms_netflow_template_hash('graph:'.$metric),array_keys(icct_nms_netflow_metrics())),
        'queries'=>[icct_nms_netflow_template_hash('query')]];
}
function icct_nms_netflow_validate_selection($json): array
{
    if (!is_string($json) || strlen($json)>131072) throw new InvalidArgumentException('Invalid template selection.');
    try { $values=json_decode($json,true,8,JSON_THROW_ON_ERROR); } catch (JsonException $e) { throw new InvalidArgumentException('Invalid template selection.'); }
    if (!is_array($values)) throw new InvalidArgumentException('Invalid template selection.');
    // Older saved presets predate the device selector.
    $devices=$values['devices'] ?? [icct_nms_netflow_template_hash('device')];
    unset($values['devices']);
    $out=icct_nms_protocol_validate_template_selection(json_encode($values,JSON_THROW_ON_ERROR));
    if (!is_array($devices) || count($devices)!==1 || !is_string($devices[0] ?? null)) throw new InvalidArgumentException('Select exactly one NetFlow device template.');
    $out['devices']=array_values($devices);
    $catalogue=icct_nms_netflow_template_catalogue();
    foreach ($out as $kind=>$hashes) foreach ($hashes as $hash) {
        if (empty($catalogue[$kind][$hash]['compatible'])) throw new InvalidArgumentException('The selected '.$kind.' item is not compatible with NetFlow collection.');
    }
    return $out;
}
