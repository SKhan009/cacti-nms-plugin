<?php

require_once __DIR__ . '/../../../protocols/shared/services/protocol_choices.php';
require_once __DIR__ . '/../../../presets/services/type_selections.php';

/** Validate the bounded, page-scoped selection before loading or saving any result. */
function icct_nms_discovery_selection_ids($input)
{
    if (!is_array($input) || !$input || count($input) > 100) {
        throw new InvalidArgumentException('Select between 1 and 100 devices.');
    }
    $ids = [];
    foreach ($input as $id) {
        if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1 || (int) $id > 4294967295) {
            throw new InvalidArgumentException('Invalid discovery selection.');
        }
        $ids[] = (int) $id;
    }
    return array_values(array_unique($ids));
}

/** Use each result's own collector, site and network defaults; never a neighbour's settings. */
function icct_nms_discovery_selection_values($id)
{
    $values = array_replace(icct_nms_defaults(), [
        'short_name' => '', 'serial_number' => '', 'mac_address' => '', 'chassis_id' => '',
        'category_id' => 0, 'device_type' => '', 'rack_id' => 0, 'rack_position' => '',
        'cross_launch_url' => '', 'notes' => '', 'enabled' => '1',
    ], icct_nms_scan_wizard_values($id));
    $values['discovery_result'] = $id;
    if (trim((string) $values['description']) === '') $values['description'] = $values['hostname'];
    return $values;
}

/** Public discovery fields only: never render credential records or raw evidence JSON. */
function icct_nms_discovery_selection_details(array $result, array $job, array $values): array
{
    require_once __DIR__ . '/../../../shared/services/discovery_presentation.php';
    $e = $result['evidence'];
    $config = json_decode($job['config_json'] ?? '{}', true) ?: [];
    $text = static function ($value) {
        $value = is_scalar($value) ? trim((string) $value) : '';
        return in_array(strtolower($value), ['', '-', '—', 'unknown', 'not detected'], true) ? '-' : $value;
    };
    $lookup = static function ($table, $id) use ($text) {
        static $cache = [];
        if (!(int) $id) return '-';
        $queries = [
            'template' => 'SELECT name FROM host_template WHERE id=?',
            'network' => 'SELECT name FROM automation_networks WHERE id=?',
            'collector' => 'SELECT name FROM poller WHERE id=?',
            'site' => 'SELECT name FROM sites WHERE id=?',
        ];
        $key = $table . ':' . (int) $id;
        return $cache[$key] ?? ($cache[$key] = $text(db_fetch_cell_prepared($queries[$table], [(int) $id])));
    };
    $protocols = [];
    if (!empty($e['icmp'])) $protocols[] = 'ICMP';
    if (!empty($e['snmp'])) $protocols[] = 'SNMP';
    if (!empty($e['ports']['open'])) $protocols[] = 'TCP';
    if (isset($e['ssh_state'])) $protocols[] = icct_nms_discovery_ssh_label($e['ssh_state']);
    foreach (['lldp', 'cdp'] as $protocol) {
        if (!empty($e['neighbors'][$protocol])) $protocols[] = strtoupper($protocol);
    }
    $requested = array_map(static fn($v) => $v === 'ports' ? 'TCP' : strtoupper((string) $v), $config['methods'] ?? []);
    return [
        'Configured protocols' => icct_nms_discovery_protocol_labels($values['onboard_protocols'] ?? []),
        'Discovery protocols' => $protocols ? implode(' / ', $protocols)
            : ($requested ? 'Configured: ' . implode(' / ', $requested) : 'No detection reported'),
        'Device template' => $lookup('template', $values['host_template_id'] ?? 0),
        'Operating system' => $text(icct_nms_discovery_operating_system(['sysDescr' => $e['sysDescr'] ?? ''])),
        'Network' => $lookup('network', $job['network_id'] ?? 0),
        'Collector' => $lookup('collector', $values['poller_id'] ?? 0),
        'Site' => $lookup('site', $values['site_id'] ?? 0),
        'Scan' => $text($job['name'] ?? ''),
        'Requested methods' => $text(implode(' / ', $requested)),
        'Last observed' => $text(icct_nms_display_time($result['observed_at'] ?? '')),
        'SNMP system name' => $text($e['sysName'] ?? ''),
        'System description' => $text($e['sysDescr'] ?? ''),
        'System object ID' => $text($e['sysObjectID'] ?? ''),
        'System location' => $text($e['sysLocation'] ?? ''),
        'System contact' => $text($e['sysContact'] ?? ''),
        'System uptime (ticks)' => $text($e['sysUptime'] ?? ''),
        'Open TCP ports' => $text(implode(', ', $e['ports']['open'] ?? [])),
        'LLDP neighbours' => (string) count($e['neighbors']['lldp'] ?? []),
        'CDP neighbours' => (string) count($e['neighbors']['cdp'] ?? []),
        'Discovery notes' => $text(implode(' ', array_filter(array_merge(
            [$result['error'] ?? ''], array_values($e['method_errors'] ?? []),
        ), 'is_scalar'))),
    ];
}

/** Read a native result that is still available for individual onboarding. */
function icct_nms_native_discovery_candidate($id)
{
    $native = db_fetch_row_prepared(
        "SELECT d.*,n.name AS network_name,n.poller_id,n.site_id,n.ping_method,n.ping_port,n.ping_timeout,n.ping_retries
         FROM automation_devices d
         JOIN automation_networks n ON n.id=d.network_id
         WHERE d.id=? AND d.known=0 AND NOT EXISTS
         (SELECT 1 FROM host h WHERE h.deleted='' AND h.poller_id=n.poller_id AND h.hostname=d.ip)",
        [$id],
    );
    if (!$native || !filter_var($native['ip'], FILTER_VALIDATE_IP)) {
        throw new InvalidArgumentException('This discovery entry is unavailable for manual addition.');
    }
    return $native;
}


function icct_nms_discovery_protocol_labels(array $protocols): string
{
    $labels = icct_nms_protocol_choices();
    $names = array_intersect_key($labels, array_flip($protocols));
    return $names ? implode(' / ', $names) : '-';
}

function icct_nms_native_discovery_protocols(array $native): string
{
    $labels = !empty($native['snmp']) ? ['SNMP'] : [];
    $configured = [
        PING_ICMP => 'ICMP', PING_TCP => 'TCP', PING_TCP_CLOSED => 'TCP',
        PING_UDP => 'UDP', PING_SNMP => 'SNMP',
    ][(int) ($native['ping_method'] ?? 0)] ?? null;
    if ($configured && !in_array($configured, $labels, true)) {
        $labels[] = 'Configured: ' . $configured;
    }
    return $labels ? implode(' / ', $labels) : 'No detection reported';
}

/** Use the Cacti template match when native discovery retained enough identity evidence. */
function icct_nms_native_discovery_template(array $native, array $type): array
{
    global $config;
    $rules = icct_nms_type_selected_ids($type, 'automation_rule_ids', 'automation_rule_id');
    if ($rules) {
        $templates = db_fetch_assoc_prepared(
            'SELECT ht.id AS host_template,ht.name,
                    IF(MIN(at.availability_method)=MAX(at.availability_method),MIN(at.availability_method),NULL) AS availability_method
             FROM automation_templates at JOIN host_template ht ON ht.id=at.host_template
             WHERE at.id IN (' . implode(',', array_fill(0, count($rules), '?')) . ')
             GROUP BY ht.id,ht.name',
            $rules,
        );
        if (count($templates ?: []) === 1) {
            return $templates[0];
        }
    }
    if (!empty($native['os'])) {
        $saved = db_fetch_row_prepared(
            'SELECT at.host_template,ht.name,at.availability_method FROM automation_templates at
             JOIN host_template ht ON ht.id=at.host_template
             WHERE ht.name=? ORDER BY at.sequence,at.id LIMIT 1',
            [$native['os']],
        );
        if ($saved) return $saved;
    }
    if (empty($native['sysDescr']) && empty($native['sysName'])) {
        return [];
    }
    require_once $config['base_path'] . '/lib/api_automation.php';
    return automation_find_os($native['sysDescr'], '', $native['sysName']) ?: [];
}

/** Add a reviewed native result through Cacti, then apply its network onboarding preset. */
function icct_nms_native_discovery_add(int $id): int
{
    global $config;
    icct_backend_require_management(3);
    icct_backend_require_management(23);
    require_once $config['base_path'] . '/lib/api_device.php';
    require_once $config['base_path'] . '/lib/api_automation.php';
    $lock = 'icct_discovery_onboard';
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) {
        throw new RuntimeException('Another device is being added. Retry shortly.');
    }
    try {
        $native = icct_nms_native_discovery_candidate($id);
        $matches = icct_nms_scan_existing($native['ip'], $native);
        if (count($matches) > 1) throw new InvalidArgumentException('Multiple inventory matches. Review the device first.');
        if ($matches) {
            icct_backend_require_device_access($matches[0]);
            return $matches[0];
        }
        $networkId = (int) $native['network_id'];
        if (db_fetch_cell_prepared('SELECT COUNT(*) FROM automation_processes WHERE network_id=?', [$networkId])) {
            throw new InvalidArgumentException('Wait for native Cacti discovery to finish before adding this device.');
        }
        $native['snmp_sysName'] = $native['sysName'];
        [$type] = icct_nms_automation_defaults($networkId);
        $template = icct_nms_native_discovery_template($native, $type);
        $native['host_template'] = (int) ($template['host_template'] ?? 0);
        if (isset($template['availability_method'])) {
            $native['availability_method'] = $template['availability_method'];
        }
        $saved = (int) automation_add_device($native, true);
        if (!$saved) {
            throw new RuntimeException('Cacti could not add this discovered device.');
        }
        icct_nms_automation_host_created(icct_nms_device($saved), $networkId);
        return $saved;
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
