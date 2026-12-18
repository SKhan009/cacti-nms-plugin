<?php

/** Use reported metadata; names alone cannot distinguish virtual NICs from Ethernet. */
function icct_nms_port_type_label(array $port)
{
    if (!empty($port['interface_type'])) {
        return $port['interface_type'];
    }
    return [6 => 'Ethernet (copper or fiber)', 24 => 'Loopback', 53 => 'Virtual interface',
        71 => 'Wi-Fi', 131 => 'Tunnel', 135 => 'VLAN', 136 => 'VLAN',
        161 => 'Bond', 209 => 'Bridge'][$port['type'] ?? 0] ?? 'Unclassified';
}

/** Classify reported interfaces without guessing from their names. */
function icct_nms_port_kind(array $port)
{
    if (!empty($port['interface_kind'])) {
        return $port['interface_kind'];
    }
    if (
        in_array($port['type'] ?? null, [24, 53, 131, 135, 136, 161, 209], true) ||
        ($port['connector'] ?? null) === 2
    ) {
        return 'Software';
    }
    if (($port['connector'] ?? null) === 1 || ($port['type'] ?? null) === 6) {
        return 'Physical';
    }
    return 'Unclassified';
}

function icct_nms_port_state_label($value)
{
    return [
        1 => 'UP',
        2 => 'DOWN',
        3 => 'TESTING',
        4 => 'UNKNOWN',
        5 => 'DORMANT',
        6 => 'NOT PRESENT',
        7 => 'LOWER LAYER DOWN',
    ][$value ?? 0] ?? 'Not recorded';
}

/** Admin down and operational up is a contradictory/transitional observation. */
function icct_nms_port_status_conflict(array $port): bool
{
    return empty($port['hardware']) && ($port['admin'] ?? null) === 2 && ($port['oper'] ?? null) === 1;
}

/** Port indicators represent the reported operational link, not alarm severity.
 * Keep admin status independent, including devices reporting Oper UP / Admin DOWN.
 */
function icct_nms_port_link_tone(array $port, bool $fresh): string
{
    if (!empty($port['placeholder']) || !$fresh) return 'unknown';
    $admin = $port['admin'] ?? null;
    $oper = $port['oper'] ?? null;
    if ($oper === 1) return 'up';
    if (in_array($oper, [2, 7], true)) {
        return empty($port['hardware']) && $admin === 1 ? 'amber' : 'down';
    }
    return 'unknown';
}

/** Display last reported values during a failed/partial poll, explicitly marked.
 * Raw admin/oper and freshness remain unchanged for alarm and rate evaluation.
 */
function icct_nms_port_display_state(array $port, bool $fresh, int $collected = 0): array
{
    $display = ['admin'=>null, 'oper'=>null, 'retained'=>[], 'reported_at'=>[]];
    if (empty($port['placeholder'])) {
        foreach (['admin'=>3, 'oper'=>7] as $field=>$max) {
            $raw = $port[$field] ?? null;
            $valid = is_int($raw) && $raw >= 1 && $raw <= $max;
            if ($fresh && $valid) {
                $display[$field] = $raw;
                $display['reported_at'][$field] = $collected;
            } else {
                $last = $port['last_reported'][$field] ?? $raw;
                if (is_int($last) && $last >= 1 && $last <= $max) {
                    $display[$field] = $last;
                    $display['retained'][] = $field;
                    // A legacy retained value may not have an individual timestamp.
                    $display['reported_at'][$field] = (int) ($port['last_reported_at'][$field] ?? ($valid && $last === $raw ? $collected : 0));
                }
            }
        }
    }
    $effective = array_replace($port, ['admin'=>$display['admin'], 'oper'=>$display['oper']]);
    $display['field_tones'] = [
        'admin' => icct_nms_port_field_tone($display['admin']),
        'oper' => icct_nms_port_field_tone($display['oper']),
    ];
    $display['tone'] = icct_nms_port_link_tone($effective, true);
    $display['conflict'] = icct_nms_port_status_conflict($effective);
    $display['status'] = match ($display['tone']) {
        'up' => 'Operational Up',
        'amber', 'down' => 'Operational Down',
        default => 'Unknown',
    };
    return $display;
}

/** A table cell represents its own IF-MIB field, never the combined state. */
function icct_nms_port_field_tone($value): string
{
    return match ($value) {1 => 'up', 2, 7 => 'down', 3, 5, 6 => 'amber', default => 'unknown'};
}

/** Capture evidence at collection time; never manufacture an earlier outage or a repair actor. */
function icct_nms_port_evidence(
    array $previous,
    array $port,
    array $view,
    array $transition,
    $contextChanged,
) {
    $fresh = !empty($view['fresh']) && ($port['name'] ?? '') === $transition['name'];
    $sample = $fresh ? (int) $view['collected'] : null;
    $old = !$contextChanged ? $previous['details'] ?? [] : [];
    $active = icct_nms_port_alarm_severity($transition['active']);
    $incident = $old['incident_key'] ?? null;
    $start = $old['down_since'] ?? null;
    $end = $old['recovered_at'] ?? null;
    if (($active || $transition['event'] === 'Cleared') && $incident === null) {
        $incident = bin2hex(random_bytes(16));
        // An already-active legacy alarm has no trustworthy historical start timestamp.
        $start =
            $fresh && $active && ($contextChanged || empty($previous['active'])) ? $sample : null;
        $end = null;
    } elseif ($transition['event'] === 'Raised') {
        $incident = bin2hex(random_bytes(16));
        $start = $sample;
        $end = null;
    }
    $issue = $old['issue'] ?? null;
    // The cause can change while one incident remains active, even when both
    // rules use the same severity. Missing readings must retain the last cause.
    if ($fresh && icct_nms_port_alarm_severity($transition['state'])) {
        $issue =
            ($port['admin'] ?? null) === 2
                ? 'The device reports the interface administratively DOWN. The user or system that disabled it is not reported.'
                : (($port['oper'] ?? null) === 7
                    ? 'The device reports a lower-layer interface DOWN. The underlying link has not become operational.'
                    : (($port['admin'] ?? null) === 1
                        ? 'The interface is enabled but reports its operational link DOWN. The device does not report the physical root cause.'
                        : 'The device reports its operational link DOWN. Current administrative status and physical root cause are not reported.'));
    }
    if ($fresh && $active && !empty($port['hardware'])) {
        $issue = 'Hardware is absent from the current OS inventory or its connector reports disconnected.';
    }
    $recovery = $transition['event'] === 'Raised' ? null : $old['recovery'] ?? null;
    if (
        $fresh &&
        $transition['event'] === 'Cleared' &&
        (!empty($port['hardware']) || ($port['admin'] ?? null) === 1) &&
        ($port['oper'] ?? null) === 1
    ) {
        $end = $sample;
        $recovery =
            'Automatic recovery detection: the collector observed administrative and operational status return to UP. No repair command was issued; the actual repair actor is not reported.';
    }
    if ($fresh && !empty($port['hardware']) && $transition['event'] === 'Cleared') {
        $recovery = 'The collector detected the hardware again or the connector reported connected.';
    }
    $last = $sample ?? ($old['last_sample'] ?? null);
    $duration =
        $start !== null && $last !== null && ($end ?? $last) >= $start
            ? ($end ?? $last) - $start
            : null;
    $interface = $fresh && empty($port['hardware']) &&
        (str_starts_with($view['source'] ?? '', 'SNMP') || str_starts_with($view['source'] ?? '', 'Cacti graph RRD'));
    return [
        'version' => 1,
        'previous_admin_status' => $previous['admin'] ?? null,
        'previous_oper_status' => $previous['oper'] ?? null,
        'kind' => $fresh ? icct_nms_port_kind($port) : $old['kind'] ?? null,
        'source' => $fresh ? $view['source'] ?? null : $old['source'] ?? null,
        'if_last_change_ticks' => $fresh
            ? $port['last_change_ticks'] ?? null
            : $old['if_last_change_ticks'] ?? null,
        'uptime_ticks' => $fresh ? $view['uptime_ticks'] ?? null : $old['uptime_ticks'] ?? null,
        'if_type' => $fresh ? $port['type'] ?? null : $old['if_type'] ?? null,
        // Event-specific IF-MIB evidence: never backfill from a previous sample.
        'if_descr' => $interface
            ? ($port['description'] ?? null) : null,
        'if_speed_bps' => $interface
            ? ($port['speed_bps'] ?? null) : null,
        'if_descr_oid' => $interface
            && trim((string) ($port['description'] ?? '')) !== '' && (int) ($port['index'] ?? 0) > 0
            ? '1.3.6.1.2.1.2.2.1.2.' . (int) $port['index'] : null,
        'connector_present' => $fresh
            ? $port['connector'] ?? null
            : $old['connector_present'] ?? null,
        'incident_key' => $incident,
        'down_since' => $start,
        'last_sample' => $last,
        'recovered_at' => $end,
        'observed_down_seconds' => $duration,
        'issue' => $issue,
        'recovery' => $recovery,
        'auto_acknowledge' => $active && $fresh,
        'observation_gap' =>
            ($transition['event'] !== 'Raised' && !empty($old['observation_gap'])) ||
            (!$fresh && $incident !== null && $end === null),
    ];
}

function icct_nms_port_duration_text($seconds)
{
    if ($seconds === null) {
        return 'Not recorded';
    }
    $seconds = (int) $seconds;
    return sprintf(
        '%dd %02dh %02dm %02ds',
        intdiv($seconds, 86400),
        intdiv($seconds % 86400, 3600),
        intdiv($seconds % 3600, 60),
        $seconds % 60,
    );
}

/** An absent severity is not a second status label; retain only the recorded state. */
function icct_nms_port_history_severity($severity, $state)
{
    if ($severity !== null && $severity !== '' && $severity !== 'None') {
        return $severity;
    }
    return $state !== null && $state !== '' ? $state : 'Not recorded';
}
