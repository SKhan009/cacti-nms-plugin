<?php

/** Return the saved settings for the operator-selected local exporter. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

try {
    $id = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 16777215],
    ]);
    if ($id === false) {
        throw new InvalidArgumentException('Set ICCT_NETFLOW_HOST_ID to the numeric Cacti device ID.');
    }
    require __DIR__ . '/../../../../../include/cli_check.php';
    require_once __DIR__ . '/../../../shared/services/bootstrap.php';
    require_once __DIR__ . '/../services/netflow_service.php';
    icct_nms_backend();
    $host = db_fetch_row_prepared("SELECT poller_id FROM host WHERE id=? AND deleted='' AND disabled=''", [$id]);
    $assignment = icct_nms_netflow_assignment($id);
    if (!$host || (int) $host['poller_id'] !== icct_backend_inventory_collector_id() ||
        empty($assignment['enabled']) || !icct_backend_protocol_enabled($id, 'netflow')) {
        throw new RuntimeException('Select an enabled NetFlow device on this Cacti collector.');
    }
    if (!empty($assignment['configuration_error'])) {
        throw new RuntimeException($assignment['configuration_error']);
    }
    if ((int) $assignment['version'] !== 9) {
        throw new RuntimeException('The local capture exporter requires NetFlow v9.');
    }
    $source = filter_var($assignment['exporter_address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
    $port = filter_var($assignment['port'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 65535],
    ]);
    $collector = $assignment['collector'];
    if (!$source || !$port || !is_string($collector) ||
        (!filter_var($collector, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) &&
            !filter_var($collector, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
        throw new RuntimeException('The local exporter needs an IPv4 source, collector address, and valid UDP port.');
    }
    $destination = gethostbyname($collector);
    if (!filter_var($destination, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        throw new RuntimeException('The saved Collector Address must resolve to IPv4 on this host.');
    }
    printf("%s\t%d\t%s\n", $destination, $port, $source);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
