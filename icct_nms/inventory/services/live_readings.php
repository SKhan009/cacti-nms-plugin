<?php

/** Device readings are independent of alarm rules and never start a collection. */
function icct_nms_device_live_readings($host)
{
    $id = (int) $host['id'];
    require_once __DIR__ . '/../../shared/services/device_readings.php';
    require_once __DIR__ . '/../../dashboard/map/services/map_service.php';
    $sources = icct_nms_link_sources($id);
    $ping = icct_nms_link_diagnostics([
        'id' => $id, 'status' => icct_backend_device_status_name($host),
        'diagnostics' => is_realm_allowed(3) ? icct_backend_diag_selected_labels($id) : [],
        'diagnostic_measurement' => icct_nms_map_measurement($host),
    ], $sources['ping'] ?? []);
    require_once __DIR__ . '/configured_readings.php';
    $base = icct_nms_poller_seconds();
    $rules = icct_nms_fault_rules($id);
    $observations = array_filter($rules, static fn($r) => in_array($r['source'] ?? '', ['snmp','iperf3_udp'], true))
        ? icct_nms_fault_observations($host) : [];
    $rows = icct_nms_configured_readings($host, $rules, $observations, $base);
    // Preserve non-graph diagnostic alarm readings, once per parameter.
    $extra = [];
    foreach ($rules as $index => $rule) {
        if (($rule['source'] ?? '') !== 'iperf3_udp') continue;
        $key = 'iperf3_udp:' . ($rule['parameter'] ?? '');
        $matches = array_values(array_filter($observations, static fn($r) => isset($r['rule']) && (string)$r['rule'] === (string)$index));
        $fields = icct_nms_fault_summary_fields($rule, $matches);
        if (!isset($extra[$key])) $extra[$key] = ['source'=>'iPerf3 UDP', 'name'=>$rule['parameter'], 'units'=>$fields['units'],
            'reading'=>$fields['reading'], 'alarm_enabled'=>'No', 'rules'=>[]];
        $extra[$key]['rules'][] = icct_nms_reading_rule($rule, $matches[0]['value'] ?? null);
        if (!empty($rule['enabled'])) $extra[$key]['alarm_enabled'] = 'Yes';
    }
    $rows = array_merge($rows, array_values($extra));
    $ntp = icct_nms_ntp_assignment($id) ? icct_nms_ntp_latest($id) : null;
    if ($ntp !== null) {
        $ntp['readings'] = icct_nms_ntp_reading_values($ntp);
        $ntp['last_success_display'] = icct_nms_ntp_clock_time($ntp['last_success'], '—');
        $ntp['last_attempt_display'] = icct_nms_protocol_time($ntp['last_attempt']);
        $rows[] = [
            'source' => 'NTP', 'name' => 'Collection status', 'units' => '—',
            'reading' => $ntp['status'], 'alarm_enabled' => '—',
        ];
        $rows[] = [
            'source' => 'NTP', 'name' => 'Last polled', 'units' => '—',
            'reading' => $ntp['last_attempt_display'], 'alarm_enabled' => '—',
        ];
        foreach (icct_nms_ntp_reading_parameters(icct_nms_ntp_effective_method(icct_nms_ntp_assignment($id))) as $field => [$label, $units]) {
            $parameter = $field === 'collection_ok' ? 'collection_available' : $field;
            $enabledRule = array_filter($rules, static fn($rule) => ($rule['source'] ?? '') === 'ntp' && ($rule['parameter'] ?? '') === $parameter && !empty($rule['enabled']));
            $value = $ntp['readings'][$field] ?? null;
            $rows[] = [
                'source' => 'NTP', 'name' => $label, 'units' => $units,
                'reading' => is_numeric($value)
                    ? number_format((float) $value, 3, '.', '')
                    : '—',
                'alarm_enabled' => $enabledRule ? 'Yes' : 'No',
            ];
        }
    }
    foreach (icct_nms_device_ping_fields($ping) as $label => $value) {
        $rows[] = ['source'=>'Diagnostics', 'name'=>$label, 'units'=>'—', 'reading'=>(string) $value, 'alarm_enabled'=>'—'];
    }
    if (icct_nms_netflow_assignment($id)) {
        $enabled = $host['disabled'] === '' && icct_backend_protocol_enabled($id, 'netflow');
        $live = $enabled ? icct_nms_visible_flow_readings($id, $sources['flow'] ?? []) : null;
        $rows[] = [
            'source' => 'NetFlow / IPFIX', 'name' => 'Flow collection', 'units' => '—',
            'reading' => !$enabled ? 'Disabled' : (isset($live['flows'])
                ? round($live['flows'], 3) . ' records in the last 5 minutes' .
                    (!empty($live['latest_epoch']) ? ' · latest ' . icct_nms_protocol_time((int) $live['latest_epoch']) : '')
                : ($live['health'] ?? 'Not collected')),
            'alarm_enabled' => '—',
        ];
        $rows[] = ['source'=>'NetFlow / IPFIX', 'name'=>'Last report date and time', 'units'=>'—',
            'reading'=>!empty($live['observed_epoch']) ? icct_nms_protocol_time((int) $live['observed_epoch']) : '—', 'alarm_enabled'=>'—'];
        foreach (icct_nms_netflow_metrics() as $metric => [$label, $unit]) {
            $value = $live['values'][$metric] ?? null;
            $rows[] = [
                'source' => 'NetFlow / IPFIX', 'name' => $label, 'units' => $unit,
                'reading' => $value !== null && is_numeric($value)
                    ? number_format((float) $value, 3, '.', '')
                    : '—',
                'alarm_enabled' => '—',
            ];
        }
    }
    return ['rows' => $rows, 'ntp' => $ntp, 'poller_seconds' => $base];
}
