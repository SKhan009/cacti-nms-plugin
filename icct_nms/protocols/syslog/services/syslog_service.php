<?php

/** Device-facing Syslog configuration helpers. */

function icct_nms_syslog_assignment($id)
{
    return icct_backend_syslog_assignment((int) $id);
}

function icct_nms_save_syslog($id, $host, $input)
{
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);

    $binding = icct_nms_syslog_assignment($id);
    $source = icct_nms_syslog_ip($binding['source_address'] ?? $host['hostname'] ?? '');
    $transport = strtolower((string) ($input['transport'] ?? 'both'));
    if (!in_array($transport, ['udp', 'tcp', 'both'], true)) {
        throw new InvalidArgumentException('Select UDP, TCP or Both for Syslog transport.');
    }

    $filters = icct_backend_syslog_filters($input);
    $derived_max = $filters['severity_codes'] ? max($filters['severity_codes']) : 0;
    $max_severity = filter_var($input['max_severity'] ?? $derived_max, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 7],
    ]);
    if ($max_severity === false) {
        throw new InvalidArgumentException('Select a valid Syslog severity threshold.');
    }
    $enabled = icct_backend_protocol_enabled($id, 'syslog') ? 1 : 0;
    icct_nms_syslog_source_write($id, $source, static function () use (
        $id,
        $enabled,
        $source,
        $transport,
        $max_severity,
        $filters,
    ) {
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_syslog_devices(host_id,enabled,source_address,transport,' .
                "max_severity,severity_codes,facility_codes,match_strings,updated_by,updated_at)\n         " .
                "VALUES(?,?,?,?,?,?,?,?,?,NOW())\n         ON DUPLICATE KEY UPDATE enabled=VALUES(enabled)," .
                "source_address=VALUES(source_address),transport=VALUES(transport),\n         " .
                'max_severity=VALUES(max_severity),severity_codes=VALUES(severity_codes),' .
                'facility_codes=VALUES(facility_codes),match_strings=VALUES(match_strings),' .
                'updated_by=VALUES(updated_by),updated_at=NOW()',
            [
                (int) $id,
                $enabled,
                $source,
                $transport,
                (int) $max_severity,
                json_encode($filters['severity_codes'], JSON_THROW_ON_ERROR),
                json_encode($filters['facility_codes'], JSON_THROW_ON_ERROR),
                json_encode($filters['match_strings'], JSON_THROW_ON_ERROR),
                icct_backend_current_user_id(),
            ],
        );
    });
}

function icct_nms_syslog_remove($id)
{
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    icct_backend_category_execute('DELETE FROM plugin_icct_nms_syslog_devices WHERE host_id=?', [
        (int) $id,
    ]);
}

/** Serialize updates while allowing native Cacti devices to share a sender address. */
function icct_nms_syslog_source_write($id, $source, callable $write)
{
    $lock = 'icct_syslog_source_' . hash('sha256', $source);
    $lock = substr($lock, 0, 64);
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,5)', [$lock]) !== 1) {
        throw new RuntimeException('Syslog source mapping is busy. Retry the change.');
    }
    try {
        $write();
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

function icct_nms_syslog_toggle($id, $enabled)
{
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    $write = static function () use ($id, $enabled) {
        icct_backend_category_execute(
            'UPDATE plugin_icct_nms_syslog_devices SET enabled=?,updated_by=?,updated_at=NOW() WHERE host_id=?',
            [$enabled ? 1 : 0, icct_backend_current_user_id(), (int) $id],
        );
    };
    $binding = icct_nms_syslog_assignment($id);
    if ($enabled && $binding) {
        icct_nms_syslog_source_write($id, icct_nms_syslog_ip($binding['source_address']), $write);
    } else {
        $write();
    }
}

/** Native discovery uses the generic new-host hook for both automatic and console additions. */
function icct_nms_syslog_device_created($host)
{
    if (in_array('automation_add_device', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
        try {
            require_once __DIR__ . '/../../../shared/services/bootstrap.php';
            icct_nms_backend();
            require_once __DIR__ . '/../../../inventory/discovery/services/automation_onboarding.php';
            // The worker registers its PID with Cacti. Console imports still have their discovery row.
            $networkId = PHP_SAPI === 'cli' ? (int) db_fetch_cell_prepared(
                'SELECT network_id FROM automation_processes WHERE pid=? AND poller_id=? LIMIT 1',
                [getmypid(), (int) $host['poller_id']]
            ) : 0;
            if (!$networkId) {
                $networkId = (int) db_fetch_cell_prepared('SELECT d.network_id FROM automation_devices d JOIN automation_networks n ON n.id=d.network_id WHERE d.ip=? AND n.poller_id=? ORDER BY d.id DESC LIMIT 1', [$host['hostname'], (int) $host['poller_id']]);
            }
            icct_nms_automation_host_created($host, $networkId);
        } catch (Throwable $error) {
            cacti_log('Automation onboarding failed for host ' . (int) $host['id'] . ': ' . $error->getMessage(), false, 'ICCT NMS');
        }
    }
    return $host;
}

function icct_nms_syslog_link_discovered(int $id, string $address, array $overrides = []): void
{
    require_once __DIR__ . '/backend/syslog.php';
    require_once __DIR__ . '/../../shared/services/protocol_preset_service.php';
    $source = icct_nms_syslog_ip($address);
    $settings = array_replace(icct_nms_protocol_presets()['syslog'] ?? [], $overrides);
    $filters = icct_backend_syslog_filters($settings);
    icct_backend_syslog_execute(
        'INSERT INTO plugin_icct_nms_syslog_devices
            (host_id, enabled, source_address, transport, max_severity, severity_codes, facility_codes, match_strings, updated_by, updated_at)
         VALUES (?,1,?,?,?,?,?,?,0,NOW()) ON DUPLICATE KEY UPDATE host_id=VALUES(host_id)',
        [$id, $source, $settings['transport'] ?? 'both',
            $filters['severity_codes'] ? max($filters['severity_codes']) : 0,
            json_encode($filters['severity_codes'], JSON_THROW_ON_ERROR),
            json_encode($filters['facility_codes'], JSON_THROW_ON_ERROR),
            json_encode($filters['match_strings'], JSON_THROW_ON_ERROR)],
    );
}
