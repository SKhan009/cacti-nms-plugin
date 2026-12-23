<?php

/**
 * Persist protocol assignments through existing NMS validation and credential services.
 */

/**
 * Load a device assignment together with its saved discovery preset.
 */
function icct_nms_discovery_assignment($id)
{
    $assignment = db_fetch_row_prepared(
        'SELECT ' .
            'd.*,p.name,p.protocol,p.enabled,p.interval_seconds,p.refresh_seconds ' .
            'FROM plugin_icct_nms_discovery_devices d LEFT JOIN plugin_icct_nms_discovery_presets p ' .
            'ON p.id=d.preset_id WHERE d.host_id=?',
        [$id],
    );
    if ($assignment) $assignment['interval_seconds'] = max(1, (int) read_config_option('poller_interval'));
    return $assignment;
}

/**
 * Create a private discovery preset; never edit a preset shared by other devices.
 */
function icct_nms_save_discovery($id, $input)
{
    // Each protocol form edits its own selection; shared observation controls preserve the other protocols.
    if (isset($input['discovery_protocol']) || !empty($input['discovery_policy'])) {
        $previous = icct_nms_discovery_assignment($id);
        $methods = $previous ? icct_backend_nd_host_methods($previous, false) : [];
        $hadMethods = (bool) $methods;
        if (isset($input['discovery_protocol'])) {
            if (!in_array($input['discovery_protocol'], ['cdp', 'lldp'], true)) {
                throw new InvalidArgumentException('Unsupported discovery protocol.');
            }
            $methods[] = $input['discovery_protocol'];
        }
        if (!empty($input['discovery_methods_present'])) {
            $observations = $input['methods'] ?? [];
            if (!is_array($observations) || array_diff($observations, ['arp', 'fdb', 'routes'])) {
                throw new InvalidArgumentException('Choose supported SNMP observation methods.');
            }
            $methods = array_merge(array_diff($methods, ['arp', 'fdb', 'routes']), $observations);
        } else {
            $input['collection_enabled'] = $hadMethods ? (int) $previous['collection_enabled'] : 1;
        }
        $input['methods'] = array_values(array_unique($methods));
    }
    $methods = $input['methods'] ?? [];
    if (!$methods) {
        icct_backend_nd_assignment_write($id, [
            'preset_id' => 0,
            'methods' => '',
            'collection_enabled' => 0,
        ]);
        return;
    }
    $preset = icct_backend_nd_preset_validate([
        'name' => 'ICCT device ' . $id . ' ' . bin2hex(random_bytes(6)),
        'methods' => $methods,
        'enabled' => 1,
        'interval_seconds' => $input['interval_seconds'] ?? '',
        'refresh_seconds' => $input['refresh_seconds'] ?? 30,
    ]);
    icct_backend_require_management();
    icct_backend_require_device_access($id);
    if (!db_fetch_cell_prepared("SELECT id FROM host WHERE id=? AND deleted=''", [$id])) {
        throw new InvalidArgumentException('Device no longer exists.');
    }
    icct_nms_store_discovery_preset($id, $preset, !empty($input['collection_enabled']));
}

function icct_nms_store_discovery_preset($id, $preset, bool $enabled)
{
    // Create a device-specific snapshot, never mutate a preset used by other devices.
    icct_backend_category_execute(
        'INSERT INTO ' .
            'plugin_icct_nms_discovery_presets(name,protocol,enabled,interval_seconds,refresh_seconds,updated_by,updated_at) ' .
            'VALUES(?,?,?,?,?,?,NOW())',
        [
            $preset['name'], $preset['protocol'], $preset['enabled'],
            $preset['interval_seconds'], $preset['refresh_seconds'], icct_backend_current_user_id(),
        ],
    );
    $presetId = (int) db_fetch_cell('SELECT LAST_INSERT_ID()');
    icct_backend_nd_store_assignment($id, [
        'preset_id' => $presetId,
        'methods' => '',
        'collection_enabled' => $enabled ? 1 : 0,
    ]);
}

/**
 * Validate native tools and assign a device-specific diagnostic profile.
 */
function icct_nms_save_diagnostics($id, $input)
{
    $tools = $input['diagnostic_tools'] ?? [];
    if (!is_array($tools) || array_diff($tools, array_keys(icct_backend_diag_available_labels()))) {
        throw new InvalidArgumentException('Unsupported diagnostic method.');
    }
    if (!$tools) {
        icct_backend_category_execute(
            'DELETE FROM plugin_icct_nms_diagnostic_devices WHERE host_id=?',
            [$id],
        );
        return;
    }
    icct_backend_require_management(3);
    icct_nms_store_diagnostic_profile($id, $input);
}

function icct_nms_store_diagnostic_profile($id, $input)
{
    $profile = icct_backend_diag_profile_validate(
        $input + [
            'diagnostic_profile_name' => 'ICCT device ' . $id . ' ' . bin2hex(random_bytes(6)),
        ],
    );
    icct_backend_category_execute(
        'INSERT INTO ' .
            ('plugin_icct_nms_diagnostic_profiles(name,tools,ping_count,trace_hops,bandwidth_seconds,' .
                'arp_interface,pathchar_hops,pathchar_timeout,' .
                'updated_by,updated_at) ') .
            'VALUES(?,?,?,?,?,?,?,?,?,NOW())',
        array_merge(array_values($profile), [icct_backend_current_user_id()]),
    );
    icct_backend_category_execute(
        'INSERT INTO plugin_icct_nms_diagnostic_devices(host_id,profile_id) VALUES(?,?) ON DUPLICATE KEY UPDATE profile_id=VALUES(profile_id)',
        [$id, (int) db_fetch_cell('SELECT LAST_INSERT_ID()')],
    );
}

/**
 * Store credentials through the encrypted service and assign a private SSH preset.
 */
function icct_nms_save_ssh($id, $input, bool $wizard = false)
{
    icct_backend_ssh_https();
    icct_backend_ssh_manage();
    icct_backend_ssh_require_schema();
    $old = db_fetch_row_prepared(
        'SELECT p.* FROM plugin_icct_nms_ssh_devices d JOIN plugin_icct_nms_ssh_presets p ON p.id=d.preset_id WHERE d.host_id=?',
        [$id],
    );
    require_once __DIR__ . '/protocol_preset_service.php';
    require_once __DIR__ . '/../../ssh/session_timeout.php';
    $settings = ($old ?: []) + icct_nms_device_protocol_preset((int) $id, 'ssh');
    // Command limits and transport keepalives are independent of interactive inactivity.
    foreach (['command_timeout', 'keepalive'] as $field) {
        if (isset($settings[$field])) $input[$field] = $settings[$field];
    }
    $sessionTimeout = icct_nms_ssh_session_seconds($input['session_timeout'] ??
        (!empty($old['id']) ? icct_nms_ssh_saved_timeout((int) $old['id']) :
            ($settings['session_timeout'] ?? ICCT_SSH_SESSION_DEFAULT)));
    if ($wizard) {
        if (isset($settings['retries'])) $input['retries'] = $settings['retries'];
        $input['monitoring'] = '1';
    }
    $values = icct_backend_ssh_preset_values(
        $input + [
            'name' => 'ICCT ' . $id . ' ' . bin2hex(random_bytes(6)),
            'description' => 'Device-specific ICCT Device Mgmt configuration',
            'enabled' => 1,
        ],
    );
    $secret = $input['secret'] ?? '';
    $phrase = $input['passphrase'] ?? '';
    if (
        !is_string($secret) ||
        !is_string($phrase) ||
        strlen($secret) > 65536 ||
        strlen($phrase) > 1024 ||
        strpos($secret, "\0") !== false ||
        strpos($phrase, "\0") !== false
    ) {
        throw new InvalidArgumentException('Invalid SSH credential.');
    }
    $upload = $_FILES['key_file'] ?? null;
    if ($upload && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if (
            $values['auth_method'] !== 'key' ||
            $secret !== '' ||
            $upload['error'] !== UPLOAD_ERR_OK ||
            !is_uploaded_file($upload['tmp_name']) ||
            $upload['size'] > 65536
        ) {
            throw new InvalidArgumentException('Choose one private key file no larger than 64 KB.');
        }
        $secret = file_get_contents($upload['tmp_name']);
    }
    if ($phrase !== '' && $secret === '') {
        throw new InvalidArgumentException('Provide the key when changing its passphrase.');
    }
    if ($secret !== '') {
        if ($values['auth_method'] === 'key') {
            icct_backend_ssh_key_envelope($secret);
        }
        $credential = icct_backend_ssh_rpc(
            icct_backend_ssh_ticket('credential') + [
                'auth_method' => $values['auth_method'],
                'secret' => $secret,
                'passphrase' => $phrase,
            ],
        );
        $ref = $credential['credential_ref'];
    } else {
        if (!$old || $old['auth_method'] !== $values['auth_method']) {
            throw new InvalidArgumentException(
                'Provide a credential for this authentication method.',
            );
        }
        $ref = $old['credential_ref'];
    }
    $preset = (int) sql_save(
        $values + [
            'id' => 0,
            'credential_ref' => $ref,
            'revision' => 1,
            'updated_by' => icct_backend_current_user_id(),
            'updated_at' => icct_backend_now(),
        ],
        'plugin_icct_nms_ssh_presets',
    );
    if (!$preset) {
        throw new RuntimeException('SSH preset was not saved.');
    }
    icct_backend_category_execute(
        'REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        ['ssh_session_timeout_' . $preset, (string) $sessionTimeout]
    );
    // Keep verification evidence. Existing NMS compares it against the current endpoint before use.
    icct_backend_category_execute(
        'INSERT INTO ' .
            'plugin_icct_nms_ssh_devices(host_id,preset_id,monitoring,updated_by,updated_at) ' .
            'VALUES(?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE ' .
            'preset_id=VALUES(preset_id),monitoring=VALUES(monitoring),revision=revision+1,updated_by=VALUES(updated_by),updated_at=NOW()',
        [$id, $preset, isset($input['monitoring']) ? 1 : 0, icct_backend_current_user_id()],
    );
    if ($wizard) {
        $device = icct_backend_ssh_device($id);
        if (!$device['host_key'] || $device['verified_endpoint'] !== $device['endpoint']) {
            // The broker observes only the public key. It sends no saved credential.
            $observation = icct_backend_ssh_rpc(icct_backend_ssh_ticket('observe', $id));
            return $observation + ['revision'=>(int)$device['device_revision']];
        }
    }
    if (isset($input['monitoring'])) icct_nms_ssh_assignment_graphs((int)$id);
    return null;
}

/** A separate, explicit confirmation must still match the exact endpoint and device revision. */
function icct_nms_confirm_ssh_host(int $id, array $input): void
{
    icct_backend_ssh_https();
    icct_backend_ssh_manage();
    icct_backend_require_device_access($id);
    $device = icct_backend_ssh_device($id);
    $key = db_fetch_cell_prepared(
        'SELECT observed_key FROM plugin_icct_nms_ssh_devices WHERE host_id=? AND observed_endpoint=? AND revision=?',
        [$id, $device['endpoint'], $device['device_revision']]
    );
    if (!$key || ($device['host_key'] && $device['verified_endpoint'] === $device['endpoint']) ||
        ($input['endpoint'] ?? '') !== $device['endpoint'] ||
        ($input['revision'] ?? '') !== (string)$device['device_revision'] ||
        !hash_equals(icct_backend_ssh_fingerprint($key), (string)($input['fingerprint'] ?? ''))) {
        throw new RuntimeException('The SSH verification details changed. Reload the device and verify again.');
    }
    icct_backend_category_execute(
        'UPDATE plugin_icct_nms_ssh_devices SET host_key=observed_key,verified_endpoint=observed_endpoint,
         verified_at=NOW(),verified_by=?,revision=revision+1
         WHERE host_id=? AND revision=? AND BINARY observed_key=? AND observed_endpoint=?',
        [icct_backend_current_user_id(), $id, $device['device_revision'], $key, $device['endpoint']]
    );
    $current = icct_backend_ssh_device($id);
    if ($current['host_key'] !== $key || $current['verified_endpoint'] !== $current['endpoint']) {
        throw new RuntimeException('SSH verification changed. Reload and verify again.');
    }
    icct_nms_ssh_assignment_graphs($id);
}

function icct_nms_ssh_assignment_graphs(int $id): void
{
    require_once __DIR__ . '/protocol_preset_service.php';
    require_once __DIR__ . '/../../../inventory/discovery/services/ssh_graph_sync.php';
    icct_nms_sync_ssh_graphs($id, icct_nms_device_type_preset($id));
}

/** Detach only this device's assignment; shared definitions and secrets remain intact. */
function icct_nms_remove_protocol($id, $host, $input)
{
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    switch ($input['protocol'] ?? '') {
        case 'snmp':
            // Removal changes native polling only; legacy or unused credentials are not edits.
            return icct_backend_device_save($id, array_replace($host, ['snmp_version' => 0]));
        case 'cdp':
        case 'lldp':
            $assignment = icct_nms_discovery_assignment($id);
            if (!$assignment) {
                return;
            }
            $methods = array_values(
                array_diff(icct_backend_nd_host_methods($assignment, false), [$input['protocol']]),
            );
            return icct_nms_save_discovery($id, [
                'methods' => $methods,
                'collection_enabled' => !empty($assignment['collection_enabled']),
                'interval_seconds' => $assignment['interval_seconds'],
                'refresh_seconds' => $assignment['refresh_seconds'],
            ]);
        case 'discovery':
            return icct_nms_save_discovery($id, ['methods' => []]);
        case 'ntp':
            return icct_backend_category_execute(
                'DELETE FROM plugin_icct_nms_ntp_monitors WHERE host_id=?',
                [(int) $id],
            );
        case 'netflow':
            return icct_nms_netflow_remove($id);
        case 'snmp_notifications':
            return icct_nms_save_trap_sender($id, []);
        case 'syslog':
            return icct_nms_syslog_remove($id);
        case 'serial':
            return icct_backend_serial_assign($id, [
                'connection_id' => 0,
                'assignment_revision' => $input['assignment_revision'] ?? '',
            ]);
        case 'ssh':
            return icct_backend_category_execute(
                'DELETE FROM plugin_icct_nms_ssh_devices WHERE host_id=?',
                [$id],
            );
        default:
            throw new InvalidArgumentException('Unsupported saved protocol removal.');
    }
}

/** Toggle only this device, retaining native SNMP credentials and all saved assignments. */
function icct_nms_toggle_protocol($id, $host, $input)
{
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    $protocol = $input['protocol'] ?? '';
    if (
        !in_array(
            $protocol,
            ['cdp', 'lldp', 'snmp', 'snmp_notifications', 'ssh', 'serial', 'syslog', 'netflow', 'ntp'],
            true,
        ) ||
        !in_array($input['enabled'] ?? '', ['0', '1'], true)
    ) {
        throw new InvalidArgumentException('Invalid protocol state.');
    }
    $enabled = $input['enabled'] === '1';
    // Reconcile Syslog on every explicit selection, including an already-enabled flag.
    // A prior selection can be missing its receiver binding or have a stale enabled bit.
    if ($protocol === 'syslog') {
        icct_nms_syslog_toggle($id, $enabled, $host);
        icct_backend_protocol_state_write($id, $protocol, $enabled);
        return;
    }
    if ($protocol === 'ssh') {
        // The wizard switch is the single monitoring control. Repair stale off bits
        // without invalidating live sessions on a no-op toggle.
        icct_backend_category_execute(
            'UPDATE plugin_icct_nms_ssh_devices SET monitoring=?,revision=revision+1 WHERE host_id=? AND monitoring<>?',
            [(int)$enabled, $id, (int)$enabled]
        );
        icct_backend_protocol_state_write($id, $protocol, $enabled);
        if ($enabled && db_fetch_cell_prepared('SELECT preset_id FROM plugin_icct_nms_ssh_devices WHERE host_id=?', [$id])) {
            icct_nms_ssh_assignment_graphs((int)$id);
        }
        return;
    }
    if (icct_backend_protocol_enabled($id, $protocol) === $enabled) {
        return;
    }
    if ($protocol === 'snmp') {
        $key = 'protocol_snmp_version_' . (int) $id;
        if (!$enabled && (int) $host['snmp_version'] > 0) {
            icct_backend_category_execute(
                'REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
                [$key, (string) $host['snmp_version']],
            );
        }
        $version = $enabled
            ? ((int) $host['snmp_version'] ?:
            (int) db_fetch_cell_prepared(
                'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
                [$key],
            ))
            : 0;
        if ($enabled && !in_array($version, [1, 2, 3], true)) {
            throw new InvalidArgumentException('Configure SNMP before enabling it.');
        }
        // Preserve unused native fields exactly, including blank legacy algorithms.
        $values = array_replace($host, ['snmp_version' => $version]);
        icct_backend_device_save($id, $values);
    }
    if ($protocol === 'netflow') {
        icct_backend_category_execute(
            'UPDATE plugin_icct_nms_netflow_devices SET enabled=?,updated_at=NOW() WHERE host_id=?',
            [$enabled ? 1 : 0, (int) $id],
        );
    }
    icct_backend_protocol_state_write($id, $protocol, $enabled);
}

require_once __DIR__ . '/../../syslog/services/syslog_service.php';
