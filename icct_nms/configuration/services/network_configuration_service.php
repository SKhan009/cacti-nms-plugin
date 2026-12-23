<?php

require_once __DIR__ . '/../../inventory/discovery/services/discovery_workflow.php';
require_once __DIR__ . '/../../presets/services/device_type_service.php';

function icct_nms_network_device_protocols(): array
{
    return array_diff_key(icct_nms_protocol_choices(), ['tacacs' => true]);
}

/** An unrestricted network follows future preset changes. Never enable a disabled protocol. */
function icct_nms_network_selection(array $type, $selection): ?array
{
    $allowed = array_values(array_intersect($type['protocols'] ?? [],
        array_diff(array_keys(icct_nms_network_device_protocols()), ['cdp', 'lldp'])));
    if (!is_array($selection) || count(array_filter($selection, 'is_string')) !== count($selection)
        || array_diff($selection, $allowed) || ($allowed && !$selection)) {
        throw new InvalidArgumentException('Choose one or more enabled protocols from the device type.');
    }
    return array_diff($allowed, $selection) ? array_values(array_intersect($allowed, $selection)) : null;
}

/** Plugin editor for Cacti's native automation network records. */
function icct_nms_network_options()
{
    global $ping_methods;
    return [
        'poller_id' => array_column(
            db_fetch_assoc('SELECT id,name FROM poller ORDER BY name'),
            'name',
            'id',
        ),
        'site_id' =>
            [0 => 'None'] +
            array_column(db_fetch_assoc('SELECT id,name FROM sites ORDER BY name'), 'name', 'id'),
        'snmp_id' => array_column(
            db_fetch_assoc('SELECT id,name FROM automation_snmp ORDER BY name'),
            'name',
            'id',
        ),
        'sched_type' => [
            1 => 'Manual',
            2 => 'Daily',
            3 => 'Weekly',
            4 => 'Monthly',
            5 => 'Monthly on Day',
        ],
        'threads' => array_combine(
            [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 20, 50],
            array_map(fn($n) => $n . ' Threads', [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 20, 50]),
        ),
        'run_limit' => [
            60 => '1 Minute',
            300 => '5 Minutes',
            600 => '10 Minutes',
            1200 => '20 Minutes',
            1800 => '30 Minutes',
            3600 => '1 Hour',
            7200 => '2 Hours',
            14400 => '4 Hours',
            28800 => '8 Hours',
        ],
        'ping_method' => $ping_methods + [PING_SNMP => 'SNMP Get', 0 => 'None'],
        'recur_every' => array_combine(range(1, 7), range(1, 7)),
        'day_of_week' => [
            1 => 'Sunday',
            2 => 'Monday',
            3 => 'Tuesday',
            4 => 'Wednesday',
            5 => 'Thursday',
            6 => 'Friday',
            7 => 'Saturday',
        ],
        'month' => array_combine(range(1, 12), [
            'January',
            'February',
            'March',
            'April',
            'May',
            'June',
            'July',
            'August',
            'September',
            'October',
            'November',
            'December',
        ]),
        'day_of_month' => array_combine(range(1, 31), range(1, 31)) + [32 => 'Last'],
        'monthly_week' => [1 => 'First', 2 => 'Second', 3 => 'Third', 32 => 'Last'],
        'monthly_day' => [
            1 => 'Sunday',
            2 => 'Monday',
            3 => 'Tuesday',
            4 => 'Wednesday',
            5 => 'Thursday',
            6 => 'Friday',
            7 => 'Saturday',
        ],
    ];
}
function icct_nms_network_defaults($options)
{
    $defaults = [
        'discovery_mode' => $options['snmp_id'] ? 'snmp' : 'ssh',
        'id' => 0,
        'name' => '',
        'subnet_range' => '',
        'dns_servers' => '',
        'sched_type' => 1,
        'threads' => 1,
        'run_limit' => 1200,
        'start_at' => date('Y-m-d H:i:s'),
        'recur_every' => 1,
        'snmp_id' => array_key_first($options['snmp_id']) ?? 0,
    ];
    foreach (
        [
            'poller_id' => 'default_poller',
            'site_id' => 'default_site',
            'ping_method' => 'ping_method',
            'ping_port' => 'ping_port',
            'ping_timeout' => 'ping_timeout',
            'ping_retries' => 'ping_retries',
        ]
        as $key => $setting
    ) {
        $defaults[$key] = read_config_option($setting);
    }
    if (!isset($options['poller_id'][$defaults['poller_id']])) {
        $defaults['poller_id'] = array_key_first($options['poller_id']);
    }
    if (!isset($options['site_id'][$defaults['site_id']])) {
        $defaults['site_id'] = 0;
    }
    return $defaults;
}
function icct_nms_network_get($id)
{
    $id = icct_backend_topology_integer($id, 1, 16777215, 'Network ID');
    $row = db_fetch_row_prepared('SELECT * FROM automation_networks WHERE id=?', [$id]);
    if (!$row) {
        throw new InvalidArgumentException('Network no longer exists.');
    }
    $settings =
        json_decode(
            (string) db_fetch_cell_prepared(
                'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
                ['discovery_network_' . $id],
            ),
            true,
        ) ?:
        [];
    return array_replace($row, $settings);
}
function icct_nms_network_save($input)
{
    icct_backend_require_management(23);
    global $config;
    require_once $config['base_path'] . '/lib/api_automation.php';
    $options = icct_nms_network_options();
    $id = icct_backend_topology_integer($input['network_id'] ?? 0, 0, 16777215, 'Network ID');
    $existing = $id ? icct_nms_network_get($id) : [];
    $plan = isset($input['discovery_mode']) ? icct_nms_discovery_plan($input, false) : [];
    if ($plan) {
        $input['scan_methods_present'] = true;
        $input['scan_methods'] = $plan['methods'];
        $input['snmp_id'] = $plan['snmp_id'];
        if ($plan['discovery_mode'] !== 'snmp') icct_nms_scan_addresses($input['subnet_range'] ?? '');
        if ($plan['discovery_mode'] === 'ssh') {
            unset($input['add_to_cacti']);
            $input['ping_method'] = PING_TCP;
            $input['ping_port'] = $plan['ssh_port'];
            $input['ping_timeout'] = $input['scan_timeout'] ?? $input['ping_timeout'] ?? '';
        }
    }
    $save = ['id' => $id];
    foreach (
        [
            'name' => 250,
            'subnet_range' => 1024,
            'dns_servers' => 250,
            'notification_email' => 250,
            'notification_fromname' => 32,
            'notification_fromemail' => 128,
        ]
        as $key => $limit
    ) {
        $v = $input[$key] ?? '';
        if (
            !is_string($v) ||
            strlen($v) > $limit ||
            preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $v)
        ) {
            throw new InvalidArgumentException('Invalid ' . str_replace('_', ' ', $key) . '.');
        }
        $save[$key] = trim($v);
    }
    if ($save['name'] === '' || $save['subnet_range'] === '') {
        throw new InvalidArgumentException('Name and subnet range are required.');
    }
    foreach (
        [
            'poller_id',
            'site_id',
            'sched_type',
            'threads',
            'run_limit',
            'ping_method',
            'recur_every',
        ]
        as $key
    ) {
        $v = $input[$key] ?? '';
        if (!is_scalar($v) || !isset($options[$key][$v])) {
            throw new InvalidArgumentException(
                'Select a valid ' . str_replace('_', ' ', $key) . '.',
            );
        }
        $save[$key] = (int) $v;
    }
    foreach (
        ['ping_port' => [0, 65535], 'ping_timeout' => [0, 99999], 'ping_retries' => [0, 99999]]
        as $key => $bounds
    ) {
        $save[$key] = icct_backend_topology_integer(
            $input[$key] ?? '',
            ...array_merge($bounds, [str_replace('_', ' ', $key)]),
        );
    }
    if (in_array($save['ping_method'], [1, 2, 3, 5], true) && $save['ping_timeout'] === 0) {
        throw new InvalidArgumentException('Ping timeout must be greater than zero.');
    }
    if (in_array($save['ping_method'], [2, 3, 5], true) && $save['ping_port'] === 0) {
        throw new InvalidArgumentException('TCP/UDP ping requires a port from 1 to 65535.');
    }
    foreach (
        [
            'enabled',
            'enable_netbios',
            'add_to_cacti',
            'same_sysname',
            'rerun_data_queries',
            'notification_enabled',
        ]
        as $key
    ) {
        $save[$key] = empty($input[$key]) ? '' : 'on';
    }
    foreach (['day_of_week', 'month', 'day_of_month', 'monthly_week', 'monthly_day'] as $key) {
        $v = $input[$key] ?? [];
        if (
            !is_array($v) ||
            array_filter($v, fn($n) => !is_scalar($n) || !isset($options[$key][$n]))
        ) {
            throw new InvalidArgumentException('Select valid schedule days and months.');
        }
        $save[$key] = implode(',', array_unique(array_map('intval', $v)));
    }
    $required = [
        3 => ['day_of_week'],
        4 => ['month', 'day_of_month'],
        5 => ['month', 'monthly_week', 'monthly_day'],
    ];
    foreach ($required[$save['sched_type']] ?? [] as $key) {
        if ($save[$key] === '') {
            throw new InvalidArgumentException(
                'Select ' . str_replace('_', ' ', $key) . ' for this schedule.',
            );
        }
    }
    $start = $input['start_at'] ?? '';
    if (!is_string($start)) {
        throw new InvalidArgumentException('Invalid starting date/time.');
    }
    $start = str_replace('T', ' ', trim($start));
    if (strlen($start) === 16) {
        $start .= ':00';
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $start);
    if ($start !== '0000-00-00 00:00:00' && (!$date || $date->format('Y-m-d H:i:s') !== $start)) {
        throw new InvalidArgumentException('Enter a valid starting date/time.');
    }
    // Preserve Cacti's existing zero start sentinel on an unchanged legacy schedule.
    if (
        $start === '0000-00-00 00:00:00' &&
        $save['sched_type'] !== 1 &&
        (($existing['start_at'] ?? '') !== $start ||
            (int) ($existing['sched_type'] ?? 0) !== $save['sched_type'])
    ) {
        throw new InvalidArgumentException('Select a starting date/time for this schedule.');
    }
    $save['start_at'] = $start;
    if (
        ($existing['start_at'] ?? '') !== $start ||
        (int) ($existing['sched_type'] ?? 0) !== $save['sched_type']
    ) {
        $save['next_start'] = '0000-00-00 00:00:00';
    }
    if (
        $save['notification_fromemail'] !== '' &&
        !filter_var($save['notification_fromemail'], FILTER_VALIDATE_EMAIL)
    ) {
        throw new InvalidArgumentException('Enter a valid sender email address.');
    }
    if ($save['notification_email'] !== '') {
        foreach (
            preg_split('/[;,\s]+/', $save['notification_email'], -1, PREG_SPLIT_NO_EMPTY)
            as $email
        ) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Enter valid notification email addresses.');
            }
        }
    }
    if ($save['notification_enabled'] === 'on' && $save['notification_email'] === '') {
        throw new InvalidArgumentException(
            'Notification email is required when notifications are enabled.',
        );
    }
    $save['subnet_range'] = implode(
        ',',
        array_map('trim', preg_split('/[,\r\n]+/', $save['subnet_range'], -1, PREG_SPLIT_NO_EMPTY)),
    );
    $save['total_ips'] = 0;
    foreach (explode(',', $save['subnet_range']) as $range) {
        $count = automation_calculate_total_ips($range);
        if ($count === false) {
            throw new InvalidArgumentException('Invalid subnet range: ' . $range);
        }
        $save['total_ips'] += $count;
    }
    $type = $existing['onboard_type'] ?? '';
    $protocols = $existing['onboard_protocols'] ?? [];
    $selection = $existing['onboard_selection'] ?? null;
    $types = icct_nms_device_types();
    if (isset($input['onboard_present'])) {
        $type = $input['onboard_type'] ?? '';
        if (!is_string($type) || ($type !== '' && !isset($types[$type]))) {
            throw new InvalidArgumentException('Choose a saved device type.');
        }
        if (isset($input['onboard_selection_present'])) {
            $selection = icct_nms_network_selection($types[$type] ?? [], $input['onboard_selection'] ?? []);
        } elseif ($type !== ($existing['onboard_type'] ?? '')) {
            $selection = null;
        }
        $protocols = [];
    }
    // Discovery credentials belong to the network, independently of the onboarding preset.
    // Legacy clients without this field retain the network's saved credential set.
    $save['snmp_id'] = icct_backend_topology_integer(
        $input['snmp_id'] ?? $existing['snmp_id'] ?? array_key_first($options['snmp_id']) ?? 0,
        0,
        4294967295,
        'SNMP credential set',
    );
    if ($save['snmp_id'] && !isset($options['snmp_id'][$save['snmp_id']])) {
        throw new InvalidArgumentException('Select an existing Cacti SNMP credential set.');
    }
    $extended = null;
    if (!empty($input['scan_methods_present'])) {
        $extended = icct_nms_scan_settings($plan + [
            'name' => $save['name'],
            'methods' => $input['scan_methods'] ?? [],
            'ports' => $input['scan_ports'] ?? '',
            'poller_id' => $save['poller_id'],
            'site_id' => $save['site_id'],
            'snmp_id' => $save['snmp_id'],
            'timeout_ms' => $input['scan_timeout'] ?? 500,
            'run_limit' => min(14400, $save['run_limit']),
        ]);
    }
    if ($extended !== null && !empty($input['neighbor_protocols_shared'])) {
        // CDP/LLDP have one control for discovery and added-device defaults.
        $protocols = array_values(array_unique(array_merge(
            array_diff($protocols, ['cdp', 'lldp']),
            array_intersect($extended['methods'], ['cdp', 'lldp'])
        )));
    }
    $result = sql_save($save, 'automation_networks');
    if (!$result) {
        throw new RuntimeException('Unable to save network.');
    }
    if ($extended !== null) {
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            [
                'discovery_network_' . $result,
                json_encode(
                    [
                        'onboard_type' => $type,
                        'onboard_protocols' => $protocols,
                        'onboard_selection' => $selection,
                        'discovery_mode' => $extended['discovery_mode'] ?? null,
                        'ssh_port' => $extended['ssh_port'] ?? null,
                        'scan_methods' => $extended['methods'],
                        'scan_ports' => in_array('ports',$extended['methods'],true)
                            ? implode(',',icct_nms_scan_ports($input['scan_ports'])) : '',
                        'scan_timeout' => $extended['timeout_ms'],
                        'scan_requested_by' => icct_backend_current_user_id(),
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ],
        );
    }
    return (int) $result;
}
/** Match native Automation actions without loading its page controller. */
function icct_nms_network_action($id, $action)
{
    icct_backend_require_management(23);
    if (!in_array($action, ['enable_network', 'disable_network', 'cancel_network'], true)) {
        throw new InvalidArgumentException('Unknown network action.');
    }
    $network = icct_nms_network_get($id);
    if ($action === 'cancel_network') {
        // Cacti's task master owns native discovery cancellation.
        db_execute_prepared('UPDATE IGNORE automation_processes SET command=? WHERE task=? AND network_id=?',
            ['cancel', 'tmaster', $network['id']]);
        foreach (db_fetch_assoc_prepared("SELECT id FROM plugin_icct_nms_scan_jobs WHERE network_id=? AND state IN ('queued','running')", [$network['id']]) as $job) {
            icct_nms_scan_cancel($job['id']);
        }
    } else {
        db_execute_prepared('UPDATE automation_networks SET enabled=? WHERE id=?',
            [$action === 'enable_network' ? 'on' : '', $network['id']]);
    }
}

function icct_nms_network_run($id): string
{
    icct_backend_require_management(23);
    global $config;
    $lock = 'icct_discovery_network_' . (int) $id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,0)', [$lock]) !== 1) throw new RuntimeException('Discovery is already starting for this network.');
    try {
        require_once $config['base_path'] . '/lib/poller.php';
        $network = icct_nms_network_get($id);
        if ($network['enabled'] !== 'on') {
            throw new InvalidArgumentException('Enable this network before running discovery.');
        }
        if (
            db_fetch_cell_prepared('SELECT COUNT(*) FROM automation_processes WHERE network_id=?', [
                $network['id'],
            ])
        ) {
            throw new InvalidArgumentException(
                'Discovery is already running or finishing for this network.',
            );
        }
        $supplementalSkipped = false;
        if (!empty($network['scan_methods'])) {
            if (
                db_fetch_cell_prepared(
                    "SELECT id FROM plugin_icct_nms_scan_jobs WHERE network_id=? AND state IN ('queued','running') LIMIT 1",
                    [$network['id']],
                )
            ) {
                throw new InvalidArgumentException('Discovery is already running for this network.');
            }
            try {
                icct_nms_scan_queue([
                    'name' => $network['name'],
                    'ranges' => $network['subnet_range'],
                    'discovery_mode' => $network['discovery_mode'] ?? null,
                    'ssh_port' => $network['ssh_port'] ?? null,
                    'methods' => $network['scan_methods'],
                    'ports' => $network['scan_ports'] ?? '',
                    'timeout_ms' => $network['scan_timeout'] ?? 500,
                    'run_limit' => min(14400, (int) $network['run_limit']),
                    'poller_id' => $network['poller_id'],
                    'site_id' => $network['site_id'],
                    'snmp_id' => $network['snmp_id'],
                    'network_id' => $network['id'],
                ]);
            } catch (IcctNmsSupplementalScanLimit $limit) {
                if (in_array('ssh', $network['scan_methods'], true)) throw $limit;
                $supplementalSkipped = true;
            }
        }
        if (($network['discovery_mode'] ?? '') === 'ssh') {
            return 'SSH discovery queued on the assigned collector. Review candidates in Discovered Devices.';
        }
        if ((int) $config['poller_id'] === (int) $network['poller_id']) {
            $script = read_config_option('path_webroot') . '/poller_automation.php';
            exec_background(
                read_config_option('path_php_binary'),
                '-q ' . escapeshellarg($script) . ' --network=' . (int) $network['id'] . ' --force',
            );
        } else {
            call_remote_data_collector(
                $network['poller_id'],
                $config['url_path'] .
                    'remote_agent.php?action=discover&network=' .
                    (int) $network['id'],
                'AUTOM8',
            );
        }
        return $supplementalSkipped
            ? 'Native Cacti discovery requested. Supplemental discovery was skipped because this network exceeds its scan limit.'
            : 'Discovery requested for the assigned collector.';
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
