<?php

/** Device readings are independent of alarm rules and never start a collection. */
function icct_nms_device_live_readings($host)
{
    $id = (int) $host['id'];
    $rows = [];
    $rules = icct_nms_fault_rules($id);
    $observations = icct_nms_fault_observations($host);
    $rrdReadings = [];
    foreach ($rules as $index => $rule) {
        $readings = array_values(array_filter(
            $observations,
            static fn($item) => isset($item['rule']) && (string) $item['rule'] === (string) $index,
        ));
        if (($rule['source'] ?? 'rrd') === 'rrd') {
            $key = ($rule['template_id'] ?? 0) . ':' . ($rule['metric_id'] ?? 0);
            if (!isset($rrdReadings[$key])) {
                try {
                    $rrdReadings[$key] = icct_nms_fault_rrd_read(
                        $host,
                        (int) $rule['template_id'],
                        (int) $rule['metric_id'],
                    );
                } catch (Throwable $error) {
                    $rrdReadings[$key] = [['value' => null, 'reason' => 'Unavailable (no fresh sample)']];
                }
            }
            $readings = $rrdReadings[$key];
        }
        $fields = icct_nms_fault_summary_fields($rule, $readings);
        $rows[] = [
            'source' => ['rrd' => 'Cacti', 'snmp' => 'SNMP', 'ntp' => 'NTP'][
                $rule['source'] ?? 'rrd'
            ] ?? 'Measurement',
            'name' => (string) $rule['name'],
            'units' => $fields['units'],
            'reading' => $fields['reading'],
            'alarm_enabled' => !empty($rule['enabled']) ? 'Yes' : 'No',
        ];
    }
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
    if (icct_nms_netflow_assignment($id)) {
        $enabled = $host['disabled'] === '' && icct_backend_protocol_enabled($id, 'netflow');
        $live = $enabled ? icct_nms_netflow_native_current($id) : null;
        $rows[] = [
            'source' => 'NetFlow / IPFIX', 'name' => 'Flow collection', 'units' => '—',
            'reading' => !$enabled ? 'Disabled' : ($live['flows']
                ? $live['flows'] . ' flows in the last 5 minutes; latest ' .
                    icct_nms_protocol_time((int) $live['latest_epoch'])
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
    return ['rows' => $rows, 'ntp' => $ntp];
}
