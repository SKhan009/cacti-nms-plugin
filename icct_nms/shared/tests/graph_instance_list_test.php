<?php
require_once __DIR__.'/../../graphs/services/graph_service.php';
function expect_instance($condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$template=['id'=>21,'name'=>'Cisco - Fan Status','indexed_count'=>4,'indexed_removable'=>true,'removable'=>false,'details'=>[]];
$native=[];
for ($i=1;$i<=4;$i++) {
    $id=500+$i;
    $native[$id]=['id'=>$id,'snmp_query_id'=>7,'snmp_index'=>(string)$i,'instance_name'=>'Fan '.$i];
    $template['details'][]=['graph_id'=>$id,'settings'=>['title_cache'=>'Cisco Router - Fan Status'],'items'=>[]];
}
$rows=icct_nms_graph_list_rows([$template],$native,true);
expect_instance(count($rows)===4,'One graph list row for each individual fan');
expect_instance(array_column($rows,'instance_id')===[501,502,503,504],'Use actual native graph ids');
expect_instance($rows[2]['name']==='Cisco - Fan Status — Fan 3 (Index 3)','Actual sensor name and index');
foreach($rows as $row) {
    expect_instance($row['id']===21 && count($row['details'])===1 && $row['instance_removable'] && !$row['indexed_removable'],'Independent row, shared template');
}
$template['details']=[$template['details'][1]];
$rows=icct_nms_graph_list_rows([$template],$native,false);
expect_instance(count($rows)===1 && $rows[0]['instance_id']===502 && !$rows[0]['instance_removable'],'Unauthorized instances cannot appear or be removed');
$standalone=['id'=>22,'name'=>'Device - Uptime','details'=>[]];
expect_instance(icct_nms_graph_list_rows([$standalone],[],true)===[$standalone],'Keep standalone template rows unchanged');
echo "PASS: independent indexed graph list rows, graph identity, permissions, standalone templates.\n";
