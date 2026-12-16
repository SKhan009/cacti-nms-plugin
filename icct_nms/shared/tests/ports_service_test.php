<?php

require __DIR__ . '/../../ports/services/backend/ports.php';
$snapshot = [];
$enabled = true;
$pollerSeconds = 300;
$nativeHost = [];
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
function db_fetch_row_prepared($sql, $args)
{
    global $nativeHost;
    return ($nativeHost['id'] ?? 0) === $args[0] ? $nativeHost : [];
}
function db_fetch_cell_prepared($sql, $args)
{
    global $snapshot;
    return json_encode($snapshot);
}
function read_config_option($key)
{
    return $GLOBALS['pollerSeconds'];
}
function icct_backend_protocol_enabled($id, $protocol)
{
    global $enabled;
    return $enabled;
}
function expectPorts($condition, $message)
{
    if (!$condition) {
        throw new Exception($message);
    }
}
$ports = icct_backend_ports_parse([
    'index' => [1 => '1', 2 => '2', 3 => '99'],
    'name' => [1 => '"Gi1/0/1"', 2 => 'Vlan10'],
    'admin' => [1 => 'up', 2 => 'down(2)'],
    'oper' => [1 => 'up(1)', 2 => '2'],
    'connector' => [1 => 'true', 2 => 'false'],
]);
expectPorts(
    count($ports) === 2 &&
        $ports[0]['name'] === 'Gi1/0/1' &&
        $ports[0]['connector'] === 1 &&
        $ports[1]['connector'] === 2,
    'IF-MIB parsing or connector classification failed',
);
expectPorts(icct_backend_ports_status($ports[0], true) === 'In use', 'Live link not in use');
$shortNames = icct_backend_ports_parse([
    'index'=>[1=>'1', 2=>'2', 3=>'3'],
    'name'=>[1=>'a', 2=>'Gi1/0/2', 3=>'b'],
    'description'=>[1=>'GigabitEthernet1/0/1', 2=>'GigabitEthernet1/0/2'],
]);
expectPorts($shortNames[0]['name'] === 'GigabitEthernet1/0/1' &&
    $shortNames[0]['reported_name'] === 'a' && $shortNames[0]['index'] === 1,
    'Short ifName must use same-index reported description');
expectPorts($shortNames[1]['name'] === 'Gi1/0/2' && $shortNames[2]['name'] === 'b',
    'Preserve meaningful names and never fabricate unreported names');

$restricted = icct_backend_ports_parse([
    'index' => [3 => '99'],
    'name' => [3 => 'mismatched', 7 => 'Gi1/0/7', 8 => 'No Such Instance currently exists'],
    'description' => [12 => 'eth12', '13.1' => 'invalid suffix'],
    'oper' => [7 => 'up', 12 => 'down'],
]);
expectPorts(
    array_column($restricted, 'index') === [7, 12] &&
        array_column($restricted, 'name') === ['Gi1/0/7', 'eth12'] &&
        array_column($restricted, 'oper') === [1, 2],
    'Restricted IF-MIB views lost valid rows or accepted invalid identities',
);
expectPorts(
    icct_backend_ports_status($ports[1], true) === 'Disabled',
    'Admin-down interface marked available',
);
expectPorts(
    icct_backend_ports_status(['admin' => 1, 'oper' => 2], true) === 'Available (link down)',
    'Enabled down link not available',
);
expectPorts(
    icct_backend_ports_status(['admin' => 1, 'oper' => 5], true) === 'Dormant',
    'Dormant interface misreported',
);
$host = [
    'id' => 2,
    'hostname' => 'test-host',
    'poller_id' => 1,
    'disabled' => '',
    'snmp_version' => 2,
    'snmp_community' => 'test',
];
$snapshot = [
    'time' => time(),
    'signature' => icct_backend_ports_signature($host),
    'ports' => $ports,
    'error' => '',
];
expectPorts(icct_backend_ports_view($host)['fresh'], 'Fresh observation rejected');
$nativeHost = $host;
$summary = ['id' => 2, 'hostname' => 'test-host', 'poller_id' => 1, 'disabled' => ''];
$summaryView = icct_backend_ports_view($summary);
expectPorts(
    $summaryView['fresh'] && $summaryView['ports'] === icct_backend_ports_view($host)['ports'],
    'Inventory summary lost native port readings',
);
$nativeHost['disabled'] = 'on';
expectPorts(
    !icct_backend_ports_view($summary)['fresh'],
    'Summary bypassed native disabled-device state',
);
$nativeHost = $host;
$nativeHost['snmp_version'] = 0;
expectPorts(
    !icct_backend_ports_view($summary)['fresh'],
    'Summary bypassed native SNMP disablement',
);
$nativeHost = [];
$missingView = icct_backend_ports_view($summary);
expectPorts(
    !$missingView['fresh'] && $missingView['ports'] === [],
    'Deleted device exposed cached ports',
);
$nativeHost = $host;
echo "Inventory summaries resolve native settings without warnings; disabled and missing devices stay unavailable.\n";
$snapshot['time'] = time() - 601;
expectPorts(
    !icct_backend_ports_view($host)['fresh'] &&
        icct_backend_ports_view($host)['ports'][0]['status'] === 'Unknown',
    'Stale status retained',
);
$snapshot['time'] = time();
expectPorts(
    icct_backend_ports_view(array_replace($host, ['hostname' => 'other']))['ports'] === [],
    'Different endpoint leaked old ports',
);
expectPorts(
    icct_backend_ports_view(array_replace($host, ['snmp_community' => 'other']))['ports'] === [],
    'Changed credentials retained old ports',
);
$enabled = false;
expectPorts(!icct_backend_ports_view($host)['fresh'], 'Disabled protocol reported live');
$enabled = true;
$snapshot['error'] = 'Interface discovery failed.';
expectPorts(!icct_backend_ports_view($host)['fresh'], 'Failed collection reported live');
echo "Port parsing, link states, physical connectors, stale observations and device isolation passed.\n";

$extended = icct_backend_ports_parse([
    'index' => ['7' => '7'],
    'name' => ['7' => 'Gi1/0/7'],
    'last_change' => ['7' => 'Timeticks: (12345) 0:02:03.45'],
    'bridge_ifindex' => ['2' => '7'],
    'pvid' => ['2' => '49'],
    'high_speed_mbps' => ['7' => '10000'],
]);
if (
    $extended[0]['last_change_ticks'] !== 12345 ||
    $extended[0]['bridge_port'] !== 2 ||
    $extended[0]['vlan_id'] !== 49 ||
    $extended[0]['high_speed_mbps'] !== 10000
) {
    throw new RuntimeException('Extended interface parsing failed.');
}
if (
    icct_backend_ports_ticks('1 day, 01:02:03.45') !== 9012345 ||
    icct_backend_ports_ticks('unavailable') !== null ||
    icct_backend_ports_ticks('1:1:02:03.45') !== 9012345 ||
    icct_backend_ports_ticks('0:0:00:00.00') !== 0
) {
    throw new RuntimeException('TimeTicks parsing failed.');
}
echo "Interface speeds, bridge mapping, PVID and last-change TimeTicks passed.\n";
$slots = icct_nms_port_slots(
    [
        ['index' => 101, 'name' => 'Gi1/0/1', 'type' => 6, 'status' => 'In use', 'oper' => 1],
        [
            'index' => 108,
            'name' => 'Gi1/0/8',
            'type' => 6,
            'status' => 'Available (link down)',
            'oper' => 2,
        ],
        ['index' => 200, 'name' => 'Vlan10', 'type' => 53, 'status' => 'In use'],
    ],
    12,
);
expectPorts(
    count($slots['chassis']) === 12 && count($slots['ports']) === 3,
    'Preset capacity fabricated interfaces',
);
expectPorts(
    $slots['chassis'][0]['index'] === 101 && $slots['chassis'][0]['panel_port'] === 1,
    'ifIndex confused with port number',
);
expectPorts($slots['chassis'][7]['index'] === 108, 'Observed interface lost');
expectPorts($slots['chassis'][7]['oper'] === 2, 'Observed down state lost');
$ambiguous = icct_nms_port_slots(
    [
        ['index' => 1, 'name' => 'Gi1/0/1', 'type' => 6],
        ['index' => 2, 'name' => 'Gi2/0/1', 'type' => 6],
    ],
    2,
);
expectPorts(
    !isset($ambiguous['chassis'][2]['panel_port']) && count($ambiguous['chassis']) === 4,
    'Ambiguous stacked ports incorrectly matched',
);
expectPorts(
    count(icct_nms_port_slots($ports, null)['ports']) === 2,
    'Unset capacity changed observed interfaces',
);
echo "Configured slots, missing readings, physical numbering and ambiguous mappings passed.\n";

$linux = icct_nms_port_slots(
    [
        ['index' => 1, 'name' => 'lo', 'type' => 24, 'connector' => 1],
        ['index' => 2, 'name' => 'enp0s8', 'type' => 6, 'connector' => 1],
        ['index' => 3, 'name' => 'tun0', 'type' => 6, 'connector' => 2],
    ],
    6,
);
expectPorts(
    count($linux['chassis']) === 7 &&
        $linux['chassis'][6]['name'] === 'enp0s8' &&
        count($linux['ports']) === 3,
    'Logical interfaces shown as physical sockets',
);
echo "Observed-only table and chassis exclude loopback and virtual connectors.\n";

expectPorts(
    icct_backend_ports_integer('ethernetCsmacd') === 6 &&
        icct_backend_ports_integer('softwareLoopback') === 24,
    'Cacti stripped interface type names not parsed',
);

expectPorts(
    !empty($slots['chassis'][1]['placeholder']) && !isset($slots['chassis'][1]['oper']),
    'Preset slot invented a measured status',
);

expectPorts(
    icct_nms_management_addresses([
        ['address' => '192.0.2.10', 'family' => 4],
        ['address' => '2001:db8::1', 'family' => 6],
        '192.0.2.10',
        'invalid',
        [],
    ]) === ['192.0.2.10', '2001:db8::1'],
    'Structured LLDP/CDP management addresses lost or invalid addresses accepted',
);
echo "Structured and legacy neighbour management addresses passed.\n";

$evidence = [
    'endpoints' => [
        ['mac' => '00:11:22:33:44:55', 'ips' => ['192.0.2.7'], 'vlans' => [10, 20]],
        ['mac' => '00:11:22:33:44:66', 'ips' => [], 'vlans' => [20]],
    ],
];
expectPorts(
    icct_nms_port_connection_cells([], $evidence, true) === [
        '00:11:22:33:44:55, 00:11:22:33:44:66 (learned)', '192.0.2.7 (learned)', '10, 20 (learned)',
    ],
    'Learned evidence did not fill the existing connection columns',
);
$evidence += ['names' => ['Switch'], 'addresses' => ['192.0.2.1']];
expectPorts(
    icct_nms_port_connection_cells(['vlan_id' => 11], $evidence, true) === ['Switch', '192.0.2.1', '[11]'] &&
        icct_nms_port_connection_cells([], $evidence, false) === array_fill(0, 3, 'Not reported'),
    'Direct evidence should take precedence, and stale port evidence should be hidden',
);
expectPorts(
    icct_nms_port_connection_cells(
        ['hardware' => true, 'status' => 'connected', 'interface_type' => 'Display connector',
            'description' => 'Graphics driver connector'],
        [],
        true,
    ) === ['Not reported', '—', '—'],
    'Display connector is not evidence of a named connected device',
);

$loop = icct_backend_ports_linux_parse(
    json_encode([
        [
            'ifindex' => 1,
            'ifname' => 'lo',
            'flags' => ['LOOPBACK', 'UP', 'LOWER_UP'],
            'operstate' => 'UNKNOWN',
            'link_type' => 'loopback',
        ],
        [
            'ifindex' => 2,
            'ifname' => 'eth0',
            'flags' => ['UP', 'LOWER_UP'],
            'operstate' => 'UNKNOWN',
            'link_type' => 'ether',
        ],
        [
            'ifindex' => 3,
            'ifname' => 'lo-down',
            'flags' => ['LOOPBACK', 'UP'],
            'operstate' => 'UNKNOWN',
            'link_type' => 'loopback',
        ],
        [
            'ifindex' => 4,
            'ifname' => 'lo-disabled',
            'flags' => ['LOOPBACK'],
            'operstate' => 'DOWN',
            'link_type' => 'loopback',
        ],
    ]),
);
expectPorts(
    $loop[0]['oper'] === 1 &&
        $loop[0]['oper_note'] === 'Up (loopback)' &&
        $loop[0]['reported_operstate'] === 'UNKNOWN',
    'Active Linux loopback must use observed admin and carrier flags while retaining the raw state',
);
expectPorts(
    $loop[1]['oper'] === 4 && $loop[2]['oper'] === 4 && $loop[3]['oper'] === 2,
    'Unknown physical, unconfirmed loopback and down interfaces must not be fabricated as Up',
);
echo "Linux loopback carrier interpretation preserves unknown physical and down interface states.\n";

// All reported links survive discovery; type metadata must not collapse virtual links into Ethernet.
$typed = icct_backend_ports_linux_parse(json_encode(array_map(static function ($kind, $index) {
    return ['ifindex' => $index + 1, 'ifname' => 'test' . $index, 'flags' => ['UP'],
        'link_type' => 'ether', 'operstate' => 'UP', 'linkinfo' => ['info_kind' => $kind]];
}, ['vlan', 'bridge', 'bond', 'veth', 'macvlan', 'vxlan'], range(0, 5))));
expectPorts(count($typed) === 6, 'All detected virtual ports are retained');
expectPorts(array_map('icct_nms_port_type_label', $typed) === ['VLAN', 'Bridge', 'Bond', 'Virtual Ethernet pair', 'MACVLAN', 'VXLAN'], 'Linux interface types');
foreach ($typed as $port) {
    expectPorts(icct_nms_port_kind($port) === 'Software', 'Virtual port grouping');
}
expectPorts(icct_nms_port_type_label(['type' => 71]) === 'Wi-Fi', 'SNMP Wi-Fi type');
expectPorts(icct_nms_port_type_label(['type' => 999]) === 'Unclassified', 'Unknown types retained without guessing');

$before = [
    'signature' => 'profile', 'source' => 'SNMP IF-MIB / IF-X-MIB', 'time' => 100, 'error' => '',
    'ports' => [['index' => 1, 'name' => 'Gi1/0/1', 'admin' => 1, 'oper' => 1]],
];
$partial = array_replace($before, [
    'time' => 160,
    'ports' => [['index' => 1, 'name' => 'Gi1/0/1', 'admin' => 1, 'oper' => null]],
]);
$partial = icct_backend_ports_keep_last_states($partial, $before);
expectPorts($partial['ports'][0]['oper'] === null, 'A missing operational sample stays missing for alarms');
expectPorts($partial['ports'][0]['last_reported'] === ['admin' => 1, 'oper' => 1], 'Partial polls retain the displayed state');
$missed = icct_backend_ports_keep_last_states(array_replace($partial, ['time' => 220, 'ports' => []]), $partial);
expectPorts($missed['time'] === 160 && $missed['error'] !== '', 'A missed poll keeps the last successful observation time');
$changed = $partial;
$changed['ports'][0]['oper'] = 2;
$changed = icct_backend_ports_keep_last_states($changed, $missed);
expectPorts($changed['ports'][0]['last_reported']['oper'] === 2, 'A reported down state replaces the previous up state');
$partial['ports'][0]['name'] = 'Gi1/0/2';
unset($partial['ports'][0]['last_reported']);
expectPorts(!isset(icct_backend_ports_keep_last_states($partial, $before)['ports'][0]['last_reported']['oper']), 'A reused ifIndex does not inherit the previous port state');
$partial['ports'][0]['name'] = 'Gi1/0/1';
$partial['signature'] = 'changed';
expectPorts(!isset(icct_backend_ports_keep_last_states($partial, $before)['ports'][0]['last_reported']['oper']), 'A changed profile does not inherit the previous state');
echo "PASS: missed and partial polls, real transitions, and port identity isolation.\n";

foreach ([10, 30, 60, 300, 600] as $pollerSeconds) {
    $nativeHost = $host;
    $enabled = true;
    $snapshot = ['time' => time() - $pollerSeconds, 'signature' => icct_backend_ports_signature($host), 'ports' => $ports, 'error' => ''];
    expectPorts(icct_backend_ports_view($host)['fresh'], 'Current-cycle sample rejected');
    $snapshot['time'] = time() - 2 * $pollerSeconds - 2;
    expectPorts(!icct_backend_ports_view($host)['fresh'], 'Expired sample accepted for changed poll interval');
}
echo "PASS: port freshness follows 10/30/60/300/600-second schedules\n";

foreach ([
    [1, 1, 'up'], [1, 2, 'amber'], [1, 7, 'amber'], [2, 2, 'down'],
    [2, 1, 'up'], [null, 1, 'up'], [1, null, 'unknown'],
] as [$admin, $oper, $tone]) {
    $port = ['admin'=>$admin, 'oper'=>$oper];
    expectPorts(icct_nms_port_link_tone($port, true) === $tone, 'Unexpected combined link tone');
    expectPorts(icct_nms_port_link_tone($port, false) === 'unknown', 'Stale port must be grey');
}
expectPorts(icct_nms_port_field_tone(1) === 'up' && icct_nms_port_field_tone(2) === 'down',
    'Table cells must independently colour UP and DOWN');
expectPorts(icct_backend_ports_status(['admin'=>2, 'oper'=>1], true) === 'Unknown', 'Contradictory status must not be reported as disabled');
expectPorts(icct_backend_ports_status_integer('INTEGER: up(1)', 'admin') === 1 &&
    icct_backend_ports_status_integer('DOWN', 'oper') === 2 &&
    icct_backend_ports_status_integer('up(2)', 'admin') === null &&
    icct_backend_ports_status_integer('4', 'admin') === null &&
    icct_backend_ports_status_integer('Timeout (2)', 'oper') === null,
    'IF-MIB status parsing must reject non-status, out-of-range and contradictory values');
$reads = [];
$columns = icct_backend_ports_read_status_columns(static function ($root) use (&$reads) {
    $reads[] = $root;
    if (str_ends_with($root, '.7')) return [
        '.' . $root . '.1' => 'INTEGER: up(1)',
        $root . '.2' => '2',
        $root . '.3' => 'No Such Instance',
        $root . '.4.1' => '1',
        '1.3.6.1.2.1.2.2.1.8.5' => '2',
    ];
    throw new RuntimeException('Simulated status walk timeout');
});
expectPorts($reads === ['1.3.6.1.2.1.2.2.1.7', '1.3.6.1.2.1.2.2.1.8'] &&
    $columns === ['admin'=>[1=>'INTEGER: up(1)', 2=>'2'], 'oper'=>[]],
    'Current status columns must use exact ifIndex and must not invent values on timeout');
echo "PASS: independent status columns, exact live OIDs, invalid readings, stale and conflicting colours.\n";

$nativeHost = $host;
$enabled = true;
$snapshot = ['time'=>time()-3*$pollerSeconds, 'status_time'=>time(),
    'signature'=>icct_backend_ports_signature($host), 'ports'=>$ports, 'error'=>''];
expectPorts(icct_backend_ports_view($host)['fresh'], 'Fresh live status must not inherit stale metadata time');
$snapshot['status_time'] = time()-3*$pollerSeconds;
$snapshot['time'] = time();
expectPorts(!icct_backend_ports_view($host)['fresh'], 'Stale status must not inherit current metadata time');
echo "PASS: status timestamp is independent of inventory cache timestamps.\n";

// Exact IF-MIB results from the reported router and switch, joined by ifIndex.
foreach ([
    [[1,2,3,4,5,6,9,10,11,12], [1,2,3,4,5], [1,2,3,4,5,6,9,10,11,12], 10, 0, 5],
    [range(1,28), [1], [1,2], 2, 26, 1],
] as [$indexes,$adminUp,$operUp,$green,$red,$conflicts]) {
    $tones = [];
    $mismatches = 0;
    foreach ($indexes as $index) {
        $port = ['admin'=>in_array($index,$adminUp,true) ? 1 : 2, 'oper'=>in_array($index,$operUp,true) ? 1 : 2];
        $display = icct_nms_port_display_state($port, true, 100);
        $tones[] = $display['tone'];
        $mismatches += (int) $display['conflict'];
        expectPorts(!$display['retained'], 'A valid current sample was marked as retained');
    }
    $counts = array_count_values($tones);
    expectPorts(($counts['up'] ?? 0) === $green && ($counts['down'] ?? 0) === $red && $mismatches === $conflicts,
        'Device-reported port status matrix does not match operational link colours');
}
$before = ['admin'=>1, 'oper'=>1, 'last_reported'=>['admin'=>1,'oper'=>1], 'last_reported_at'=>['admin'=>100,'oper'=>100]];
$failed = icct_nms_port_display_state($before, false, 100);
expectPorts($failed['tone'] === 'up' && $failed['retained'] === ['admin','oper'] && $failed['reported_at']['oper'] === 100,
    'A failed poll must retain the last reported colour with stale provenance');
$partial = $before;
$partial['oper'] = null;
$display = icct_nms_port_display_state($partial, true, 160);
expectPorts($display['tone'] === 'up' && $display['retained'] === ['oper'] && $display['reported_at']['oper'] === 100 && $partial['oper'] === null,
    'A partial poll must not replace raw missing status with retained evidence for alarm evaluation');
$partial['oper'] = 2;
$display = icct_nms_port_display_state($partial, true, 220);
expectPorts($display['tone'] === 'amber' && !$display['retained'], 'A genuine new link down must update immediately');
$partial['oper'] = 4;
expectPorts(icct_nms_port_display_state($partial, true, 220)['tone'] === 'unknown', 'Explicit device UNKNOWN must not be hidden by prior UP');
expectPorts(icct_nms_port_display_state(['index'=>1,'placeholder'=>true],true,220)['tone'] === 'unknown', 'Undiscovered ports cannot inherit status');
echo "PASS: user SNMP fixtures, dynamic link changes, last-reported provenance and unknown slots.\n";
