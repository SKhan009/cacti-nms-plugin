<?php

/** A separate NTP server must never inherit the collector's selected source or jitter. */
function icct_nms_ntp_local_telemetry_eligible(array $device, bool $provisioning = false): bool
{
    $server = ($device['server_address'] ?? '') ?: ($device['hostname'] ?? '');
    if ((int) ($device['server_port'] ?? 123) !== 123 || !filter_var($server, FILTER_VALIDATE_IP) ||
        !icct_nms_ntp_local_device($device, $provisioning)) {
        return false;
    }
    $endpoint = array_replace($device, ['hostname' => $server]);
    if ($provisioning) {
        return icct_nms_ntp_local_device($endpoint, true);
    }
    // At collection time prove that the queried server actually belongs to this machine.
    $address = inet_pton($server);
    if ($address === inet_pton('127.0.0.1') || $address === inet_pton('::1')) {
        return true;
    }
    foreach (function_exists('net_get_interfaces') ? (net_get_interfaces() ?: []) : [] as $interface) {
        foreach ($interface['unicast'] ?? [] as $entry) {
            if (filter_var($entry['address'] ?? '', FILTER_VALIDATE_IP) && inet_pton($entry['address']) === $address) {
                return true;
            }
        }
    }
    return false;
}

/** Pair only chrony statistics for the selected source that supplied the UDP reply. */
function icct_nms_ntp_local_telemetry(array $reply, callable $read): array
{
    if (empty($reply['synchronized'])) {
        return $reply;
    }
    try {
        $before = icct_nms_ntp_parse($read('tracking'));
        if (!$before['synchronized'] || $before['source_address'] === null ||
            $before['source_id'] !== ($reply['source_id'] ?? null)) {
            return $reply;
        }
        try {
            $stats = icct_nms_ntp_jitter($read('jitter'), $before['source_address']);
        } catch (RuntimeException $error) {
            $stats = [];
        }
        $after = icct_nms_ntp_parse($read('tracking'));
        if (!$after['synchronized'] || $after['source_id'] !== $before['source_id'] ||
            $after['source_address'] !== $before['source_address'] ||
            $after['reference_epoch'] !== $before['reference_epoch']) {
            return $reply;
        }
    } catch (RuntimeException $error) {
        return $reply;
    }

    return array_replace($reply, $stats, [
        'source_address' => $before['source_address'],
        'sync_telemetry' => 'chrony-local',
    ]);
}

/** Keep each fixed, read-only socket request within the Cacti input deadline. */
function icct_nms_ntp_local_telemetry_command(string $kind): string
{
    if (!function_exists('exec') || !is_executable('/usr/bin/timeout')) {
        throw new RuntimeException('Local chrony telemetry is unavailable.');
    }
    $command = array_merge(['/usr/bin/timeout', '--kill-after=1s', '1s'], icct_nms_ntp_command($kind));
    $lines = [];
    exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>/dev/null', $lines, $status);
    if ($status !== 0 || !$lines) {
        throw new RuntimeException('Local chrony telemetry is unavailable.');
    }
    return implode("\n", $lines);
}

/** Expose the existing jitter graph when the collector first obtains this reading. */
function icct_nms_ntp_link_jitter_graph(int $id, array $binding): void
{
    require_once __DIR__ . '/ntp_templates.php';
    $hash = icct_nms_ntp_template_hash('graph:jitter_ms');
    $settings = $binding['settings'] ?? [];
    if (empty($binding['local_data_id']) ||
        !in_array('quality', $settings['graphs'] ?? [], true) ||
        (isset($settings['template_links']) && !in_array($hash, $settings['template_links']['graphs'] ?? [], true))) {
        return;
    }
    $graph = (int) db_fetch_cell_prepared(
        'SELECT g.id FROM graph_local g JOIN graph_templates t ON t.id=g.graph_template_id
         JOIN graph_templates_item i ON i.local_graph_id=g.id JOIN data_template_rrd r ON r.id=i.task_item_id
         WHERE g.host_id=? AND t.hash=? AND r.local_data_id=? AND r.data_source_name=? ORDER BY g.id LIMIT 1',
        [$id, $hash, (int) $binding['local_data_id'], 'jitter_ms'],
    );
    $graphs = json_decode($binding['graph_ids'], true, 16, JSON_THROW_ON_ERROR);
    if ($graph && !in_array($graph, array_map('intval', $graphs), true)) {
        $graphs[] = $graph;
        icct_backend_category_execute('UPDATE plugin_icct_nms_ntp_bindings SET graph_ids=? WHERE host_id=?',
            [json_encode($graphs, JSON_THROW_ON_ERROR), $id]);
    }
}
