#!/usr/bin/env php
<?php

if (PHP_SAPI !== 'cli') exit(1);
try {
    $opts = getopt('', ['host-id:', 'apply'], $end);
    if ($end !== count($argv)) throw new InvalidArgumentException('Usage: migrate_graphs.php [--host-id ID] [--apply]');
    require dirname(__DIR__, 5) . '/include/cli_check.php';
    require_once __DIR__ . '/../services/netflow_graph_upgrade.php';
    $apply = isset($opts['apply']);
    if ($apply && read_config_option('poller_enabled') === 'on') {
        throw new RuntimeException('Disable Cacti polling, wait for in-flight polls and flush or stop RRDcached before applying this migration.');
    }
    if (isset($opts['host-id'])) {
        $host = filter_var($opts['host-id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$host) throw new InvalidArgumentException('Provide one positive Cacti host ID.');
        $hosts = [$host];
    } else {
        $hosts = array_column(db_fetch_assoc_prepared(
            "SELECT DISTINCT dl.host_id FROM data_local dl JOIN data_template dt ON dt.id=dl.data_template_id
             JOIN host h ON h.id=dl.host_id WHERE dt.hash=? AND h.deleted='' ORDER BY dl.host_id",
            [icct_nms_netflow_template_hash('data')],
        ), 'host_id');
    }
    $failed = false;
    foreach ($hosts as $host) {
        try {
            echo json_encode(icct_nms_netflow_bind_expanded_graphs((int) $host, $apply), JSON_THROW_ON_ERROR) . PHP_EOL;
        } catch (Throwable $error) {
            $failed = true;
            fwrite(STDERR, 'Host ' . $host . ': ' . $error->getMessage() . PHP_EOL);
        }
    }
    exit($failed ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
