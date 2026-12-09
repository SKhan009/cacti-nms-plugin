<?php

require_once __DIR__ . '/../../../shared/services/presentation.php';
require_once __DIR__ . '/../../../shared/services/polling_cadence.php';

/** Direct NTP monitoring. Legacy method labels remain for historical observations only. */
function icct_nms_ntp_fields()
{
    return ['method', 'timeout', 'interval_seconds'];
}

function icct_nms_ntp_optional_fields()
{
    return ['server_address', 'server_port', 'maximum_offset_ms', 'maximum_delay_ms', 'alarm_unsynchronized', 'expected_source'];
}

/** Shared, non-secret settings carried from device types into inventory drafts. */
function icct_nms_ntp_setting_fields(): array
{
    return array_merge(icct_nms_ntp_fields(), icct_nms_ntp_optional_fields(), ['retention_days', 'graphs']);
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
    unset($input['ntp_source_addressing']);
    return $input;
}

function icct_nms_ntp_validate($input)
{
    $input = icct_nms_ntp_form_values($input);
    $input['interval_seconds'] = max(1, (int) read_config_option('poller_interval', true));
    foreach (icct_nms_ntp_fields() as $field) {
        if (!array_key_exists($field, $input) || !is_scalar($input[$field])) {
            throw new InvalidArgumentException('Missing or invalid NTP field: ' . $field);
        }
    }
    $values = array_intersect_key($input, array_flip(icct_nms_ntp_fields()));
    if ($values['method'] !== 'udp') {
        throw new InvalidArgumentException('Only Direct NTP (UDP 123) is supported.');
    }
    foreach (
        ['timeout' => [1, 30], 'interval_seconds' => [0, 86400]]
        as $field => $range
    ) {
        $values[$field] = icct_backend_topology_integer(
            $values[$field],
            $range[0],
            $range[1],
            'NTP ' . $field,
        );
    }
    $cadence = max(1, (int) read_config_option('poller_interval', true));
    // Retain the legacy column for compatibility; freshness is calculated at read time.
    $values['stale_seconds'] = icct_nms_ntp_stale_window($values, $cadence);
    foreach (icct_nms_ntp_optional_fields() as $field) {
        $value = $input[$field] ?? '';
        if (!is_scalar($value)) {
            throw new InvalidArgumentException('Invalid NTP field: ' . $field);
        }
        $values[$field] = trim((string) $value);
    }
    $server = $values['server_address'];
    $values['server_port'] = icct_backend_topology_integer($values['server_port'] === '' ? 123 : $values['server_port'], 1, 65535, 'NTP server port');
    if (!filter_var($server, FILTER_VALIDATE_IP)) {
        throw new InvalidArgumentException('Enter a valid NTP server IPv4 or IPv6 address.');
    }
    $values['server_address'] = inet_ntop(inet_pton($server));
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

/** Read the native data source cadence on each request so changes apply immediately. */
function icct_nms_ntp_data_source_interval(int $id): int
{
    $step = (int) db_fetch_cell_prepared(
        'SELECT d.rrd_step FROM plugin_icct_nms_ntp_bindings b JOIN data_template_data d ON d.local_data_id=b.local_data_id WHERE b.host_id=? LIMIT 1',
        [$id]
    );
    return $step > 0 ? $step : max(1, (int) read_config_option('poller_interval', true));
}

/** Cacti dispatches this input on the first base poll at or beyond the RRD step. */
function icct_nms_ntp_effective_cadence(int $pollerInterval, int $rrdStep): int
{
    return icct_nms_effective_poll_interval($pollerInterval, $rrdStep);
}

function icct_nms_ntp_poll_interval(int $id): int
{
    return icct_nms_ntp_effective_cadence(
        icct_nms_poller_seconds(),
        icct_nms_ntp_data_source_interval($id),
    );
}

/** Allow one missed cycle plus the collection timeout before hiding an old reading. */
function icct_nms_ntp_stale_window(array $device, int $step): int
{
    $step = max(1, $step);
    $interval = $step;
    return 2 * $interval + max(1, (int) ($device['timeout'] ?? 5));
}

function icct_nms_ntp_assignment($id)
{
    if (!$id || !icct_nms_ntp_ready()) {
        return [];
    }
    $assignment = db_fetch_row_prepared(
        'SELECT d.*,h.hostname,h.poller_id,h.disabled,h.deleted,COALESCE(m.meta_value,\'\') AS server_address,COALESCE(p.meta_value,\'123\') AS server_port ' .
            'FROM plugin_icct_nms_ntp_monitors d JOIN host h ON h.id=d.host_id ' .
            'LEFT JOIN plugin_icct_nms_meta m ON m.meta_key=CONCAT(\'ntp_server_\',d.host_id) ' .
            'LEFT JOIN plugin_icct_nms_meta p ON p.meta_key=CONCAT(\'ntp_port_\',d.host_id) ' .
            'WHERE d.host_id=? AND h.deleted=\'\'',
        [(int) $id],
    );
    if ($assignment) $assignment['interval_seconds'] = max(1, (int) read_config_option('poller_interval', true));
    return $assignment;
}

function icct_nms_ntp_effective_method($device)
{
    return 'udp';
}

/** Local collection must never relabel the collector's clock as an unrelated device's clock. */
function icct_nms_ntp_local_device($device, bool $validatingSave = false)
{
    $hostname = strtolower(rtrim(trim((string) $device['hostname']), '.'));
    if (in_array($hostname, ['localhost', '127.0.0.1', '::1'], true)) {
        return true;
    }
    $pollerId = (int) ($device['poller_id'] ?? 0);
    if ($hostname === '' || $pollerId < 1) {
        return false;
    }
    $address = filter_var($hostname, FILTER_VALIDATE_IP) ? inet_pton($hostname) : false;
    // The native collector address is the inventory identity even when PHP runs
    // on a separate web server or cannot see the collector's network interfaces.
    if (!$validatingSave && $pollerId !== icct_backend_inventory_collector_id()) {
        return false;
    }
    $configured = strtolower(rtrim(trim((string) db_fetch_cell_prepared(
        "SELECT hostname FROM poller WHERE id=? AND disabled=''",
        [$pollerId],
    )), '.'));
    if ($hostname === $configured ||
        ($address !== false && filter_var($configured, FILTER_VALIDATE_IP) &&
            inet_pton($configured) === $address)
    ) {
        return true;
    }
    if ($validatingSave && $pollerId !== icct_backend_inventory_collector_id()) {
        return false;
    }
    $collectorHostname = gethostname();
    if ($collectorHostname !== false && $hostname === strtolower(rtrim($collectorHostname, '.'))) {
        return true;
    }
    if ($address === false || !function_exists('net_get_interfaces')) {
        return false;
    }
    foreach (net_get_interfaces() ?: [] as $interface) {
        foreach ($interface['unicast'] ?? [] as $entry) {
            if (filter_var($entry['address'] ?? '', FILTER_VALIDATE_IP) &&
                inet_pton($entry['address']) === $address
            ) {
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
    require_once __DIR__ . '/ntp_presets.php';
    require_once __DIR__ . '/ntp_templates.php';
    if (!icct_nms_ntp_ready()) {
        throw new RuntimeException(
            'Upgrade ICCT NMS through Plugin Management before configuring NTP.',
        );
    }
    $explicitForm = array_key_exists('ntp_method', $input);
    $input = icct_nms_ntp_form_values($input);
    $input['interval_seconds'] = max(1, (int) read_config_option('poller_interval', true));
    $binding = icct_nms_ntp_binding((int) $id);
    require_once __DIR__ . '/../../shared/services/protocol_preset_service.php';
    $defaults = $binding ? $binding['settings'] : icct_nms_device_protocol_preset((int) $id, 'ntp');
    // An empty checkbox selection is intentional and must fail validation, not re-enable graphs.
    if (isset($input['ntp_graph_selection']) && !isset($input['graphs'])) $input['graphs'] = [];
    $input = array_replace($defaults, $input);
    $host = db_fetch_row_prepared(
        'SELECT hostname,poller_id FROM host WHERE id=? AND deleted=\'\'',
        [(int) $id],
    );
    if (!$host) {
        throw new RuntimeException('Existing inventory device required for NTP.');
    }
    if (!$explicitForm && trim((string) ($input['server_address'] ?? '')) === '') {
        $input['server_address'] = $host['hostname'];
    }
    $values = icct_nms_ntp_validate($input);
    $options = icct_nms_ntp_options($input, $binding['settings'] ?? []);
    $existing = icct_nms_ntp_assignment($id);
    if (icct_nms_ntp_effective_method($host + $values) === 'udp') {
        $values['expected_source'] = '';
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
            icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['ntp_port_' . (int) $id, (string) $values['server_port']]);
            if (!$existing && $assignFaultDefaults &&
                !array_key_exists('fault_rules', icct_nms_device_type_preset((int) $id)['alarms'] ?? [])) {
                require_once __DIR__ . '/../../../fcaps/services/ntp_fault_service.php';
                if (array_key_exists('alarm_rules', $input) || array_key_exists('migrated_alarm_rules', $input)) {
                    // Existing type or operator-owned NTP rules win over protocol defaults.
                    $rules = json_decode((string) db_fetch_cell_prepared(
                        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=? FOR UPDATE', ['fault_rules_' . (int) $id],
                    ), true) ?: [];
                    if (!array_filter($rules, static fn($rule) => ($rule['source'] ?? '') === 'ntp')) {
                        icct_nms_ntp_apply_alarm_preset((int) $id, $input, 'udp');
                    }
                } else {
                    icct_nms_ntp_fault_assign_defaults($id, $values);
                }
            }
            $settings = $values + $options;
            $savedRules = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['fault_rules_' . (int) $id]);
            $rules = $savedRules ? json_decode($savedRules, true, 64, JSON_THROW_ON_ERROR) : [];
            if ($existing && !empty($input['ntp_alarm_controls']) && empty($input['apply_ntp_alarm_preset'])) {
                $updatedRules = icct_nms_ntp_update_alarm_controls($rules, $values, $input);
                if ($updatedRules !== $rules) icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['fault_rules_' . (int) $id, json_encode($updatedRules, JSON_THROW_ON_ERROR)]);
                $rules = $updatedRules;
            }
            $settings = array_replace($settings, icct_nms_ntp_alarm_controls($rules)['values']);
            $settings['alarm_rules'] = array_values(array_filter($rules, static fn($rule) => ($rule['source'] ?? '') === 'ntp'));
            require_once __DIR__ . '/../../shared/services/template_selection.php';
            $settings['template_links'] = $binding
                ? ($binding['settings']['template_links'] ?? icct_nms_protocol_default_template_selection('ntp'))
                : ($input['template_links'] ?? icct_nms_protocol_default_template_selection('ntp'));
            if (!$binding) {
                require_once __DIR__.'/ntp_template_selection.php';
                $settings['template_links']=icct_nms_ntp_validate_selection(json_encode($settings['template_links'],JSON_THROW_ON_ERROR));
                icct_nms_apply_protocol_device_template((int) $id, $settings['template_links']);
            }
            $native = icct_nms_ntp_provision((int) $id, $settings);
            icct_nms_protocol_attach_extra_templates((int)$id, 'ntp', $settings['template_links']);
            icct_backend_category_execute('INSERT INTO plugin_icct_nms_ntp_bindings(host_id,settings_json,local_data_id,graph_ids) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json),local_data_id=VALUES(local_data_id),graph_ids=VALUES(graph_ids)',
                [(int) $id, json_encode($settings, JSON_THROW_ON_ERROR), $native['local_data_id'], json_encode($native['graph_ids'], JSON_THROW_ON_ERROR)]);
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
                'stale_seconds', // Keep existing observation hashes compatible.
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
    if ((int) ($device['server_port'] ?? 123) !== 123) $values['server_port'] = (int) $device['server_port'];
    $values['measurement_version'] = 3;
    return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
}

/** Display the last recorded poll and its timestamp until Cacti records another attempt. */
function icct_nms_ntp_latest($id)
{
    return icct_nms_ntp_current($id, false);
}

/** Require fresh measurements for collection and alarms by default. */
function icct_nms_ntp_current($id, bool $requireFresh = true)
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
    if ($requireFresh && ($age < 0 || $age > icct_nms_ntp_stale_window($device, icct_nms_ntp_poll_interval((int) $id)))) {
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
        'summary' => icct_nms_ntp_summary($sample, array_replace($out, ['error' => $state['last_error']]), $device),
        'collector' => $sample['collector'] ?? $out['collector'],
        'method_used' => icct_nms_ntp_methods()[$sample['collection_method'] ?? ''] ?? $out['method_used'],
        'measured_host' => $sample['measured_host'] ?? $out['measured_host'],
    ]);
}

/** Prefer Cacti's saved server zone when it enables browser-local time. */
function icct_nms_ntp_cacti_timezone(): DateTimeZone
{
    return new DateTimeZone($_SESSION['sess_php_tz'] ?? date_default_timezone_get());
}

/** Convert recorded timestamps to Cacti time. NTP packets contain no time zone. */
function icct_nms_ntp_clock_time($value, string $missing = 'Not reported', bool $milliseconds = false): string
{
    if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
        return $missing;
    }
    $zone = icct_nms_ntp_cacti_timezone();
    try {
        if (is_numeric($value)) {
            if (!is_finite((float) $value) || $value <= 0) {
                return $missing;
            }
            $date = $milliseconds
                ? DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', (float) $value))
                : new DateTimeImmutable('@' . (int) $value);
        } elseif (is_string($value)) {
            $date = new DateTimeImmutable($value, $zone);
        } else {
            return $missing;
        }
        return $date ? $date->setTimezone($zone)->format($milliseconds ? 'd M Y, H:i:s.v T' : 'd M Y, H:i:s T') : $missing;
    } catch (Exception $error) {
        return $missing;
    }
}

/** Human-facing evidence from the same saved poller observation, never a ticking browser clock. */
function icct_nms_ntp_summary(?array $sample, array $current, array $device): array
{
    $method = $sample['collection_method'] ?? $current['method'] ?? icct_nms_ntp_effective_method($device);
    $target = $sample['measured_host'] ?? $current['measured_host'] ??
        (($method === 'udp' ? ($device['server_address'] ?? '') : '') ?: $device['hostname']);
    $source = $method === 'udp' ? 'Upstream source not reported by Direct NTP'
        : ($sample['source_address'] ?? 'No selected source reported');
    $deviceTime = $method === 'udp' ? ($sample['server_sent_epoch'] ?? null) : ($sample['target_clock_epoch'] ?? null);
    $sourceTime = $sample['source_clock_epoch'] ?? null;
    return [
        'target' => $target,
        'source' => $source,
        'target_time' => icct_nms_ntp_clock_time($deviceTime),
        'source_time' => icct_nms_ntp_clock_time($sourceTime),
        'reference_time' => icct_nms_ntp_clock_time($sample['reference_epoch'] ?? null),
        'explanation' => !$sample ? (($current['error'] ?? '') ?: 'No measurement was recorded for this collection attempt.')
            : ($method === 'udp' ? 'Cacti queries this device as an NTP server. Its reply supplies the device time, but does not identify or read its upstream clock.'
            : $target . (!empty($sample['synchronized']) ? ' is synchronized using ' : ' is not synchronized. Reported source: ') . $source . '.'),
        'clock_note' => 'Times are snapshots from the last collection, not continuously running clocks. Source transmit and device read times can differ by network and command delay. Not reported means the clock was not measured; no time is invented.',
    ];
}
