<?php

require dirname(__DIR__, 3) . '/shared/services/auth.php';
require_once dirname(__DIR__, 3) . '/shared/services/bootstrap.php';
try {
    icct_nms_backend();
    $id = icct_nms_id($_GET['id'] ?? 0);
    icct_backend_require_device_access($id);
    if (isset($_GET['export'])) {
        $filter = icct_nms_netflow_filter($id, $_GET);
        $breakdown = $_GET['export'] === 'breakdown';
        $events = $_GET['export'] === 'events';
        $group = $_GET['group'] ?? 'overuse';
        if (!is_string($group) || !in_array($group, ['hosts','protocols','applications','conversations','overuse'], true)) {
            throw new InvalidArgumentException('Choose a report group.');
        }
        header('Content-Type: text/csv; charset=utf-8');
        header(
            'Content-Disposition: attachment; filename="netflow-device-' .
                $id .
                ($breakdown ? '-' . $group : ($events ? '-anomalies' : '')) .
                '.csv"',
        );
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        $csvRow = static fn($row) => fputcsv(
            $out,
            array_map(
                static fn($value) => preg_match('/^[\s]*[=+@-]/', (string) $value)
                    ? "'" . $value
                    : $value,
                $row,
            ),
        );
        if ($events) {
            [$where, $args] = icct_nms_netflow_event_filter($id, $_GET, $filter);
            $csvRow(['Detected', 'Updated', 'Closed', 'Severity', 'State', 'Affected IPs', 'Why it triggered']);
            $offset = 0;
            do {
                $rows = db_fetch_assoc_prepared('SELECT e.opened_at,e.updated_at,e.closed_at,e.severity,e.state,e.message FROM plugin_icct_nms_netflow_events e WHERE ' . implode(' AND ', $where) . ' ORDER BY e.updated_at DESC,e.id DESC LIMIT 1000 OFFSET ' . $offset, $args);
                if ($rows === false) throw new RuntimeException('Unable to export anomaly history.');
                foreach ($rows as $row) {
                    $reason = $row['message'];
                    unset($row['message']);
                    $csvRow([...array_values($row), implode(', ', icct_nms_netflow_finding_ips($reason)), $reason]);
                }
                $offset += count($rows);
            } while (count($rows) === 1000 && !connection_aborted());
            fclose($out);
            exit();
        }
        if ($breakdown) {
            if ($group === 'overuse') {
                require_once __DIR__ . '/../services/netflow_rrd.php';
                $archive = icct_nms_netflow_rrd_report($id, $filter['start'], $filter['end'], 'port_util_peak', null, (string) ($_GET['archive_severity'] ?? ''));
                $csvRow(['Interval end', 'Archive interval (seconds)', 'Peak monitored port utilization (%)']);
                foreach ($archive['rows'] as $row) {
                    $csvRow([date('c', $row['epoch']), $archive['interval'], $row['values']['port_util_peak']]);
                }
                fclose($out);
                exit();
            }
            $expression = icct_nms_netflow_report_expressions()[$group];
            $talkers = $group === 'hosts';
            $label = ['protocols'=>'Protocols', 'applications'=>'Applications', 'conversations'=>'Conversations'][$group] ?? '';
            $allMatches = ($_GET['all_matches'] ?? '') === '1';
            $limit = $allMatches ? 1000 : $filter['top_n'];
            $total = (float) db_fetch_cell_prepared('SELECT SUM(bytes) FROM plugin_icct_nms_netflow_flows WHERE ' . $filter['where'], $filter['args']);
            $seconds = max(1, $filter['end'] - $filter['start']);
            $columns = $talkers ? ['IP address', 'Role', 'Last seen'] : ['Group', 'Entry'];
            $csvRow(array_merge($columns, ['Bytes', 'Packets', 'Flows', 'Average Mbps', 'Traffic share %', 'Period start', 'Period end', 'Interface index', 'Direction']));
            $offset = 0;
            do {
                $rows = icct_nms_netflow_rank_rows($filter, $expression, $limit, $offset);
                foreach ($rows as $row) {
                    $entry = $talkers
                        ? [$row['label'], $row['talker_role'], $row['last_epoch'] ? date('c', (int) $row['last_epoch']) : '']
                        : [$label, $row['label']];
                    $csvRow(array_merge($entry, [$row['bytes'], $row['packets'], $row['flows'], $row['bytes'] * 8 / $seconds / 1000000,
                        $total > 0 ? $row['bytes'] * 100 / $total : 0, date('c', $filter['start']), date('c', $filter['end']),
                        $filter['interface']['index'] ?: 'All', $_GET['interface_direction'] ?? 'both']));
                }
                $offset += count($rows);
            } while ($allMatches && count($rows) === $limit && !connection_aborted());
            fclose($out);
            exit();
        }
        $columns = [
            'first_seen',
            'last_seen',
            'version',
            'src_addr',
            'src_port',
            'dst_addr',
            'dst_port',
            'protocol',
            'input_if',
            'output_if',
            'bytes',
            'packets',
            'traffic_scope',
            'application',
            'application_basis',
            'sampled',
        ];
        fputcsv($out, $columns);
        $offset = 0;
        do {
            $rows = db_fetch_assoc_prepared(
                'SELECT ' .
                    implode(',', $columns) .
                    ' FROM plugin_icct_nms_netflow_flows WHERE ' .
                    $filter['where'] .
                    ' ORDER BY last_seen DESC,id DESC LIMIT 1000 OFFSET ' .
                    $offset,
                $filter['args'],
            );
            foreach ($rows as $row) {
                $csvRow(array_values($row));
            }
            $offset += count($rows);
        } while (count($rows) === 1000 && !connection_aborted());
        fclose($out);
        exit();
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $result = isset($_GET['reception'])
        ? icct_nms_netflow_reception($id, true)
        : icct_nms_netflow_read($id, $_GET);
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => $e->getMessage()]);
}
