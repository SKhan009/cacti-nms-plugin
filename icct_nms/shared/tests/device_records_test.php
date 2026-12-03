<?php

// Template regression: permission gates, owner/device isolation, pagination and escaping.
$id = 2;
$_SESSION = ['sess_user_id' => 7];
$_GET = ['changes_page' => 99999, 'diagnostics_page' => 2, 'diagnostics_size' => 25];
$management = true;
$diagnosticAccess = true;
$queries = [];
function is_realm_allowed($realm)
{
    global $management;
    return $management;
}
function html_escape($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
require_once __DIR__ . '/../services/bootstrap.php';
$display = static fn($v) => icct_nms_h($v ?: '—');
function icct_backend_diag_authorize_job($job)
{
    global $diagnosticAccess;
    if (!$diagnosticAccess) {
        throw new RuntimeException('Denied');
    }
    if ($job !== ['host_id' => 2, 'user_id' => 7]) {
        throw new Exception('Bad owner');
    }
}
function icct_backend_diag_labels()
{
    return ['ping' => 'Ping ICMP'];
}
function db_fetch_cell_prepared($sql, $args)
{
    global $queries;
    $queries[] = [$sql, $args];
    return 51;
}
function db_fetch_assoc_prepared($sql, $args)
{
    global $queries;
    $queries[] = [$sql, $args];
    if (str_contains($sql, 'plugin_icct_nms_port_alarm_events')) {
        return [
            [
                'id' => 1,
                'created_at' => 'now',
                'port_name' => 'Port 1',
                'if_index' => 1,
                'event' => 'changed',
                'severity_before' => 'Normal',
                'severity_after' => 'Warning',
                'state_after' => 'Down',
                'admin_status' => 1,
                'oper_status' => 2,
            ],
        ];
    }
    if (str_contains($sql, 'meta_value')) {
        return [
            [
                'meta_value' => json_encode([
                    'time' => 'now',
                    'user' => 'admin',
                    'action' => 'Saved',
                    'changes' => ['name' => ['before' => 'old', 'after' => '<script>bad</script>']],
                    'snapshot' => ['name' => 'saved'],
                ]),
            ],
        ];
    }
    return [
        [
            'id' => 1,
            'tool' => 'ping',
            'status' => 'complete',
            'requested_at' => 'now',
            'started_at' => 'now',
            'finished_at' => 'now',
            'request_json' => json_encode(['hostname' => '<script>target</script>']),
            'result_json' => json_encode(['output' => '<img src=x onerror=alert(1)>']),
        ],
    ];
}
// Includes use caller scope for device and display variables.
function captureRecords($section = 'records')
{
    global $id, $display;
    ob_start();
    include __DIR__ . '/../../inventory/templates/device_' . $section . '.php';
    return ob_get_clean();
}
$html = captureRecords();
assert(str_contains($html, 'OFFSET 50') === false); // SQL must not leak into presentation.
assert(!str_contains($html, 'Configuration snapshot'));
foreach ($queries as [$sql, $args]) {
    if (str_contains($sql, 'meta_key') && ($args[1] ?? '') === 'configuration_history_2_') {
        assert(str_contains($sql, 'JSON_LENGTH'));
        assert(str_contains($sql, 'Initial baseline'));
    }
}
assert(str_contains($html, '&lt;script&gt;'));
assert(!str_contains($html, 'Diagnostic readings'));
assert(str_contains($html, 'Page 6 of 6'));
$html = captureRecords('diagnostics');
assert(str_contains($html, '&lt;img'));
assert(str_contains($html, 'data-log-status="complete"'));
assert(str_contains($html, '#view-diagnostics'));
assert(!str_contains($html, '<p>Your saved diagnostic'));
assert(
    preg_match(
        '/<select name="diagnostics_page">.*?<option\s+selected>2<\/option>.*?<\/select>/s',
        $html,
    ) === 1,
);
assert(str_contains($html, 'of 3 pages'));
foreach ($queries as [$sql, $args]) {
    if (str_contains($sql, 'diagnostic_jobs')) {
        assert($args === [2, 7]);
    }
    if (
        str_starts_with($sql, 'SELECT meta_value') &&
        ($args[1] ?? '') === 'configuration_history_2_'
    ) {
        assert(str_contains($sql, 'OFFSET 50'));
        assert(str_contains($sql, 'LIMIT 10'));
    }
    if (str_contains($sql, 'result_json')) {
        assert(str_contains($sql, 'OFFSET 25'));
    }
}
$diagnosticAccess = false;
$queries = [];
$html = captureRecords('diagnostics');
assert(!str_contains($html, 'View result'));
foreach ($queries as [$sql, $args]) {
    assert(!str_contains($sql, 'diagnostic_jobs'));
}
$management = false;
$queries = [];
$html = captureRecords();
assert(str_contains($html, 'permission'));
assert(!$queries);
echo "PASS: Diagnostic tab, status colours, tooltips, records permissions, owner/device scope, escaped output, change-only history and independent pagination\n";

// General Diagnosis uses the same renderer with a fixed owner/host scope and its own route.
function captureGeneralRecords()
{
    global $display;
    $diagnosticHostId = 0;
    $owner = (int) $_SESSION['sess_user_id'];
    $diagnosticAction = 'inventory/diagnostics/controllers/general_diagnosis.php';
    $baseParams = ['tab' => 'records'];
    ob_start();
    include __DIR__ . '/../../inventory/templates/diagnostic_records.php';
    return ob_get_clean();
}
$_GET = ['diagnostics_method' => 'ping', 'diagnostics_status' => 'complete',
    'diagnostics_from' => '2026-12-01', 'diagnostics_until' => '2026-12-03',
    'diagnostics_size' => 25, 'diagnostics_target' => 999, 'host_id' => 999, 'user_id' => 999];
$queries = [];
$html = captureGeneralRecords();
assert(str_contains($html, '&lt;script&gt;target&lt;/script&gt;'));
assert(str_contains($html, 'name="tab" value="records"'));
assert(str_contains($html, 'general_diagnosis.php#view-diagnostics'));
assert(str_contains($html, '51–51'));
assert(str_contains($html, 'Raw data'));
foreach ($queries as [$sql, $args]) {
    assert($args === [0, 7, 'ping', 'complete', '2026-12-01 00:00:00', '2026-12-03 23:59:59']);
    assert(str_contains($sql, 'WHERE host_id=? AND user_id=?'));
    if (str_contains($sql, 'result_json')) assert(str_contains($sql, 'LIMIT 25 OFFSET 50'));
}
$_GET = ['diagnostics_size' => '100; DROP TABLE', 'diagnostics_page' => -1,
    'diagnostics_method' => 'bogus', 'diagnostics_from' => '2026-02-31'];
$queries = [];
captureGeneralRecords();
foreach ($queries as [$sql, $args]) {
    assert($args === [0, 7]);
    if (str_contains($sql, 'result_json')) assert(str_contains($sql, 'LIMIT 10 OFFSET 0'));
}
echo "PASS: General records owner isolation, filter bindings, target escaping, route retention and bounded pagination\n";
