<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../../../../include/cli_check.php';
require_once __DIR__.'/../../shared/services/bootstrap.php';
require_once __DIR__.'/../services/ssh_install.php';
icct_nms_backend();
icct_nms_ssh_install_templates();
icct_nms_ssh_reindex_interfaces();
$query = icct_nms_ssh_interface_query();
if (!$query) throw new RuntimeException('SSH interface query missing.');
echo "SSH interface query ID ",$query,PHP_EOL;
foreach (db_fetch_assoc_prepared("SELECT h.id, h.description, COUNT(DISTINCT c.snmp_index) AS indexed
    FROM host_snmp_query q JOIN host h ON h.id=q.host_id
    LEFT JOIN host_snmp_cache c ON c.host_id=h.id AND c.snmp_query_id=q.snmp_query_id AND c.field_name='ifIndex' AND c.present=1
    WHERE q.snmp_query_id=? AND h.poller_id=? GROUP BY h.id,h.description", [$query,$config['poller_id']]) as $row) {
    echo $row['description'], ' | indexed interfaces ', $row['indexed'], PHP_EOL;
}
