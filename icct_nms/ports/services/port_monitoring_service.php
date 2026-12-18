<?php

require_once __DIR__ . '/port_evidence.php';
require_once __DIR__ . '/../../inventory/discovery/services/onboarding_snapshot.php';
require_once __DIR__ . '/backend/hardware.php';

/** Device-owned alarm settings bound to a real interface index and name. */
function icct_nms_saved_port_monitoring($id)
{
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [
        'port_monitoring_' . $id,
    ]);
    $settings = json_decode((string) $raw, true);
    return is_array($settings) &&
        is_bool($settings['enabled'] ?? null) &&
        is_array($settings['ports'] ?? null)
        ? $settings
        : null;
}
function icct_nms_port_type_defaults($type, $ports)
{
    $settings = ['enabled'=>$type['enabled'], 'ports'=>[]];
    foreach (icct_nms_port_slots($ports, 0)['ports'] as $port) {
        $index = $port['index'];
        $slot = empty($port['hardware']) ? ($port['panel_port'] ?? 0) : 0;
        $rule = $type['ports']['slot:' . $slot] ?? $type['ports'][$index . ':' . $port['name']] ?? $type['ports']['default'] ?? null;
        if (!$rule) continue;
        $rule['name'] = $port['name'];
        if (!empty($port['hardware'])) $rule['admin_severity'] = '';
        $settings['ports'][$index] = $rule;
    }
    return $settings;
}

function icct_nms_port_monitoring($id, $view = null)
{
    $saved = icct_nms_saved_port_monitoring($id);
    $class = db_fetch_row_prepared("SELECT category_id,device_type FROM plugin_icct_nms_device_classification
        WHERE host_id=? AND device_type<>''", [$id]);
    if ($class) {
        $snapshot = icct_nms_onboarding_type((int) $id, $class);
        $raw = $snapshot ? '' : db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['device_type_profiles']);
        foreach ($snapshot ? [$snapshot] : (json_decode((string) $raw, true) ?: []) as $type) {
            if (isset($type['port_settings']) && (int) $type['category_id'] === (int) $class['category_id']
                && $type['name'] === $class['device_type']) {
                if ($view === null) {
                    $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted=''", [$id]);
                    $view = $host ? icct_nms_config_ports_view($host) : ['ports'=>[]];
                }
                $ports = array_column($view['ports'], null, 'index');
                foreach (icct_nms_port_alarm_snapshot($id)['ports'] ?? [] as $index=>$previous) {
                    if (!isset($ports[$index]) && !empty($previous['name'])) {
                        $ports[$index] = ['index'=>$index, 'name'=>$previous['name'], 'hardware'=>$index > 2147483647];
                    }
                }
                $inherited = icct_nms_port_type_defaults($type['port_settings'], $ports);
                // Saved per-interface rules win; newly discovered ports still inherit their preset.
                return [
                    'enabled' => $saved['enabled'] ?? $inherited['enabled'],
                    'ports' => array_replace($inherited['ports'], $saved['ports'] ?? []),
                ];
            }
        }
    }
    return $saved ?? ['enabled'=>true, 'ports'=>[]];
}

function icct_nms_validate_type_ports($raw, $capacity = 65535)
{
    if (!is_string($raw) || strlen($raw) > 60000) throw new InvalidArgumentException('Invalid port preset.');
    $settings = json_decode($raw, true);
    if (!is_bool($settings['enabled'] ?? null) || !is_array($settings['ports'] ?? null)) {
        throw new InvalidArgumentException('Invalid port preset.');
    }
    $out = ['enabled'=>$settings['enabled'], 'ports'=>[]];
    foreach ($settings['ports'] as $key=>$row) {
        $name = $row['name'] ?? '';
        $index = $key === 'default' ? 1 : (int) $key;
        if (preg_match('/^slot:([1-9][0-9]{0,4})$/D', (string) $key, $match)) {
            $index = (int) $match[1];
            if ($index > $capacity) continue;
            $name = $row['name'] = 'Port ' . $index;
        } elseif (!is_string($name) || $name === '' || ($key === 'default' ? $name !== 'All other ports' : $key !== "$index:$name")) {
            throw new InvalidArgumentException('Invalid port identity.');
        }
        $valid = icct_nms_port_monitor_validate(['enabled'=>$out['enabled'], 'ports'=>[$index=>$row]], [$index=>$name]);
        $out['ports'][$key] = $valid['ports'][$index];
    }
    return $out;
}
function icct_nms_port_monitor_validate($settings, $known)
{
    if (
        !is_array($settings) ||
        !is_bool($settings['enabled'] ?? null) ||
        !is_array($settings['ports'] ?? null) ||
        count($settings['ports']) > 4096
    ) {
        throw new InvalidArgumentException('Invalid port monitoring settings.');
    }
    $out = ['enabled' => $settings['enabled'], 'ports' => []];
    foreach ($settings['ports'] as $key => $row) {
        // Older browser drafts used sparse arrays, which JSON pads with null.
        if ($row === null) {
            continue;
        }
        if (
            !ctype_digit((string) $key) ||
            (int) $key < 1 ||
            !is_array($row) ||
            !isset($known[$key]) ||
            $known[$key] !== ($row['name'] ?? null)
        ) {
            throw new InvalidArgumentException(
                'Port identity changed. Reload the device before saving.',
            );
        }
        foreach (['oper_severity', 'admin_severity'] as $field) {
            if (
                !in_array(
                    $row[$field] ?? '',
                    ['', 'Information', 'Warning', 'Minor', 'Major', 'Critical'],
                    true,
                )
            ) {
                throw new InvalidArgumentException('Select a valid port severity.');
            }
        }
        if (
            !empty($row['alarm']) &&
            (($row['oper_severity'] ?? '') === '' || ((int) $key <= 2147483647 && ($row['admin_severity'] ?? '') === ''))
        ) {
            throw new InvalidArgumentException(
                'Select both down-state severities for enabled port alarms.',
            );
        }
        $out['ports'][$key] = [
            'name' => $row['name'],
            'alarm' => !empty($row['alarm']),
            'cnms' => !empty($row['cnms']),
            'oper_severity' => $row['oper_severity'] ?? '',
            'admin_severity' => $row['admin_severity'] ?? '',
        ];
    }
    return $out;
}
function icct_nms_save_port_monitoring($id, $input)
{
    icct_backend_require_management(3);
    $host = icct_nms_device($id);
    $raw = $input['port_settings'] ?? '';
    if (!is_string($raw) || strlen($raw) > 1000000) {
        throw new InvalidArgumentException('Port settings exceeded limit.');
    }
    $known = array_column(icct_nms_config_ports_view($host)['ports'], 'name', 'index');
    foreach (icct_nms_port_monitoring($id)['ports'] as $index => $row) {
        if (!isset($known[$index])) {
            $known[$index] = $row['name'];
        }
    }
    try {
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new InvalidArgumentException(
            'Port settings could not be read. Reopen Port Config and try again.',
            0,
            $error,
        );
    }
    $settings = icct_nms_port_monitor_validate($decoded, $known);
    icct_backend_category_execute(
        'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
            'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
        ['port_monitoring_' . $id, json_encode($settings, JSON_THROW_ON_ERROR)],
    );
}
/** Use only the collector's direct interface observation for port-config alarms.
 * RRD buckets can average enumerations or lag the IF-MIB snapshot. The graph
 * display remains unchanged, but must not replace the alarm's live evidence. */
function icct_nms_port_alarm_view($host): array
{
    $view = icct_backend_ports_view($host);
    $hardware = icct_nms_hardware_view($host);
    $view['ports'] = array_merge($view['ports'], icct_nms_hardware_ports(
        $hardware, icct_nms_saved_port_monitoring($host['id']) ?? ['ports'=>[]]
    ));
    return $view;
}

/** Existing rules can use the original ifName or the same interface's ifDescr.
 * Caller has already bound the observation to the saved ifIndex; never match a different index. */
function icct_nms_port_rule_name_matches(array $port, string $name): bool
{
    if ($name === '') return false;
    if (($port['name'] ?? '') === $name) return true;
    if (!empty($port['hardware'])) return false;
    return in_array($name, [$port['reported_name'] ?? '', $port['description'] ?? ''], true);
}

function icct_nms_port_fault_state($port, $rule, $fresh, array $previous = [])
{
    if (!$fresh) {
        return 'Unknown';
    }
    if (!empty($port['hardware'])) {
        return ($port['oper'] ?? null) === 1 ? 'Normal' : (($port['oper'] ?? null) === 2 ? ($rule['oper_severity'] ?: 'Unknown') : 'Unknown');
    }
    // Admin DOWN is an independent configured condition, even if oper reports UP.
    if (($port['admin'] ?? null) === 2) {
        return $rule['admin_severity'] ?: 'Unknown';
    }
    // A first fresh operational DOWN can raise an alarm when admin is unavailable.
    // Never reclassify an existing incident from partial admin evidence.
    $admin = $port['admin'] ?? null;
    if (in_array($port['oper'] ?? null, [2, 7], true) &&
        ($admin === 1 || ($admin === null && (
            !icct_nms_port_alarm_severity($previous['active'] ?? '') ||
            (($previous['admin'] ?? null) === null && in_array($previous['oper'] ?? null, [2, 7], true) &&
                icct_nms_port_alarm_severity($previous['state'] ?? ''))
        )))) {
        return $rule['oper_severity'] ?: 'Unknown';
    }
    if (($port['admin'] ?? null) === 1 && ($port['oper'] ?? null) === 1) {
        return 'Normal';
    }
    return 'Unknown';
}
function icct_nms_port_faults($host, bool $collector = false)
{
    $view = icct_nms_port_alarm_view($host);
    $settings = icct_nms_port_monitoring((int) $host['id'], $view);
    if (!$settings['enabled']) {
        return [];
    }
    $ports = array_column($view['ports'], null, 'index');
    $out = [];
    $saved = icct_nms_port_alarm_snapshot((int) $host['id']);
    foreach ($settings['ports'] as $index => $rule) {
        if (empty($rule['alarm'])) {
            continue;
        }
        $port = $ports[$index] ?? [];
        $fresh = ($port['fresh'] ?? $view['fresh']) && icct_nms_port_rule_name_matches($port, $rule['name']);
        $previous = $saved['ports'][$index] ?? [];
        $sameContext = ($previous['name'] ?? '') === $rule['name'] &&
            ($saved['endpoint'] ?? '') === icct_nms_port_alarm_endpoint($host);
        $state = icct_nms_port_fault_state($port, $rule, $fresh, $sameContext ? $previous : []);
        if (
            !$collector && $state === 'Unknown' &&
            ($host['disabled'] ?? '') === '' &&
            ($previous['name'] ?? '') === $rule['name'] &&
            ($saved['endpoint'] ?? '') === icct_nms_port_alarm_endpoint($host) &&
            icct_nms_port_alarm_severity($previous['active'] ?? '')
        ) {
            $state = $previous['active'];
        }
        $out[] = [
            'rule' => 'port:' . $index,
            'graph_id' => 0,
            'graph' => $rule['name'] . ' link status',
            'value' => $fresh ? ($port['oper'] ?? null) : null,
            'sample_time' => $fresh ? ($port['collected'] ?? $view['collected']) : 0,
            'observed_at' => $fresh ? date('Y-m-d H:i:s', (int) ($port['collected'] ?? $view['collected'])) : null,
            'state' => $state,
            'port_context' => $sameContext ? ($previous['details'] ?? []) : [],
        ];
    }
    return $out;
}

/** Persisted active state is separate from the last observed state. */
function icct_nms_port_alarm_snapshot($id)
{
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [
        'port_alarm_state_' . $id,
    ]);
    $value = json_decode((string) $raw, true);
    return is_array($value) ? $value : ['ports' => []];
}
function icct_nms_port_alarm_severity($value)
{
    return in_array($value, ['Information', 'Warning', 'Minor', 'Major', 'Critical'], true);
}
function icct_nms_port_alarm_endpoint($host)
{
    return hash(
        'sha256',
        json_encode([
            (int) $host['id'],
            (string) ($host['hostname'] ?? ''),
            (int) ($host['poller_id'] ?? 0),
        ]),
    );
}
/** Pure state transition: missing/stale readings never claim an alarm recovered. */
function icct_nms_port_alarm_transition($previous, $state, $name, $contextChanged = false)
{
    $before = $previous['active'] ?? '';
    $active =
        $state === 'Unknown' && !$contextChanged
            ? $before
            : (icct_nms_port_alarm_severity($state)
                ? $state
                : '');
    $event = 'Observed';
    if ($contextChanged) {
        $event = 'Configuration changed';
    } elseif ($state === 'Disabled') {
        $event = 'Monitoring disabled';
    } elseif ($state === 'Unknown') {
        $event = 'Observation unavailable';
    } elseif ($before !== '' && $active === '') {
        $event = 'Cleared';
    } elseif ($before === '' && $active !== '') {
        $event = 'Raised';
    } elseif ($before !== $active) {
        $event = 'Severity changed';
    } elseif (($previous['state'] ?? '') === 'Unknown') {
        $event = 'Observation restored';
    }
    $changed =
        !$previous ||
        $contextChanged ||
        ($previous['state'] ?? '') !== $state ||
        $before !== $active ||
        ($previous['name'] ?? '') !== $name;
    return [
        'name' => $name,
        'state' => $state,
        'active' => $active,
        'event' => $event,
        'changed' => $changed,
    ];
}
/** Poller-owned history write; web views only read saved observations. */
function icct_nms_record_port_alarms($host, $view, $settings)
{
    $id = (int) $host['id'];
    $lock = 'icct_nms_port_alarm_' . $id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,0)', [$lock]) !== 1) {
        return;
    }
    try {
        icct_backend_category_execute('START TRANSACTION', []);
        $saved = icct_nms_port_alarm_snapshot($id);
        $next = ['endpoint' => icct_nms_port_alarm_endpoint($host), 'ports' => []];
        $ports = array_column($view['ports'], null, 'index');
        foreach (
            array_unique(
                array_merge(array_keys($settings['ports']), array_keys($saved['ports'] ?? [])),
            )
            as $index
        ) {
            $rule = $settings['ports'][$index] ?? null;
            $previous = $saved['ports'][$index] ?? [];
            $enabled =
                $settings['enabled'] && !empty($rule['alarm']) && ($host['disabled'] ?? '') === '';
            if (!$enabled && !$previous) {
                continue;
            }
            $name = $rule['name'] ?? $previous['name'];
            $port = $ports[$index] ?? [];
            $observation = array_replace($view, array_intersect_key($port, array_flip(['fresh', 'source', 'collected'])));
            $fresh = $observation['fresh'] && icct_nms_port_rule_name_matches($port, $name);
            $changedContext =
                $previous &&
                (($saved['endpoint'] ?? '') !== $next['endpoint'] ||
                    ($previous['name'] ?? '') !== $name);
            $state = $enabled ? icct_nms_port_fault_state($port, $rule, $fresh, $changedContext ? [] : $previous) : 'Disabled';
            $transition = icct_nms_port_alarm_transition($previous, $state, $name, $changedContext);
            $admin = $fresh ? $port['admin'] ?? null : null;
            $oper = $fresh ? $port['oper'] ?? null : null;
            if (
                !$transition['changed'] &&
                (($previous['admin'] ?? null) !== $admin || ($previous['oper'] ?? null) !== $oper)
            ) {
                $transition['changed'] = true;
                $transition['event'] = 'Interface state changed';
            }
            if (
                $fresh &&
                isset($previous['details']['last_sample']) &&
                (int) $observation['collected'] < (int) $previous['details']['last_sample']
            ) {
                $next['ports'][$index] = $previous;
                continue;
            }
            if (!$transition['changed'] && $fresh && !isset($previous['details'])) {
                $transition['changed'] = true;
                $transition['event'] = 'Observation details recorded';
            }
            $transition['details'] = icct_nms_port_evidence(
                $previous,
                $port,
                $observation,
                $transition,
                $changedContext,
            );
            if (!$transition['changed'] && $fresh) {
                foreach (['source', 'kind', 'if_type', 'connector_present'] as $field) {
                    if (
                        ($previous['details'][$field] ?? null) !==
                        ($transition['details'][$field] ?? null)
                    ) {
                        $transition['changed'] = true;
                        $transition['event'] = 'Interface metadata changed';
                        break;
                    }
                }
            }
            $transition['admin'] = $admin;
            $transition['oper'] = $oper;
            if ($transition['changed']) {
                icct_backend_category_execute(
                    'INSERT INTO ' .
                        ('plugin_icct_nms_port_alarm_events(host_id,if_index,port_name,event,state_before,' .
                            'state_after,severity_before,severity_after,admin_status,oper_status,collected_at,' .
                            'created_at,incident_key,details_json) ') .
                        'VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW(),?,?)',
                    [
                        $id,
                        (int) $index,
                        $name,
                        $transition['event'],
                        $previous['state'] ?? '',
                        $state,
                        $previous['active'] ?? '',
                        $transition['active'],
                        $admin,
                        $oper,
                        $fresh ? date('Y-m-d H:i:s', (int) $observation['collected']) : null,
                        $transition['details']['incident_key'],
                        json_encode($transition['details'], JSON_THROW_ON_ERROR),
                    ],
                );
            }
            unset($transition['event'], $transition['changed']);
            $next['ports'][$index] = $transition;
        }
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['port_alarm_state_' . $id, json_encode($next, JSON_THROW_ON_ERROR)],
        );
        icct_backend_category_execute('COMMIT', []);
    } catch (Throwable $error) {
        icct_backend_category_execute('ROLLBACK', []);
        throw $error;
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
function icct_backend_collect_port_alarms()
{
    $collector = icct_backend_inventory_collector_id();
    $conditions = ["m.meta_key IS NOT NULL", "state.meta_key IS NOT NULL"];
    $args = [$collector];
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['device_type_profiles']);
    foreach (json_decode((string) $raw, true) ?: [] as $type) {
        if (empty($type['port_settings']['ports'])) continue;
        $conditions[] = '(c.category_id=? AND c.device_type=?)';
        array_push($args, $type['category_id'], $type['name']);
    }
    $hosts = db_fetch_assoc_prepared("SELECT h.* FROM host h
        LEFT JOIN plugin_icct_nms_device_classification c ON c.host_id=h.id
        LEFT JOIN plugin_icct_nms_meta m ON m.meta_key=CONCAT('port_monitoring_',h.id)
        LEFT JOIN plugin_icct_nms_meta state ON state.meta_key=CONCAT('port_alarm_state_',h.id)
        WHERE h.deleted='' AND h.poller_id=? AND (" . implode(' OR ', $conditions) . ')', $args);
    foreach ($hosts as $host) {
        try {
            $view = icct_nms_port_alarm_view($host);
            icct_nms_record_port_alarms($host, $view, icct_nms_port_monitoring((int) $host['id'], $view));
        } catch (Throwable $error) {
            cacti_log(
                'ICCT NMS port alarm history for device ' .
                    (int) $host['id'] .
                    ': ' .
                    $error->getMessage(),
                false,
                'ICCT NMS',
            );
        }
    }
}
