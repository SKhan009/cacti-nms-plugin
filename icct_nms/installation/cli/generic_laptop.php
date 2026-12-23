<?php
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 4) . '/include/cli_check.php';
require_once __DIR__ . '/../services/generic_laptop.php';
try {
    $id = icct_install_generic_laptop(in_array('--install', $argv, true));
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
if (!$id) {
    fwrite(STDERR, "Run this installer on the main Cacti poller.\n");
    exit(1);
}
echo "Generic Laptop - NMS ready (device template ID $id).\n";

foreach (db_fetch_assoc_prepared('SELECT g.name FROM host_template_graph h JOIN graph_templates g ON g.id=h.graph_template_id WHERE h.host_template_id=?', [$id]) as $row) {
    echo 'Graph preset: ' . $row['name'] . PHP_EOL;
}
foreach (db_fetch_assoc_prepared('SELECT q.name FROM host_template_snmp_query h JOIN snmp_query q ON q.id=h.snmp_query_id WHERE h.host_template_id=?', [$id]) as $row) {
    echo 'Data query: ' . $row['name'] . PHP_EOL;
}
foreach (db_fetch_assoc_prepared("SELECT description FROM host WHERE host_template_id=? AND deleted=''", [$id]) as $row) {
    echo 'Assigned device: ' . $row['description'] . PHP_EOL;
}
