<?php
require __DIR__.'/../services/netflow_query.php';
require __DIR__.'/../services/netflow_templates.php';
function catalogueCheck($ok,$message) { if (!$ok) throw new RuntimeException($message); }
$query=new DOMDocument(); $query->loadXML(icct_nms_netflow_query_xml());
$xpath=new DOMXPath($query); $outputs=[];
foreach ($xpath->query('/interface/fields/*[direction="output"]') as $field) $outputs[]=$field->nodeName;
catalogueCheck($outputs===array_keys(icct_nms_netflow_metrics()),'Query fields differ from script outputs');
$template=new DOMDocument(); $template->loadXML(icct_nms_netflow_template_xml());
$xpath=new DOMXPath($template);
foreach (icct_nms_netflow_metrics() as $name=>$definition) {
    catalogueCheck($xpath->query('//data_name[text()="'.$name.'"]')->length===1,'Missing/duplicate script field '.$name);
    catalogueCheck($xpath->query('//data_source_name[text()="'.$name.'"]')->length===1,'Missing/duplicate RRD field '.$name);
    $hash=icct_nms_netflow_template_hash('graph:'.$name);
    catalogueCheck($xpath->query('/cacti/hash_000103'.$hash)->length===1,'Missing graph '.$name);
}
catalogueCheck(substr_count(icct_nms_netflow_output([]),':U')===count($outputs),'Missing data must remain unknown for every output');
echo "PASS script, query, RRD and graph metric catalogue consistency\n";
