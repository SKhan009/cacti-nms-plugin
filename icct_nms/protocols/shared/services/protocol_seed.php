<?php

/** Portable, non-secret starter values. Run only from plugin install/upgrade. */
require_once __DIR__ . '/../../netflow/services/netflow_service.php';
require_once __DIR__ . '/protocol_preset_service.php';
require_once __DIR__ . '/../../../fcaps/services/ntp_fault_service.php';
function icct_nms_protocol_starters()
{
    $pollerCadence = max(1, (int) read_config_option('poller_interval'));
    $ntpInterval = $pollerCadence;
    $ntpFaultDefaults = icct_nms_ntp_fault_default_preset();
    $neighbourInterval = $pollerCadence;
    $snmpDiscoveryInterval = $pollerCadence;
    $hostname = gethostname() ?: 'localhost';
    if (!filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        $hostname = 'localhost';
    }
    return [
        'snmp' => [
            'snmp_version' => 2,
            'snmp_port' => 161,
            'snmp_timeout' => 500,
            'max_oids' => 10,
            'availability_method' => 2,
            'ping_method' => 1,
            'ping_timeout' => 400,
            'ping_retries' => 1,
            'snmp_username' => '',
            'snmp_auth_protocol' => '[None]',
            'snmp_priv_protocol' => '[None]',
            'snmp_context' => '',
            'snmp_security_level' => 'noAuthNoPriv',
        ],
        'snmp_notifications' => [
            'trap_enabled' => '0',
            'trap_source_mode' => 'device',
        ],
        'snmp_discovery' => [
            'interval_seconds' => $snmpDiscoveryInterval,
            'refresh_seconds' => 30,
        ],
        'cdp' => [
            'interval_seconds' => $neighbourInterval,
            'refresh_seconds' => 30,
        ],
        'lldp' => [
            'interval_seconds' => $neighbourInterval,
            'refresh_seconds' => 30,
        ],
        'ssh' => [
            'port' => 22,
            'connect_timeout' => 10,
            'session_timeout' => 600,
            'command_timeout' => 30,
            'retries' => 1,
            'keepalive' => 30,
            'auth_method' => 'password',
            'username' => 'operator',
            'monitoring' => '0',
        ],
        'serial' => [
            'serial_interface' => 'rs485',
            'baud_rate' => 9600,
            'data_bits' => 8,
            'parity' => 'even',
            'stop_bits' => 1,
            'flow_control' => 'none',
            'response_timeout' => 3,
            'serial_retries' => 2,
            'serial_interval' => $pollerCadence,
            'serial_protocol' => 'modbus_rtu',
        ],
        'syslog' => [
            'severity_codes' => json_encode(range(0, 7)),
            'facility_codes' => json_encode(range(0, 23)),
            'match_strings' => '[]',
            'transport' => 'both',
            'console_refresh_seconds' => ICCT_SYSLOG_REFRESH_DEFAULT,
        ],
        'ntp' => [
            'method' => 'udp',
            'timeout' => 5,
            'interval_seconds' => $ntpInterval,
            'stale_seconds' => 3 * $ntpInterval,
            'server_address' => '',
            'server_port' => 123,
            'expected_source' => '',
            'retention_days' => 30,
            'graphs' => array_keys(icct_nms_ntp_graph_groups()),
            'maximum_offset_ms' => $ntpFaultDefaults['absolute_offset_ms']['maximum'],
            'maximum_delay_ms' => $ntpFaultDefaults['peer_delay_ms']['maximum'],
            'alarm_unsynchronized' => $ntpFaultDefaults['synchronized']['enabled'] ? '1' : '0',
        ],
        'netflow' => array_replace(icct_nms_netflow_defaults(), ['collector' => $hostname]),
    ];
}
function icct_nms_seed_protocol_presets()
{
    $lock = 'icct_protocol_defaults';
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,5)', [$lock]) !== 1) {
        throw new RuntimeException('Protocol defaults are busy. Retry the upgrade.');
    }
    $execute = static function ($sql, $args = []) {
        if (!db_execute_prepared($sql, $args)) {
            throw new RuntimeException('Could not save protocol starter presets.');
        }
    };
    try {
        $before = icct_nms_protocol_presets();
        $presets = $before;
        $starters = icct_nms_protocol_starters();
        foreach ($starters as $protocol => $starter) {
            // Presets use stored field names, which can differ from the form inputs.
            $extra = match ($protocol) {
                'ssh' => ['template_links'],
                'ntp' => [...icct_nms_ntp_setting_fields(), 'template_links', 'alarm_rules', 'migrated_alarm_rules'],
                'netflow' => ['template_links', 'automatic', 'transport', 'expected_version', 'destination_mode'],
                default => [],
            };
            $allowed = array_fill_keys(array_merge(
                array_keys($starter), icct_nms_protocol_preset_fields($protocol), $extra,
            ), true);
            $presets[$protocol] = array_replace(
                $starter,
                array_intersect_key($before[$protocol] ?? [], $allowed),
            );
        }
        $oldVersions = icct_nms_protocol_profiles();
        $versions = [];
        foreach (icct_nms_protocol_variants() as $protocol => $variant) {
            foreach ($variant['labels'] as $value => $label) {
                $base = array_replace($starters[$protocol], [$variant['field'] => (string) $value]);
                if ($protocol === 'serial' && $value === 'modbus_ascii') {
                    $base['data_bits'] = 7;
                }
                $active = $before[$protocol] ?? [];
                $existing =
                    $oldVersions[$protocol][$value] ??
                    ((string) ($active[$variant['field']] ?? '') === (string) $value
                        ? $active
                        : []);
                $versions[$protocol][$value] = array_replace(
                    $base,
                    array_intersect_key(
                        $existing,
                        array_flip(array_merge(icct_nms_protocol_preset_fields($protocol), $protocol === 'ssh' ? ['template_links'] : [])),
                    ),
                    [$variant['field'] => (string) $value],
                );
            }
        }
        $execute('START TRANSACTION');
        try {
            foreach (
                [
                    'protocol_defaults' => [$before, $presets],
                    'protocol_versions' => [$oldVersions, $versions],
                ]
                as $key => [$old, $new]
            ) {
                if ($old === $new) {
                    continue;
                }
                $execute(
                    'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                        'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
                    [$key, json_encode($new, JSON_THROW_ON_ERROR)],
                );
            }
            $execute('COMMIT');
        } catch (Throwable $e) {
            $execute('ROLLBACK');
            throw $e;
        }
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
