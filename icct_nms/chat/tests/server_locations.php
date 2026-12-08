<?php
require __DIR__.'/../services/servers.php';
$config=['poller_id'=>3];
function db_fetch_assoc($sql) {
    if(str_contains($sql,'FROM poller'))return [['id'=>1,'name'=>'Main Poller','hostname'=>'cacti-rhel9.local'],['id'=>3,'name'=>'Cacti-Remote-RHEL9','hostname'=>'cacti-remote-rhel9'],['id'=>4,'name'=>'Duplicate','hostname'=>'duplicate'],['id'=>5,'name'=>'Duplicate','hostname'=>'duplicate']];
    if(str_contains($sql,'FROM sites'))return [['id'=>7,'name'=>'Delhi','latitude'=>28.6448,'longitude'=>77.216721]];
    return [['meta_key'=>'lnms_poller_sites','meta_value'=>'{"1":7,"3":7,"4":7,"5":7}'],['meta_key'=>'lnms_poller_coordinates','meta_value'=>'{"3":[28.529,77.219]}']];
}
$locations=icct_chat_server_locations(['node_id'=>'local','name'=>'Remote'],[['node_id'=>'main','name'=>'Cacti-RHEL9'],['node_id'=>'unknown','name'=>'Unknown'],['node_id'=>'duplicate','name'=>'Duplicate']]);
if(count($locations)!==2 || $locations['local']['coordinates']!==[28.529,77.219] || $locations['main']['coordinates']!==[28.6448,77.216721] || $locations['main']['site']!=='Delhi')throw new RuntimeException('Site assignment, per-poller override or ambiguous match failure');
echo "PASS: native site locations, unique peer mapping, local collector and separate coordinates\n";
