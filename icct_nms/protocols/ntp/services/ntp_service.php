<?php

/** Read-only NTP monitoring. Presets seed drafts; saved assignments are independent. */
function icct_nms_ntp_fields()
{
    return ['method', 'timeout', 'interval_seconds', 'stale_seconds'];
}

function icct_nms_ntp_optional_fields()
{
    return ['server_address', 'maximum_offset_ms', 'maximum_delay_ms', 'alarm_unsynchronized', 'expected_source'];
}

function icct_nms_ntp_methods()
{
    return [
        'auto' => 'Automatic (local chrony or direct NTP)',
        'udp' => 'Direct NTP (UDP 123)',
        'local' => 'Local collector chrony',
        'ssh' => 'Device chrony over verified SSH',
    ];
}

/** Keep the browser field from shadowing HTMLFormElement.method used by Cacti CSRF. */
function icct_nms_ntp_form_values($input)
{
    if (array_key_exists('ntp_method', $input)) {
        $input['method'] = $input['ntp_method'];
        unset($input['ntp_method']);
    }
    return $input;
}

function icct_nms_ntp_validate($input)
{
    $input = icct_nms_ntp_form_values($input);
    foreach (icct_nms_ntp_fields() as $field) {
        if (!array_key_exists($field, $input) || !is_scalar($input[$field])) {
            throw new InvalidArgumentException('Missing or invalid NTP field: ' . $field);
        }
    }
    $values = array_intersect_key($input, array_flip(icct_nms_ntp_fields()));
    if (!isset(icct_nms_ntp_methods()[$values['method']])) {
        throw new InvalidArgumentException('Choose an NTP collection method.');
    }
    foreach (
        ['timeout' => [1, 30], 'interval_seconds' => [0, 86400], 'stale_seconds' => [60, 604800]]
        as $field => $range
    ) {
        $values[$field] = icct_backend_topology_integer(
            $values[$field],
            $range[0],
            $range[1],
            'NTP ' . $field,
        );
    }
    $cadence = (int) read_config_option('poller_interval');
    if ($cadence < 1 || ($values['interval_seconds'] !== 0 &&
        ($values['interval_seconds'] < 60 || $values['interval_seconds'] % $cadence !== 0))) {
        throw new InvalidArgumentException(
            'NTP collection interval must be a multiple of the Cacti poller interval.',
        );
    }
    if ($values['stale_seconds'] < ($values['interval_seconds'] ?: $cadence) + $values['timeout']) {
        throw new InvalidArgumentException(
            'NTP stale interval must cover the collection interval and timeout.',
        );
    }
    foreach (icct_nms_ntp_optional_fields() as $field) {
        $value = $input[$field] ?? '';
        if (!is_scalar($value)) {
            throw new InvalidArgumentException('Invalid NTP field: ' . $field);
        }
        $values[$field] = trim((string) $value);
    }
    $server = $values['server_address'];
    if ($server !== '' && !filter_var($server, FILTER_VALIDATE_IP) &&
        !filter_var($server, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        throw new InvalidArgumentException('Enter a valid NTP server IP address or hostname.');
    }
    if (!in_array($values['method'], ['auto', 'udp'], true)) {
        $values['server_address'] = '';
        $values['maximum_delay_ms'] = '';
    }
    foreach (['maximum_offset_ms', 'maximum_delay_ms'] as $field) {
        $value = $values[$field];
        if ($value !== '' && (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0)) {
            throw new InvalidArgumentException('NTP thresholds must be finite nonnegative milliseconds.');
        }
    }
    if (!in_array($values['alarm_unsynchronized'], ['', '0', '1'], true) ||
        ($values['expected_source'] !== '' && !filter_var($values['expected_source'], FILTER_VALIDATE_IP))) {
        throw new InvalidArgumentException('Choose an alarm setting and enter an expected time source IP if needed.');
    }
    if ($values['method'] === 'udp' || $values['server_address'] !== '') {
        $values['expected_source'] = '';
    }
    return $values;
}

function icct_nms_ntp_ready()
{
    return db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [
        'icct_nms_ntp_monitor_schema_version',
    ]) === '1';
}

function icct_nms_ntp_assignment($id)
{
    if (!$id || !icct_nms_ntp_ready()) {
        return [];
    }
    return db_fetch_row_prepared(
        'SELECT d.*,h.hostname,h.poller_id,h.disabled,h.deleted,COALESCE(m.meta_value,\'\') AS server_address ' .
            'FROM plugin_icct_nms_ntp_monitors d JOIN host h ON h.id=d.host_id ' .
            'LEFT JOIN plugin_icct_nms_meta m ON m.meta_key=CONCAT(\'ntp_server_\',d.host_id) ' .
            'WHERE d.host_id=? AND h.deleted=\'\'',
        [(int) $id],
    );
}

function icct_nms_ntp_effective_method($device)
{
    if ($device['method'] !== 'auto') {
        return $device['method'];
    }
    return empty($device['server_address']) && icct_nms_ntp_local_device($device) ? 'local' : 'udp';
}

/** Local collection must never relabel the collector's clock as an unrelated device's clock. */
function icct_nms_ntp_local_device($device)
{
    $hostname = strtolower(rtrim($device['hostname'], '.'));
    if (in_array($hostname, ['localhost', '127.0.0.1', '::1'], true)) {
        return true;
    }
    $collectorHostname = gethostname();
    $matchesHostname = $collectorHostname !== false &&
        $hostname === strtolower(rtrim($collectorHostname, '.'));
    if (!$matchesHostname && !filter_var($hostname, FILTER_VALIDATE_IP)) {
        return false;
    }
    if (
        !isset($device['poller_id']) ||
        (int) $device['poller_id'] !== icct_backend_inventory_collector_id()
    ) {
        return false;
    }
    if ($matchesHostname) {
        return true;
    }
    $address = inet_pton($hostname);
    foreach (net_get_interfaces() ?: [] as $interface) {
        foreach ($interface['unicast'] ?? [] as $entry) {
            if (isset($entry['address']) && inet_pton($entry['address']) === $address) {
                return true;
            }
        }
    }
    return false;
}

function icct_nms_ntp_save($id, $input)
{
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    icct_nms_ntp_store_assignment($id, $input);
}

function icct_nms_ntp_store_assignment($id, $input, bool $assignFaultDefaults = true)
{
    if (!icct_nms_ntp_ready()) {
        throw new RuntimeException(
            'Upgrade ICCT NMS through Plugin Management before configuring NTP.',
        );
    }
    $values = icct_nms_ntp_validate($input);
    $existing = icct_nms_ntp_assignment($id);
    $host = db_fetch_row_prepared(
        'SELECT hostname,poller_id FROM host WHERE id=? AND deleted=\'\'',
        [(int) $id],
    );
    if (!$host) {
        throw new RuntimeException('Existing inventory device required for NTP.');
    }
    if (icct_nms_ntp_effective_method($host + $values) === 'udp') {
        $values['expected_source'] = '';
    }
    if ($values['method'] === 'local' && !icct_nms_ntp_local_device($host)) {
        throw new InvalidArgumentException(
            'Local chrony requires the assigned collector’s hostname, a loopback address, or an IP on that collector. Choose Direct NTP for a remote time server or verified SSH for a remote chrony device.',
        );
    }
    if ($values['method'] === 'ssh') {
        $ssh = icct_backend_ssh_device($id);
        if (!$ssh['host_key'] || $ssh['verified_endpoint'] !== $ssh['endpoint']) {
            throw new InvalidArgumentException(
                'Configure SSH and approve this device host key before assigning NTP over SSH.',
            );
        }
    }
    $lock = 'icct_ntp_' . (int) $id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,5)', [$lock]) !== 1) {
        throw new RuntimeException('NTP collection is busy. Retry saving the settings.');
    }
    try {
        icct_backend_category_execute('START TRANSACTION');
        try {
            icct_backend_category_execute(
                'INSERT INTO plugin_icct_nms_ntp_monitors(host_id,method,timeout,interval_seconds,stale_seconds,revision,updated_by,updated_at) ' .
                    'VALUES(?,?,?,?,?,1,?,NOW()) ON DUPLICATE KEY UPDATE method=VALUES(method),timeout=VALUES(timeout),' .
                    'interval_seconds=VALUES(interval_seconds),stale_seconds=VALUES(stale_seconds),revision=revision+1,updated_by=VALUES(updated_by),updated_at=NOW()',
                [
                    (int) $id,
                    $values['method'],
                    $values['timeout'],
                    $values['interval_seconds'],
                    $values['stale_seconds'],
                    icct_backend_current_user_id(),
                ],
            );
            icct_backend_category_execute(
                'REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
                ['ntp_server_' . (int) $id, $values['server_address']],
            );
            if (!$existing && $assignFaultDefaults) {
                require_once __DIR__ . '/../../../fcaps/services/ntp_fault_service.php';
                icct_nms_ntp_fault_assign_defaults($id, $values);
            }
            icct_backend_category_execute(
                'DELETE FROM plugin_icct_nms_ntp_monitor_state WHERE host_id=?',
                [(int) $id],
            );
            icct_backend_category_execute('COMMIT');
        } catch (Throwable $error) {
            icct_backend_category_execute('ROLLBACK');
            throw $error;
        }
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

/** Bind observations to the current endpoint, collector, assignment and SSH identity revisions. */
function icct_nms_ntp_hash($device)
{
    $values = array_intersect_key(
        $device,
        array_flip(
            array_merge(icct_nms_ntp_fields(), [
                'host_id',
                'hostname',
                'poller_id',
                'disabled',
                'deleted',
                'revision',
            ]),
        ),
    );
    if (!empty($device['server_address'])) {
        $values['server_address'] = $device['server_address'];
    }
    $values['measurement_version'] = 2;
    if ($device['method'] === 'ssh') {
        $ssh = icct_backend_ssh_device($device['host_id']);
        foreach (['endpoint', 'preset_revision', 'device_revision', 'host_key'] as $field) {
            $values['ssh_' . $field] = $ssh[$field];
        }
    }
    return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
}

/** Keep stale/error data out of current metrics; historical samples remain explicitly historical. */
function icct_nms_ntp_current($id)
{
    $device = icct_nms_ntp_assignment($id);
    $out = [
        'status' => 'Not configured',
        'error' => '',
        'sample' => null,
        'last_attempt' => null,
        'last_success' => null,
        'attempted_epoch' => null,
    ];
    if (!$device) {
        return $out;
    }
    $poller = db_fetch_row_prepared('SELECT name,hostname FROM poller WHERE id=?', [(int) $device['poller_id']]);
    $out['collector'] = ($poller['hostname'] ?? '') ?: ($poller['name'] ?? 'Assigned Cacti poller');
    $method = icct_nms_ntp_effective_method($device);
    $out['method_used'] = icct_nms_ntp_methods()[$method];
    $out['measured_host'] = $method === 'local'
        ? $out['collector']
        : (($method === 'udp' ? $device['server_address'] : '') ?: $device['hostname']);
    if ($device['disabled'] !== '' || !icct_backend_protocol_enabled($id, 'ntp')) {
        return array_replace($out, ['status' => 'Disabled']);
    }
    $state = db_fetch_row_prepared(
        'SELECT *,UNIX_TIMESTAMP(last_attempt) AS attempted_epoch FROM plugin_icct_nms_ntp_monitor_state WHERE host_id=?',
        [(int) $id],
    );
    if (!$state) {
        return array_replace($out, ['status' => 'Not collected']);
    }
    $out['last_attempt'] = $state['last_attempt'];
    $out['last_success'] = $state['last_success'];
    $out['attempted_epoch'] = (int) $state['attempted_epoch'];
    try {
        if (!hash_equals($state['config_hash'], icct_nms_ntp_hash($device))) {
            return array_replace($out, [
                'status' => 'Settings changed',
                'error' => 'Waiting for a reading with the current device settings.',
            ]);
        }
    } catch (Throwable $error) {
        return array_replace($out, ['status' => 'Unavailable', 'error' => $error->getMessage()]);
    }
    $age = time() - (int) $state['attempted_epoch'];
    if ($age < 0 || $age > (int) $device['stale_seconds']) {
        return array_replace($out, [
            'status' => 'Stale',
            'error' => 'No current NTP observation from the assigned collector.',
        ]);
    }
    $sample = $state['sample_json'] === null ? null : json_decode($state['sample_json'], true, 16, JSON_THROW_ON_ERROR);
    return array_replace($out, [
        'status' => $state['status'],
        'error' => $state['last_error'],
        'sample' => $sample,
        'collector' => $sample['collector'] ?? $out['collector'],
        'method_used' => icct_nms_ntp_methods()[$sample['collection_method'] ?? ''] ?? $out['method_used'],
        'measured_host' => $sample['measured_host'] ?? $out['measured_host'],
    ]);
}
