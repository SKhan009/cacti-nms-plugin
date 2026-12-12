<?php

/** Fresh per-device state shared by UI, scheduled collectors and interactive services. */
function icct_backend_protocol_enabled($id, $protocol)
{
    if (!(int) $id) {
        return (string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
            ['protocol_default_disabled_' . $protocol],
        ) !== '1';
    }
    return (string) db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
        ['protocol_disabled_' . $protocol . '_' . (int) $id],
    ) !== '1';
}
function icct_backend_protocol_state_write($id, $protocol, $enabled)
{
    icct_backend_category_execute(
        'REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        ['protocol_disabled_' . $protocol . '_' . (int) $id, $enabled ? '0' : '1'],
    );
}

/** Reject protocol settings writes while disabled; explicit SNMP enable validates settings first. */
function icct_backend_require_protocol_write($id, string $action, array $input): void
{
    $protocol = match ($action) {
        'trap_sender' => 'snmp_notifications',
        'snmp', 'ssh', 'serial', 'syslog', 'netflow', 'ntp' => $action,
        'discovery' => $input['discovery_protocol'] ?? 'snmp',
        default => null,
    };
    if ($protocol === null) return;
    if (!is_string($protocol) || !in_array($protocol, ['snmp_notifications', 'snmp', 'ssh', 'serial', 'syslog', 'netflow', 'ntp', 'cdp', 'lldp'], true)) {
        throw new InvalidArgumentException('Unsupported protocol.');
    }
    if (!icct_backend_protocol_enabled($id, $protocol) &&
        !($action === 'snmp' && ($input['enable_protocol'] ?? '') === '1')) {
        throw new RuntimeException('Enable the protocol before editing its settings.');
    }
}
