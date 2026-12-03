<?php

require_once __DIR__ . '/ntp_service.php';
require_once __DIR__ . '/ntp_metrics.php';

/** New devices inherit the ordinary protocol defaults, as other protocols do. */
function icct_nms_ntp_new_device_defaults(): array
{
    require_once __DIR__ . '/../../shared/services/protocol_preset_service.php';
    return icct_nms_protocol_presets()['ntp'] ?? [];
}

/** Use the server endpoint, never the browser Host header or forwarded address. */
function icct_nms_ntp_cacti_address(): string
{
    $address = $_SERVER['SERVER_ADDR'] ?? '';
    if (filter_var($address, FILTER_VALIDATE_IP)) return $address;
    $address = gethostbyname(gethostname());
    return filter_var($address, FILTER_VALIDATE_IP) ? $address : '';
}

/** Shared fixed endpoint for protocol presets, device types and add/edit forms. */
function icct_nms_ntp_form_server_address(array $settings): string
{
    $address = trim((string) ($settings['server_address'] ?? ''));
    return $address !== '' ? $address : icct_nms_ntp_cacti_address();
}

function icct_nms_ntp_options(array $input, array $previous = []): array
{
    $retention = $input['retention_days'] ?? $previous['retention_days'] ?? 30;
    $retention = icct_backend_topology_integer($retention, 1, 3650, 'NTP history retention days');
    // The form always enables every group, including when a saved preset/type has an older subset.
    if (($input['ntp_graph_selection'] ?? '') === 'all') {
        return ['retention_days' => $retention, 'graphs' => array_keys(icct_nms_ntp_graph_groups())];
    }
    $graphs = $input['graphs'] ?? (isset($input['ntp_graph_selection']) ? [] : ($previous['graphs'] ?? array_keys(icct_nms_ntp_graph_groups())));
    if (is_string($graphs)) $graphs = json_decode($graphs, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($graphs) || !$graphs || array_diff($graphs, array_keys(icct_nms_ntp_graph_groups()))) {
        throw new InvalidArgumentException('Select at least one supported NTP graph.');
    }
    return ['retention_days' => $retention, 'graphs' => array_values(array_unique($graphs))];
}

/** Keep preset controls and their stored policy in agreement, including migrated defaults. */
function icct_nms_ntp_preset_rules(array $settings, array $previous = [], array $input = []): array
{
    require_once __DIR__ . '/../../../fcaps/services/fcaps_service.php';
    $rules = $previous['alarm_rules'] ?? $previous['migrated_alarm_rules'] ?? array_values(icct_nms_ntp_fault_default_preset());
    if ($settings['expected_source'] !== '' && !array_filter($rules, static fn($r) => $r['parameter'] === 'source_matches')) {
        $rules[] = icct_nms_ntp_fault_default_preset()['source_matches'];
    }
    $supported = icct_nms_ntp_fault_parameters($settings['method'] === 'auto' ? null : $settings['method']);
    $rules = array_values(array_filter($rules, static fn($r) => isset($supported[$r['parameter']]) && ($r['parameter'] !== 'source_matches' || $settings['expected_source'] !== '')));
    foreach ($rules as &$rule) {
        foreach (['absolute_offset_ms' => 'maximum_offset_ms', 'peer_delay_ms' => 'maximum_delay_ms'] as $parameter => $field) {
            if ($rule['parameter'] === $parameter && $settings[$field] !== '') $rule['maximum'] = (float) $settings[$field];
        }
        if ($rule['parameter'] === 'synchronized' && $settings['alarm_unsynchronized'] !== '') $rule['enabled'] = $settings['alarm_unsynchronized'] === '1';
        if ($rule['parameter'] === 'source_matches') $rule['expected_source'] = $settings['expected_source'];
        if (isset($input['alarm_severity'])) $rule['severity'] = $input['alarm_severity'];
        if (isset($input['alarm_email_recipients'])) {
            $rule['email_recipients'] = $input['alarm_email_recipients'];
            $rule['email'] = trim($input['alarm_email_recipients']) !== '';
            $rule['audio'] = !empty($input['alarm_audio']);
        }
    }
    unset($rule);
    return icct_nms_fault_validate($rules, [], []);
}

/** Only explicit application may replace a saved device's NTP alarm policy. */
function icct_nms_ntp_apply_alarm_preset(int $id, array $preset, string $method): void
{
    require_once __DIR__ . '/../../../fcaps/services/fcaps_service.php';
    $rules = $preset['alarm_rules'] ?? $preset['migrated_alarm_rules'] ?? [];
    if (!array_key_exists('alarm_rules', $preset) && !array_key_exists('migrated_alarm_rules', $preset)) return;
    $supported = icct_nms_ntp_fault_parameters($method);
    $rules = array_values(array_filter($rules, static fn($r) => isset($supported[$r['parameter']])));
    $rules = icct_nms_fault_validate($rules, [], []);
    $raw = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['fault_rules_' . $id]);
    $existing = $raw ? json_decode($raw, true, 64, JSON_THROW_ON_ERROR) : [];
    $all = array_merge(array_values(array_filter($existing, static fn($r) => ($r['source'] ?? '') !== 'ntp')), $rules);
    if (count($all) > 100) throw new InvalidArgumentException('NTP preset would exceed the 100-rule device limit.');
    icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())', ['fault_rules_' . $id, json_encode($all, JSON_THROW_ON_ERROR)]);
}

function icct_nms_ntp_binding(int $id): array
{
    $row = db_fetch_row_prepared('SELECT * FROM plugin_icct_nms_ntp_bindings WHERE host_id=?', [$id]) ?: [];
    if ($row) $row['settings'] = json_decode($row['settings_json'], true, 32, JSON_THROW_ON_ERROR);
    return $row;
}

function icct_nms_ntp_alarm_control_parameters(): array
{
    return ['maximum_offset_ms' => 'absolute_offset_ms', 'maximum_delay_ms' => 'peer_delay_ms',
        'alarm_unsynchronized' => 'synchronized', 'expected_source' => 'source_matches'];
}

/** Read the same FCAPS policy in every editor; complex rules stay in the alarm editor. */
function icct_nms_ntp_alarm_controls(array $rules): array
{
    $values = $locked = [];
    foreach (icct_nms_ntp_alarm_control_parameters() as $field => $parameter) {
        $matches = array_values(array_filter($rules, static fn($r) => ($r['source'] ?? '') === 'ntp' && ($r['parameter'] ?? '') === $parameter));
        $values[$field] = '';
        $rule = $matches[0] ?? [];
        $condition = in_array($field, ['maximum_offset_ms', 'maximum_delay_ms'], true) ? 'above' : 'equals';
        $locked[$field] = count($matches) > 1 || ($rule && (($rule['condition'] ?? '') !== $condition ||
            ($condition === 'equals' && (float) ($rule['maximum'] ?? -1) !== 0.0)));
        if (count($matches) === 1 && !$locked[$field]) {
            $values[$field] = $field === 'alarm_unsynchronized' ? (!empty($rule['enabled']) ? '1' : '0') :
                (empty($rule['enabled']) ? '' : ($field === 'expected_source' ? $rule['expected_source'] ?? '' : $rule['maximum'] ?? ''));
        }
    }
    return ['values' => $values, 'locked' => $locked];
}

/** Edit only explicitly submitted simple limits; preserve other rules and their metadata. */
function icct_nms_ntp_update_alarm_controls(array $rules, array $values, array $input): array
{
    require_once __DIR__ . '/../../../fcaps/services/fcaps_service.php';
    $controls = icct_nms_ntp_alarm_controls($rules);
    foreach (icct_nms_ntp_alarm_control_parameters() as $field => $parameter) {
        if (!array_key_exists($field, $input)) continue;
        $next = $values[$field];
        $before = $controls['values'][$field];
        if ((string) $next === (string) $before || (is_numeric($next) && is_numeric($before) && (float) $next === (float) $before)) continue;
        if ($controls['locked'][$field]) throw new InvalidArgumentException('Edit the multiple or custom NTP rules in Alarms before changing ' . $field . '.');
        $index = null;
        foreach ($rules as $key => $rule) if (($rule['source'] ?? '') === 'ntp' && ($rule['parameter'] ?? '') === $parameter) $index = $key;
        if ($index === null && $next === '') continue;
        $rule = $index === null ? icct_nms_ntp_fault_default_preset()[$parameter] : $rules[$index];
        if ($field === 'alarm_unsynchronized') $rule['enabled'] = $next === '1';
        elseif ($next === '') $rule['enabled'] = false;
        else {
            $rule[$field === 'expected_source' ? 'expected_source' : 'maximum'] = $field === 'expected_source' ? $next : (float) $next;
            $rule['enabled'] = true;
        }
        $rule = icct_nms_fault_validate([$rule], [], [])[0];
        if ($index === null) $rules[] = $rule; else $rules[$index] = $rule;
    }
    if (count($rules) > 100) throw new InvalidArgumentException('NTP settings would exceed the 100-rule device limit.');
    return $rules;
}
